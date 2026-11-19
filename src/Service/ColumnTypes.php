<?php

declare(strict_types=1);

namespace Doublespark\ContaoAtlasBundle\Service;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Column;

/**
 * v0.10. The one place the page and content writers look at a table's real columns: which exist, and whether a flag is held as a number
 * (Contao 5.x boolean/integer columns: 1/0) or as text (Contao 4.13 char(1): '1'/''). Uses only listTableColumns and tablesExist on DBAL's schema
 * manager, the same two calls NewsWriter uses.
 */
final class ColumnTypes
{
    /**
     * Lower-cased column name => column for $table, or null when the table does not exist.
     *
     * @return array<string, Column>|null
     */
    public static function of(Connection $db, string $table): ?array
    {
        $schema = $db->createSchemaManager();
        if (!$schema->tablesExist([$table])) {
            return null;
        }
        $out = [];
        // Column::getName() rather than the array keys: the keys are names on DBAL 3 but not guaranteed to be on DBAL 4.
        foreach (array_values($schema->listTableColumns($table)) as $column) {
            $out[strtolower($column->getName())] = $column;
        }

        return $out;
    }

    /** Integer, small, big integer and boolean columns hold numbers (the same test NewsWriter::typed uses). */
    public static function isNumeric(Column $column): bool
    {
        $type = $column->getType();

        return $type instanceof \Doctrine\DBAL\Types\IntegerType
            || $type instanceof \Doctrine\DBAL\Types\SmallIntType
            || $type instanceof \Doctrine\DBAL\Types\BigIntType
            || $type instanceof \Doctrine\DBAL\Types\BooleanType;
    }

    /** A flag in the column's real type: 1/0 for a number or boolean column, '1'/'' for a char column. */
    public static function flag(Column $column, bool $on): int|string
    {
        return self::isNumeric($column) ? ($on ? 1 : 0) : ($on ? '1' : '');
    }

    /** A whole number in the column's real type (digits for a text column). */
    public static function number(Column $column, int $value): int|string
    {
        return self::isNumeric($column) ? $value : (string) $value;
    }

    /** A flag read back from either shape: '1', 1, true are on; '', '0', 0, null, false are off. */
    public static function isOn(mixed $value): bool
    {
        return \in_array($value, [true, 1, '1'], true);
    }

    /**
     * $row with only the keys $columns has (case-insensitive), the keys renamed to the column's own spelling.
     *
     * @param array<string, mixed>  $row
     * @param array<string, Column> $columns
     *
     * @return array<string, mixed>
     */
    public static function existing(array $row, array $columns): array
    {
        $out = [];
        foreach ($row as $name => $value) {
            $column = $columns[strtolower((string) $name)] ?? null;
            if (null !== $column) {
                $out[$column->getName()] = $value;
            }
        }

        return $out;
    }
}
