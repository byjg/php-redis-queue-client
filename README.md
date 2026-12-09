---
sidebar_key: redis-queue-client
sidebar_category: messaging
tags: [php, queue]
---

# Redis Queue Client

A simple and efficient abstraction layer for publishing and consuming messages from Redis queues using the [byjg/message-queue-client](https://opensource.byjg.com/docs/php/message-queue-client) framework.

[![Sponsor](https://img.shields.io/badge/Sponsor-%23ea4aaa?logo=githubsponsors&logoColor=white&labelColor=0d1117)](https://github.com/sponsors/byjg)
[![Build Status](https://github.com/byjg/php-redis-queue-client/actions/workflows/phpunit.yml/badge.svg?branch=main)](https://github.com/byjg/php-redis-queue-client/actions/workflows/phpunit.yml)
[![Opensource ByJG](https://img.shields.io/badge/opensource-byjg-success.svg)](https://opensource.byjg.com)
[![Install MCP Server](https://img.shields.io/badge/Install-MCP_Server-8A2BE2?logo=modelcontextprotocol&logoColor=white)](https://opensource.byjg.com/docs/ai/mcpserver-byjg-docs/)
[![GitHub source](https://img.shields.io/badge/Github-source-informational?logo=github)](https://github.com/byjg/php-redis-queue-client/)
[![GitHub license](https://img.shields.io/github/license/byjg/php-redis-queue-client.svg)](https://opensource.byjg.com/license/)
[![GitHub release](https://img.shields.io/github/release/byjg/php-redis-queue-client.svg)](https://github.com/byjg/php-redis-queue-client/releases/)

## Why

This is the Redis connector of [byjg/message-queue-client](https://opensource.byjg.com/docs/php/message-queue-client).
Your code publishes and consumes through the same `ConnectorInterface` whatever the
broker, so it does not depend on Redis: switching to another broker, or to the
in-memory `MockConnector` in tests, means a different connection URI (`redis://…` →
`amqp://…` or `mock://…`), not a rewrite.

## Installation

```bash
composer require "byjg/redis-queue-client"
```

## Documentation

- [Installation](docs/installation.md)
- [Connection](docs/connection.md)
- [Publishing Messages](docs/publishing.md)
- [Consuming Messages](docs/consuming.md)
- [Error Handling](docs/error-handling.md)

## Usage

### Publish

```php
<?php
// Register the connector and associate with a scheme
ConnectorFactory::registerConnector(RedisQueueConnector::class);

// Create a connector
$connector = ConnectorFactory::create(new Uri("redis://$user:$pass@$host:$port"));

// Create a queue
$pipe = new Pipe("test");
$pipe->withDeadLetter(new Pipe("dlq_test"));

// Create a message
$message = new Message("Hello World");

// Publish the message into the queue
$connector->publish(new Envelope($pipe, $message));
```

### Consume

```php
<?php
// Register the connector and associate with a scheme
ConnectorFactory::registerConnector(RedisQueueConnector::class);

// Create a connector
$connector = ConnectorFactory::create(new Uri("redis://$user:$pass@$host:$port"));

// Create a queue
$pipe = new Pipe("test");
$pipe->withDeadLetter(new Pipe("dlq_test"));

// Connect to the queue and wait to consume the message
$connector->consume(
    $pipe,                                 // Queue name
    function (Envelope $envelope) {         // Callback function to process the message
        echo "Process the message";
        echo $envelope->getMessage()->getBody();
        return Message::ACK;
    },
    function (Envelope $envelope, $ex) {    // Callback function to process the failed message
        echo "Process the failed message";
        echo $ex->getMessage();
        return Message::REQUEUE;
    }
);
```

The consume method will wait for a message and call the callback function to process the message.
If there is no message in the queue, the method will wait until a message arrives.

If you want to exit the consume method, just return `Message::ACK | Message::EXIT` from the callback function.

Possible return values from the callback function:

* `Message::ACK` - Acknowledge the message and remove from the queue
* `Message::NACK` - Not acknowledge the message and remove from the queue. If the queue has a dead letter queue, the message will be sent to the dead letter queue.
* `Message::REQUEUE` - Requeue the message
* `Message::EXIT` - Exit the consume method

Messages are taken with `BLMOVE` into a processing list (`<queue>:processing`) and removed from it only
after the outcome is done, so a consumer that dies mid-processing does not lose the message: the next
`consume()` puts it back on the queue. Delivery is at-least-once, and Redis 6.2 or later is required.
When several consumers read the same queue, give each one a stable identification
(`consume($pipe, $onReceive, $onError, "worker-1")`). See [Reliable Delivery](docs/consuming.md#reliable-delivery).

## Protocols

| Protocol | URI Example                 | Notes               |
|----------|-----------------------------|---------------------|
| Redis    | redis://user:pass@host:port | Default port: 6379  |

## Running Tests

```bash
docker compose up -d
vendor/bin/phpunit
```

----
[Open source ByJG](https://opensource.byjg.com)
