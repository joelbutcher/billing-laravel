<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Gateways\Checkout;

use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayError;
use Superscript\Monads\Option\Option;

use function Superscript\Monads\Option\None;
use function Superscript\Monads\Option\Some;

/**
 * Why a checkout did not go ahead, in words you can show the customer, and the provider's error
 * when the provider refused it.
 */
final readonly class CheckoutRefused
{
    /**
     * @param  Option<GatewayError>  $error
     */
    private function __construct(
        private string $reason,
        private Option $error,
    ) {}

    /**
     * The provider refused or could not be reached. The reason is the provider's own message,
     * which a gateway adapter writes for people; a retryable failure with no message asks the
     * customer to try again.
     */
    public static function gateway(GatewayError $error): self
    {
        $reason = match (true) {
            $error->message !== '' => $error->message,
            $error->retryable => 'The payment provider could not be reached. Please try again.',
            default => 'The payment provider declined this request.',
        };

        return new self($reason, Some($error));
    }

    /**
     * The provider took the charge, but its reference already belongs to another payment, so its
     * webhooks cannot be matched to this one. The money has moved: the customer must not pay
     * again, and someone has to reconcile the charge by hand.
     */
    public static function conflictingReference(): self
    {
        return new self(
            'Your payment went through, but we could not match it to this order. Please do not pay again: we will be in touch to sort it out.',
            None(),
        );
    }

    /**
     * The provider accepted the refund, but its reference already belongs to another refund, so
     * its webhooks cannot be matched to this one. The refund may yet be paid: the customer must
     * not be refunded again, and someone has to reconcile it by hand.
     */
    public static function conflictingRefundReference(): self
    {
        return new self(
            'Your refund was accepted, but we could not match it to this payment. Please do not ask for it again: we will be in touch to sort it out.',
            None(),
        );
    }

    public static function unknownOrder(OrderId $order): self
    {
        return new self("We could not find the order {$order->toString()}.", None());
    }

    /**
     * The payment has no authorization the adapter recorded, so there is no hold to capture or
     * release: it was never authorized here, or it was taken as an instant charge.
     */
    public static function unknownPayment(PaymentId $payment): self
    {
        return new self("We could not find an authorization for the payment {$payment->toString()}.", None());
    }

    /**
     * The payment has no uncaptured authorization to void. A void is only possible before any
     * capture: once the payment has been captured, voided or expired there is nothing it can
     * release, even where the provider's terms keep part of the hold open after a partial capture.
     * Nothing was asked of the provider.
     */
    public static function nothingToVoid(PaymentId $payment): self
    {
        return new self("The payment {$payment->toString()} has no uncaptured authorization to void.", None());
    }

    /**
     * The refund is for more than the payment has left to refund: what it captured, less every
     * refund of it that has not failed, including those still waiting for the provider. An amount
     * that is not positive, or in another currency, is refused the same way. Nothing was recorded
     * and nothing was asked of the provider.
     */
    public static function exceedsRefundable(Money $left): self
    {
        return new self("This payment has {$left} left to refund.", None());
    }

    /**
     * The tax stated inside the refund does not fit what the line has left to give back. Nothing was
     * recorded and nothing was asked of the provider.
     */
    public static function taxNotRelievable(string $why): self
    {
        return new self($why, None());
    }

    /**
     * The order was sold as a principal's agent, and its placement cannot give this much back: the sale
     * was taxed and the refund states no tax, or earlier refunds have already taken it. Nothing was
     * recorded and nothing was asked of the provider.
     */
    public static function placementCannotReverse(string $why): self
    {
        return new self($why, None());
    }

    /**
     * The payment has captured nothing, so there is nothing to refund: it is still waiting for its
     * money, it failed, or it was never taken in this tenant.
     */
    public static function notCaptured(PaymentId $payment): self
    {
        return new self("The payment {$payment->toString()} has nothing captured to refund.", None());
    }

    /**
     * The payment has captured money, but it has not reached the read models yet, so what is left
     * to refund cannot be worked out. This passes once the relay has delivered the payment's
     * events, usually within moments. Nothing was recorded and nothing was asked of the provider.
     */
    public static function notYetRecorded(PaymentId $payment): self
    {
        return new self("The payment {$payment->toString()} is still being recorded. Please try again in a moment.", None());
    }

    public function reason(): string
    {
        return $this->reason;
    }

    /**
     * @return Option<GatewayError>
     */
    public function error(): Option
    {
        return $this->error;
    }
}
