<?php

namespace Tests;

use ByJG\MessageQueueClient\Connector\Pipe;
use ByJG\MessageQueueClient\Envelope;
use ByJG\MessageQueueClient\Message;
use ByJG\MessageQueueClient\RedisQueue\RedisQueueConnector;
use ByJG\Util\Uri;
use LogicException;
use PHPUnit\Framework\Attributes\WithoutErrorHandler;
use PHPUnit\Framework\TestCase;
use RedisException;

/**
 * Fails on the first backoff pause instead of taking it, so a test can tell "retried" from
 * "gave up" without waiting, and an endless retry loop ends the test instead of hanging it.
 */
class NoRetryConnector extends RedisQueueConnector
{
    #[\Override]
    protected function sleepMicros(int $micros): void
    {
        throw new LogicException('retried');
    }
}

/**
 * Talks to a scripted fake Redis server (a forked child speaking RESP on a local port), so the real
 * phpredis behaviour - the exceptions it throws - is exercised without a Redis server.
 */
class FakeRedisServerTest extends TestCase
{
    private ?int $serverPid = null;

    #[\Override]
    public function setUp(): void
    {
        if (!function_exists('pcntl_fork')) {
            $this->markTestSkipped('pcntl is required to run the fake Redis server');
        }
    }

    #[\Override]
    public function tearDown(): void
    {
        if ($this->serverPid !== null) {
            posix_kill($this->serverPid, SIGKILL);
            pcntl_waitpid($this->serverPid, $status);
            $this->serverPid = null;
        }
    }

    /**
     * Start a fake server that accepts one connection. Each command gets the reply mapped to its
     * name; unmapped, INFO gets a version and anything else a nil (an empty list, no message).
     *
     * @param array<string, string> $replies
     * @return int The port it listens on.
     */
    private function fakeServer(array $replies): int
    {
        $server = stream_socket_server('tcp://127.0.0.1:0');
        $this->assertNotFalse($server);
        $name = (string)stream_socket_get_name($server, false);
        $port = (int)substr($name, (int)strrpos($name, ':') + 1);

        $pid = pcntl_fork();
        $this->assertNotSame(-1, $pid, 'Could not fork');

        if ($pid === 0) {
            $conn = stream_socket_accept($server, 10);
            while ($conn !== false && ($line = fgets($conn)) !== false) {
                if ($line[0] !== '*') {
                    continue;
                }
                $args = [];
                for ($i = 0, $n = (int)substr($line, 1); $i < $n; $i++) {
                    fgets($conn);
                    $args[] = trim((string)fgets($conn));
                }
                $command = strtoupper($args[0]);
                $default = $command === 'INFO' ? "\$19\r\nredis_version:7.2.0\r\n" : "\$-1\r\n";
                fwrite($conn, $replies[$command] ?? $default);
            }
            // Leave without running PHPUnit's shutdown in the child.
            posix_kill(posix_getpid(), SIGKILL);
        }

        fclose($server);
        $this->serverPid = $pid;

        return $port;
    }

    private function connector(string $uri): NoRetryConnector
    {
        $connector = new NoRetryConnector();
        $connector->setUp(new Uri($uri));
        return $connector;
    }

    private function consume(RedisQueueConnector $connector): void
    {
        $connector->consume(
            new Pipe('fake_queue'),
            fn(Envelope $envelope) => Message::ACK | Message::EXIT,
            fn(Envelope $envelope, $ex) => throw $ex
        );
    }

    /**
     * A wrong password is not a lost connection: retrying cannot fix it, so consume() must throw
     * instead of retrying forever in silence.
     */
    public function testAWrongPasswordIsThrownNotRetried(): void
    {
        $port = $this->fakeServer(['AUTH' => "-WRONGPASS invalid username-password pair or user is disabled.\r\n"]);

        $this->expectException(RedisException::class);
        $this->expectExceptionMessage('WRONGPASS');

        $this->consume($this->connector("redis://user:wrong@127.0.0.1:$port"));
    }

    /**
     * Redis before 6 replies "-ERR invalid password", which phpredis does not throw: auth() just
     * returns false.
     */
    public function testAnAuthReplyOfFalseIsThrownNotRetried(): void
    {
        $port = $this->fakeServer(['AUTH' => "-ERR invalid password\r\n"]);

        $this->expectException(RedisException::class);
        $this->expectExceptionMessage('ERR invalid password');

        $this->consume($this->connector("redis://:wrong@127.0.0.1:$port"));
    }

    public function testAMissingPasswordIsThrownNotRetried(): void
    {
        $port = $this->fakeServer(['INFO' => "-NOAUTH Authentication required.\r\n"]);

        $this->expectException(RedisException::class);
        $this->expectExceptionMessage('NOAUTH');

        $this->consume($this->connector("redis://127.0.0.1:$port"));
    }

    /**
     * phpredis also raises a PHP warning for the failed lookup; PHPUnit's handler is off so that
     * warning does not fail the test.
     */
    #[WithoutErrorHandler]
    public function testAnUnknownHostIsThrownNotRetried(): void
    {
        $this->expectException(RedisException::class);
        $this->expectExceptionMessage('getaddrinfo');

        @$this->consume($this->connector("redis://no-such-host.invalid:6379"));
    }

    /**
     * The other side of the distinction: a server that is not there (yet) is a connection loss,
     * and is still retried.
     */
    public function testARefusedConnectionIsStillRetried(): void
    {
        $server = stream_socket_server('tcp://127.0.0.1:0');
        $this->assertNotFalse($server);
        $name = (string)stream_socket_get_name($server, false);
        fclose($server);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('retried');

        $this->consume($this->connector("redis://$name"));
    }
}
