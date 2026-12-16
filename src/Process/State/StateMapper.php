<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Process\State;

use JoelButcher\Billing\Laravel\Exceptions\NoStateMapper;

/**
 * Turns one saga state class (or a value nested in one) into stored JSON and back.
 *
 * The stored shape is as permanent as an event payload: keys are the state constructor's parameter
 * names in snake_case, and values use the codecs in Values. `fromArray()` reads every key it needs
 * and throws MalformedProcessState when one is missing or unreadable; it never defaults a field.
 */
interface StateMapper
{
    /**
     * @return class-string
     */
    public function stateClass(): string;

    /**
     * @return array<string, mixed>
     *
     * @throws NoStateMapper when given state of another class
     */
    public function toArray(object $state): array;

    /**
     * @param  array<array-key, mixed>  $data
     */
    public function fromArray(array $data): object;
}
