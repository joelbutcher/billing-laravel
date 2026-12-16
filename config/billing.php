<?php

declare(strict_types=1);

return [

    /*
     | The database connection every billing table lives on. Leave it null to use the application's
     | default connection.
     */
    'database' => [
        'connection' => env('BILLING_DB_CONNECTION'),
    ],

    /*
     | Where the adapter reads the time: every command it issues, every message's time of
     | recording and every deadline check. `carbon` reads Laravel's Date facade, so travelTo() and
     | the other time-travel test helpers move it. `brick` reads brick/date-time's system clock.
     | Bind your own Psr\Clock\ClockInterface to read it any other way.
     */
    'clock' => [
        'driver' => env('BILLING_CLOCK_DRIVER', 'carbon'),
    ],

    /*
     | `single` stamps every message with the one fixed tenant. `multi` reads the tenant from the
     | TenantResolver you bind, and refuses to record a message when no tenant has been set.
     */
    'tenancy' => [
        'mode' => env('BILLING_TENANCY_MODE', 'single'),
    ],

    /*
     | Every request through the SeedBillingContext middleware starts a fresh workflow. Set
     | `trust_header` to true only when the requests come from your own trusted clients: the
     | middleware then takes the correlation from a request's `X-Correlation-Id` header, when it is
     | a valid ULID, so several requests can join one workflow.
     */
    'correlation' => [
        'trust_header' => (bool) env('BILLING_TRUST_CORRELATION_HEADER', false),
    ],

    /*
     | Where the relay and the effect drain run. A null connection uses the default queue connection.
     */
    'queue' => [
        'connection' => env('BILLING_QUEUE_CONNECTION'),
        'name' => env('BILLING_QUEUE', 'billing'),
    ],

    /*
     | `auto` applies committed effects as soon as they are stored. `manual` leaves them in the
     | outbox until you drain them, one at a time if you like, which is how a test or a walkthrough
     | steps through a flow.
     */
    'outbox' => [
        'apply' => env('BILLING_OUTBOX_APPLY', 'auto'),
    ],

    /*
     | What happens when a relayed message or a saga's effect keeps failing. A failed attempt is
     | retried after `backoff_seconds`, doubling each time up to `max_backoff_seconds`. The attempt
     | that reaches `max_attempts` parks it: MessageParked or EffectParked is dispatched, and it waits
     | for `php artisan billing:retry`. A parked message holds back only the later messages of its
     | stream, and a parked effect only the later effects of its process.
     */
    'failures' => [
        'max_attempts' => (int) env('BILLING_FAILURE_MAX_ATTEMPTS', 5),
        'backoff_seconds' => (int) env('BILLING_FAILURE_BACKOFF_SECONDS', 30),
        'max_backoff_seconds' => (int) env('BILLING_FAILURE_MAX_BACKOFF_SECONDS', 600),
    ],

    /*
     | The time limits, in days, the sagas wait before giving up on an outcome. Set each from your
     | provider or scheme: the authorization window is your card provider's hold period, and so on.
     */
    'windows' => [
        'payment' => 7,
        'authorization' => 7,
        'direct_debit_confirmation' => 5,
        'chargeback_evidence' => 10,
        'refund_gateway' => 5,
    ],

    /*
     | One entry per provider name. `capabilities` maps each capability interface the provider
     | supports to the class that implements it, `translator`
     | names the GatewayEventTranslator that turns its webhooks into core commands, and `verifier`
     | the VerifiesWebhookSignature that checks them. `reader` optionally replaces the JSON reader
     | that takes the event id and type from the body's `id` and `type`.
     |
     | Webhooks fail closed: a provider with no `verifier` has every webhook refused with a 401.
     | HmacWebhookSignature checks a hex HMAC-SHA256 of the body, keyed by `signing.secret`, in
     | the `signing.header` header (X-Billing-Signature by default). `'verifier' => false` skips
     | verification for a simulated provider, and the adapter refuses to boot with it in production.
     |
     | 'acme' => [
     |     'capabilities' => [SupportsInstantCharge::class => AcmeInstantCharge::class],
     |     'translator' => AcmeEventTranslator::class,
     |     'verifier' => HmacWebhookSignature::class,
     |     'signing' => ['secret' => env('ACME_WEBHOOK_SECRET'), 'header' => 'X-Acme-Signature'],
     | ],
     */
    'gateways' => [],

    /*
     | Webhooks are received at POST {prefix}/{provider}.
     */
    'webhooks' => [
        'prefix' => 'billing/webhooks',
    ],

    /*
     | The chart of accounts the ledger posts to:
     |
     | - `default` for your own sales.
     | - `agency` when you collect for a principal and the share owed onward must stay out of your
     |   income. Bind an AgencyComponentsResolver to split each placed order.
     | - `agency_segregated` is the same, with customer, principal and operating money in separate bank
     |   accounts. Bind a HoldingBasisRouting as well, to say which account holds each movement.
     |
     | No regulator's rules on holding other people's money are built into either agency chart.
     */
    'ledger' => [
        'chart' => 'default',
    ],

];
