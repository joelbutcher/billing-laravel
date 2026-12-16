<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Tests\Feature\Delivery;

use EventSauce\EventSourcing\Header;
use EventSauce\EventSourcing\Message;
use EventSauce\EventSourcing\MessageConsumer;
use EventSauce\MessageOutbox\OutboxRepository;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use JoelButcher\Billing\Contracts\Shared\MessageHeaders;
use JoelButcher\Billing\Laravel\BillingServiceProvider;
use JoelButcher\Billing\Laravel\Delivery\BillingMessageConsumer;
use JoelButcher\Billing\Laravel\Delivery\Events\MessageParked;
use JoelButcher\Billing\Laravel\Delivery\FailurePolicy;
use JoelButcher\Billing\Laravel\Delivery\Relay;
use JoelButcher\Billing\Laravel\EventSourcing\TenantStampedOutboxRepository;
use JoelButcher\Billing\Laravel\Tests\Feature\Commands\RecordingLogger;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use RuntimeException;

/**
 * A message that cannot be delivered holds back only its own stream: other tenants, and other
 * streams of its own tenant, are delivered while it backs off and, after its last attempt, is parked.
 */
final class RelayFailureTest extends DeliveryTestCase
{
    use MultiTenant {
        defineEnvironment as multiTenantEnvironment;
    }

    private FaultyReactor $reactor;

    private RecordingLogger $logger;

    protected function setUp(): void
    {
        parent::setUp();

        $this->reactor = new FaultyReactor(failing: 'ord-bad');
        $this->application()->instance(FaultyReactor::class, $this->reactor);
        $this->application()->tag([FaultyReactor::class], BillingServiceProvider::REACTORS_TAG);

        $this->logger = new RecordingLogger;
        $this->application()->instance(LoggerInterface::class, $this->logger);
    }

    /**
     * @param  Application  $app
     */
    protected function defineEnvironment($app): void
    {
        $this->multiTenantEnvironment($app);

        $app['config']->set('billing.failures', ['max_attempts' => 3, 'backoff_seconds' => 0, 'max_backoff_seconds' => 0]);
    }

    public function test_an_undeliverable_message_is_parked_and_holds_back_only_its_own_stream(): void
    {
        Event::fake([MessageParked::class]);

        $this->draft('ord-bad', 'tenant-bad', 'corr-bad');
        $this->draft('ord-bad-2', 'tenant-bad', 'corr-bad-2');
        $this->draft('ord-good', 'tenant-good', 'corr-good');

        $this->relayWithoutRethrowing();

        self::assertSame(['billing.order.drafted', 'billing.order.line_added'], $this->reactor->seenOn('ord-good'), 'Another tenant is delivered.');
        self::assertSame(['billing.order.drafted', 'billing.order.line_added'], $this->reactor->seenOn('ord-bad-2'), 'Another stream of the same tenant is delivered.');
        self::assertSame([], $this->reactor->seenOn('ord-bad'), 'The failing stream does not run ahead of its first message.');

        [$drafted, $lineAdded] = $this->outboxRows('ord-bad');
        self::assertFalse((bool) $drafted['consumed']);
        self::assertNotNull($drafted['parked_at']);
        self::assertSame(3, self::int($drafted['attempts']));
        self::assertIsString($drafted['last_error']);
        self::assertStringContainsString('RuntimeException: reactor bug on ord-bad', $drafted['last_error']);

        self::assertFalse((bool) $lineAdded['consumed']);
        self::assertNull($lineAdded['parked_at'], 'Only the failing message is parked; the next one waits.');
        self::assertSame(0, self::int($lineAdded['attempts']));

        Event::assertDispatchedTimes(MessageParked::class, 1);
        Event::assertDispatched(MessageParked::class, static fn (MessageParked $parked): bool => $parked->id === self::int($drafted['id'])
            && $parked->tenantId === 'tenant-bad'
            && $parked->eventType === 'billing.order.drafted'
            && $parked->streamId === 'ord-bad'
            && $parked->attempts === 3);

        $levels = array_column($this->logger->records, 'level');
        self::assertSame([LogLevel::WARNING, LogLevel::WARNING, LogLevel::ERROR], $levels);
        self::assertSame('ord-bad', $this->logger->records[2]['context']['stream']);
    }

    public function test_a_parked_message_released_for_retry_is_delivered_before_the_rest_of_its_stream(): void
    {
        $this->draft('ord-bad', 'tenant-bad', 'corr-bad');
        $this->relayWithoutRethrowing();

        [$drafted] = $this->outboxRows('ord-bad');
        self::assertNotNull($drafted['parked_at']);

        // A parked message is not retried on its own.
        $this->relayWithoutRethrowing();
        self::assertSame(3, self::int(DB::table('billing_message_outbox')->where('id', $drafted['id'])->value('attempts')));

        $this->reactor->failing = null;
        $this->runCommand('billing:retry message '.self::int($drafted['id']));
        $this->relay();

        self::assertSame(['billing.order.drafted', 'billing.order.line_added'], $this->reactor->seenOn('ord-bad'));
        self::assertSame(0, DB::table('billing_message_outbox')->where('consumed', false)->count());
    }

    public function test_a_failed_message_backs_off_before_it_is_tried_again(): void
    {
        $this->application()['config']->set('billing.failures', ['max_attempts' => 5, 'backoff_seconds' => 30, 'max_backoff_seconds' => 600]);

        $this->draft('ord-bad', 'tenant-bad', 'corr-bad');
        $this->relayWithoutRethrowing();

        $attempts = fn (): int => self::int(DB::table('billing_message_outbox')->where('stream', '!=', null)->orderBy('id')->value('attempts'));
        self::assertSame(1, $attempts());

        $this->relayWithoutRethrowing();
        self::assertSame(1, $attempts(), 'Not tried again inside its back-off.');

        $this->travel(31)->seconds();
        $this->relayWithoutRethrowing();
        self::assertSame(2, $attempts());

        $this->travel(31)->seconds();
        $this->relayWithoutRethrowing();
        self::assertSame(2, $attempts(), 'The second back-off is twice the first.');

        $this->travel(30)->seconds();
        $this->relayWithoutRethrowing();
        self::assertSame(3, $attempts());
        self::assertNull(DB::table('billing_message_outbox')->whereNotNull('parked_at')->value('id'));
    }

    public function test_a_message_that_no_longer_decodes_is_parked_without_stopping_other_streams(): void
    {
        Event::fake([MessageParked::class]);
        $this->reactor->failing = null;

        $this->draft('ord-bad', 'tenant-bad', 'corr-bad');
        $this->draft('ord-good', 'tenant-good', 'corr-good');

        [$drafted, $lineAdded] = $this->outboxRows('ord-bad');
        $this->renameEvent(self::int($drafted['id']), 'gone.since.the.last.deploy');

        $this->relayWithoutRethrowing();

        self::assertSame(['billing.order.drafted', 'billing.order.line_added'], $this->reactor->seenOn('ord-good'));
        self::assertSame([], $this->reactor->seenOn('ord-bad'));

        $parked = (array) DB::table('billing_message_outbox')->where('id', $drafted['id'])->first();
        self::assertNotNull($parked['parked_at']);
        self::assertSame(3, self::int($parked['attempts']));
        self::assertNull(DB::table('billing_message_outbox')->where('id', $lineAdded['id'])->value('parked_at'), 'The rest of its stream waits behind it.');

        Event::assertDispatched(MessageParked::class, static fn (MessageParked $event): bool => $event->id === self::int($drafted['id'])
            && $event->eventType === 'gone.since.the.last.deploy'
            && $event->streamId === 'ord-bad'
            && $event->tenantId === 'tenant-bad');
    }

    public function test_a_batch_stops_at_its_lock_deadline_after_a_failure_too(): void
    {
        $this->reactor->failing = null;

        $this->draft('ord-x', 'tenant-bad', 'corr-x');
        $this->draft('ord-y', 'tenant-bad', 'corr-y');
        $this->renameEvent(self::int($this->outboxRows('ord-x')[0]['id']), 'gone.x');
        $this->renameEvent(self::int($this->outboxRows('ord-y')[0]['id']), 'gone.y');

        // A lock with no time to spare: the deadline has passed once the first attempt is made.
        $outbox = $this->resolve(OutboxRepository::class);
        self::assertInstanceOf(TenantStampedOutboxRepository::class, $outbox);
        $relay = new Relay(
            $outbox,
            $this->resolve(BillingMessageConsumer::class),
            $this->resolve(FailurePolicy::class),
            $this->logger,
            $this->resolve(Dispatcher::class),
            lockSeconds: 0,
        );

        self::assertSame(1, $relay->relayBatch(), 'The batch stopped after one failed attempt.');
        self::assertSame(1, DB::table('billing_message_outbox')->where('attempts', '>', 0)->count());
    }

    public function test_the_relay_records_each_failure_for_the_caller_to_rethrow(): void
    {
        $this->draft('ord-bad', 'tenant-bad', 'corr-bad');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('reactor bug on ord-bad');

        $this->relay();
    }

    private function relayWithoutRethrowing(): void
    {
        $relay = $this->resolve(Relay::class);

        while ($relay->relayBatch() > 0) {
            // Keep relaying until nothing more may be delivered now.
        }
    }

    /**
     * Gives a stored message an event name nothing decodes any more, as a deploy that removed its
     * class would.
     */
    private function renameEvent(int $id, string $eventType): void
    {
        $payload = json_decode(self::string(DB::table('billing_message_outbox')->where('id', $id)->value('payload')), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);
        self::assertIsArray($payload['headers']);
        $payload['headers'][Header::EVENT_TYPE] = $eventType;

        DB::table('billing_message_outbox')->where('id', $id)->update(['payload' => json_encode($payload, JSON_THROW_ON_ERROR)]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function outboxRows(string $stream): array
    {
        $rows = [];

        foreach (DB::table('billing_message_outbox')->orderBy('id')->get() as $row) {
            /** @var object{payload: string} $row */
            $payload = json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR);
            self::assertIsArray($payload);
            self::assertIsArray($payload['headers']);

            if (($payload['headers'][Header::AGGREGATE_ROOT_ID] ?? null) === $stream) {
                /** @var array<string, mixed> $columns */
                $columns = (array) $row;
                $rows[] = $columns;
            }
        }

        return $rows;
    }
}

/**
 * A reactor with a bug on one stream, which can be fixed mid-test. Records what it handled.
 */
final class FaultyReactor implements MessageConsumer
{
    /** @var list<array{stream: string, event: string}> */
    private array $seen = [];

    public function __construct(public ?string $failing) {}

    public function handle(Message $message): void
    {
        $stream = $message->aggregateRootId()?->toString() ?? '';

        if ($stream === $this->failing && $message->header(MessageHeaders::TENANT_ID) !== null) {
            throw new RuntimeException("reactor bug on {$stream}");
        }

        $event = $message->header(Header::EVENT_TYPE);
        $this->seen[] = ['stream' => $stream, 'event' => is_string($event) ? $event : ''];
    }

    /**
     * @return list<string>
     */
    public function seenOn(string $stream): array
    {
        return array_values(array_map(
            static fn (array $seen): string => $seen['event'],
            array_filter($this->seen, static fn (array $seen): bool => $seen['stream'] === $stream),
        ));
    }
}
