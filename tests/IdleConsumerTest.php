<?php

namespace Tests;

use ByJG\MessageQueueClient\Connector\Pipe;
use ByJG\MessageQueueClient\Envelope;
use ByJG\MessageQueueClient\Message;
use ByJG\MessageQueueClient\RedisQueue\RedisQueueConnector;
use ByJG\Util\Uri;
use PHPUnit\Framework\TestCase;
use Redis;
use RedisException;

/**
 * A connector with a short BLMOVE wait, so a test can idle through several of them in seconds.
 * It counts its connections and records the backoff pauses instead of taking them.
 */
class ShortWaitConnector extends RedisQueueConnector
{
    protected const BLOCKING_POP_TIMEOUT_SECONDS = 2;
    protected const READ_TIMEOUT_MARGIN_SECONDS = 1;

    public int $connects = 0;

    /** @var list<int> */
    public array $sleeps = [];

    #[\Override]
    protected function lazyLoadRedisServer(): Redis
    {
        $this->connects++;
        return parent::lazyLoadRedisServer();
    }

    #[\Override]
    protected function sleepMicros(int $micros): void
    {
        $this->sleeps[] = $micros;
    }
}

/**
 * An idle consumer against the real Redis: BLMOVE times out every BLOCKING_POP_TIMEOUT_SECONDS and
 * the consumer waits again on the same connection; only a real connection loss reconnects.
 */
class IdleConsumerTest extends TestCase
{
    private string $host;
    private string|false $socketTimeout = false;

    /** @var list<int> */
    private array $children = [];

    #[\Override]
    public function setUp(): void
    {
        if (!function_exists('pcntl_fork')) {
            $this->markTestSkipped('pcntl is required to publish from another process');
        }
        $host = getenv('REDIS_HOST');
        $this->host = empty($host) ? '127.0.0.1' : $host;
        $this->socketTimeout = ini_get('default_socket_timeout');
    }

    #[\Override]
    public function tearDown(): void
    {
        foreach ($this->children as $pid) {
            posix_kill($pid, SIGKILL);
            pcntl_waitpid($pid, $status);
        }
        $this->children = [];
        ini_set('default_socket_timeout', (string)$this->socketTimeout);
    }

    private function redis(): Redis
    {
        $redis = new Redis();
        $redis->connect($this->host);
        return $redis;
    }

    private function connector(): ShortWaitConnector
    {
        $connector = new ShortWaitConnector();
        $connector->setUp(new Uri("redis://{$this->host}"));
        return $connector;
    }

    /**
     * Run $script in a child process, with its own Redis connection.
     *
     * @param \Closure(Redis): void $script
     */
    private function inChild(\Closure $script): void
    {
        $pid = pcntl_fork();
        $this->assertNotSame(-1, $pid, 'Could not fork');

        if ($pid === 0) {
            $script($this->redis());
            // Leave without running PHPUnit's shutdown in the child.
            posix_kill(posix_getpid(), SIGKILL);
        }

        $this->children[] = $pid;
    }

    /**
     * @return list<string> The bodies received, in order.
     */
    private function consumeUntil(ShortWaitConnector $connector, string $queue, string $lastBody): array
    {
        $received = [];
        $connector->consume(
            new Pipe($queue),
            function (Envelope $envelope) use (&$received, $lastBody) {
                $received[] = $envelope->getMessage()->getBody();
                return $envelope->getMessage()->getBody() === $lastBody ? Message::ACK | Message::EXIT : Message::ACK;
            },
            fn(Envelope $envelope, $ex) => throw $ex
        );

        return $received;
    }

    /**
     * The message arrives after the BLMOVE wait timed out, and default_socket_timeout is shorter than
     * that wait. The consumer must still be on its first connection, without having backed off.
     */
    public function testAnIdleConsumerReceivesAMessagePublishedAfterTheBlockingTimeoutWithoutReconnecting(): void
    {
        ini_set('default_socket_timeout', '1');
        $queue = 'idle_consumer_late_message';
        $this->redis()->del($queue, "$queue:processing");

        $this->inChild(function (Redis $redis) use ($queue) {
            usleep(3_000_000);
            $redis->lPush($queue, 'late');
        });

        $connector = $this->connector();
        $received = $this->consumeUntil($connector, $queue, 'late');

        $this->assertSame(['late'], $received);
        $this->assertSame(1, $connector->connects, 'A BLMOVE timeout must not reconnect');
        $this->assertSame([], $connector->sleeps, 'A BLMOVE timeout must not back off');
    }

    /**
     * Messages published between several BLMOVE timeouts arrive once each, in order, and none is
     * left in the queue or in the processing list.
     */
    public function testNoMessageIsLostOrDuplicatedAcrossBlockingTimeouts(): void
    {
        $queue = 'idle_consumer_across_timeouts';
        $this->redis()->del($queue, "$queue:processing");

        $this->inChild(function (Redis $redis) use ($queue) {
            usleep(2_500_000);
            $redis->lPush($queue, 'first');
            usleep(2_500_000);
            $redis->lPush($queue, 'second');
        });

        $connector = $this->connector();
        $received = $this->consumeUntil($connector, $queue, 'second');

        $this->assertSame(['first', 'second'], $received);
        $this->assertSame(1, $connector->connects);
        $this->assertSame([], $connector->sleeps);

        $redis = $this->redis();
        $this->assertSame(0, $redis->lLen($queue));
        $this->assertSame(0, $redis->lLen("$queue:processing"));
    }

    /**
     * The connection is killed while BLMOVE waits. That is a lost connection, not a timeout: the
     * consumer backs off once, reconnects, and receives the message published afterwards.
     */
    public function testAConnectionLostWhileIdleStillReconnects(): void
    {
        $queue = 'idle_consumer_connection_lost';
        $this->redis()->del($queue, "$queue:processing");

        $connector = $this->connector();
        $clientId = (string)$connector->getDriver()->client('id');

        $this->inChild(function (Redis $redis) use ($queue, $clientId) {
            usleep(1_000_000);
            $redis->rawCommand('CLIENT', 'KILL', 'ID', $clientId);
            usleep(500_000);
            $redis->lPush($queue, 'after-loss');
        });

        $received = $this->consumeUntil($connector, $queue, 'after-loss');

        $this->assertSame(['after-loss'], $received);
        $this->assertSame(2, $connector->connects, 'A lost connection must reconnect');
        $this->assertCount(1, $connector->sleeps, 'A lost connection must back off before reconnecting');
    }

    /**
     * The read timeout is finite: a server that accepts the connection but never answers fails the
     * command after BLOCKING_POP_TIMEOUT_SECONDS + READ_TIMEOUT_MARGIN_SECONDS (3s here), instead of
     * hanging publish() forever.
     */
    public function testPublishToAServerThatNeverAnswersFailsInsteadOfHanging(): void
    {
        // Listens, but never accepts nor answers: the connection completes from the backlog.
        $server = stream_socket_server('tcp://127.0.0.1:0');
        $this->assertNotFalse($server);
        $name = (string)stream_socket_get_name($server, false);

        $connector = new ShortWaitConnector();
        $connector->setUp(new Uri("redis://$name"));

        $start = microtime(true);
        try {
            $connector->publish(new Envelope(new Pipe('never_answered'), new Message('body')));
            $this->fail('publish() must not succeed against a server that never answers');
        } catch (RedisException $ex) {
            $this->assertStringContainsString('read error on connection', $ex->getMessage());
        } finally {
            fclose($server);
        }

        $this->assertLessThan(6, microtime(true) - $start, 'publish() must fail within the read timeout');
    }
}
