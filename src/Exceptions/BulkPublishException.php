<?php

declare(strict_types=1);

namespace Lettermint\RabbitMQ\Exceptions;

/**
 * Exception thrown when RabbitMQ did not confirm every job of a bulk publish.
 */
class BulkPublishException extends PublishException
{
    /**
     * @param  non-empty-array<array-key, PublishException>  $failures  The failed jobs, by their key in the published array.
     */
    public function __construct(public readonly array $failures, int $total)
    {
        $first = $failures[array_key_first($failures)];

        parent::__construct(
            sprintf('RabbitMQ did not confirm %d of %d jobs. First failure: %s', count($failures), $total, $first->getMessage()),
            exchange: $first->exchange,
            routingKey: $first->routingKey,
            previous: $first,
            uncertain: array_filter($failures, fn (PublishException $failure): bool => $failure->uncertain) !== [],
        );
    }
}
