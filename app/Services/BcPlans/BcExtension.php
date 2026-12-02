<?php

namespace App\Services\BcPlans;

/**
 * Where BC keeps the fields an extension adds to a base table. Older BC versions: one table per extension
 * (Company$Table$<ext app>, plain field names). Since BC 2023 wave 2 (v23): one companion table for all extensions
 * (Company$Table$<base app>$ext, names like "WMS Plan Status$<ext app>"), without $systemModifiedAt: BC updates the base
 * record's instead.
 */
class BcExtension
{
    /** What goes in FROM / JOIN, with plain field names. */
    public $sql;

    /** @var string[] plain field names; empty when the extension adds none */
    public $columns;

    /** Whether it has its own $systemModifiedAt. */
    public $hasModifiedAt;

    private function __construct(string $sql, array $columns, bool $hasModifiedAt)
    {
        $this->sql = $sql;
        $this->columns = $columns;
        $this->hasModifiedAt = $hasModifiedAt;
    }

    /**
     * @param callable $columnsOf physical table name => its column names (empty when the table does not exist)
     * @param string[] $keys primary key of the base table
     */
    public static function of(string $company, string $table, string $baseApp, string $extApp, array $keys, callable $columnsOf): self
    {
        $quote = fn($n) => '[' . str_replace(']', ']]', $n) . ']';
        $own = "{$company}\${$table}\${$extApp}";
        $columns = $columnsOf($own);
        if ($columns) {
            return new self($quote($own), $columns, in_array('$systemModifiedAt', $columns, true));
        }

        $companion = "{$company}\${$table}\${$baseApp}\$ext";
        $suffix = '$' . strtolower($extApp);
        $select = array_map($quote, $keys);
        $fields = [];
        foreach ($columnsOf($companion) as $column) {
            if (substr(strtolower($column), -strlen($suffix)) === $suffix) {
                $fields[] = $name = substr($column, 0, -strlen($suffix));
                $select[] = $quote($column) . ' AS ' . $quote($name);
            }
        }
        return $fields ? new self('(SELECT ' . implode(', ', $select) . ' FROM ' . $quote($companion) . ')', array_merge($keys, $fields), false)
            : new self($quote($own), [], false);
    }

    public function has(string $field): bool
    {
        return in_array($field, $this->columns, true);
    }
}
