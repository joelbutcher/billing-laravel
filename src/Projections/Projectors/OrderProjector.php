<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Projections\Projectors;

use Brick\Money\Money;
use EventSauce\EventSourcing\Message;
use JoelButcher\Billing\Contracts\Ordering\CreditedLine;
use JoelButcher\Billing\Contracts\Ordering\OrderLine;
use JoelButcher\Billing\Contracts\Ordering\OrderState;
use JoelButcher\Billing\Contracts\Ordering\TaxLine;
use JoelButcher\Billing\Core\Ordering\Event\OrderCancelled;
use JoelButcher\Billing\Core\Ordering\Event\OrderCompleted;
use JoelButcher\Billing\Core\Ordering\Event\OrderCreditLineAdded;
use JoelButcher\Billing\Core\Ordering\Event\OrderDrafted;
use JoelButcher\Billing\Core\Ordering\Event\OrderExpired;
use JoelButcher\Billing\Core\Ordering\Event\OrderLineAdded;
use JoelButcher\Billing\Core\Ordering\Event\OrderLineAdjusted;
use JoelButcher\Billing\Core\Ordering\Event\OrderLineRemoved;
use JoelButcher\Billing\Core\Ordering\Event\OrderMarkedPaid;
use JoelButcher\Billing\Core\Ordering\Event\OrderMarkedPartiallyPaid;
use JoelButcher\Billing\Core\Ordering\Event\OrderMarkedPartiallyRefunded;
use JoelButcher\Billing\Core\Ordering\Event\OrderMarkedRefunded;
use JoelButcher\Billing\Core\Ordering\Event\OrderMarkedUnpaid;
use JoelButcher\Billing\Core\Ordering\Event\OrderPaymentDeadlineSet;
use JoelButcher\Billing\Core\Ordering\Event\OrderPlaced;
use JoelButcher\Billing\Core\Ordering\OrderAllocationPolicy;
use JoelButcher\Billing\Laravel\Context\TenantContext;
use JoelButcher\Billing\Laravel\Projections\Messages;
use JoelButcher\Billing\Laravel\Projections\Models\BillingOrder;
use JoelButcher\Billing\Laravel\Projections\Models\BillingOrderLine;
use JoelButcher\Billing\Laravel\Projections\Projector;
use JoelButcher\Billing\Laravel\Projections\Values;
use Psl\Str;
use Psl\Vec;

/**
 * Keeps `billing_orders` and `billing_order_lines`: each order's status, amount due, what
 * allocation has covered and refunds have given back, its payment deadline, and its priced lines with
 * their tax.
 */
final readonly class OrderProjector implements Projector
{
    public function __construct(
        private TenantContext $tenants,
    ) {}

    public function name(): string
    {
        return 'orders';
    }

    public function handles(): array
    {
        return [
            OrderDrafted::class,
            OrderLineAdded::class,
            OrderCreditLineAdded::class,
            OrderLineAdjusted::class,
            OrderLineRemoved::class,
            OrderPlaced::class,
            OrderPaymentDeadlineSet::class,
            OrderMarkedPartiallyPaid::class,
            OrderMarkedPaid::class,
            OrderMarkedUnpaid::class,
            OrderMarkedPartiallyRefunded::class,
            OrderMarkedRefunded::class,
            OrderExpired::class,
            OrderCancelled::class,
            OrderCompleted::class,
        ];
    }

    public function project(Message $message): void
    {
        $order = Messages::stream($message);
        $event = $message->payload();

        match (true) {
            $event instanceof OrderDrafted => BillingOrder::query()->insert([
                'order_id' => $order,
                'customer_id' => $event->customerId->value,
                'currency' => $event->currency->getCurrencyCode(),
                'status' => OrderState::Drafted->value,
                'amount_due' => 0,
                'amount_allocated' => 0,
                'tenant_id' => $this->tenants->current()->toString(),
            ]),
            $event instanceof OrderCreditLineAdded => $this->writeLine($order, $event->line, $event->credits),
            $event instanceof OrderLineAdded,
            $event instanceof OrderLineAdjusted => $this->writeLine($order, $event->line),
            $event instanceof OrderLineRemoved => BillingOrderLine::query()
                ->where('order_id', $order)
                ->where('line_id', $event->lineId->value)
                ->delete(),
            $event instanceof OrderPlaced => $this->update($order, [
                'status' => OrderState::Placed->value,
                'amount_due' => Values::minor($event->totals->amountDue),
                'placed_at' => Values::timestamp($event->placedAt),
            ]),
            $event instanceof OrderPaymentDeadlineSet => $this->update($order, [
                'payment_deadline_at' => Values::timestamp($event->deadlineAt),
            ]),
            $event instanceof OrderMarkedPartiallyPaid => $this->fund($order, OrderState::PartiallyPaid, $event->amountAllocated),
            $event instanceof OrderMarkedPaid => $this->fund($order, OrderState::Paid, $event->amountAllocated),
            $event instanceof OrderMarkedUnpaid => $this->update($order, [
                'status' => OrderState::Placed->value,
                'amount_allocated' => 0,
            ]),
            $event instanceof OrderMarkedPartiallyRefunded => $this->refund($order, OrderState::PartiallyRefunded, $event->amountRefunded),
            $event instanceof OrderMarkedRefunded => $this->refund($order, OrderState::Refunded, $event->amountRefunded),
            $event instanceof OrderExpired => $this->update($order, ['status' => OrderState::Expired->value]),
            $event instanceof OrderCancelled => $this->update($order, ['status' => OrderState::Cancelled->value]),
            $event instanceof OrderCompleted => $this->update($order, ['status' => OrderState::Completed->value]),
            default => null,
        };
    }

    /**
     * @param  array<string, int|string>  $columns
     */
    private function update(string $order, array $columns): void
    {
        BillingOrder::query()->where('order_id', $order)->update($columns);
    }

    /**
     * Records what the order now holds. Money that comes back to an order in a refund state is a refund
     * undone, not new funding, so it comes off the refunded total: the order itself counts it the
     * same way.
     */
    private function fund(string $order, OrderState $state, Money $allocated): void
    {
        $row = BillingOrder::query()->find($order);

        if ($row === null) {
            return;
        }

        $refunded = OrderAllocationPolicy::refundedAfterFunding(
            OrderState::from($row->status),
            $row->amountFunded(),
            $row->amountRefunded(),
            $allocated,
        );

        $this->update($order, [
            'status' => $state->value,
            'amount_allocated' => Values::minor($allocated),
            'amount_funded' => Values::minor($allocated->plus($refunded)),
            'amount_refunded' => Values::minor($refunded),
        ]);
    }

    private function refund(string $order, OrderState $state, Money $refunded): void
    {
        $row = BillingOrder::query()->find($order);

        $this->update($order, [
            'status' => $state->value,
            'amount_allocated' => max(0, ($row->amount_funded ?? 0) - Values::minor($refunded)),
            'amount_refunded' => Values::minor($refunded),
        ]);
    }

    private function writeLine(string $order, OrderLine $line, ?CreditedLine $credits = null): void
    {
        $codes = Vec\unique(Vec\map($line->taxLines, static fn (TaxLine $tax): string => $tax->code));

        BillingOrderLine::query()->upsert(
            [[
                'order_id' => $order,
                'line_id' => $line->lineId->value,
                'description' => $line->description,
                'quantity' => $line->quantity,
                'currency' => $line->currency()->getCurrencyCode(),
                'unit_price' => Values::minor($line->unitAmount),
                'tax_code' => $codes === [] ? null : Str\join($codes, ','),
                'tax_amount' => Values::minor($line->taxTotal()),
                'net' => Values::minor($line->netOfTax()),
                'gross' => Values::minor($line->lineTotal),
                'credits_order_id' => $credits?->order->value,
                'credits_line_id' => $credits?->line->value,
                'tenant_id' => $this->tenants->current()->toString(),
            ]],
            ['tenant_id', 'order_id', 'line_id'],
            ['description', 'quantity', 'currency', 'unit_price', 'tax_code', 'tax_amount', 'net', 'gross'],
        );
    }
}
