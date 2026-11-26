<?php

namespace App\Support;

use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\Expression;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use LogicException;

/**
 * The query builder for models whose salary figures are encrypted at rest.
 *
 * The database holds ciphertext, so it can no longer add, average, compare or
 * sort those columns — and it would not say so: MySQL sums a ciphertext as 0
 * and orders it alphabetically. This builder closes that gap in both
 * directions:
 *
 *  - `sum`, `avg`, `min` and `max` on an encrypted column are answered in PHP
 *    over the decrypted values, so existing callers keep working unchanged.
 *  - a WHERE or ORDER BY that names an encrypted column throws before the
 *    query runs, so a filter that would quietly return the wrong rows fails
 *    loudly in tests instead. Only NULL checks are allowed: null is stored as
 *    null.
 *
 * Raw SQL (`selectRaw`, `DB::table`) is out of its reach; those call sites
 * were rewritten when the columns were encrypted.
 *
 * @template TModel of Model
 *
 * @extends Builder<TModel>
 */
class EncryptedFigureBuilder extends Builder
{
    /** WHERE types that only test for null — still meaningful on ciphertext. */
    private const NULL_CHECKS = ['Null', 'NotNull'];

    public function sum($column)
    {
        if (! $this->isEncryptedFigure($column)) {
            return $this->toBase()->sum($column);
        }

        return (string) $this->revealed($column)->reduce(
            fn (BigDecimal $total, string $value): BigDecimal => $total->plus($value),
            BigDecimal::zero(),
        );
    }

    public function avg($column)
    {
        if (! $this->isEncryptedFigure($column)) {
            return $this->toBase()->avg($column);
        }

        $values = $this->revealed($column);

        return $values->isEmpty() ? null : $values->map(fn (string $value): float => (float) $value)->avg();
    }

    public function average($column)
    {
        return $this->avg($column);
    }

    public function min($column)
    {
        if (! $this->isEncryptedFigure($column)) {
            return $this->toBase()->min($column);
        }

        return $this->revealed($column)->sortBy(fn (string $value): float => (float) $value)->first();
    }

    public function max($column)
    {
        if (! $this->isEncryptedFigure($column)) {
            return $this->toBase()->max($column);
        }

        return $this->revealed($column)->sortByDesc(fn (string $value): float => (float) $value)->first();
    }

    /**
     * The keys of the matching rows, ordered by a decrypted figure — the PHP
     * stand-in for `ORDER BY figure` (with `WHERE figure ...` as `$keep`).
     * Ties fall back to the key so paging is stable.
     *
     * Only the key and the one figure are read, so ordering a run of a few
     * thousand payslips decrypts a few thousand short strings, not snapshots.
     *
     * @param  (callable(float): bool)|null  $keep
     * @return Collection<int, int|string>
     */
    public function keysSortedByFigure(string $column, bool $descending = true, ?callable $keep = null): Collection
    {
        $keyName = $this->model->getKeyName();

        $figures = $this->clone()
            ->pluck($column, $keyName)
            ->map(fn (mixed $value): float => (float) $value);

        if ($keep !== null) {
            $figures = $figures->filter(fn (float $value): bool => $keep($value));
        }

        return collect($figures->all())
            ->map(fn (float $value, int|string $key): array => ['key' => $key, 'figure' => $value])
            ->sort(function (array $a, array $b) use ($descending): int {
                $byFigure = $descending ? $b['figure'] <=> $a['figure'] : $a['figure'] <=> $b['figure'];

                return $byFigure !== 0 ? $byFigure : $a['key'] <=> $b['key'];
            })
            ->pluck('key')
            ->values();
    }

    /**
     * `orderBy(figure)->paginate()` for an encrypted figure.
     *
     * @param  (callable(float): bool)|null  $keep
     */
    public function paginateByFigure(
        string $column,
        int $perPage,
        bool $descending = true,
        ?callable $keep = null,
        string $pageName = 'page',
    ): LengthAwarePaginator {
        $keys = $this->keysSortedByFigure($column, $descending, $keep);
        $page = Paginator::resolveCurrentPage($pageName);

        return new LengthAwarePaginator(
            $this->modelsInOrder($keys->forPage($page, $perPage)->values()),
            $keys->count(),
            $perPage,
            $page,
            ['path' => Paginator::resolveCurrentPath(), 'pageName' => $pageName],
        );
    }

    /**
     * `orderBy(figure)->chunk()` for an encrypted figure: hands the callback
     * the matching models in figure order, `$size` at a time.
     *
     * @param  callable(EloquentCollection<int, TModel>): mixed  $callback
     */
    public function chunkByFigure(string $column, int $size, callable $callback, bool $descending = true): void
    {
        foreach ($this->keysSortedByFigure($column, $descending)->chunk($size) as $keys) {
            if ($callback($this->modelsInOrder($keys->values())) === false) {
                return;
            }
        }
    }

    /**
     * @param  Collection<int, int|string>  $keys
     * @return EloquentCollection<int, TModel>
     */
    private function modelsInOrder(Collection $keys): EloquentCollection
    {
        if ($keys->isEmpty()) {
            return $this->model->newCollection();
        }

        $position = $keys->flip();

        return $this->clone()
            ->whereKey($keys->all())
            ->get()
            ->sortBy(fn (Model $model): int => (int) $position[$model->getKey()])
            ->values();
    }

    /**
     * Refuse a query that filters or sorts on an encrypted column before any
     * SQL runs. Every read — get, paginate, count, pluck — passes through here.
     */
    public function applyScopes()
    {
        $builder = parent::applyScopes();

        $this->guardEncryptedFigures($builder->getQuery());

        return $builder;
    }

    /**
     * The decrypted values of one column across the matching rows, nulls
     * dropped — the same rows SQL's aggregate would have ignored.
     *
     * @return Collection<int, string>
     */
    private function revealed(string $column): Collection
    {
        return $this->clone()
            ->pluck($column)
            ->filter(fn (mixed $value): bool => $value !== null)
            ->map(fn (mixed $value): string => (string) $value)
            ->values();
    }

    private function isEncryptedFigure(mixed $column): bool
    {
        $name = $this->ownColumn($column);

        return $name !== null
            && in_array($name, $this->model->encryptedFigureColumns(), true);
    }

    /**
     * The bare column name when the reference is to this model's own table;
     * null for an expression or another table's column.
     */
    private function ownColumn(mixed $column): ?string
    {
        if (! is_string($column)) {
            return null;
        }

        // A JSON path ("calculation_snapshot->tax->method") reads its column.
        $column = Str::before($column, '->');

        if (str_contains($column, '.')) {
            [$table, $name] = explode('.', $column, 2);

            return $table === $this->model->getTable() ? $name : null;
        }

        return $column;
    }

    private function guardEncryptedFigures(QueryBuilder $query): void
    {
        foreach ($query->wheres as $where) {
            if (($where['type'] ?? null) === 'Nested' && isset($where['query'])) {
                $this->guardEncryptedFigures($where['query']);

                continue;
            }

            if (in_array($where['type'] ?? null, self::NULL_CHECKS, true)) {
                continue;
            }

            foreach (['column', 'first', 'second'] as $key) {
                if (isset($where[$key]) && $this->isEncryptedFigure($where[$key])) {
                    throw $this->refusal($where[$key], 'filter on');
                }
            }
        }

        foreach ($query->orders ?? [] as $order) {
            $column = $order['column'] ?? null;

            if ($column instanceof Expression) {
                continue;
            }

            if ($this->isEncryptedFigure($column)) {
                throw $this->refusal($column, 'sort by');
            }
        }
    }

    private function refusal(string $column, string $verb): LogicException
    {
        return new LogicException(sprintf(
            'Cannot %s [%s.%s] in SQL: the column is encrypted. Load the rows and do it in PHP.',
            $verb,
            $this->model->getTable(),
            $column,
        ));
    }
}
