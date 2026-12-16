<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Tests\Feature\EndToEnd;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Ledger\AgencyPlacementId;
use JoelButcher\Billing\Contracts\Ledger\AgencyPlacementRepository;
use JoelButcher\Billing\Contracts\Ledger\ChartOfAccounts;
use JoelButcher\Billing\Contracts\Ledger\HoldingBasis;
use JoelButcher\Billing\Contracts\Ledger\HoldingBasisRouting;
use JoelButcher\Billing\Contracts\Ledger\PrincipalTermsId;
use JoelButcher\Billing\Contracts\Ledger\PrincipalTermsRepository;
use JoelButcher\Billing\Contracts\Ledger\Provenance;
use JoelButcher\Billing\Contracts\Ledger\ProvenanceType;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\CreditNote;
use JoelButcher\Billing\Contracts\Ordering\LineId;
use JoelButcher\Billing\Contracts\Ordering\OrderState;
use JoelButcher\Billing\Contracts\Ordering\TaxTotal;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Ports\Gateway\RefundReason;
use JoelButcher\Billing\Contracts\Refunds\RefundId;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Financing\Command\RefundAdvanceToLender;
use JoelButcher\Billing\Core\Ledger\AgencyComponents;
use JoelButcher\Billing\Core\Ordering\Event\OrderPlaced;
use JoelButcher\Billing\Laravel\Exceptions\AgencyResolverNotBound;
use JoelButcher\Billing\Laravel\Exceptions\AgencyReversalRefused;
use JoelButcher\Billing\Laravel\Exceptions\HoldingBasisNotBound;
use JoelButcher\Billing\Laravel\Exceptions\MismatchedAgencyComponents;
use JoelButcher\Billing\Laravel\Gateways\Checkout\RefundPayment;
use JoelButcher\Billing\Laravel\Projections\Models\BillingLedgerLine;
use JoelButcher\Billing\Laravel\Projections\Models\BillingOrder;
use JoelButcher\Billing\Laravel\Reactors\PlacementPosting\AgencyComponentsResolver;
use JoelButcher\Billing\Laravel\Reactors\PlacementPosting\PlacementPosting;
use PHPUnit\Framework\Attributes\DataProvider;
use Superscript\Monads\Option\Some;

/**
 * Sales collected as a principal's agent: £100.00 owed onward, a £10.00 levy and a £15.00 commission.
 */
final class AgencyPathTest extends EndToEndTestCase
{
    public function test_a_placement_keeps_what_is_owed_onward_out_of_income(): void
    {
        $this->sellAsAgent();

        $this->placeOrder();

        self::assertSame([
            'Dr accounts_receivable 125.00',
            'Cr principal_creditor:acme_principal 100.00',
            'Cr commission_income:acme_principal 15.00',
            'Cr tax_liability:LEVY 10.00',
        ], $this->lines());
    }

    public function test_a_levy_the_principal_settles_is_owed_to_the_principal(): void
    {
        $this->sellAsAgent();
        $terms = $this->resolve(PrincipalTermsRepository::class);
        $this->inBillingContext(static function () use ($terms): void {
            $principal = $terms->retrieve(PrincipalTermsId::forPrincipal(Provider::fromString('acme_principal')));
            $principal->electTaxPassThrough('LEVY', Instant::of(1_500_000_000));
            $terms->persist($principal);
        });

        $this->placeOrder();

        self::assertContains('Cr principal_tax_creditor:acme_principal 10.00', $this->lines());
        self::assertNotContains('Cr tax_liability:LEVY 10.00', $this->lines());
    }

    public function test_a_refund_takes_its_share_out_of_each_account_and_its_reversal_puts_it_back(): void
    {
        $this->sellAsAgent();
        $order = $this->placeOrder();
        $payment = $this->payByCard($order, '125.00');
        $before = $this->balances();

        $refund = $this->refundPlan($payment, '110.00', '10.00');
        $this->card->refundSucceeded($refund);
        $this->settle();

        $after = $this->balances();
        self::assertSame(0, $after['tax_liability:LEVY']);
        self::assertSame(
            11_000,
            $before['principal_creditor:acme_principal'] - $after['principal_creditor:acme_principal']
            + $before['commission_income:acme_principal'] - $after['commission_income:acme_principal']
            + $before['tax_liability:LEVY'] - $after['tax_liability:LEVY'],
        );
        self::assertArrayNotHasKey('refunds', $after);

        $this->card->refundReversed($refund, 'account_closed');
        $this->settle();

        self::assertSame($before, $this->balances());
        self::assertSame(OrderState::Paid->value, BillingOrder::query()->findOrFail($order->toString())->status);
    }

    public function test_a_refund_that_states_no_tax_is_refused_before_the_provider_is_asked(): void
    {
        $this->sellAsAgent();
        $payment = $this->payByCard($this->placeOrder(), '125.00');

        $refused = $this->resolve(RefundPayment::class)->refund($payment, Money::of('20.00', 'GBP'), RefundReason::CustomerRequest);

        self::assertStringContainsString('must carry its tax breakdown', $refused->unwrapErr()->reason());
        self::assertSame([], $this->card->refunds()->refunds());
        $this->assertNotRecorded('billing.refund.requested');
    }

    public function test_money_already_taken_out_of_the_placement_is_not_sent_back_again_after_a_reversal(): void
    {
        $this->sellAsAgent();
        $payment = $this->payByCard($this->placeOrder(), '125.00');
        $refund = $this->refundPlan($payment, '110.00', '10.00');
        $this->card->refundSucceeded($refund);
        $this->settle();
        $this->card->refundReversed($refund, 'account_closed');
        $this->settle();

        $refused = $this->resolve(RefundPayment::class)->refund(
            $payment,
            Money::of('110.00', 'GBP'),
            RefundReason::CustomerRequest,
            new Some(LineId::fromString('plan')),
            [new TaxTotal('LEVY', Money::of('10.00', 'GBP'))],
        );

        self::assertTrue($refused->isErr());
        self::assertCount(1, $this->card->refunds()->refunds());
    }

    public function test_an_untaxed_reversal_from_elsewhere_is_refused_by_name(): void
    {
        $this->sellAsAgent();
        $order = $this->placeOrder();
        $posting = $this->resolve(PlacementPosting::class);

        $this->expectException(AgencyReversalRefused::class);
        $this->expectExceptionMessage('must carry its tax breakdown');

        $this->inBillingContext(fn () => $posting->reversalEntryFor(new Transaction(
            TransactionId::fromString('txn-1'),
            new CreditNote,
            Money::of('20.00', 'GBP'),
            new ExternalRef(Provider::fromString('internal'), 'credit_note', 'txn-1'),
            new Provenance(ProvenanceType::CustomerBalance, 'balance-cus-1'),
            $this->now(),
        ), $order));
    }

    public function test_a_reversal_of_more_than_the_placement_has_left_is_refused(): void
    {
        $this->sellAsAgent();
        $order = $this->placeOrder();
        $posting = $this->resolve(PlacementPosting::class);
        $reversal = fn (string $id): Transaction => new Transaction(
            TransactionId::fromString($id),
            new CreditNote,
            Money::of('110.00', 'GBP'),
            new ExternalRef(Provider::fromString('internal'), 'credit_note', $id),
            new Provenance(ProvenanceType::CustomerBalance, 'balance-cus-1'),
            $this->now(),
            [new TaxTotal('LEVY', Money::of('10.00', 'GBP'))],
        );
        $this->inBillingContext(static fn () => $posting->reversalEntryFor($reversal('txn-1'), $order)->unwrap());

        $this->expectException(AgencyReversalRefused::class);
        $this->expectExceptionMessage('ord-1');

        $this->inBillingContext(static fn () => $posting->reversalEntryFor($reversal('txn-2'), $order));
    }

    public function test_a_reversal_naming_several_orders_is_refused(): void
    {
        $this->sellAsAgent();
        $advance = $this->fundAdvance('250.00', $this->placeOrder('ord-1'), $this->placeOrder('ord-2'));

        $this->expectException(AgencyReversalRefused::class);

        $this->onAdvance($advance, new RefundAdvanceToLender($advance, TransactionId::fromString('txn-refund-1'), Money::of('250.00', 'GBP'), [], self::lenderRef('refund', 'ref_1'), $this->now()));
    }

    public function test_an_order_placed_before_the_agency_chart_refunds_through_the_posting_policies(): void
    {
        $order = $this->placeOrder();
        $payment = $this->payByCard($order, '125.00');
        $this->sellAsAgent();
        $refund = $this->refundPlan($payment, '110.00', '10.00');

        $this->card->refundSucceeded($refund);
        $this->settle();

        self::assertSame(-10_000, $this->balances()['refunds']);
        $placements = $this->resolve(AgencyPlacementRepository::class);
        self::assertSame(0, $this->inBillingContext(static fn (): int => $placements->retrieve(AgencyPlacementId::forOrder($order))->aggregateRootVersion()));
    }

    public function test_components_that_do_not_add_up_to_the_amount_due_are_refused(): void
    {
        $this->sellAsAgent(commission: '14.00');

        $this->expectException(MismatchedAgencyComponents::class);

        $this->placeOrder();
    }

    #[DataProvider('agencyCharts')]
    public function test_an_agency_chart_needs_a_components_resolver(string $chart): void
    {
        $this->application()->make('config')->set('billing.ledger.chart', $chart);

        $this->expectException(AgencyResolverNotBound::class);
        $this->expectExceptionMessage($chart);

        $this->application()->make(PlacementPosting::class);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function agencyCharts(): iterable
    {
        yield 'agency' => ['agency'];
        yield 'agency_segregated' => ['agency_segregated'];
    }

    public function test_the_segregated_chart_needs_to_know_which_account_holds_each_movement(): void
    {
        $this->application()->make('config')->set('billing.ledger.chart', 'agency_segregated');

        $this->expectException(HoldingBasisNotBound::class);

        $this->application()->make(ChartOfAccounts::class);
    }

    public function test_the_segregated_chart_posts_once_a_routing_is_bound(): void
    {
        $this->application()->instance(HoldingBasisRouting::class, new class implements HoldingBasisRouting
        {
            public function basisFor(Transaction $transaction): HoldingBasis
            {
                return HoldingBasis::Customers;
            }
        });
        $this->sellAsAgent(chart: 'agency_segregated');

        $this->payByCard($this->placeOrder(), '125.00');

        self::assertSame(0, $this->balances()['accounts_receivable']);
        self::assertSame(10_000, $this->balances()['principal_creditor:acme_principal']);
    }

    private function sellAsAgent(string $commission = '15.00', string $chart = 'agency'): void
    {
        $this->application()->make('config')->set('billing.ledger.chart', $chart);
        $this->application()->forgetInstance(ChartOfAccounts::class);
        $this->application()->forgetInstance(PlacementPosting::class);
        $this->application()->instance(AgencyComponentsResolver::class, new readonly class($commission) implements AgencyComponentsResolver
        {
            public function __construct(private string $commission) {}

            public function componentsFor(OrderPlaced $placed, string $orderId): AgencyComponents
            {
                return new AgencyComponents(
                    Provider::fromString('acme_principal'),
                    Money::of('100.00', 'GBP'),
                    Money::zero('GBP'),
                    Money::of($this->commission, 'GBP'),
                    [new TaxTotal('LEVY', Money::of('10.00', 'GBP'))],
                );
            }
        });
    }

    private function refundPlan(PaymentId $payment, string $amount, string $tax): RefundId
    {
        $refund = $this->resolve(RefundPayment::class)->refund(
            $payment,
            Money::of($amount, 'GBP'),
            RefundReason::CustomerRequest,
            new Some(LineId::fromString('plan')),
            [new TaxTotal('LEVY', Money::of($tax, 'GBP'))],
        )->unwrap();
        $this->settle();

        return $refund;
    }

    /**
     * @return list<string>
     */
    private function lines(): array
    {
        $lines = [];

        foreach (BillingLedgerLine::query()->orderBy('id')->get() as $line) {
            $lines[] = ($line->side === 'debit' ? 'Dr' : 'Cr')." {$line->account} ".Money::ofMinor($line->amount, $line->currency)->getAmount();
        }

        return $lines;
    }

    /**
     * Each account's credits less its debits, in minor units.
     *
     * @return array<string, int>
     */
    private function balances(): array
    {
        $balances = [];

        foreach (BillingLedgerLine::query()->orderBy('account')->get() as $line) {
            $balances[$line->account] = ($balances[$line->account] ?? 0) + ($line->side === 'credit' ? $line->amount : -$line->amount);
        }

        return $balances;
    }
}
