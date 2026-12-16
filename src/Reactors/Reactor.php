<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Reactors;

use EventSauce\EventSourcing\Message;

/**
 * Acts on the message stream: opens what a fact implies, drives an aggregate onward, posts to the
 * ledger. It has the shape of a Projector, and is claimed the same way.
 *
 * Register your own by tagging it `billing.reactors`. Each reactor is run through a
 * ReactorRunner, which calls react() at most once per message, inside a transaction, with the
 * message's tenant and correlation set. Do the work through the CommandBus or a repository, so it
 * commits with the claim: a reactor that throws rolls both back, and the message is reacted to
 * when it is next delivered.
 *
 * **Never issue a command the aggregate would refuse.** A refusal throws, the relay stops on the
 * message, and every message after it waits. Read the aggregate or the read model first and do
 * nothing when the move no longer applies.
 */
interface Reactor
{
    /**
     * A stable name for the reactor. It keys the claims that stop a message being reacted to
     * twice, so renaming it would react to every message again.
     */
    public function name(): string;

    /**
     * The event classes this reactor reads. Messages carrying any other payload are not given to
     * it.
     *
     * @return list<class-string>
     */
    public function handles(): array;

    public function react(Message $message): void;
}
