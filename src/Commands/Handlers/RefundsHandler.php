<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Commands\Handlers;

use EventSauce\EventSourcing\AggregateRootId;
use JoelButcher\Billing\Contracts\Refunds\RefundId;
use JoelButcher\Billing\Contracts\Refunds\RefundRejection;
use JoelButcher\Billing\Contracts\Refunds\RefundRepository;
use JoelButcher\Billing\Core\Refunds\Command\FailRefund;
use JoelButcher\Billing\Core\Refunds\Command\RequestRefund;
use JoelButcher\Billing\Core\Refunds\Command\ReverseRefund;
use JoelButcher\Billing\Core\Refunds\Command\SubmitRefund;
use JoelButcher\Billing\Core\Refunds\Command\SucceedRefund;
use JoelButcher\Billing\Core\Refunds\Command\SucceedRefundFromGateway;
use JoelButcher\Billing\Infra\Refunds\Refund;
use JoelButcher\Billing\Laravel\Commands\Addressing;
use JoelButcher\Billing\Laravel\Commands\CommandHandler;
use JoelButcher\Billing\Laravel\Exceptions\UnhandledCommand;
use Psr\Log\LoggerInterface;

/**
 * Applies the Refunds commands to refund streams. `RequestRefund` creates the stream; the
 * others retrieve the refund, record what the provider reported and persist it. A webhook reports
 * success with `SucceedRefundFromGateway`, which also covers a provider that settles a refund before
 * its acknowledgement was recorded.
 *
 * These record what a provider did. They never call the provider: sending the refund instruction
 * is the caller's step, taken through the gateway's `SupportsRefunds::refund()`, and its
 * acknowledgement is what `SubmitRefund` carries.
 *
 * A request beyond what the charge can still refund is answered with a `RefundRejection`, not an
 * exception. Nothing is recorded, so there is nothing to persist; the rejection is logged as a
 * warning with its reason. A caller that needs to tell the customer should check the charge's
 * refundability before dispatching.
 */
final readonly class RefundsHandler implements CommandHandler
{
    public function __construct(
        private RefundRepository $refunds,
        private LoggerInterface $logger,
    ) {}

    public function target(): string
    {
        return RefundId::class;
    }

    public function handles(): array
    {
        return [
            RequestRefund::class,
            SubmitRefund::class,
            SucceedRefund::class,
            SucceedRefundFromGateway::class,
            FailRefund::class,
            ReverseRefund::class,
        ];
    }

    public function handle(AggregateRootId $target, object $command, ?string $effectKey = null): void
    {
        if (
            ! $command instanceof RequestRefund
            && ! $command instanceof SubmitRefund
            && ! $command instanceof SucceedRefund
            && ! $command instanceof SucceedRefundFromGateway
            && ! $command instanceof FailRefund
            && ! $command instanceof ReverseRefund
        ) {
            throw UnhandledCommand::for($command::class, $target::class);
        }

        Addressing::assertSame($target, $command->refundId, $command);

        if ($command instanceof RequestRefund) {
            $this->request($command);

            return;
        }

        $refund = $this->refunds->retrieve($target);

        match (true) {
            $command instanceof SubmitRefund => $refund->submitToGateway($command->ack),
            $command instanceof SucceedRefund => $refund->succeed($command->transactionId, $command->occurredAt),
            $command instanceof SucceedRefundFromGateway => $refund->succeedFromGateway($command->providerRef, $command->transactionId, $command->occurredAt),
            $command instanceof FailRefund => $refund->fail($command->error, $command->failedAt),
            $command instanceof ReverseRefund => $refund->reverse($command->error, $command->transactionId, $command->reversedAt),
        };

        $this->refunds->persist($refund);
    }

    private function request(RequestRefund $command): void
    {
        Refund::request($command)->match(
            fn (RefundRejection $rejection) => $this->logger->warning('A refund request was refused.', [
                'refund_id' => $command->refundId->toString(),
                'reason' => $rejection->reason->value,
                'message' => $rejection->message,
            ]),
            fn (Refund $refund) => $this->refunds->persist($refund),
        );
    }
}
