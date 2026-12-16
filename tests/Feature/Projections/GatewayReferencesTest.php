<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Tests\Feature\Projections;

use Illuminate\Support\Facades\DB;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Contracts\Shared\TenantId;
use JoelButcher\Billing\Laravel\Context\TenantContext;
use JoelButcher\Billing\Laravel\Exceptions\ConflictingGatewayReference;
use JoelButcher\Billing\Laravel\Projections\GatewayReferences;
use JoelButcher\Billing\Laravel\Projections\ReferenceConflict;
use JoelButcher\Billing\Laravel\Tests\TestCase;

final class GatewayReferencesTest extends TestCase
{
    public function test_a_recorded_reference_finds_its_stream(): void
    {
        $references = $this->resolve(GatewayReferences::class);
        $ref = new ExternalRef(Provider::fromString('acme'), 'charge', 'ch_1');

        $this->resolve(TenantContext::class)->within(
            TenantId::fromString('tenant-1'),
            static fn () => $references->record($ref, PaymentId::fromString('pay-1')),
        );

        $found = $references->find($ref)->unwrap();
        self::assertSame('pay-1', $found->stream);
        self::assertSame('tenant-1', $found->tenant->toString());
        self::assertSame('tenant-1', DB::table('billing_gateway_references')->value('tenant_id'));
    }

    public function test_recording_the_same_mapping_again_changes_nothing(): void
    {
        $references = $this->resolve(GatewayReferences::class);
        $ref = new ExternalRef(Provider::fromString('acme'), 'charge', 'ch_1');

        $references->record($ref, PaymentId::fromString('pay-1'));
        $references->record($ref, PaymentId::fromString('pay-1'));

        self::assertSame('pay-1', $references->find($ref)->unwrap()->stream);
        self::assertSame(1, DB::table('billing_gateway_references')->count());
    }

    public function test_a_reference_already_recorded_against_another_stream_is_refused(): void
    {
        $references = $this->resolve(GatewayReferences::class);
        $ref = new ExternalRef(Provider::fromString('acme'), 'charge', 'ch_1');
        $references->record($ref, PaymentId::fromString('pay-1'));

        try {
            $references->record($ref, PaymentId::fromString('pay-2'));
            self::fail('Recording a known reference against another stream should be refused.');
        } catch (ConflictingGatewayReference $conflict) {
            self::assertStringContainsString('pay-1', $conflict->getMessage());
            self::assertStringContainsString('pay-2', $conflict->getMessage());
        }

        self::assertSame('pay-1', $references->find($ref)->unwrap()->stream);
    }

    public function test_a_reference_already_recorded_under_another_tenant_is_refused(): void
    {
        $references = $this->resolve(GatewayReferences::class);
        $tenants = $this->resolve(TenantContext::class);
        $ref = new ExternalRef(Provider::fromString('acme'), 'charge', 'ch_1');
        $tenants->within(TenantId::fromString('tenant-1'), static fn () => $references->record($ref, PaymentId::fromString('pay-1')));

        $this->expectException(ConflictingGatewayReference::class);
        $this->expectExceptionMessage('tenant-1');

        $tenants->within(TenantId::fromString('tenant-2'), static fn () => $references->record($ref, PaymentId::fromString('pay-1')));
    }

    public function test_recording_unless_conflicting_answers_with_the_conflict_and_keeps_the_first_owner(): void
    {
        $references = $this->resolve(GatewayReferences::class);
        $tenants = $this->resolve(TenantContext::class);
        $ref = new ExternalRef(Provider::fromString('acme'), 'charge', 'ch_1');
        $tenants->within(TenantId::fromString('tenant-1'), static fn () => $references->record($ref, PaymentId::fromString('pay-1')));

        self::assertTrue($tenants->within(TenantId::fromString('tenant-1'), static fn () => $references->recordUnlessConflicting($ref, PaymentId::fromString('pay-1')))->isOk());

        $conflict = $tenants->within(TenantId::fromString('tenant-2'), static fn () => $references->recordUnlessConflicting($ref, PaymentId::fromString('pay-2')))->unwrapErr();
        self::assertInstanceOf(ReferenceConflict::class, $conflict);
        self::assertSame([
            'provider' => 'acme',
            'kind' => 'charge',
            'reference' => 'ch_1',
            'known_stream' => 'pay-1',
            'known_tenant' => 'tenant-1',
            'stream' => 'pay-2',
            'tenant' => 'tenant-2',
        ], $conflict->context());

        $owner = $references->find($ref)->unwrap();
        self::assertSame('pay-1', $owner->stream);
        self::assertSame('tenant-1', $owner->tenant->toString());
        self::assertSame(1, DB::table('billing_gateway_references')->count());
    }

    public function test_resolving_inside_tracking_reports_each_matched_reference_s_tenant(): void
    {
        $references = $this->resolve(GatewayReferences::class);
        $tenants = $this->resolve(TenantContext::class);
        $one = new ExternalRef(Provider::fromString('acme'), 'charge', 'ch_1');
        $two = new ExternalRef(Provider::fromString('acme'), 'charge', 'ch_2');
        $tenants->within(TenantId::fromString('tenant-1'), static fn () => $references->record($one, PaymentId::fromString('pay-1')));
        $tenants->within(TenantId::fromString('tenant-2'), static fn () => $references->record($two, PaymentId::fromString('pay-2')));

        [$resolved, $matched, $matchedStreams] = $references->tracking(static fn (): array => [$references->resolve($two), $references->resolve($one)]);

        self::assertSame(['pay-2', 'pay-1'], $resolved);
        self::assertSame(['tenant-2', 'tenant-1'], array_map(static fn (TenantId $tenant): string => $tenant->toString(), $matched));
        self::assertSame(['pay-2', 'pay-1'], $matchedStreams);

        // Outside tracking, resolving reports nothing and leaves no residue for the next tracking.
        $references->resolve($one);
        self::assertSame([], $references->tracking(static fn (): null => null)[1]);
        self::assertSame([], $references->tracking(static fn (): null => null)[2]);
    }

    public function test_two_tenants_reusing_a_stream_id_each_get_their_own_reference(): void
    {
        $references = $this->resolve(GatewayReferences::class);
        $tenants = $this->resolve(TenantContext::class);
        $acme = Provider::fromString('acme');
        $payment = PaymentId::fromString('pay-1');
        $tenants->within(TenantId::fromString('tenant-1'), static fn () => $references->record(new ExternalRef($acme, 'charge', 'ch_1'), $payment));
        $tenants->within(TenantId::fromString('tenant-2'), static fn () => $references->record(new ExternalRef($acme, 'charge', 'ch_2'), $payment));

        self::assertSame('ch_1', $references->referenceOf($payment, $acme, 'charge', TenantId::fromString('tenant-1'))->unwrap()->id);
        self::assertSame('ch_2', $references->referenceOf($payment, $acme, 'charge', TenantId::fromString('tenant-2'))->unwrap()->id);
        self::assertTrue($references->referenceOf($payment, $acme, 'charge', TenantId::fromString('tenant-3'))->isNone());
    }

    public function test_an_unknown_reference_is_none(): void
    {
        $references = $this->resolve(GatewayReferences::class);
        $references->record(new ExternalRef(Provider::fromString('acme'), 'charge', 'ch_1'), PaymentId::fromString('pay-1'));

        self::assertTrue($references->find(new ExternalRef(Provider::fromString('acme'), 'refund', 'ch_1'))->isNone());
        self::assertTrue($references->find(new ExternalRef(Provider::fromString('other'), 'charge', 'ch_1'))->isNone());
    }
}
