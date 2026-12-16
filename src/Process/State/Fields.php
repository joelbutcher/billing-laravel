<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Process\State;

use BackedEnum;
use Brick\DateTime\Instant;
use Brick\Money\Money;
use Closure;
use JoelButcher\Billing\Contracts\Allocation\FundingSourceRef;
use JoelButcher\Billing\Contracts\Allocation\ObligationRef;
use JoelButcher\Billing\Contracts\Financing\EndingReason;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Identifier;
use JoelButcher\Billing\Laravel\Exceptions\MalformedProcessState;
use Superscript\Monads\Option\Option;

/**
 * Reads the stored fields of one state or value class.
 *
 * Every read requires its key to be present, even for an Option, whose `None` is stored as `null`:
 * a missing key is a field that was never stored, and is refused rather than defaulted.
 */
final readonly class Fields
{
    /**
     * @param  class-string  $class
     * @param  array<array-key, mixed>  $data
     */
    public function __construct(
        private string $class,
        private array $data,
    ) {}

    public function value(string $key): mixed
    {
        if (! array_key_exists($key, $this->data)) {
            throw MalformedProcessState::missingKey($this->class, $key);
        }

        return $this->data[$key];
    }

    public function money(string $key): Money
    {
        return Values::moneyFrom($this->value($key), $this->class, $key);
    }

    /**
     * @return Option<Money>
     */
    public function optionalMoney(string $key): Option
    {
        return Values::optionFrom($this->value($key), fn (mixed $value): Money => Values::moneyFrom($value, $this->class, $key));
    }

    /**
     * @return Option<Instant>
     */
    public function optionalInstant(string $key): Option
    {
        return Values::optionFrom($this->value($key), fn (mixed $value): Instant => Values::instantFrom($value, $this->class, $key));
    }

    public function instant(string $key): Instant
    {
        return Values::instantFrom($this->value($key), $this->class, $key);
    }

    public function bool(string $key): bool
    {
        return Values::boolFrom($this->value($key), $this->class, $key);
    }

    /**
     * @return int<0, max>
     */
    public function count(string $key): int
    {
        return Values::countFrom($this->value($key), $this->class, $key);
    }

    /**
     * @return non-empty-string
     */
    public function string(string $key): string
    {
        return Values::stringFrom($this->value($key), $this->class, $key);
    }

    /**
     * @return Option<non-empty-string>
     */
    public function optionalString(string $key): Option
    {
        return Values::optionFrom($this->value($key), fn (mixed $value): string => Values::stringFrom($value, $this->class, $key));
    }

    /**
     * @return list<non-empty-string>
     */
    public function strings(string $key): array
    {
        return Values::listFrom(
            $this->value($key),
            $this->class,
            $key,
            fn (mixed $value, string $path): string => Values::stringFrom($value, $this->class, $path),
        );
    }

    /**
     * @template T of Identifier
     *
     * @param  class-string<T>  $type
     * @return T
     */
    public function id(string $type, string $key): Identifier
    {
        return Values::idFrom($type, $this->value($key), $this->class, $key);
    }

    /**
     * @template T of Identifier
     *
     * @param  class-string<T>  $type
     * @return Option<T>
     */
    public function optionalId(string $type, string $key): Option
    {
        return Values::optionFrom($this->value($key), fn (mixed $value): Identifier => Values::idFrom($type, $value, $this->class, $key));
    }

    /**
     * @template T of Identifier
     *
     * @param  class-string<T>  $type
     * @return list<T>
     */
    public function ids(string $type, string $key): array
    {
        return Values::listFrom(
            $this->value($key),
            $this->class,
            $key,
            fn (mixed $value, string $path): Identifier => Values::idFrom($type, $value, $this->class, $path),
        );
    }

    /**
     * @template T of BackedEnum
     *
     * @param  class-string<T>  $type
     * @return T
     */
    public function enum(string $type, string $key): BackedEnum
    {
        return Values::enumFrom($type, $this->value($key), $this->class, $key);
    }

    /**
     * @template T of BackedEnum
     *
     * @param  class-string<T>  $type
     * @return Option<T>
     */
    public function optionalEnum(string $type, string $key): Option
    {
        return Values::optionFrom($this->value($key), fn (mixed $value): BackedEnum => Values::enumFrom($type, $value, $this->class, $key));
    }

    /**
     * @return Option<ExternalRef>
     */
    public function optionalExternalRef(string $key): Option
    {
        return Values::optionFrom($this->value($key), fn (mixed $value): ExternalRef => Values::externalRefFrom($value, $this->class, $key));
    }

    /**
     * @return Option<EndingReason>
     */
    public function optionalEndingReason(string $key): Option
    {
        return Values::optionFrom($this->value($key), fn (mixed $value): EndingReason => Values::endingReasonFrom($value, $this->class, $key));
    }

    /**
     * @return array<non-empty-string, Money>
     */
    public function moneyMap(string $key): array
    {
        return Values::mapFrom(
            $this->value($key),
            $this->class,
            $key,
            fn (mixed $value, string $path): Money => Values::moneyFrom($value, $this->class, $path),
        );
    }

    public function fundingSource(string $key): FundingSourceRef
    {
        return Values::fundingSourceFrom($this->value($key), $this->class, $key);
    }

    public function obligation(string $key): ObligationRef
    {
        return Values::obligationFrom($this->value($key), $this->class, $key);
    }

    /**
     * A value stored by a nested mapper, rebuilt by that mapper's fromArray().
     *
     * @template T of object
     *
     * @param  Closure(array<array-key, mixed>): T  $fromArray
     * @return T
     */
    public function nested(string $key, Closure $fromArray): object
    {
        return $fromArray(Values::fieldsFrom($this->value($key), $this->class, $key));
    }

    /**
     * @template T of object
     *
     * @param  Closure(array<array-key, mixed>): T  $fromArray
     * @return Option<T>
     */
    public function optionalNested(string $key, Closure $fromArray): Option
    {
        return Values::optionFrom(
            $this->value($key),
            fn (mixed $value): object => $fromArray(Values::fieldsFrom($value, $this->class, $key)),
        );
    }

    /**
     * @template T of object
     *
     * @param  Closure(array<array-key, mixed>): T  $fromArray
     * @return list<T>
     */
    public function nestedList(string $key, Closure $fromArray): array
    {
        return Values::listFrom(
            $this->value($key),
            $this->class,
            $key,
            fn (mixed $value, string $path): object => $fromArray(Values::fieldsFrom($value, $this->class, $path)),
        );
    }

    /**
     * @template T of object
     *
     * @param  Closure(array<array-key, mixed>): T  $fromArray
     * @return array<non-empty-string, T>
     */
    public function nestedMap(string $key, Closure $fromArray): array
    {
        return Values::mapFrom(
            $this->value($key),
            $this->class,
            $key,
            fn (mixed $value, string $path): object => $fromArray(Values::fieldsFrom($value, $this->class, $path)),
        );
    }
}
