<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Projections\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use JoelButcher\Billing\Laravel\Context\TenancyMode;
use JoelButcher\Billing\Laravel\Context\TenantContext;

/**
 * A read model the projectors keep. Read it freely; never write it, because the projectors own
 * every row and rebuild it from the event store.
 *
 * Models live on the billing connection. In multi-tenant mode every query is scoped to the current
 * tenant, so a read outside any tenant fails with MissingTenantContext rather than seeing everyone's
 * rows.
 */
abstract class BillingReadModel extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    public function getConnectionName(): ?string
    {
        $connection = config('billing.database.connection');

        return is_string($connection) ? $connection : parent::getConnectionName();
    }

    protected static function booted(): void
    {
        static::addGlobalScope('billing-tenant', static function (Builder $query): void {
            if (TenancyMode::fromConfig(config('billing.tenancy.mode')) !== TenancyMode::Multi) {
                return;
            }

            $query->where($query->qualifyColumn('tenant_id'), app(TenantContext::class)->current()->toString());
        });
    }
}
