<?php

namespace App\Concerns;

use App\Casts\EncryptedDecimal;
use App\Casts\EncryptedJson;
use App\Support\EncryptedFigureBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * For models that keep salary figures encrypted at rest.
 *
 * Swaps in {@see EncryptedFigureBuilder}, which aggregates those columns in
 * PHP and refuses to filter or sort on them in SQL. The encrypted columns are
 * read off the casts, so declaring the cast is all a model has to do.
 */
trait HasEncryptedFigures
{
    /**
     * @param  QueryBuilder  $query
     * @return EncryptedFigureBuilder<static>
     */
    public function newEloquentBuilder($query): EncryptedFigureBuilder
    {
        return new EncryptedFigureBuilder($query);
    }

    /**
     * @return list<string>
     */
    public function encryptedFigureColumns(): array
    {
        $columns = [];

        foreach ($this->getCasts() as $column => $cast) {
            $class = is_string($cast) ? explode(':', $cast, 2)[0] : null;

            if ($class === EncryptedDecimal::class || $class === EncryptedJson::class) {
                $columns[] = $column;
            }
        }

        return $columns;
    }
}
