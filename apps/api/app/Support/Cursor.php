<?php

namespace App\Support;

use App\Http\ApiException;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Database\Query\Builder;

/**
 * Keyset ("cursor") paging for long lists, newest first: stable while new rows
 * arrive and cheap at any depth, unlike page numbers. The cursor is an opaque
 * base64url string of "<timestamp>|<id>" for the last row of the previous page.
 *
 * Lists return { items: [...], next_cursor: string|null } inside the usual data envelope.
 */
final class Cursor
{
    public const MAX_LIMIT = 100;

    /** Applies "after this cursor", newest first, and fetches one extra row to know if there is a next page. */
    public static function apply(Builder $query, ?string $cursor, int $limit, string $timeColumn, string $idColumn): Builder
    {
        if ($cursor !== null && $cursor !== '') {
            [$time, $id] = self::decode($cursor);
            $query->where(fn ($q) => $q->where($timeColumn, '<', $time)->orWhere(fn ($q) => $q->where($timeColumn, $time)->where($idColumn, '<', $id)));
        }

        return $query->orderByDesc($timeColumn)->orderByDesc($idColumn)->limit(min(max($limit, 1), self::MAX_LIMIT) + 1);
    }

    /**
     * @template T
     *
     * @param  iterable<T>  $rows  what apply() fetched
     * @return array{0: list<T>, 1: ?string} the page and the cursor for the next one
     */
    public static function page(iterable $rows, int $limit, string $timeField, string $idField): array
    {
        $limit = min(max($limit, 1), self::MAX_LIMIT);
        $rows = array_values(is_array($rows) ? $rows : iterator_to_array($rows));
        $more = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);
        $last = end($rows);

        return [$rows, $more && $last ? self::encode((string) data_get($last, $timeField), (string) data_get($last, $idField)) : null];
    }

    public static function encode(string $time, string $id): string
    {
        return Base64Url::encode($time.'|'.$id);
    }

    /** @return array{0: string, 1: string} */
    private static function decode(string $cursor): array
    {
        $raw = Base64Url::decode($cursor);
        $parts = is_string($raw) ? explode('|', $raw, 2) : [];
        if (count($parts) !== 2 || ! preg_match('/^[0-9a-f-]{36}$/i', $parts[1])) {
            throw new ApiException('validation_failed', 'That page link has expired. Start the list again.', 422);
        }
        try {
            CarbonImmutable::parse($parts[0]);
        } catch (\Throwable) {
            throw new ApiException('validation_failed', 'That page link has expired. Start the list again.', 422);
        }

        return [$parts[0], strtolower($parts[1])];
    }
}
