<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Projections;

use EventSauce\EventSourcing\Message;

/**
 * Keeps one read model up to date from the message stream.
 *
 * Register your own by tagging it `billing.projectors`. The ProjectionRunner calls
 * project() at most once per message, inside a transaction, with the message's tenant set, so a
 * projector only has to write its rows: redelivery and tenancy are handled for it.
 */
interface Projector
{
    /**
     * A stable name for the projector. It keys the claims that stop a message being projected
     * twice, so renaming it would project every message again.
     */
    public function name(): string;

    /**
     * The event classes this projector reads. Messages carrying any other payload are not given to
     * it.
     *
     * @return list<class-string>
     */
    public function handles(): array;

    public function project(Message $message): void;
}
