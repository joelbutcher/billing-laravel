<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Delivery;

use EventSauce\EventSourcing\Header;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\Facades\Cache;
use JoelButcher\Billing\Laravel\EventSourcing\TenantStampedOutboxRepository;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Reads pending messages from the outbox, oldest first, and hands each to the
 * BillingMessageConsumer, marking it consumed once it has been handled.
 *
 * One relay runs at a time, across every worker, under the cache lock `billing:relay`,
 * because the consumers rely on seeing a stream's messages in order. By default a relay that finds
 * the lock taken relays nothing and returns 0, leaving the batch to the relay already running. The
 * lock is taken for one batch at a time, and a batch stops early once it has run for half the lock's
 * lifetime, so a slow batch does not outlive its lock.
 *
 * That relay may already have read its last, empty batch before a newer message committed, so
 * whoever relays on behalf of a particular commit passes `$waitSeconds` to wait for the lock
 * instead; it still returns 0 if the lock is not free in time, and the scheduled sweep relays
 * the message then. A relay started while this process is itself relaying, as a sync queue does
 * when a consumer's command queues one, never waits: the relay running around it keeps reading
 * until a batch comes back empty, so it delivers that message itself.
 *
 * **A message whose delivery throws, or that no longer decodes, holds back only its own stream.** The failure is recorded on
 * its row and logged, the rest of its stream waits, and the batch carries on with every other
 * stream. The message is tried again after the FailurePolicy's back-off, and after its last allowed
 * attempt it is parked: MessageParked is dispatched, an error is logged, and it waits for
 * `billing:retry`.
 */
final class Relay
{
    public const string LOCK = 'billing:relay';

    /** Whether this process is inside a relay right now. */
    private static bool $relaying = false;

    /** @var list<Throwable> every delivery failure this relay has seen, oldest first */
    private array $failures = [];

    public function __construct(
        private readonly TenantStampedOutboxRepository $outbox,
        private readonly BillingMessageConsumer $consumer,
        private readonly FailurePolicy $policy,
        private readonly LoggerInterface $logger,
        private readonly Dispatcher $events,
        private readonly int $lockSeconds = 300,
    ) {}

    /**
     * @param  positive-int  $size
     * @param  non-negative-int  $waitSeconds  how long to wait for a relay running elsewhere
     * @return int how many messages were handled, delivered or failed; 0 once nothing is deliverable
     */
    public function relayBatch(int $size = 100, int $waitSeconds = 0): int
    {
        $publish = function () use ($size): int {
            self::$relaying = true;

            try {
                return $this->publish($size);
            } finally {
                self::$relaying = false;
            }
        };
        $lock = Cache::lock(self::LOCK, $this->lockSeconds);

        try {
            $relayed = $waitSeconds > 0 && ! self::$relaying ? $lock->block($waitSeconds, $publish) : $lock->get($publish);
        } catch (LockTimeoutException) {
            return 0;
        }

        return is_int($relayed) ? $relayed : 0;
    }

    /**
     * The delivery failures this relay has recorded, oldest first. The testing helpers rethrow the
     * first, so a test sees the exception rather than a message quietly backing off.
     *
     * @return list<Throwable>
     */
    public function failures(): array
    {
        return $this->failures;
    }

    private function publish(int $size): int
    {
        $deadline = hrtime(true) + intdiv($this->lockSeconds, 2) * 1_000_000_000;
        $handled = 0;
        /** @var array<string, true> $failedStreams */
        $failedStreams = [];

        foreach ($this->outbox->deliverableRows($size) as $row) {
            // An earlier message of this stream failed in this batch, so this one waits for it.
            if ($row->stream !== null && isset($failedStreams[$row->stream])) {
                continue;
            }

            // Stop before outliving the lock, whether the last attempt succeeded or failed.
            if ($handled > 0 && hrtime(true) >= $deadline) {
                break;
            }

            $handled++;

            try {
                // Decoded here, so a message that no longer decodes fails like any other.
                $message = $this->outbox->decode($row);
                $this->consumer->handle($message);
            } catch (Throwable $failure) {
                if ($row->stream !== null) {
                    $failedStreams[$row->stream] = true;
                }

                $this->failed($row, $failure);

                continue;
            }

            $this->outbox->markConsumed($message);
        }

        return $handled;
    }

    /**
     * @param  object{id: int|string, payload: string, stream: ?string, tenant_id: ?string}  $row
     */
    private function failed(object $row, Throwable $failure): void
    {
        $this->failures[] = $failure;
        $parked = $this->outbox->recordFailure($row, $failure, $this->policy);
        $headers = TenantStampedOutboxRepository::headersOf($row->payload);
        $context = [
            'outbox_id' => (int) $row->id,
            'event_type' => $headers[Header::EVENT_TYPE] ?? null,
            'stream' => $headers[Header::AGGREGATE_ROOT_ID] ?? null,
            'tenant_id' => $row->tenant_id,
            'error' => TenantStampedOutboxRepository::describe($failure),
        ];

        if ($parked === null) {
            $this->logger->warning('A billing message failed delivery and will be retried; later messages of its stream wait for it.', $context);

            return;
        }

        $this->logger->error('A billing message failed delivery on every attempt and is parked; later messages of its stream wait for it.', $context + ['attempts' => $parked->attempts]);
        $this->events->dispatch($parked);
    }
}
