<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Process\State;

use BackedEnum;
use Brick\DateTime\Instant;
use Brick\Money\Money;
use Closure;
use Exception;
use JoelButcher\Billing\Contracts\Allocation\FundingSourceKind;
use JoelButcher\Billing\Contracts\Allocation\FundingSourceRef;
use JoelButcher\Billing\Contracts\Allocation\ObligationRef;
use JoelButcher\Billing\Contracts\Financing\EndingReason;
use JoelButcher\Billing\Contracts\Ordering\LineId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Identifier;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Shared\PayloadValues;
use JoelButcher\Billing\Laravel\Exceptions\MalformedProcessState;
use Psl\Vec;
use Superscript\Monads\Option\None;
use Superscript\Monads\Option\Option;
use Superscript\Monads\Option\Some;

/**
 * The codecs every state mapper shares, so one type has one stored shape wherever it appears.
 *
 * - Money and instants use the core's PayloadValues, the same shapes stored events use.
 * - An Option is `null` or its inner value.
 * - An id is its string, and an enum is its backing value.
 * - A keyed map is a list of `{key, value}` entries, so its order survives a store (PostgreSQL's
 *   jsonb, for one) that reorders object keys.
 *
 * Each decoder takes the class and key it is reading for, and throws MalformedProcessState naming
 * them when the stored value is not one the encoder writes.
 */
final class Values
{
    /**
     * @return array{amount: non-empty-string, currency: non-empty-string}
     */
    public static function money(Money $money): array
    {
        return PayloadValues::money($money);
    }

    /**
     * @return array{second: int, nano: int}
     */
    public static function instant(Instant $instant): array
    {
        return PayloadValues::instant($instant);
    }

    /**
     * @template T
     *
     * @param  Option<T>  $option
     * @param  Closure(T): mixed  $encode
     */
    public static function option(Option $option, Closure $encode): mixed
    {
        return $option->mapOr(null, $encode);
    }

    /**
     * @return non-empty-string
     */
    public static function id(Identifier $id): string
    {
        return $id->toString();
    }

    public static function enum(BackedEnum $case): int|string
    {
        return $case->value;
    }

    /**
     * @return array{provider: non-empty-string, type: string, id: string}
     */
    public static function externalRef(ExternalRef $ref): array
    {
        return ['provider' => $ref->provider->toString(), 'type' => $ref->type, 'id' => $ref->id];
    }

    /**
     * @return array{kind: string, reference: string}
     */
    public static function fundingSource(FundingSourceRef $source): array
    {
        return ['kind' => $source->kind->value, 'reference' => $source->reference];
    }

    /**
     * @return array{order: non-empty-string, line: non-empty-string|null}
     */
    public static function obligation(ObligationRef $obligation): array
    {
        return [
            'order' => $obligation->order->toString(),
            'line' => $obligation->line->mapOr(null, static fn (LineId $line): string => $line->toString()),
        ];
    }

    /**
     * @param  list<Identifier>  $ids
     * @return list<non-empty-string>
     */
    public static function ids(array $ids): array
    {
        return Vec\map($ids, static fn (Identifier $id): string => $id->toString());
    }

    /**
     * @template T
     *
     * @param  array<array-key, T>  $map
     * @param  Closure(T): mixed  $encode
     * @return list<array{key: string, value: mixed}>
     */
    public static function map(array $map, Closure $encode): array
    {
        $entries = [];

        foreach ($map as $key => $value) {
            $entries[] = ['key' => (string) $key, 'value' => $encode($value)];
        }

        return $entries;
    }

    /**
     * @param  class-string  $class
     */
    public static function moneyFrom(mixed $value, string $class, string $key): Money
    {
        return self::attempt(static fn (): Money => PayloadValues::moneyFrom($value), $class, $key, 'expected {amount, currency}');
    }

    /**
     * @param  class-string  $class
     */
    public static function instantFrom(mixed $value, string $class, string $key): Instant
    {
        return self::attempt(static fn (): Instant => PayloadValues::instantFrom($value), $class, $key, 'expected {second, nano}');
    }

    /**
     * @param  class-string  $class
     * @return non-empty-string
     */
    public static function stringFrom(mixed $value, string $class, string $key): string
    {
        if (! is_string($value) || $value === '') {
            throw MalformedProcessState::invalidValue($class, $key, 'expected a non-empty string.');
        }

        return $value;
    }

    /**
     * @param  class-string  $class
     */
    public static function boolFrom(mixed $value, string $class, string $key): bool
    {
        if (! is_bool($value)) {
            throw MalformedProcessState::invalidValue($class, $key, 'expected a boolean.');
        }

        return $value;
    }

    /**
     * @param  class-string  $class
     * @return int<0, max>
     */
    public static function countFrom(mixed $value, string $class, string $key): int
    {
        if (! is_int($value) || $value < 0) {
            throw MalformedProcessState::invalidValue($class, $key, 'expected a whole number, zero or more.');
        }

        return $value;
    }

    /**
     * @param  class-string  $class
     */
    public static function endingReasonFrom(mixed $value, string $class, string $key): EndingReason
    {
        return self::attempt(
            static fn (): EndingReason => EndingReason::fromString(self::stringFrom($value, $class, $key)),
            $class,
            $key,
            'expected a lower_snake_case name',
        );
    }

    /**
     * @template T of Identifier
     *
     * @param  class-string<T>  $type
     * @param  class-string  $class
     * @return T
     */
    public static function idFrom(string $type, mixed $value, string $class, string $key): Identifier
    {
        return $type::fromString(self::stringFrom($value, $class, $key));
    }

    /**
     * @template T of BackedEnum
     *
     * @param  class-string<T>  $type
     * @param  class-string  $class
     * @return T
     */
    public static function enumFrom(string $type, mixed $value, string $class, string $key): BackedEnum
    {
        $case = is_string($value) || is_int($value) ? $type::tryFrom($value) : null;

        if ($case === null) {
            throw MalformedProcessState::invalidValue($class, $key, 'expected one of the values of '.$type.'.');
        }

        return $case;
    }

    /**
     * @param  class-string  $class
     */
    public static function externalRefFrom(mixed $value, string $class, string $key): ExternalRef
    {
        $fields = self::fieldsFrom($value, $class, $key);

        return self::attempt(
            static fn (): ExternalRef => new ExternalRef(
                Provider::fromString(self::stringFrom($fields['provider'] ?? null, $class, "{$key}.provider")),
                self::stringFrom($fields['type'] ?? null, $class, "{$key}.type"),
                self::stringFrom($fields['id'] ?? null, $class, "{$key}.id"),
            ),
            $class,
            $key,
            'expected {provider, type, id}',
        );
    }

    /**
     * @param  class-string  $class
     */
    public static function fundingSourceFrom(mixed $value, string $class, string $key): FundingSourceRef
    {
        $fields = self::fieldsFrom($value, $class, $key);

        return new FundingSourceRef(
            self::enumFrom(FundingSourceKind::class, $fields['kind'] ?? null, $class, "{$key}.kind"),
            self::stringFrom($fields['reference'] ?? null, $class, "{$key}.reference"),
        );
    }

    /**
     * @param  class-string  $class
     */
    public static function obligationFrom(mixed $value, string $class, string $key): ObligationRef
    {
        $fields = self::fieldsFrom($value, $class, $key);

        if (! array_key_exists('line', $fields)) {
            throw MalformedProcessState::missingKey($class, "{$key}.line");
        }

        $order = self::idFrom(OrderId::class, $fields['order'] ?? null, $class, "{$key}.order");

        return $fields['line'] === null
            ? ObligationRef::forOrder($order)
            : ObligationRef::forLine($order, self::idFrom(LineId::class, $fields['line'], $class, "{$key}.line"));
    }

    /**
     * @template T
     *
     * @param  Closure(mixed): T  $decode
     * @return Option<T>
     */
    public static function optionFrom(mixed $value, Closure $decode): Option
    {
        return $value === null ? new None : new Some($decode($value));
    }

    /**
     * @template T
     *
     * @param  class-string  $class
     * @param  Closure(mixed, string): T  $decode  given each element and its key path
     * @return list<T>
     */
    public static function listFrom(mixed $value, string $class, string $key, Closure $decode): array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            throw MalformedProcessState::invalidValue($class, $key, 'expected a list.');
        }

        $items = [];

        foreach ($value as $index => $item) {
            $items[] = $decode($item, "{$key}[{$index}]");
        }

        return $items;
    }

    /**
     * @template T
     *
     * @param  class-string  $class
     * @param  Closure(mixed, string): T  $decode  given each entry's value and its key path
     * @return array<non-empty-string, T>
     */
    public static function mapFrom(mixed $value, string $class, string $key, Closure $decode): array
    {
        $map = [];

        foreach (self::listFrom($value, $class, $key, static fn (mixed $entry, string $path): mixed => $entry) as $index => $entry) {
            $path = "{$key}[{$index}]";
            $fields = self::fieldsFrom($entry, $class, $path);

            if (! array_key_exists('value', $fields)) {
                throw MalformedProcessState::missingKey($class, "{$path}.value");
            }

            $map[self::stringFrom($fields['key'] ?? null, $class, "{$path}.key")] = $decode($fields['value'], "{$path}.value");
        }

        return $map;
    }

    /**
     * @param  class-string  $class
     * @return array<array-key, mixed>
     */
    public static function fieldsFrom(mixed $value, string $class, string $key): array
    {
        if (! is_array($value)) {
            throw MalformedProcessState::invalidValue($class, $key, 'expected an object.');
        }

        return $value;
    }

    /**
     * Runs a core constructor or decoder, turning the exception it raises on a bad value into one
     * that names the stored class and key.
     *
     * @template T
     *
     * @param  Closure(): T  $decode
     * @param  class-string  $class
     * @return T
     */
    private static function attempt(Closure $decode, string $class, string $key, string $expected): mixed
    {
        try {
            return $decode();
        } catch (MalformedProcessState $e) {
            throw $e;
        } catch (Exception $e) {
            throw MalformedProcessState::invalidValue($class, $key, "{$expected}; {$e->getMessage()}");
        }
    }
}
