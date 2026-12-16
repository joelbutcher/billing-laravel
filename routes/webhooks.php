<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use JoelButcher\Billing\Laravel\Gateways\WebhookController;

$prefix = config('billing.webhooks.prefix');

Route::post(trim(is_string($prefix) ? $prefix : 'billing/webhooks', '/').'/{provider}', WebhookController::class)
    ->middleware('throttle:billing-webhooks')
    ->name('billing.webhooks');
