<?php

declare(strict_types=1);

use Illuminate\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Lettermint\RabbitMQ\Connection\ChannelManager;
use Lettermint\RabbitMQ\Connection\ConnectionManager;
use Lettermint\RabbitMQ\Contracts\HasPriority;
use Lettermint\RabbitMQ\Events\MessagePublished;
use Lettermint\RabbitMQ\Events\MessagePublishFailed;
use Lettermint\RabbitMQ\Exceptions\BulkPublishException;
use Lettermint\RabbitMQ\Exceptions\ConnectionException;
use Lettermint\RabbitMQ\Exceptions\PublishException;
use Lettermint\RabbitMQ\Exceptions\UnknownBindingException;
use Lettermint\RabbitMQ\Exceptions\UnknownQueueException;
use Lettermint\RabbitMQ\Queue\RabbitMQJob;
use Lettermint\RabbitMQ\Queue\RabbitMQQueue;
use Lettermint\RabbitMQ\Tests\Fixtures\Jobs\PriorityJob;
use Lettermint\RabbitMQ\Tests\Fixtures\Jobs\RoutedJob;
use Lettermint\RabbitMQ\Tests\Fixtures\Jobs\SimpleJob;
use Mockery\MockInterface;
use PhpAmqpLib\Exception\AMQPHeartbeatMissedException;
use PhpAmqpLib\Exception\AMQPIOException;
use PhpAmqpLib\Exception\AMQPTimeoutException;
use PhpAmqpLib\Message\AMQPMessage;
use PhpAmqpLib\Wire\AMQPTable;

/** @param array<string, mixed> $overrides */
function queueTestConfig(array $overrides = []): array
{
    return array_replace_recursive([
        'queue' => ['default' => 'default'],
        'connection' => 'broker',
        'physical_prefix' => 'test.',
        'strict_topology' => true,
        'dead_letter' => ['enabled' => false],
        'publisher' => [
            'confirm' => true,
            'mandatory' => true,
            'confirm_timeout' => 2.0,
        ],
        'retry' => [
            'maximum_delay' => 3600,
            'delay_queue_cleanup_grace' => 60000,
        ],
        'topology' => [
            'exchanges' => [
                'jobs' => ['type' => 'topic'],
                'dlx' => ['type' => 'direct'],
            ],
            'queues' => [
                'default' => [
                    'bindings' => ['jobs' => ['default']],
                    'dead_letter' => false,
                ],
                'events:shard' => [
                    'bindings' => ['jobs' => ['events.shard.*']],
                    'dead_letter' => false,
                ],
                'test-queue' => [
                    'bindings' => ['jobs' => ['test-queue']],
                    'dead_letter' => false,
                ],
            ],
        ],
    ], $overrides);
}

beforeEach(function () {
    $this->channel = mockAMQPChannel();
    $this->channelManager = Mockery::mock(ChannelManager::class);
    $this->channelManager->shouldReceive('publishChannel')->with('broker')->andReturn($this->channel)->byDefault();
    $this->channelManager->shouldReceive('consumeChannel')->with('broker')->andReturn($this->channel)->byDefault();
    $this->channelManager->shouldReceive('topologyChannel')->with('broker')->andReturn($this->channel)->byDefault();
    $this->channelManager->shouldReceive('closeChannel')->andReturnNull()->byDefault();

    $this->config = queueTestConfig();
    $this->registry = testTopologyRegistry($this->config);
    $this->queue = testRabbitMQQueue($this->channelManager, $this->config, $this->registry);
    $this->queue->setContainer(new Container);
    $this->queue->setConnectionName('rabbitmq');
});

/**
 * @param  Closure(list<AMQPMessage>, array<string, callable>): void  $answer  The broker's answer to the written messages.
 */
function captureBulkPublish(MockInterface $channel, Closure $answer): void
{
    $messages = [];
    $handlers = [];

    foreach (['return' => 'set_return_listener', 'nack' => 'set_nack_handler', 'ack' => 'set_ack_handler'] as $name => $method) {
        $channel->shouldReceive($method)->andReturnUsing(function (callable $handler) use ($name, &$handlers): void {
            $handlers[$name] = $handler;
        });
    }

    $channel->shouldReceive('basic_publish')->andReturnUsing(function (AMQPMessage $message) use (&$messages): void {
        $messages[] = $message;
    });
    $channel->shouldReceive('wait_for_pending_acks_returns')->andReturnUsing(function () use (&$messages, &$handlers, $answer): void {
        $answer($messages, $handlers);
    });
}

test('the channel handlers ignore messages from other publishers', function (array $properties) {
    $handlers = [];
    captureBulkPublish($this->channel, function (array $messages, array $captured) use (&$handlers): void {
        $handlers = $captured;
        $captured['ack']($messages[0]);
    });
    $this->queue->pushRaw('{"uuid":"job-1"}', 'default');

    $foreign = new AMQPMessage('{}', $properties);
    $handlers['ack']($foreign);
    $handlers['nack']($foreign);
    $handlers['return'](312, 'NO_ROUTE', '', 'reply-queue', $foreign);
})->with([
    'without a message ID' => [[]],
    'with an unknown message ID' => [['message_id' => 'other']],
])->throwsNoExceptions();

test('requires publisher confirmations and mandatory routing', function (array $publisher) {
    $config = queueTestConfig(['publisher' => $publisher]);

    expect(fn () => testRabbitMQQueue($this->channelManager, $config, testTopologyRegistry($config)))
        ->toThrow(InvalidArgumentException::class, 'requires publisher confirmations and mandatory routing');
})->with([
    'confirmations disabled' => [['confirm' => false, 'mandatory' => true]],
    'mandatory routing disabled' => [['confirm' => true, 'mandatory' => false]],
]);

test('uses logical names and a physical prefix', function () {
    expect($this->queue->getQueue(null))->toBe('default')
        ->and($this->queue->physicalQueue('default'))->toBe('test.default')
        ->and($this->queue->getBrokerConnectionName())->toBe('broker');
});

test('publishing records when a job becomes due and preserves its payload and properties', function (int $delay, bool $tableHeaders) {
    $this->travelTo(now()->startOfSecond());
    $publishedAt = now()->getTimestampMs();
    $payload = '{"uuid":"timed-1","displayName":"ExampleJob"}';
    $headers = [
        'custom' => 'keep',
        RabbitMQJob::AVAILABLE_AT_HEADER => $publishedAt - 60000,
    ];
    $originalHeaders = $tableHeaders ? new AMQPTable($headers) : $headers;

    $this->channel->shouldReceive('basic_publish')->once()->withArgs(
        function (AMQPMessage $message) use ($delay, $publishedAt, $payload): bool {
            expect($message->getBody())->toBe($payload)
                ->and($message->get('timestamp'))->toBe(123456789)
                ->and($message->get('correlation_id'))->toBe('correlation-1')
                ->and($message->get('application_headers')->getNativeData())->toBe([
                    'custom' => 'keep',
                    'x-available-at-ms' => $publishedAt + max(0, $delay) * 1000,
                ]);

            return true;
        },
    );

    $this->queue->pushRaw($payload, 'default', [
        'delay' => $delay,
        'properties' => [
            'timestamp' => 123456789,
            'correlation_id' => 'correlation-1',
            'application_headers' => $originalHeaders,
        ],
    ]);

    expect($tableHeaders ? $originalHeaders->getNativeData() : $originalHeaders)->toBe($headers);
})->with([0, 30, -1])->with([true, false]);

test('publisher connection setup is excluded from ready wait', function (int $delay) {
    $this->travelTo(now()->startOfSecond());
    $beforeSetup = now()->getTimestampMs();
    $this->channelManager->shouldReceive('publishChannel')->with('broker')->andReturnUsing(function () {
        $this->travel(10)->seconds();

        return $this->channel;
    });
    $this->channel->shouldReceive('basic_publish')->once()->withArgs(
        function (AMQPMessage $message) use ($beforeSetup, $delay): bool {
            expect($message->get('application_headers')->getNativeData()[RabbitMQJob::AVAILABLE_AT_HEADER])
                ->toBe($beforeSetup + 10000 + $delay * 1000);

            return true;
        },
    );

    $this->queue->pushRaw('{"uuid":"connection-setup"}', 'default', ['delay' => $delay]);
})->with([0, 30]);

test('rejects an unknown queue in strict mode', function () {
    expect(fn () => $this->queue->getQueue('missing'))
        ->toThrow(UnknownQueueException::class, 'missing');
});

test('publishes with mandatory routing and waits for confirmation', function () {
    $this->channel->shouldReceive('basic_publish')
        ->once()
        ->withArgs(function (AMQPMessage $message, string $exchange, string $routingKey, bool $mandatory): bool {
            return $message->getBody() === '{"uuid":"job-1"}'
                && $message->get('message_id') === 'job-1'
                && $exchange === 'test.jobs'
                && $routingKey === 'default'
                && $mandatory;
        });
    $this->channel->shouldReceive('wait_for_pending_acks_returns')->once()->with(2.0);

    expect($this->queue->pushRaw('{"uuid":"job-1"}', 'default'))->toBe('job-1');
});

test('reuses the publisher channel for multiple confirmed publishes', function () {
    $this->channel->shouldReceive('basic_publish')->twice();
    $this->channel->shouldReceive('wait_for_pending_acks_returns')->twice();

    $this->queue->pushRaw('{"uuid":"job-1"}', 'default');
    $this->queue->pushRaw('{"uuid":"job-2"}', 'default');
});

test('does not repeat a publish when the write reports a missed heartbeat', function () {
    $this->channel->shouldReceive('basic_publish')->once()->andThrow(new AMQPHeartbeatMissedException('Missed server heartbeat'));
    $this->channel->shouldNotReceive('wait_for_pending_acks_returns');

    try {
        $this->queue->pushRaw('{"uuid":"uncertain-heartbeat"}', 'default');
        $this->fail('A failed write must not report a successful publish.');
    } catch (PublishException $exception) {
        expect($exception->uncertain)->toBeTrue()
            ->and($exception->getPrevious())->toBeInstanceOf(AMQPHeartbeatMissedException::class);
    }
});

test('a failed idle reconnect is a definite failure before publication', function () {
    $stale = mockAMQPConnection();
    $stale->shouldReceive('getLastActivity')->andReturn(microtime(true) - 180);
    $stale->shouldNotReceive('channel');
    $connections = Mockery::mock(ConnectionManager::class);
    $connections->shouldReceive('connection')->with('broker')->andReturn($stale);
    $connections->shouldReceive('recover')->once()->with('broker')->andThrow(new ConnectionException('Broker unavailable'));
    $queue = testRabbitMQQueue(new ChannelManager($connections), $this->config, $this->registry);

    try {
        $queue->pushRaw('{"uuid":"not-published"}', 'default');
        $this->fail('A failed reconnect must not report a successful publish.');
    } catch (PublishException $exception) {
        expect($exception->uncertain)->toBeFalse()
            ->and($exception->getPrevious())->toBeInstanceOf(ConnectionException::class);
    }
});

test('fails a returned unroutable publish and emits a failure event', function () {
    $events = Mockery::mock(Dispatcher::class);
    $events->shouldReceive('dispatch')->once()->with(Mockery::type(MessagePublishFailed::class));
    $queue = new RabbitMQQueue($this->channelManager, $this->registry, $events, $this->config);

    $this->channel->shouldReceive('set_return_listener')
        ->once()
        ->withArgs(function (callable $listener): bool {
            $listener(312, 'NO_ROUTE', 'test.jobs', 'default', new AMQPMessage('', ['message_id' => 'job-1']));

            return true;
        });

    expect(fn () => $queue->pushRaw('{"uuid":"job-1"}', 'default'))
        ->toThrow(PublishException::class, 'unroutable');
});

test('fails a negative publisher confirmation', function () {
    $this->channel->shouldReceive('set_nack_handler')
        ->once()
        ->withArgs(function (callable $handler): bool {
            $handler(new AMQPMessage('', ['message_id' => 'job-1']));

            return true;
        });

    expect(fn () => $this->queue->pushRaw('{"uuid":"job-1"}', 'default'))
        ->toThrow(PublishException::class, 'negatively confirmed');
});

test('fails an uncertain confirmation timeout and closes the publish channel', function () {
    $this->channel->shouldReceive('wait_for_pending_acks_returns')
        ->once()
        ->andThrow(new AMQPTimeoutException('timeout'));
    $this->channelManager->shouldReceive('closeChannel')->once()->with('publish', 'broker');

    expect(fn () => $this->queue->pushRaw('{"uuid":"job-1"}', 'default'))
        ->toThrow(PublishException::class, 'result is uncertain');
});

test('emits a success event only after the publish is confirmed', function () {
    $events = Mockery::mock(Dispatcher::class);
    $events->shouldReceive('dispatch')->once()->with(Mockery::type(MessagePublished::class));
    $queue = new RabbitMQQueue($this->channelManager, $this->registry, $events, $this->config);

    $queue->pushRaw('{"uuid":"job-1"}', 'default');
});

test('does not turn a confirmed publish into a failure when an event listener fails', function () {
    $events = Mockery::mock(Dispatcher::class);
    $events->shouldReceive('dispatch')->once()->andThrow(new RuntimeException('listener failed'));
    $queue = new RabbitMQQueue($this->channelManager, $this->registry, $events, $this->config);

    expect($queue->pushRaw('{"uuid":"job-1"}', 'default'))->toBe('job-1');
});

test('accepts only a registered dynamic routing key', function () {
    $payload = json_encode([
        'uuid' => 'job-1',
        'routingKey' => 'events.shard.9',
    ]);

    $this->channel->shouldReceive('basic_publish')
        ->once()
        ->withArgs(fn (AMQPMessage $message, string $exchange, string $routingKey): bool => $exchange === 'test.jobs'
            && $routingKey === 'events.shard.9');

    $this->queue->pushRaw($payload, 'events:shard');
});

test('rejects invalid or unbound dynamic routing keys', function (string $routingKey, string $exception) {
    $payload = json_encode(['uuid' => 'job-1', 'routingKey' => $routingKey]);

    expect(fn () => $this->queue->pushRaw($payload, 'events:shard'))
        ->toThrow($exception);
})->with([
    'empty' => ['', InvalidArgumentException::class],
    'wildcard' => ['events.#', InvalidArgumentException::class],
    'unknown binding' => ['other.route', UnknownBindingException::class],
]);

test('adds a HasRoutingKey value to the Laravel payload', function () {
    $reflection = new ReflectionClass($this->queue);
    $method = $reflection->getMethod('createPayloadArray');

    $payload = $method->invoke($this->queue, new RoutedJob('events.shard.9'), 'events:shard', '');

    expect($payload['routingKey'])->toBe('events.shard.9');
});

test('uses a durable classic TTL queue for a delayed publish', function () {
    $this->channel->shouldReceive('queue_declare')
        ->once()
        ->withArgs(function (string $queue, bool $passive, bool $durable, bool $exclusive, bool $autoDelete, bool $nowait, AMQPTable $arguments): bool {
            $values = $arguments->getNativeData();

            return str_starts_with($queue, 'test.delay-v2:default:15000:')
                && ! $passive
                && $durable
                && ! $exclusive
                && ! $autoDelete
                && ! $nowait
                && $values['x-queue-type'] === 'quorum'
                && $values['x-message-ttl'] === 15000
                && ! isset($values['x-expires']) && $values['x-dead-letter-strategy'] === 'at-least-once'
                && $values['x-dead-letter-exchange'] === 'test.jobs'
                && $values['x-dead-letter-routing-key'] === 'default';
        });
    $this->channel->shouldReceive('basic_publish')
        ->once()
        ->withArgs(fn (AMQPMessage $message, string $exchange, string $routingKey): bool => $exchange === ''
            && str_starts_with($routingKey, 'test.delay-v2:default:15000:'));

    $this->queue->pushRaw('{"uuid":"job-1"}', 'default', ['delay' => 15]);
});

test('rejects a delay above the configured maximum', function () {
    expect(fn () => $this->queue->pushRaw('{"uuid":"job-1"}', 'default', ['delay' => 3601]))
        ->toThrow(InvalidArgumentException::class, 'exceeds the configured maximum');
});

test('reports a delayed publish setup failure as a publish failure', function () {
    $events = Mockery::mock(Dispatcher::class);
    $events->shouldReceive('dispatch')->once()->with(Mockery::type(MessagePublishFailed::class));
    $queue = new RabbitMQQueue($this->channelManager, $this->registry, $events, $this->config);
    $this->channel->shouldReceive('queue_declare')->once()->andThrow(new AMQPIOException('declare failed'));
    $this->channelManager->shouldReceive('closeChannel')->once()->with('topology', 'broker');

    expect(fn () => $queue->pushRaw('{"uuid":"job-1"}', 'default', ['delay' => 15]))
        ->toThrow(PublishException::class, 'delayed publish setup failed');
});

test('preserves supplied AMQP properties', function () {
    $this->channel->shouldReceive('basic_publish')
        ->once()
        ->withArgs(function (AMQPMessage $message): bool {
            $headers = $message->get('application_headers');

            return $message->get('message_id') === 'message-1'
                && $message->get('correlation_id') === 'correlation-1'
                && $message->get('timestamp') === 1234
                && $message->get('priority') === 7
                && $headers instanceof AMQPTable
                && $headers->getNativeData()['trace'] === 'keep';
        });

    $this->queue->pushRaw('{"uuid":"job-1"}', 'default', [
        'properties' => [
            'message_id' => 'message-1',
            'correlation_id' => 'correlation-1',
            'timestamp' => 1234,
            'priority' => 7,
            'application_headers' => new AMQPTable(['trace' => 'keep']),
        ],
    ]);
});

test('returns a Laravel job from the physical queue', function () {
    $message = mockAMQPMessage();
    $this->channel->shouldReceive('basic_get')->once()->with('test.test-queue', false)->andReturn($message);

    $job = $this->queue->pop('test-queue');

    expect($job)->toBeInstanceOf(RabbitMQJob::class)
        ->and($job?->getQueue())->toBe('test-queue');
});

test('reports ready jobs through the Laravel queue size contract', function () {
    $this->channel->shouldReceive('queue_declare')
        ->twice()
        ->with('test.default', true, false, false, false)
        ->andReturn(['test.default', 12, 3]);

    expect($this->queue->size('default'))->toBe(12)
        ->and($this->queue->pendingSize('default'))->toBe(12)
        ->and($this->queue->delayedSize('default'))->toBe(0)
        ->and($this->queue->reservedSize('default'))->toBe(0)
        ->and($this->queue->creationTimeOfOldestPendingJob('default'))->toBeNull();
});

test('does not report a missing broker queue as empty', function () {
    $this->channel->shouldReceive('queue_declare')->once()->andThrow(new AMQPIOException('queue missing'));

    expect(fn () => $this->queue->size('default'))
        ->toThrow(ConnectionException::class, 'Failed to read');
});

test('publishes an empty batch without broker work', function () {
    $this->channel->shouldNotReceive('basic_publish');

    expect($this->queue->pushBatch([]))->toBe([]);
});

test('bulk writes every job before it waits for the confirmations', function () {
    $this->channel->shouldReceive('basic_publish')->times(3)->ordered();
    $this->channel->shouldReceive('wait_for_pending_acks_returns')->once()->with(2.0)->ordered();
    $events = Mockery::mock(Dispatcher::class);
    $events->shouldReceive('dispatch')->times(3)->with(Mockery::type(MessagePublished::class))->ordered();
    $queue = new RabbitMQQueue($this->channelManager, $this->registry, $events, $this->config);
    $queue->setContainer(new Container);
    $queue->setConnectionName('rabbitmq');

    $queue->bulk([new SimpleJob, new SimpleJob, new SimpleJob], '', 'default');
});

test('bulk waits for confirmations between groups', function () {
    $this->channel->shouldReceive('basic_publish')->times(501);
    $this->channel->shouldReceive('wait_for_pending_acks_returns')->twice();

    $this->queue->bulk(array_fill(0, 501, new SimpleJob), '', 'default');
});

test('bulk reports the jobs that the broker did not accept', function () {
    captureBulkPublish($this->channel, function (array $messages, array $handlers): void {
        $handlers['return'](312, 'NO_ROUTE', 'test.jobs', 'default', $messages[0]);
        $handlers['ack']($messages[0]);
        $handlers['nack']($messages[1]);
        $handlers['ack']($messages[2]);
    });

    try {
        $this->queue->bulk(['a' => new SimpleJob, 'b' => new SimpleJob, 'c' => new SimpleJob], '', 'default');
        $this->fail('Refused jobs must not report a successful publish.');
    } catch (BulkPublishException $exception) {
        expect(array_keys($exception->failures))->toBe(['a', 'b'])
            ->and($exception->failures['a']->getMessage())->toContain('unroutable')
            ->and($exception->failures['b']->getMessage())->toContain('negatively confirmed')
            ->and($exception->uncertain)->toBeFalse()
            ->and($exception->getMessage())->toContain('2 of 3 jobs');
    }
});

test('bulk keeps the confirmed jobs out of the failures after a timeout', function () {
    captureBulkPublish($this->channel, function (array $messages, array $handlers): void {
        $handlers['ack']($messages[0]);

        throw new AMQPTimeoutException('timeout');
    });
    $this->channelManager->shouldReceive('closeChannel')->once()->with('publish', 'broker');

    try {
        $this->queue->bulk([new SimpleJob, new SimpleJob], '', 'default');
        $this->fail('An unconfirmed job must not report a successful publish.');
    } catch (BulkPublishException $exception) {
        expect(array_keys($exception->failures))->toBe([1])
            ->and($exception->uncertain)->toBeTrue()
            ->and($exception->failures[1]->uncertain)->toBeTrue();
    }
});

test('bulk separates jobs with an unknown result from jobs that were not written', function () {
    $this->channel->shouldReceive('basic_publish')->once()->ordered();
    $this->channel->shouldReceive('basic_publish')->once()->ordered()->andThrow(new AMQPIOException('Broken pipe'));
    $this->channelManager->shouldReceive('closeChannel')->once()->with('publish', 'broker');

    try {
        $this->queue->bulk([new SimpleJob, new SimpleJob, new SimpleJob], '', 'default');
        $this->fail('A broken connection must not report a successful publish.');
    } catch (BulkPublishException $exception) {
        expect(array_map(fn (PublishException $failure): bool => $failure->uncertain, $exception->failures))
            ->toBe([true, true, false]);
    }
});

test('bulk publishes nothing when a job cannot be encoded', function () {
    $this->channel->shouldNotReceive('basic_publish');

    expect(fn () => $this->queue->bulk([new SimpleJob, new RoutedJob('unknown.key')], '', 'default'))
        ->toThrow(UnknownBindingException::class);
});

test('acknowledges and rejects deliveries', function () {
    $message = mockAMQPMessage(['deliveryTag' => 42]);
    $this->channel->shouldReceive('basic_ack')->once()->with(42);
    $this->channel->shouldReceive('basic_reject')->once()->with(42, false);

    $this->queue->ack($message, $this->channel);
    $this->queue->reject($message, $this->channel);
});

test('reads priority from jobs that provide it', function () {
    expect(new PriorityJob(priority: 8))->toBeInstanceOf(HasPriority::class)
        ->and((new PriorityJob(priority: 8))->getPriority())->toBe(8)
        ->and(new SimpleJob)->not->toBeInstanceOf(HasPriority::class);
});
