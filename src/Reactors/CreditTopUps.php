<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Reactors;

use EventSauce\EventSourcing\Message;
use Illuminate\Contracts\Container\Container;
use JoelButcher\Billing\Contracts\CustomerBalance\CreditOrigin;
use JoelButcher\Billing\Contracts\CustomerBalance\CustomerBalanceId;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Payments\PaymentRepository;
use JoelButcher\Billing\Contracts\Process\AddressedCommand;
use JoelButcher\Billing\Core\CustomerBalance\Command\CreditBalance;
use JoelButcher\Billing\Core\Payments\Event\PaymentCaptured;
use JoelButcher\Billing\Core\Payments\Event\PaymentConfirmed;
use JoelButcher\Billing\Laravel\Commands\CommandBus;
use JoelButcher\Billing\Laravel\Projections\Messages;
use Psr\Log\LoggerInterface;

/**
 * Credits a top-up to the customer's balance: money taken on a payment that names no order.
 *
 * The bound TopUpBalanceResolver says whose balance it is. The credit names the payment, its charge
 * and the gateway's event, and joins the payment's workflow. That is how a chargeback on the top-up is
 * later recovered from the balance, how the customer can withdraw it, and why the same capture
 * delivered twice credits once.
 *
 * Money that no balance is named for is not credited, and is logged as a warning: an application that
 * takes payments without an order has to say where they go.
 */
final readonly class CreditTopUps implements Reactor
{
    public const string UNCREDITED = 'A payment with no order was taken, and no balance was named for it. Nothing was credited.';

    public function __construct(
        private PaymentRepository $payments,
        private CommandBus $commands,
        private Container $container,
        private LoggerInterface $logger,
    ) {}

    public function name(): string
    {
        return 'credit-top-ups';
    }

    public function handles(): array
    {
        return [PaymentCaptured::class, PaymentConfirmed::class];
    }

    public function react(Message $message): void
    {
        $taken = $message->payload();

        if (! $taken instanceof PaymentCaptured && ! $taken instanceof PaymentConfirmed) {
            return;
        }

        $payment = PaymentId::fromString(Messages::stream($message));

        if ($this->payments->retrieve($payment)->orderId()->isSome()) {
            return;
        }

        $balance = $this->container->bound(TopUpBalanceResolver::class)
            ? $this->container->make(TopUpBalanceResolver::class)->balanceFor($payment)->unwrapOr(null)
            : null;

        if (! $balance instanceof CustomerBalanceId) {
            $this->logger->warning(self::UNCREDITED, ['payment_id' => $payment->toString()]);

            return;
        }

        $this->commands->dispatch(AddressedCommand::of($balance, new CreditBalance(
            $balance,
            $taken->amount,
            CreditOrigin::prepaymentFor($payment, $taken->reference, $taken->gatewayEventId),
        )));
    }
}
