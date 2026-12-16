<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Gateways\Checkout;

use Brick\Money\Money;
use EventSauce\EventSourcing\Message;
use EventSauce\EventSourcing\MessageRepository;
use Illuminate\Database\ConnectionInterface;
use JoelButcher\Billing\Contracts\Ledger\Provenance;
use JoelButcher\Billing\Contracts\Ledger\ProvenanceType;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Refund as RefundTransaction;
use JoelButcher\Billing\Contracts\Ordering\LineId;
use JoelButcher\Billing\Contracts\Ordering\OrderRepository;
use JoelButcher\Billing\Contracts\Ordering\RelievingDocument;
use JoelButcher\Billing\Contracts\Ordering\TaxTotal;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Payments\PaymentRepository;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayAck;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayError;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayRegistry;
use JoelButcher\Billing\Contracts\Ports\Gateway\RefundReason;
use JoelButcher\Billing\Contracts\Ports\Gateway\SupportsRefunds;
use JoelButcher\Billing\Contracts\Ports\IdGenerator;
use JoelButcher\Billing\Contracts\Process\AddressedCommand;
use JoelButcher\Billing\Contracts\Refunds\ChargeRefundability;
use JoelButcher\Billing\Contracts\Refunds\RefundedCharge;
use JoelButcher\Billing\Contracts\Refunds\RefundId;
use JoelButcher\Billing\Contracts\Refunds\RefundRoute;
use JoelButcher\Billing\Contracts\Shared\CorrelationId;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Core\Ordering\Command\RecordLineCredit;
use JoelButcher\Billing\Core\Payments\Event\PaymentCaptured;
use JoelButcher\Billing\Core\Payments\Event\PaymentConfirmed;
use JoelButcher\Billing\Core\Refunds\Command\FailRefund;
use JoelButcher\Billing\Core\Refunds\Command\RequestRefund;
use JoelButcher\Billing\Core\Refunds\Command\SubmitRefund;
use JoelButcher\Billing\Core\Shared\Instants;
use JoelButcher\Billing\Infra\Refunds\Refund;
use JoelButcher\Billing\Laravel\Commands\CommandBus;
use JoelButcher\Billing\Laravel\Context\CorrelationContext;
use JoelButcher\Billing\Laravel\Context\TenantContext;
use JoelButcher\Billing\Laravel\Exceptions\GatewayNotConfigured;
use JoelButcher\Billing\Laravel\Gateways\StreamWorkflows;
use JoelButcher\Billing\Laravel\Projections\GatewayReferences;
use JoelButcher\Billing\Laravel\Projections\Models\BillingRefund;
use JoelButcher\Billing\Laravel\Projections\Projectors\RefundProjector;
use JoelButcher\Billing\Laravel\Projections\ReferenceConflict;
use JoelButcher\Billing\Laravel\Reactors\PlacementPosting\PlacementPosting;
use JoelButcher\Billing\Laravel\Reactors\PostToLedger;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Superscript\Monads\Option\None;
use Superscript\Monads\Option\Option;
use Superscript\Monads\Result\Result;

use function Superscript\Monads\Option\Some;
use function Superscript\Monads\Result\Err;
use function Superscript\Monads\Result\Ok;

/**
 * Refunds a captured payment through the provider that took it, in the payment's own workflow.
 *
 * 1. In one transaction on the billing connection, it locks the payment's row in the payments read
 *    model, reads what the payment captured from its stream, and what has already been refunded
 *    from the refunds read model: every refund of the payment that has neither failed nor been
 *    reversed, including those still waiting for the provider. A refund for more than is left is refused with
 *    CheckoutRefused::exceedsRefundable(), before anything is recorded or sent. A payment the
 *    relay has not yet brought into the payments read model is refused with
 *    CheckoutRefused::notYetRecorded(): ask again once it has.
 * 2. Still holding the lock, it opens the refund (`billing.refund.requested`, gateway route) against the
 *    payment's capture, the reference the money was captured under and the ledger transaction the
 *    capture was posted as, and writes the refund's row to the refunds read model at once. The
 *    transaction then commits.
 * 3. It asks the provider's SupportsRefunds adapter to refund that reference. On an
 *    acknowledgement it records the provider's reference, of kind `refund`, against the refund
 *    and records the submission (`billing.refund.submitted_to_gateway`). On a refusal it fails the refund,
 *    marks its row failed, and answers with the reason.
 *
 * The money goes back when the provider says so by webhook. The refund saga then reverses that
 * much of the payment's allocation, and the order becomes partially refunded or refunded.
 *
 * **A payment is never refunded beyond what it captured**, however many refunds are asked for at
 * once. The row lock makes refunds of one payment take turns, and each refund's row is in the
 * read model before its lock is released, so the next refund counts it without waiting for the
 * relay. Call refund() outside any transaction of your own on the billing connection: inside one,
 * the lock is held until that transaction commits, across the call to the provider.
 *
 * **State the tax when you refund part of a taxed sale.** The refund then relieves that tax in the
 * ledger, and the order's line records how much of it has been given back, so no two refunds or credit
 * notes can relieve the same tax. A refund that states none posts whole against `refunds`, and an agency
 * chart refuses it for a taxed sale with CheckoutRefused::placementCannotReverse(). A refund that later fails keeps its relief on the line.
 *
 * Credit withdrawn from a customer's balance goes back through the top-up's charge too, and is not
 * counted here: do not refund a top-up the customer has withdrawn.
 *
 * A payment captured in several parts is refunded against its first capture, up to what all its
 * captures took. A reference that already belongs to another refund is refused after the provider
 * acted: the refund is left requested, and the conflict is logged as critical for a person to
 * settle.
 */
final readonly class RefundPayment
{
    /**
     * The critical log message written when the provider accepted a refund but its reference
     * already belongs to another refund. Its context names `refund_id` and the reference's
     * `provider`, `kind` and `reference`, plus the streams and tenants on both sides of the
     * conflict.
     */
    public const string REFERENCE_CONFLICT = 'A refund was accepted by the provider but its reference already belongs to another refund. Reconcile it by hand.';

    public function __construct(
        private CommandBus $commands,
        private PaymentRepository $payments,
        private OrderRepository $orders,
        private GatewayRegistry $gateways,
        private GatewayReferences $references,
        private MessageRepository $messages,
        private RefundProjector $refunds,
        private PlacementPosting $placements,
        private ConnectionInterface $connection,
        private IdGenerator $ids,
        private StreamWorkflows $workflows,
        private TenantContext $tenants,
        private CorrelationContext $correlations,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {}

    /**
     * Refunds the amount of the payment, or of one of its order's lines, back the way it was paid.
     *
     * @param  Option<LineId>  $line  the order line the refund reverses, for a return out of a basket
     * @param  list<TaxTotal>  $taxes  the tax inside the amount, one entry per code, when the refund
     *                                 gives back part of a taxed sale; it needs the line
     * @return Result<RefundId, CheckoutRefused>
     *
     * @throws GatewayNotConfigured when the payment's provider has no SupportsRefunds adapter
     */
    public function refund(PaymentId $payment, Money $amount, RefundReason $reason, Option $line = new None, array $taxes = []): Result
    {
        return $this->workflows->correlationOf($this->tenants->current(), $payment->toString())->mapOrElse(
            static fn (): Result => Err(CheckoutRefused::notCaptured($payment)),
            fn (CorrelationId $workflow): Result => $this->correlations->within(
                $workflow,
                fn (): Result => $this->refundWithin($payment, $amount, $reason, $line, $taxes),
            ),
        );
    }

    /**
     * @param  Option<LineId>  $line
     * @param  list<TaxTotal>  $taxes
     * @return Result<RefundId, CheckoutRefused>
     */
    private function refundWithin(PaymentId $payment, Money $amount, RefundReason $reason, Option $line, array $taxes): Result
    {
        /** @var Result<array{RefundId, ExternalRef, SupportsRefunds}, CheckoutRefused> $opened */
        $opened = $this->connection->transaction(fn (): Result => $this->open($payment, $amount, $reason, $line, $taxes));

        return $opened->andThen(
            /** @param array{RefundId, ExternalRef, SupportsRefunds} $opened */
            fn (array $opened): Result => $this->submit($opened[0], $opened[1], $opened[2], $amount, $reason),
        );
    }

    /**
     * Locks the payment, checks what it has left to refund, and opens the refund with its row in
     * the refunds read model. Runs inside the transaction that holds the lock.
     *
     * @param  Option<LineId>  $line
     * @param  list<TaxTotal>  $taxes
     * @return Result<array{RefundId, ExternalRef, SupportsRefunds}, CheckoutRefused>
     */
    private function open(PaymentId $payment, Money $amount, RefundReason $reason, Option $line, array $taxes): Result
    {
        $tenant = $this->tenants->current();

        $projected = $this->connection->table('billing_payments')
            ->where('tenant_id', $tenant->toString())
            ->where('payment_id', $payment->value)
            ->lockForUpdate()
            ->value('payment_id');

        $captures = $this->capturesOf($payment);

        if ($captures === []) {
            return Err(CheckoutRefused::notCaptured($payment));
        }

        if ($projected === null) {
            return Err(CheckoutRefused::notYetRecorded($payment));
        }

        [$first, $capture] = $captures[0];
        $reference = $capture->reference;
        $captured = $capture->amount;

        foreach (array_slice($captures, 1) as [, $further]) {
            $captured = $captured->plus($further->amount);
        }

        $refundability = new ChargeRefundability($captured, BillingRefund::refundedSoFar($tenant, $payment));

        if (! $refundability->permits($amount)) {
            return Err(CheckoutRefused::exceedsRefundable($refundability->remaining()));
        }

        $gateway = $this->gateways->forCapability(SupportsRefunds::class, $reference->provider);
        $refund = RefundId::fromString($this->ids->ulid());

        $sale = $this->payments->retrieve($payment)->orderId()->unwrapOr(null);
        $order = $taxes === [] ? null : $sale;
        $taxed = $taxes === [] ? null : $line->unwrapOr(null);

        if ($taxes !== [] && ($order === null || $taxed === null)) {
            return Err(CheckoutRefused::taxNotRelievable('A refund that states its tax must name the order line it reverses.'));
        }

        $position = $order === null
            ? new None
            : Some($this->orders->retrieve($order)->creditPosition($taxed, RelievingDocument::refund($refund, $taxed)));

        $request = new RequestRefund(
            $refund,
            RefundedCharge::of($payment, PostToLedger::transactionIdOf($first), $reference),
            $amount,
            $reason,
            $refundability,
            RefundRoute::toGateway(),
            $line,
            $taxes,
            $position,
        );

        // The handler only logs a rejection, and the amount is already known to fit: what is left to
        // refuse is tax the line cannot give back, which the caller needs to hear.
        $rejection = Refund::request($request)->err()->unwrapOr(null);

        if ($rejection !== null) {
            return Err(CheckoutRefused::taxNotRelievable($rejection->message));
        }

        if ($sale !== null) {
            $refusal = $this->placements->reversalRefusalFor(new Transaction(
                TransactionId::fromString('txn-'.$refund->value),
                new RefundTransaction,
                $amount,
                $reference,
                new Provenance(ProvenanceType::Refund, $refund->value),
                Instants::now($this->clock),
                $taxes,
            ), $sale)->unwrapOr(null);

            if ($refusal !== null) {
                return Err(CheckoutRefused::placementCannotReverse($refusal));
            }
        }

        if ($order !== null) {
            // The order is the one record of what its lines have given back, so it takes the relief first.
            $net = $amount;

            foreach ($taxes as $tax) {
                $net = $net->minus($tax->amount);
            }

            $this->commands->dispatch(AddressedCommand::of($order, new RecordLineCredit(
                $taxed,
                $net,
                $taxes,
                RelievingDocument::refund($refund, $taxed),
            )));
        }

        $this->commands->dispatch(AddressedCommand::of($refund, $request));
        $this->project($refund);

        return Ok([$refund, $reference, $gateway]);
    }

    /**
     * Asks the provider to refund the reference, once the refund is open and the lock released.
     *
     * @return Result<RefundId, CheckoutRefused>
     */
    private function submit(RefundId $refund, ExternalRef $reference, SupportsRefunds $gateway, Money $amount, RefundReason $reason): Result
    {
        return $gateway->refund($reference, $amount, $reason)->match(
            function (GatewayError $error) use ($refund): Result {
                $this->commands->dispatch(AddressedCommand::of($refund, new FailRefund($refund, $error, Instants::now($this->clock))));
                $this->project($refund);

                return Err(CheckoutRefused::gateway($error));
            },
            function (GatewayAck $ack) use ($refund): Result {
                $ack = new GatewayAck(new ExternalRef($ack->ref->provider, 'refund', $ack->ref->id), $ack->acknowledgedAt);

                return $this->references->recordUnlessConflicting($ack->ref, $refund)
                    ->mapErr(function (ReferenceConflict $conflict) use ($refund): CheckoutRefused {
                        $this->logger->critical(self::REFERENCE_CONFLICT, ['refund_id' => $refund->toString(), ...$conflict->context()]);

                        return CheckoutRefused::conflictingRefundReference();
                    })
                    ->map(function () use ($refund, $ack): RefundId {
                        $this->commands->dispatch(AddressedCommand::of($refund, new SubmitRefund($refund, $ack)));

                        return $refund;
                    });
            },
        );
    }

    /**
     * Writes what the refund's stream has recorded to the refunds read model now, rather than
     * when the relay delivers it, so the next refund of the payment counts this one. The refunds
     * projector writes the same rows and leaves them as they are when it gets there.
     */
    private function project(RefundId $refund): void
    {
        foreach ($this->messages->retrieveAll($refund) as $message) {
            $this->refunds->project($message);
        }
    }

    /**
     * The messages that captured the payment's money, in the order they were recorded: card
     * captures and confirmed collections alike.
     *
     * @return list<array{Message, PaymentCaptured|PaymentConfirmed}>
     */
    private function capturesOf(PaymentId $payment): array
    {
        $captures = [];

        foreach ($this->messages->retrieveAll($payment) as $message) {
            $event = $message->payload();

            if ($event instanceof PaymentCaptured || $event instanceof PaymentConfirmed) {
                $captures[] = [$message, $event];
            }
        }

        return $captures;
    }
}
