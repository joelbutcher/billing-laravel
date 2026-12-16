<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Projections\Projectors;

use EventSauce\EventSourcing\Message;
use JoelButcher\Billing\Contracts\Financing\LenderAdvanceId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Core\Financing\Event\LenderAdvanceClawbackRecorded;
use JoelButcher\Billing\Core\Financing\Event\LenderAdvanceCommissionClawbackRecorded;
use JoelButcher\Billing\Core\Financing\Event\LenderAdvanceCommissionRecorded;
use JoelButcher\Billing\Core\Financing\Event\LenderAdvanceEndedEarly;
use JoelButcher\Billing\Core\Financing\Event\LenderAdvanceFunded;
use JoelButcher\Billing\Core\Financing\Event\LenderAdvanceRefundedToLender;
use JoelButcher\Billing\Laravel\Context\TenantContext;
use JoelButcher\Billing\Laravel\Projections\GatewayReferences;
use JoelButcher\Billing\Laravel\Projections\Messages;
use JoelButcher\Billing\Laravel\Projections\Models\BillingLenderAdvance;
use JoelButcher\Billing\Laravel\Projections\Projector;
use JoelButcher\Billing\Laravel\Projections\ReferenceConflict;
use JoelButcher\Billing\Laravel\Projections\Values;
use Psl\Json;
use Psl\Vec;
use Psr\Log\LoggerInterface;

/**
 * Keeps `billing_lender_advances`: what each lender paid and for which orders, what has gone back to it,
 * and the commission it stated.
 *
 * It also records the lender's reference for the advance in GatewayReferences, so a webhook naming it
 * finds the advance. A reference that already belongs to another stream or tenant keeps its first
 * owner and is logged as an error rather than thrown: a throw would hold up the advance's own stream,
 * and someone needs to find out which advance the lender really meant.
 */
final readonly class LenderAdvanceProjector implements Projector
{
    public function __construct(
        private TenantContext $tenants,
        private GatewayReferences $references,
        private LoggerInterface $logger,
    ) {}

    public function name(): string
    {
        return 'lender_advances';
    }

    public function handles(): array
    {
        return [
            LenderAdvanceFunded::class,
            LenderAdvanceCommissionRecorded::class,
            LenderAdvanceCommissionClawbackRecorded::class,
            LenderAdvanceClawbackRecorded::class,
            LenderAdvanceRefundedToLender::class,
            LenderAdvanceEndedEarly::class,
        ];
    }

    public function project(Message $message): void
    {
        $advance = Messages::stream($message);
        $event = $message->payload();

        match (true) {
            $event instanceof LenderAdvanceFunded => $this->funded($advance, $event),
            $event instanceof LenderAdvanceCommissionRecorded => $this->add($advance, ['commission' => Values::minor($event->amount)]),
            $event instanceof LenderAdvanceCommissionClawbackRecorded => $this->add($advance, ['commission' => -Values::minor($event->amount)]),
            $event instanceof LenderAdvanceClawbackRecorded => $this->add($advance, ['returned' => Values::minor($event->amount)]),
            $event instanceof LenderAdvanceRefundedToLender => $this->add($advance, [
                'returned' => Values::minor($event->gross),
                'refunded' => Values::minor($event->gross),
            ]),
            $event instanceof LenderAdvanceEndedEarly => $this->add(
                $advance,
                ['returned' => Values::minor($event->taken), 'refunded' => Values::minor($event->undone)],
                ['ended_early_at' => Values::timestamp($event->endedAt), 'ending_reason' => $event->reason->value],
            ),
            default => null,
        };
    }

    private function funded(string $advance, LenderAdvanceFunded $event): void
    {
        BillingLenderAdvance::query()->insert([
            'advance_id' => $advance,
            'lender' => $event->lender->toString(),
            'reference' => $event->advanceRef->id,
            'order_ids' => Json\encode(Vec\map($event->orderIds, static fn (OrderId $order): string => $order->value)),
            'currency' => $event->amount->getCurrency()->getCurrencyCode(),
            'amount' => Values::minor($event->amount),
            'funded_at' => Values::timestamp($event->fundedAt),
            'tenant_id' => $this->tenants->current()->toString(),
        ]);

        $this->references->recordUnlessConflicting($event->advanceRef, LenderAdvanceId::fromString($advance))->inspectErr(
            fn (ReferenceConflict $conflict) => $this->logger->error(
                'A lender reference already belongs to another stream, so it was not recorded against this advance.',
                $conflict->context(),
            ),
        );
    }

    /**
     * @param  array<string, int>  $amounts
     * @param  array<string, string>  $columns
     */
    private function add(string $advance, array $amounts, array $columns = []): void
    {
        BillingLenderAdvance::query()->whereKey($advance)->incrementEach($amounts, $columns);
    }
}
