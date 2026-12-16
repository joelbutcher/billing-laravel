<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Laravel\Process;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\Date;
use JoelButcher\Billing\Contracts\Process\AddressedCommand;
use JoelButcher\Billing\Contracts\Process\ConcurrentProcessModification;
use JoelButcher\Billing\Contracts\Process\ProcessManager;
use JoelButcher\Billing\Contracts\Process\ProcessReaction;
use JoelButcher\Billing\Contracts\Process\ProcessStateKey;
use JoelButcher\Billing\Contracts\Process\ProcessStateStore;
use JoelButcher\Billing\Contracts\Process\SavedProcess;
use JoelButcher\Billing\Contracts\Process\StoredProcess;
use JoelButcher\Billing\Laravel\Exceptions\MalformedProcessState;
use JoelButcher\Billing\Laravel\Exceptions\MismatchedProcessKey;
use JoelButcher\Billing\Laravel\Exceptions\UnencodableEffect;
use JoelButcher\Billing\Laravel\Process\State\StateMappers;
use Psl\Json;
use Psl\Type;
use Psl\Vec;
use Superscript\Monads\Option\Option;
use Superscript\Monads\Result\Result;
use Throwable;

use function Superscript\Monads\Option\None;
use function Superscript\Monads\Option\Some;
use function Superscript\Monads\Result\Err;
use function Superscript\Monads\Result\Ok;

/**
 * Keeps saga state in `billing_processes` and the effects each save decides in
 * `billing_process_effects`, in one transaction.
 *
 * A save is a compare-and-set on the row's version. Creating a process is an insert that ignores a
 * conflict, and an update matches only the version the caller read, so a second writer gets
 * `Err(ConcurrentProcessModification)` rather than an integrity error or a silent overwrite.
 *
 * Effects are inserted keyed on their EffectKey, ignoring a key already stored, because a re-handle
 * after a crash reproduces the same keys and the existing row, and its `applied_at`, must be left
 * alone. Each row also carries readable columns (kind, class, target, causation) for an operator.
 *
 * State is stored as JSON through the StateMappers and rebuilt through the SagaFactory, keyed by
 * ProcessType. `is_complete` and `completed_at` are there for pruning only: the saga's own
 * isComplete() is what decides whether a process still runs.
 */
final readonly class DatabaseProcessStateStore implements ProcessStateStore
{
    public const string PROCESSES_TABLE = 'billing_processes';

    public const string EFFECTS_TABLE = 'billing_process_effects';

    public function __construct(
        private ConnectionInterface $connection,
        private SagaFactory $sagas,
        private StateMappers $mappers,
        private EffectCodec $codec,
    ) {}

    /**
     * @return Option<StoredProcess>
     *
     * @throws MalformedProcessState when the stored state is not readable JSON
     */
    public function load(ProcessStateKey $key): Option
    {
        $row = $this->connection->table(self::PROCESSES_TABLE)
            ->where('process_key', $key->key())
            ->first(['state', 'version']);

        if ($row === null) {
            return None();
        }

        /** @var object{state: string, version: int|string} $row */
        $stateClass = $this->sagas->stateClass($key->type);

        try {
            $data = Type\dict(Type\array_key(), Type\mixed())->coerce(Json\decode($row->state));
        } catch (Throwable $e) {
            throw MalformedProcessState::invalidValue($stateClass, 'state', $e->getMessage());
        }

        $state = $this->mappers->fromArray($stateClass, $data);

        return Some(new StoredProcess($this->sagas->restore($key->type, $state), (int) $row->version));
    }

    /**
     * @return Result<SavedProcess, ConcurrentProcessModification>
     *
     * @throws MismatchedProcessKey when the process is not of the key's type
     * @throws UnencodableEffect when an effect cannot be stored; nothing is written
     */
    public function save(ProcessStateKey $key, ProcessManager $process, int $expectedVersion, ProcessReaction $reaction): Result
    {
        if (! $process::type()->equals($key->type)) {
            throw MismatchedProcessKey::for($process::type()->value, $key->type->value);
        }

        return $this->connection->transaction(function () use ($key, $process, $expectedVersion, $reaction): Result {
            $now = Date::now();
            $complete = $process->isComplete();
            $row = [
                'version' => $expectedVersion + 1,
                'state' => Json\encode($this->mappers->toArray($process->state())),
                'is_complete' => $complete,
                'completed_at' => $complete ? $now : null,
                'updated_at' => $now,
            ];

            $written = $expectedVersion === self::NEW_PROCESS
                ? $this->connection->table(self::PROCESSES_TABLE)->insertOrIgnore($row + [
                    'process_key' => $key->key(),
                    'process_type' => $key->type->toString(),
                    'tenant_id' => $key->tenant->toString(),
                    'correlation_id' => $key->correlation->toString(),
                    'scope' => $key->scope->unwrapOr(null),
                    'created_at' => $now,
                ])
                : $this->connection->table(self::PROCESSES_TABLE)
                    ->where('process_key', $key->key())
                    ->where('version', $expectedVersion)
                    ->update($row);

            if ($written !== 1) {
                return Err(new ConcurrentProcessModification($key, $expectedVersion, $this->versionOf($key)));
            }

            $effects = [];

            foreach ($reaction->effects() as $ordinal => $effect) {
                $instruction = $effect->effect;

                $effects[] = [
                    'effect_key' => $effect->key->value,
                    'process_key' => $key->key(),
                    'tenant_id' => $key->tenant->toString(),
                    'correlation_id' => $key->correlation->toString(),
                    'ordinal' => $ordinal,
                    'kind' => EffectCodec::kindOf($instruction),
                    'effect_class' => EffectCodec::classOf($instruction),
                    'target' => $instruction instanceof AddressedCommand ? $instruction->target->toString() : null,
                    'causation' => $instruction instanceof AddressedCommand ? $instruction->causation->unwrapOr(null) : null,
                    'effect' => $this->codec->encode($instruction),
                    'created_at' => $now,
                ];
            }

            // One row at a time, so the ids, and with them the drain's order, follow decision order.
            foreach ($effects as $effect) {
                $this->connection->table(self::EFFECTS_TABLE)->insertOrIgnore($effect);
            }

            return Ok(new SavedProcess($key, $expectedVersion + 1));
        });
    }

    /**
     * The scope of every stored instance of the key's type in the key's tenant and workflow, in the
     * order they were created. A workflow-wide route delivers its message to each of them.
     *
     * @return list<non-empty-string>
     */
    public function scopesIn(ProcessStateKey $workflow): array
    {
        $scopes = $this->connection->table(self::PROCESSES_TABLE)
            ->where('process_type', $workflow->type->toString())
            ->where('tenant_id', $workflow->tenant->toString())
            ->where('correlation_id', $workflow->correlation->toString())
            ->whereNotNull('scope')
            ->orderBy('created_at')
            ->orderBy('scope')
            ->pluck('scope')
            ->all();

        return Vec\filter_nulls(Vec\map(
            $scopes,
            static fn (mixed $scope): ?string => is_string($scope) && $scope !== '' ? $scope : null,
        ));
    }

    private function versionOf(ProcessStateKey $key): int
    {
        $version = $this->connection->table(self::PROCESSES_TABLE)->where('process_key', $key->key())->value('version');

        return is_numeric($version) ? (int) $version : self::NEW_PROCESS;
    }
}
