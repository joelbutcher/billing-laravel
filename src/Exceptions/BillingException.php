<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Exceptions;

use Throwable;

/**
 * Every exception the adapter throws implements this, so one catch can tell the adapter's failures
 * apart from the framework's.
 */
interface BillingException extends Throwable {}
