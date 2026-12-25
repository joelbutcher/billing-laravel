<h1>
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="art/logo-dark.svg">
    <img src="art/logo-light.svg" alt="Billing Laravel" height="64">
  </picture>
</h1>

The Laravel adapter for [`joelbutcher/billing`](https://github.com/joelbutcher/billing-php).
The core decides; this package gives a Laravel application durable, tenant-aware implementations of
every port the core leaves to its consumer: the event store, process state, the effect outbox,
deadlines, idempotency, read models and webhook ingestion.

## Installing

```bash
composer require joelbutcher/billing-laravel:^0.1
```

It needs PHP 8.4 or 8.5 and Laravel 13. Each `0.N` release of this package works with
`joelbutcher/billing` `^0.N`; patch releases of the two are independent. Before 1.0 a minor release may
break the PHP API or the database schema. What is already in your event store stays readable: the core
[freezes every stored name](https://github.com/joelbutcher/billing-php/blob/main/docs/stability.md).

The service provider is auto-discovered. Publish the config to change its defaults:

```bash
php artisan vendor:publish --tag=billing-config
```

## Configuring

Every key lives in `config/billing.php`:

| Key | Default | What it sets |
|---|---|---|
| `database.connection` | the default connection | The connection every `billing_*` table lives on |
| `clock.driver` | `carbon` | Where the adapter reads the time: `carbon` through Laravel's `Date` facade, or `brick` through brick/date-time's system clock |
| `tenancy.mode` | `single` | `single` or `multi`; see [Tenancy](#tenancy) |
| `correlation.trust_header` | `false` | Whether `SeedBillingContext` takes a request's workflow from its `X-Correlation-Id` header; see [Tenancy](#tenancy) |
| `queue.connection`, `queue.name` | default, `billing` | Where the relay and drain jobs run |
| `outbox.apply` | `auto` | `auto` applies the sagas' effects as soon as they are stored; `manual` leaves them for you to drain |
| `failures.max_attempts`, `failures.backoff_seconds`, `failures.max_backoff_seconds` | 5, 30, 600 | How a message or effect that keeps failing is retried, and when it is parked; see [When delivery fails](#when-delivery-fails) |
| `windows.*` | 7, 7, 5, 10, 5 days | How long each saga waits for an outcome: payment, authorization, direct debit confirmation, chargeback evidence, refund gateway |
| `gateways` | none | One entry per provider; see [Webhooks](#webhooks) |
| `webhooks.prefix` | `billing/webhooks` | Where webhooks are received |
| `ledger.chart` | `default` | `default`, or `agency` or `agency_segregated` when you collect as an agent; see [The ledger](#the-ledger) |

The adapter binds `Psr\Clock\ClockInterface` from `clock.driver`, and every command it issues,
every message's time of recording and every deadline check reads that one clock. Bind your own
`ClockInterface` to read the time any other way. Convert what it returns to an `Instant` with the
core's `Instants::now($clock)`.

Run the migrations as usual. They create the event store and outbox, saga state and effects,
deadlines, idempotency keys, the webhook log, provider references and the read models, all prefixed
`billing_` and each with a `tenant_id`.

## Tenancy

Tenancy is header-only: every stored message carries a `tenant_id` header, never a payload field.
Where that tenant comes from depends on the mode:

- **`single`** (the default) stamps every message with `TenantId::single()`. Nothing to set up.
- **`multi`** reads the tenant from the context of the work in hand, and refuses to record a message
  outside any tenant. Bind a `TenantResolver` that picks the tenant from a request, and add the
  `SeedBillingContext` middleware to the routes that take payments:

  ```php
  $this->app->singleton(TenantResolver::class, AccountTenantResolver::class);

  Route::middleware(SeedBillingContext::class)->group(...);
  ```

  The provider refuses to boot in `multi` mode without a resolver.

Every entry point sets the tenant and the workflow's correlation from its own data and restores
what was there before: a request through the middleware, a relayed message from its headers, an
effect from the process that decided it, a webhook from the tenant its provider reference was
recorded under. So a long-lived worker handling two tenants back to back never stamps one with the
other's tenant. Code of your own that dispatches commands runs inside `TenantContext::within()` and
`CorrelationContext::within()`.

The middleware mints a fresh correlation for every request. Set `correlation.trust_header` to
`true` only when your own trusted clients call these routes: the middleware then takes the
correlation from the `X-Correlation-Id` header, when it is a valid ULID, so several requests can
join one workflow. Left on for public requests, it would let a client graft a request onto another
of its tenant's workflows.

Every stream belongs to one tenant. Stream ids are your own strings and the adapter derives some of
them, such as `balance-{customerId}`, so two tenants may well use the same one: the event store keys
each stream by tenant, and every read-model key starts with `tenant_id`, so they never share events
or rows. Read models are scoped to the current tenant in `multi` mode.

Provider references and webhook idempotency keys are global, because a webhook's tenant is unknown
until its reference is found. **When tenants have provider accounts of their own, put the provider
and the account in both**: in the references your adapters record and your translators look up,
and in the event ids your reader returns, which make the idempotency key. Otherwise one account's
reference or event id can collide with another's, and a webhook is refused as a conflict or read
as another tenant's duplicate. See [Webhooks](#webhooks).

## What runs where

A command goes through the `CommandBus`, which stores the aggregate's events and an outbox row in
one transaction. Everything after that is delivery:

| Piece | What it does | How it runs |
|---|---|---|
| The relay | Hands each outbox message, in order, to the projections, the reactors (open the allocation, drive paid and refunded state, post to the ledger) and the sagas | `RelayMessages`, queued after every commit; `billing:relay` every minute as a sweep |
| The effect drain | Applies the commands, deadlines and notifications the sagas decided, oldest first within each process | `ApplyEffects`, queued by the relay when `outbox.apply` is `auto`, and by the sweep while an effect is due |
| Deadlines | Fire the windows the sagas armed, such as an unpaid order's expiry | `billing:fire-deadlines` every minute; `--tenant=` fires one tenant's only |

So an application needs three things running:

- **a queue worker** for the billing queue: `php artisan queue:work --queue=billing`;
- **the scheduler**, which runs the relay sweep and the deadlines: `php artisan schedule:work`, or
  `schedule:run` from cron;
- optionally `php artisan billing:relay --loop` as a long-running relay, if you would rather not
  wait for queued jobs.

The scheduled commands use `withoutOverlapping()`, and the relay takes a cache lock, so use a cache
store every server shares. Saga notifications, such as `FallbackPaymentMethodRequested`, are
dispatched as Laravel events: listen for them as for any other event. They are dispatched inside
the drain's transaction, so a listener that throws is retried with its effect. Keep a synchronous
listener idempotent and inside your database, and give one that sends email or calls an API
`ShouldQueueAfterCommit`, so it runs once the effect has committed.

With `outbox.apply` set to `manual`, effects wait until you apply them, all at once with
`EffectOutbox::drain()` or one at a time for a tenant with `EffectOutbox::applyNext()`. That is
how a walkthrough steps through a flow.

## When delivery fails

A message the relay cannot deliver, or an effect the drain cannot apply, is retried and then
parked. It never blocks more than it has to:

- **A failing message holds back only its own stream.** Later messages of that aggregate wait
  behind it, because the consumers rely on a stream's order; every other stream, in this tenant
  and others, is still delivered.
- **A failing effect holds back only its own process.** Later effects of that saga instance wait
  behind it; every other process, in this tenant and others, keeps applying. What the failed
  attempt wrote is rolled back.
- **A command its aggregate refuses is not a failure.** It recorded nothing and never will, so it
  is set aside with its refusal in `refusal` and the drain carries on.

A failed attempt is recorded on its row (`attempts`, `last_error`) and logged as a warning, and the
row is not tried again for `failures.backoff_seconds`, doubling each time up to
`failures.max_backoff_seconds`. The scheduled `billing:relay` sweep picks it up when that time is
up. The attempt that reaches `failures.max_attempts` parks the row: it is logged as an error, and
`MessageParked` or `EffectParked` is dispatched once. Listen for those to page someone.

Nothing is lost while something is parked, only delayed. Fix the cause, then:

| Command | What it does |
|---|---|
| `billing:parked [--tenant=]` | Lists what is parked: the row, what it holds back, its attempts and its last error |
| `billing:parked message 12`, `billing:parked effect 34` | Shows one row in full |
| `billing:retry message 12`, `billing:retry effect 34`, `billing:retry --all [--tenant=]` | Releases it with a fresh count of attempts and queues the relay and drain. Once it succeeds, what it held back follows in order |
| `billing:discard message 12 --reason=…` | Gives up on it for good, and releases what it held back. A discarded message never reaches the projections, reactors or sagas; a discarded effect is never applied, and its saga waits for an outcome that never comes. It asks first; `--force` skips the question |
| `billing:status [--tenant=] [--json] [--fail-when-parked]` | The backlog: messages and effects pending, backing off and parked, and how long the oldest has waited. With `--fail-when-parked` it exits non-zero while anything is parked, for a health check |

A growing wait with nothing parked is a stall too, usually a queue worker or the scheduler that
is not running, so alert on the oldest wait as well as on parking.

## Taking payments

Four checkout services take money or give it back, each in the workflow of the order or payment it
acts on, and each answering with a `Result` whose error is a `CheckoutRefused`. A provider that lacks
the capability a service needs is a configuration error, and throws `GatewayNotConfigured`.

```php
use JoelButcher\Billing\Laravel\Gateways\Checkout\ChargeCard;

$charge->charge($orderId, Money::of('125.00', 'GBP'), Provider::fromString('acme'), $cardToken)->match(
    err: fn (CheckoutRefused $refusal) => back()->withErrors($refusal->reason()),
    ok: fn (PaymentId $payment) => redirect()->route('orders.show', $orderId),
);
```

- **`ChargeCard`** opens the payment, asks the provider's `SupportsInstantCharge` adapter to charge
  with the idempotency key `charge:{paymentId}`, and records the provider's reference. The capture
  arrives later by webhook. A refusal fails the payment; a retry is a new payment.

The services below record each provider reference in `GatewayReferences` under a kind of its own:
`authorization`, `capture`, `refund` and `collection`. These kinds are stored,
so they never change. A provider's webhooks find the payment, refund or order through them. A
reference that already belongs to another stream is refused and logged as critical, naming both
sides, for a person to reconcile. A mandate's reference is not recorded there: it is the provider's
own, as its adapter issues it, and is attached to the payment it collects.

### Authorize and capture

```php
use JoelButcher\Billing\Laravel\Gateways\Checkout\AuthorizeCard;

$payment = $authorizeCard->authorize($orderId, $amount, $provider, $cardToken, AuthorizationTerms::singleCapture($amount))->unwrap();
$authorizeCard->capture($payment, $amount);   // or $authorizeCard->void($payment)
```

**`AuthorizeCard`** places a hold through the provider's `SupportsAuthorizeCapture` adapter, with the
idempotency key `authorize:{paymentId}`, and records the authorization. `capture()` records the
instruction and asks the provider to capture all or part of the hold; the money is captured when
the provider says so by webhook. `void()` asks the provider to release the hold first and then
records the void, and answers `CheckoutRefused::nothingToVoid()` once anything has been captured.
A capture or void the provider refuses answers `CheckoutRefused::gateway()` and leaves the payment
authorized, ready to try again.
The `AuthorizationTerms` say what the provider's programme does with the rest of a hold after a
partial capture. Capture and void find the payment by its authorization reference, so a payment not
authorized here is refused with `CheckoutRefused::unknownPayment()`.

### Refunds

```php
use JoelButcher\Billing\Laravel\Gateways\Checkout\RefundPayment;

$refund = $refundPayment->refund($paymentId, Money::of('20.00', 'GBP'), RefundReason::CustomerRequest)->unwrap();
```

**`RefundPayment`** refunds a captured payment, card or direct debit, through the provider that took
it and its `SupportsRefunds` adapter. A refund for more than is left after earlier refunds is
refused with `CheckoutRefused::exceedsRefundable()`, before anything is recorded or sent. A payment
captured moments ago whose events the relay has not delivered yet is refused with
`CheckoutRefused::notYetRecorded()`: ask again once it has. For a return out of a basket, pass the
order line wrapped in an `Option` as the fourth argument, `new Some($lineId)`. The money goes back
when the provider says so by webhook; the refund saga then reverses that much of the
allocation, and the order becomes partially refunded or refunded. If the provider later reverses a
refund it had paid, the money counts towards the order again.

**State the tax when you refund part of a taxed sale.** Pass the line and the tax inside the amount, one
`TaxTotal` per code:

```php
$refundPayment->refund($paymentId, Money::of('55.00', 'GBP'), $reason, new Some($lineId), [
    new TaxTotal('LEVY', Money::of('5.00', 'GBP')),
]);
```

The refund then relieves that tax in the ledger, and the order's line records how much of it has been
given back (`billing.order.line_credited`), so no two refunds can relieve the same tax. A refund that
states none posts whole against `refunds`. Tax stated without its line, or beyond what the line has
left, is refused before the provider is asked.

**A payment is never refunded beyond what it captured**, however many refunds are asked for at
once. What is left is read from `billing_refunds` (`BillingRefund`) while `RefundPayment` holds a
row lock on the payment's `billing_payments` row, and each refund's row is written before the lock
is released, so the next refund counts it without waiting for the relay. The provider is asked
only after the lock is released. Call `refund()` outside any transaction of your own on the billing
connection, or the lock is held until yours commits.

### Direct-debit mandates

```php
use JoelButcher\Billing\Laravel\Gateways\Checkout\CollectByMandate;

$payment = $collectByMandate->collect($orderId, $amount, $provider, $mandateReference)->unwrap();
```

**`CollectByMandate`** collects under a mandate the customer has already set up with the provider.
It opens the payment and attaches the mandate before asking the provider's `SupportsMandates`
adapter to collect, with the idempotency key `collect:{paymentId}`. Where the scheme lets you choose
the day, pass a `LocalDate` as the last argument. The acknowledgement is not the money: the scheme
confirms or fails the collection by webhook, often days later, and the direct-debit saga raises
`DirectDebitConfirmationOverdue` if it takes longer than the configured window. A collection
refused at submission fails the payment, and the saga raises `FallbackPaymentMethodRequested`. A
mandate another provider issued throws `MismatchedMandateProvider`. A confirmed collection is
refunded with `RefundPayment` when the provider also has a `SupportsRefunds` adapter.

## How an order becomes paid

An order becomes paid because funding was allocated to it, not because a provider said yes: the
captured payment, the customer's balance or the lender's advance is allocated by the sagas, and the
order is marked paid once its allocation covers the amount due. A deposit plus a lender's advance is one
order with two funding sources.

## Lender advances

When a lender pays you for a customer's order, record what the lender did. The agreement between
the lender and the customer is theirs: this package records the money, not the application, the
decision or the repayments.

```php
use JoelButcher\Billing\Contracts\Ports\OrderCorrelations;

$workflow = app(OrderCorrelations::class)->correlationOf($orderId)->unwrap();

app(CorrelationContext::class)->within($workflow, fn () => app(CommandBus::class)->dispatch(
    AddressedCommand::of($advanceId, new FundLenderAdvance(
        $advanceId,
        Provider::fromString('acme_lender'),
        new Vector([$orderId]),
        Money::of('112.50', 'GBP'),
        new ExternalRef(Provider::fromString('acme_lender'), 'advance', 'adv_1'),
        TransactionId::fromString($ids->ulid()),
        Instants::now($clock),
    )),
));
```

Record an advance in the workflow of an order it pays for, and everything later about that advance
in the same one. The commands that follow are addressed to the advance in the same way:

| Command | What it means for the orders |
|---|---|
| `RecordLenderCommission`, `RecordCommissionClawback` | Nothing: commission the lender pays you, or takes back |
| `RecordAdvanceClawback` | The lender took money back and the sale stands, so the orders owe that much again |
| `RefundAdvanceToLender` | The sale was undone by that much, so the orders become partially refunded or refunded |
| `EndLenderAdvanceEarly` | Both at once: part of the sale undone, and the rest owed again |

`billing_lender_advances` (`BillingLenderAdvance`) holds each advance with what was returned and
refunded and its commission, and `GatewayReferences` finds one by the reference the lender gave it.

An advance may pay for several orders. When it ends early having undone part of those sales and left
the rest owed, only you know which sale was undone: bind a `SplitsEarlyEndings` to say so. Without
one, `UnsplitEarlyEnding` is thrown and the effect is retried, then parked.

To check a lender's statement against what you recorded, dispatch `IngestLenderStatement` with the
report and the transactions you already know, as `LenderStatementFacts`. Matched lines, discrepancies and
the statement's net are recorded, and the net is posted to the ledger.

## Customer balances

A customer's balance is the stream `balance-{customerId}`. The settlement saga draws on it when an order is
placed, before any card is charged, and overpayments go back to it.

- **Top-ups.** A captured payment that names no order is a top-up. Bind a `TopUpBalanceResolver` to say
  which balance it belongs to, and it is credited when the capture arrives. Without one, or when the
  resolver answers None, the payment is logged as a warning and credited nowhere.
- **Charged-back top-ups.** The money is recovered from the balance. What the balance no longer
  holds is recorded as owed, and a dispute you win restores what was taken.
- **Paying earlier orders from later credit.** `SettleShortfallsFromCredit` lets a balance pay the
  orders it fell short on as credit arrives; `StopSettlingShortfallsFromCredit` ends it.
- **Withdrawals.** `RequestBalanceWithdrawal` takes the money out of the balance at once. Ask the
  provider to pay it, then record `SubmitBalanceWithdrawal`, and `MarkBalanceWithdrawalPaid` or
  `FailBalanceWithdrawal`. `billing_balance_withdrawals` follows each one. No checkout service asks the
  provider for you. Don't refund a top-up with `RefundPayment` once the customer has withdrawn it: the
  two are counted separately.

- **Credit notes.** A corrective order whose credits outweigh its charges records
  `billing.order.netted_to_credit`, and what you owe the customer is posted to the ledger. Giving it to them
  is your decision, since the original order may never have been paid. To add it to their balance, dispatch
  `CreditBalance` with `CreditOrigin::of(CreditSource::CreditNote)`, which posts nothing more. Tag a
  `Reactor` of your own with `billing.reactors` to do that as each one arrives.

## The ledger

Every money movement is posted to the tenant's ledger, `ledger-{tenantId}`, and projected into
`billing_ledger_entries` and `billing_ledger_lines`. `PostToLedger` lists each fact and its posting.
`ledger.chart` chooses the accounts:

- **`default`** is for your own sales.
- **`agency`** is for sales you collect on a principal's behalf, where the share owed onward must stay
  out of your income. Bind an `AgencyComponentsResolver` that splits each placed order into that share,
  your fee, your commission and the tax under each code, adding up to the amount due. A tax the principal
  settles itself is recorded on its `PrincipalTerms`.
- **`agency_segregated`** is the same with customer, principal and operating money in separate bank
  accounts. Bind a `HoldingBasisRouting` as well, to say which account holds each movement.

On an agency chart, a refund, a credit note or a refund to a lender takes its share out of each account the
placement credited. A reversal of a taxed placement must state its tax, and can take no more than the
placement has left. `RefundPayment` refuses a refund that breaks either rule before the provider is
asked. One that reaches the ledger another way, or a refund to a lender that covers several orders at
once, throws `AgencyReversalRefused`, and the message is retried, then parked. Orders placed before you
chose an agency chart keep posting as they did.

No regulator's rules on holding other people's money are built into either agency chart.

Two balance facts are left for you to post, because only you know the other side of the entry:
`billing.balance.debited` and `billing.balance.chargeback_owed_paid_elsewhere`.

## Completing orders

A paid order's `order_settlement` saga stays open after payment. It stops collecting, but it keeps
following the card and direct-debit payments that name the order, so when a chargeback or a lender's
clawback takes funding back, the customer's next payment reaches the order and pays it again. It
closes when the order is completed, refunded, partially refunded, expired or cancelled.

So complete an order once you have fulfilled it, when nothing more can happen to its money that you
would want settled again:

```php
use JoelButcher\Billing\Laravel\Ordering\CompletionRefused;
use JoelButcher\Billing\Laravel\Ordering\FulfilOrder;

$fulfil->complete($orderId)->match(
    err: fn (CompletionRefused $refusal) => report($refusal->reason()),
    ok: fn (OrderId $order) => null,
);
```

**`FulfilOrder`** records `CompleteOrder` in the workflow the order was placed in. An order that is
unknown in the current tenant, or not paid, is refused with a `CompletionRefused` and nothing is
recorded. Dispatching `CompleteOrder` through the `CommandBus` yourself works only inside that same
workflow: a completion recorded under another correlation never reaches the settlement saga, which
then stays open.

The adapter prunes no process rows. A settlement's row is marked `is_complete`, with its
`completed_at`, only once its order is final, so prune by those columns if you prune at all. The
payment deadline is not armed again after payment, so an order that falls back and is never paid
again stays open until you expire it.

## Webhooks

Each provider gets an entry in `billing.gateways`: the capability adapters it supports, the
translator that turns its webhooks into core commands, and the verifier that checks them:

```php
'gateways' => [
    'acme' => [
        'capabilities' => [SupportsInstantCharge::class => AcmeInstantCharge::class],
        'translator' => AcmeEventTranslator::class,
        'verifier' => HmacWebhookSignature::class,
        'signing' => [
            'secret' => env('ACME_WEBHOOK_SECRET'),
            'header' => 'X-Acme-Signature',   // optional: X-Billing-Signature by default
        ],
    ],
],
```

The provider checks every entry on boot. Webhooks are received at `POST billing/webhooks/{provider}`
(the prefix is `billing.webhooks.prefix`), outside the `web` middleware group and rate
limited per provider. The response says what became of the delivery: 204 when it was applied or was
a duplicate or an event you do not model, 202 when it names a reference not recorded yet, 401 for a
bad signature or a provider with no verifier, 400 for a body that cannot be read and 404 for a
provider that is not configured.

- **Webhooks fail closed.** A provider with no `verifier` has every webhook refused with a 401.
  `HmacWebhookSignature` checks a hex HMAC-SHA256 of the raw body, keyed by `signing.secret`, in
  the `signing.header` header, and compares in constant time; a provider that signs differently
  needs its own `VerifiesWebhookSignature`, which is built with the provider passed as `$provider`.
  An HMAC verifier without a secret fails the boot.
- **Only a simulated provider may skip verification**, with `'verifier' => false`. The service
  provider refuses to boot with that in production, throwing `UnsignedWebhooksInProduction`.
- **Each delivery is applied once.** The ingestor claims `webhook:{provider}:{eventId}` in the
  transaction that applies the commands, so your translator does not claim anything itself.
- **A webhook naming a reference not recorded yet is answered 202** and logged as `unmatched`; the
  provider's redelivery is processed once the reference is known. Translators look references up with
  `GatewayReferences::resolve()`, which throws `UnknownGatewayReference` for that case.
- **A webhook runs in the tenant its references belong to.** The ingestor notes the tenant of
  every reference your translator resolves and runs the commands there; a webhook whose references
  belong to several tenants is refused with `AmbiguousWebhookTenant`. A reference belongs to one
  stream of one tenant for good: recording it against another throws `ConflictingGatewayReference`.
- **When tenants use their own provider accounts**, put the provider and the account in the
  references your adapters record and your translators look up, and in the event ids your reader
  returns, which make the idempotency key `webhook:{provider}:{eventId}`. Webhooks are matched
  before their tenant is known, so nothing else tells two accounts' ids apart.

Every delivery is logged to `billing_webhooks` with its outcome.

## Testing your app

The `InteractsWithBilling` trait runs billing's delivery by hand and asserts on what it
recorded. Fake the two delivery jobs so nothing runs behind the test's back, and use the fake
providers in place of real ones:

```php
use Illuminate\Support\Facades\Bus;
use JoelButcher\Billing\Laravel\Delivery\Jobs\ApplyEffects;
use JoelButcher\Billing\Laravel\Delivery\Jobs\RelayMessages;
use JoelButcher\Billing\Laravel\Testing\FakeCardProvider;
use JoelButcher\Billing\Laravel\Testing\InteractsWithBilling;

final class CheckoutTest extends TestCase
{
    use InteractsWithBilling;

    public function test_a_card_checkout_pays_the_order(): void
    {
        Bus::fake([RelayMessages::class, ApplyEffects::class]);
        $card = FakeCardProvider::register($this->app);

        $order = $this->placeAnOrder();          // yours, through the CommandBus
        $this->settle();

        $payment = app(ChargeCard::class)->charge($order, Money::of('125.00', 'GBP'), $card->provider(), $token)->unwrap();
        $card->succeed($payment);
        $this->settle();

        $this->assertRecorded('billing.order.marked_paid');
        $this->assertNoOpenSagas();
    }
}
```

A message or effect that fails is not thrown in production: it is recorded, retried and parked.
In a test that would hide the failure, so `settle()`, `relay()` and `applyNextEffect()` rethrow the
first failure they record.

The trait offers:

| Method | What it does |
|---|---|
| `settle()` | Relays and drains until a round finds nothing to do. After 50 rounds it throws `BillingDidNotSettle`, naming what the last round queued and decided, which is the loop |
| `relay()` | Relays every pending message, and returns how many were handled |
| `applyNextEffect(?TenantId)` | Applies the oldest pending effect, and returns its row id or None |
| `assertRecorded($eventName, ?$where)` | An event of that stored name was recorded; `$where` is given the event, its stream id and its message |
| `assertNotRecorded($eventName)` | No such event was recorded |
| `assertEffectApplied($class)` | A saga's command, notification or deadline effect of that class was applied, and not refused |
| `assertNoOpenSagas(?TenantId, $except)` | Every saga that can complete has, or is resting with nothing to do: the chargeback, refund and lender-return sagas never complete, and a paid order's settlement rests until the order is completed, so neither is counted |
| `withBillingTenant(TenantId)` | Scopes the assertions to a tenant, and resolves every request in the test to it |
| `inBillingContext(Closure, ?CorrelationId)` | Runs your own commands as the billing tenant, inside a workflow |

Time travel works as it does everywhere else in Laravel. The default `carbon` clock reads the
`Date` facade, so `$this->travelTo()` and `$this->travel(8)->days()` move every command's timestamp,
every message's time of recording and every deadline together: travel past a saga's window, run
`billing:fire-deadlines`, and `settle()`. The `brick` clock does not follow Laravel's time travel.

The fakes:

- **`FakeCardProvider`** charges cards, places, captures and voids holds, and takes refunds, through
  the core's `FakeInstantChargeGateway`, `FakeAuthorizeCaptureGateway` and `FakeRefundGateway`.
  `succeed(PaymentId)` and `fail(PaymentId, $reason)` report a charge's outcome, `captured(PaymentId,
  Money)` reports a capture, and `refundSucceeded(RefundId)` and `refundFailed(RefundId, $reason)`
  report a refund's, and `refundReversed(RefundId, $reason)` one that came back, each as the webhook a provider would send. `refuseNext(GatewayError)`,
  `refuseNextAuthorization()`, `refuseNextCapture()`, `refuseNextVoid()` and `refuseNextRefund()`
  decline the next charge, hold, capture, void or refund at once. `chargeBack(PaymentId)` and
  `resolveDispute(PaymentId, won:)` dispute an instant charge, as the cardholder's bank would.
- **`FakeMandateProvider`** collects by direct debit. `setUpMandate($customer)` stands in for the
  customer's mandate set-up and returns the mandate's reference. `confirm(PaymentId)`,
  `fail(PaymentId, $reason)`, `indemnityClaim(PaymentId)` and `resolveDispute(PaymentId, won:)` send
  the scheme's webhooks, and `refuseNext()` refuses the next collection at submission.

Each fake registers `HmacWebhookSignature` with a random secret, or the `signing.secret` already
configured for them, and sign, verify and read each webhook as the route would before the
`WebhookIngestor` applies it, translated by `FakeEventTranslator`. A simulated provider posting to
the route over HTTP signs its body with `signatureHeaders($body)`.

A simulated provider speaks its own webhook shape by extending a fake. Every webhook the fake
sends is built by its `payload()`, and named by `envelope()` (`{id, type}` by default), so a
subclass overrides those two, `translator()`, and, when its event id and type sit outside `id` and
`type`, configures a `reader` for them.

`assertNoOpenSagas()` counts a paid order's `order_settlement` only while it still holds money it
has to account for, such as a balance draw with no answer yet. Otherwise it is resting: it has
nothing to do until your application completes, refunds, expires or cancels the order. The
assertion says nothing about whether the order is paid now, so assert that separately. To see a
settlement close, complete the order with `FulfilOrder` and `settle()`.

## Deploying a new version

**Let the effect drain finish first.** Each row in `billing_process_effects` waits as a PHP-serialized
object, so a row still unapplied when a release moves or renames its class no longer decodes: the
drain records `UndecodableEffect` naming the row, and parks it after its last attempt with the rest of
its process waiting behind it. Restore the class or repair the row, then `billing:retry effect {id}`. Let
the billing queue empty (with `outbox.apply` set to `manual`, call `EffectOutbox::drain()`), and check
that no row has a null `applied_at` before you deploy. Events, saga state and deadlines are stored
under stable names and are not affected.

## Known limitations

- **No customer balances at a provider.** The core has a `SupportsCustomerBalance` port, but no
  checkout service here uses it yet.
- **No aggregate factories.** Commands are the only way in: build them yourself and dispatch them
  through the `CommandBus`.
- **A reversed refund does not free the agency placement.** The ledger is put right, but the placement
  still counts that refund, so on an agency chart a later refund of the same money is refused.
- **On an agency chart, an untaxed line of a taxed sale cannot be refunded on its own.** The placement needs
  the tax stated and the line has none to state, so `RefundPayment` refuses it before the provider is
  asked.
- **A payment captured in parts is refunded against its first capture**, up to what all its captures
  took.
- **No service expires or cancels an order.** A paid order that falls back and is never paid again
  keeps its settlement open until you dispatch `ExpireOrder` (or, once a full reversal has put it
  back to `placed`, `CancelOrder`) through the `CommandBus`, inside the order's workflow:
  `StreamWorkflows::correlationOf()` finds it.

## Testing the package

The suite runs against SQLite in memory by default. Point it at PostgreSQL with the usual variables:

```bash
vendor/bin/phpunit
DB_CONNECTION=pgsql DB_HOST=127.0.0.1 DB_PORT=5432 DB_DATABASE=billing_adapter_test \
    DB_USERNAME=root DB_PASSWORD= vendor/bin/phpunit
vendor/bin/phpstan analyse
```
