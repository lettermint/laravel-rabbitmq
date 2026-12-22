<?php

declare(strict_types=1);

namespace Lettermint\RabbitMQ\Queue;

use Lettermint\RabbitMQ\Exceptions\PublishException;
use Lettermint\RabbitMQ\Topology\QueueDefinition;
use PhpAmqpLib\Message\AMQPMessage;

/**
 * A message and what is known about its delivery to the broker.
 *
 * @internal
 */
final class PendingPublish
{
    public bool $written = false;

    public bool $confirmed = false;

    public ?PublishException $failure = null;

    public function __construct(
        public readonly QueueDefinition $definition,
        public readonly string $exchange,
        public readonly string $routingKey,
        public readonly AMQPMessage $message,
        public readonly int $delaySeconds = 0,
    ) {}

    public function messageId(): string
    {
        return (string) $this->message->get('message_id');
    }

    public function fail(string $reason, ?\Throwable $previous = null, bool $uncertain = false): void
    {
        $this->failure ??= new PublishException(
            $reason,
            exchange: $this->exchange,
            routingKey: $this->routingKey,
            previous: $previous,
            uncertain: $uncertain,
        );
    }
}
