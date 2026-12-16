<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Testing;

use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Payments\DisputeOutcome;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayError;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayEventTranslator;
use JoelButcher\Billing\Contracts\Ports\Gateway\RawGatewayEvent;
use JoelButcher\Billing\Contracts\Process\AddressedCommand;
use JoelButcher\Billing\Contracts\Refunds\RefundId;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Core\Payments\Command\CapturePayment;
use JoelButcher\Billing\Core\Payments\Command\ConfirmCollection;
use JoelButcher\Billing\Core\Payments\Command\DisputePayment;
use JoelButcher\Billing\Core\Payments\Command\FailPayment;
use JoelButcher\Billing\Core\Payments\Command\ResolveDispute;
use JoelButcher\Billing\Core\Refunds\Command\FailRefund;
use JoelButcher\Billing\Core\Refunds\Command\ReverseRefund;
use JoelButcher\Billing\Core\Refunds\Command\SucceedRefund;
use JoelButcher\Billing\Laravel\Exceptions\MalformedWebhookPayload;
use JoelButcher\Billing\Laravel\Exceptions\UnknownGatewayReference;
use JoelButcher\Billing\Laravel\Projections\GatewayReferences;
use Superscript\Monads\Option\Some;

/**
 * Turns the webhooks of FakeCardProvider and FakeMandateProvider into core commands.
 *
 * | Type | Command |
 * |---|---|
 * | `charge.succeeded` | CapturePayment, for `amount` |
 * | `charge.failed` | FailPayment, with `reason` as the error code |
 * | `charge.captured` | CapturePayment, for `amount`, drawn on the authorization |
 * | `charge.disputed` | DisputePayment, for `amount` |
 * | `charge.dispute_resolved` | ResolveDispute, with `outcome` `won` or `lost` |
 * | `refund.succeeded` | SucceedRefund |
 * | `refund.failed` | FailRefund, with `reason` as the error code |
 * | `refund.reversed` | ReverseRefund, with `reason` as the error code |
 * | `collection.confirmed` | ConfirmCollection, for `amount` |
 * | `collection.failed` | FailPayment, with `reason` as the error code |
 * | `collection.disputed` | DisputePayment, for `amount` |
 * | `dispute.resolved` | ResolveDispute, with `outcome` `won` or `lost` |
 *
 * Every transaction a refund webhook yields is identified from the provider and the webhook's event
 * id, so a redelivered webhook names the same transaction.
 *
 * A charge's `reference`, and its dispute's, names the charge, a capture's the authorization it drew
 * on, a refund's the refund, and a collection's or its dispute's the collection. Each is looked up in
 * GatewayReferences, so a reference not recorded yet makes the webhook unmatched. Any other type is
 * ignored.
 */
final readonly class FakeEventTranslator implements GatewayEventTranslator
{
    public function __construct(private GatewayReferences $references) {}

    /**
     * @return list<AddressedCommand>
     *
     * @throws UnknownGatewayReference for a reference not recorded yet
     * @throws MalformedWebhookPayload when a modelled type lacks a field it needs
     */
    public function translate(RawGatewayEvent $event): iterable
    {
        return match ($event->type) {
            'charge.succeeded' => [AddressedCommand::of($this->payment($event, 'charge'), new CapturePayment(
                $this->money($event),
                $this->reference($event, 'charge'),
                $event->eventId,
                $event->receivedAt,
            ))],
            'charge.captured' => [AddressedCommand::of($this->payment($event, 'authorization'), new CapturePayment(
                $this->money($event),
                $this->reference($event, 'authorization'),
                $event->eventId,
                $event->receivedAt,
            ))],
            'charge.failed' => [AddressedCommand::of($this->payment($event, 'charge'), new FailPayment(
                $this->error($event),
                $event->eventId,
            ))],
            'charge.disputed' => [AddressedCommand::of($this->payment($event, 'charge'), new DisputePayment(
                $this->money($event),
                $this->reference($event, 'charge'),
                $event->eventId,
                $event->receivedAt,
            ))],
            'charge.dispute_resolved' => [AddressedCommand::of($this->payment($event, 'charge'), new ResolveDispute(
                DisputeOutcome::tryFrom($this->string($event, 'outcome'))
                    ?? throw MalformedWebhookPayload::missing($event->provider->toString(), $event->type, 'outcome'),
                $event->eventId,
            ))],
            'collection.confirmed' => [AddressedCommand::of($this->payment($event, 'collection'), new ConfirmCollection(
                $this->money($event),
                $this->reference($event, 'collection'),
                $event->eventId,
                $event->receivedAt,
            ))],
            'collection.failed' => [AddressedCommand::of($this->payment($event, 'collection'), new FailPayment(
                $this->error($event),
                $event->eventId,
            ))],
            'collection.disputed' => [AddressedCommand::of($this->payment($event, 'collection'), new DisputePayment(
                $this->money($event),
                $this->reference($event, 'collection'),
                $event->eventId,
                $event->receivedAt,
            ))],
            'dispute.resolved' => [AddressedCommand::of($this->payment($event, 'collection'), new ResolveDispute(
                DisputeOutcome::tryFrom($this->string($event, 'outcome'))
                    ?? throw MalformedWebhookPayload::missing($event->provider->toString(), $event->type, 'outcome'),
                $event->eventId,
            ))],
            'refund.succeeded' => $this->toRefund($event, fn (RefundId $id) => new SucceedRefund($id, $this->transaction('refund', $event), $event->receivedAt)),
            'refund.failed' => $this->toRefund($event, fn (RefundId $id) => new FailRefund($id, $this->error($event), $event->receivedAt)),
            'refund.reversed' => $this->toRefund($event, fn (RefundId $id) => new ReverseRefund($id, $this->error($event), $this->transaction('refund-reversal', $event), $event->receivedAt)),
            default => [],
        };
    }

    /**
     * @param  non-empty-string  $kind
     */
    private function transaction(string $kind, RawGatewayEvent $event): TransactionId
    {
        return TransactionId::fromString("{$kind}-{$event->provider->toString()}-{$event->eventId}");
    }

    private function money(RawGatewayEvent $event): Money
    {
        return Money::ofMinor($this->int($event, 'amount'), $this->string($event, 'currency'));
    }

    /**
     * @param  non-empty-string  $kind
     */
    private function payment(RawGatewayEvent $event, string $kind): PaymentId
    {
        return PaymentId::fromString($this->references->resolve($this->reference($event, $kind)));
    }

    /**
     * @param  callable(RefundId): object  $command
     * @return list<AddressedCommand>
     */
    private function toRefund(RawGatewayEvent $event, callable $command): array
    {
        $id = RefundId::fromString($this->references->resolve($this->reference($event, 'refund')));

        return [AddressedCommand::of($id, $command($id))];
    }

    /**
     * The provider's `reason` as the error, its code and message both.
     */
    private function error(RawGatewayEvent $event): GatewayError
    {
        $reason = $this->string($event, 'reason');

        return new GatewayError($event->provider, $reason, $reason, false, new Some($reason));
    }

    /**
     * @param  non-empty-string  $type
     */
    private function reference(RawGatewayEvent $event, string $type): ExternalRef
    {
        return new ExternalRef($event->provider, $type, $this->string($event, 'reference'));
    }

    /**
     * @return non-empty-string
     */
    private function string(RawGatewayEvent $event, string $field): string
    {
        $value = $event->payload[$field] ?? null;

        return is_string($value) && $value !== ''
            ? $value
            : throw MalformedWebhookPayload::missing($event->provider->toString(), $event->type, $field);
    }

    private function int(RawGatewayEvent $event, string $field): int
    {
        $value = $event->payload[$field] ?? null;

        return is_int($value)
            ? $value
            : throw MalformedWebhookPayload::missing($event->provider->toString(), $event->type, $field);
    }
}
