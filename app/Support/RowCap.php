<?php

namespace App\Support;

/**
 * The 20-row cap on tool results handed to a model (chat and MCP): enough to answer,
 * small enough for a context window. Counts and totals still cover every row.
 */
final class RowCap
{
    public const MAX_ROWS = 20;

    /** Result keys that hold lists of rows. */
    private const LIST_KEYS = ['transactions', 'counterparties', 'bills'];

    /** The tool's JSON schema with "limit" allowing at most MAX_ROWS. */
    public static function schema(array $schema): array
    {
        if (isset($schema['properties']['limit']['maximum'])) {
            $schema['properties']['limit']['maximum'] = min($schema['properties']['limit']['maximum'], self::MAX_ROWS);
        }

        return $schema;
    }

    /** Above the cap the call still runs, capped; anything else is left to the tool's validation. */
    public static function arguments(array $args): array
    {
        if (is_numeric($args['limit'] ?? null) && $args['limit'] > self::MAX_ROWS) {
            $args['limit'] = self::MAX_ROWS;
        }

        return $args;
    }

    /** Lists without a "limit" parameter (open bills) are trimmed here. */
    public static function result(array $result): array
    {
        foreach (self::LIST_KEYS as $key) {
            if (is_array($result[$key] ?? null)) {
                $result[$key] = array_slice($result[$key], 0, self::MAX_ROWS);
            }
        }

        return $result;
    }
}
