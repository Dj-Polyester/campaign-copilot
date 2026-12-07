<?php
declare(strict_types=1);

// Evaluate the query tree over fixture rows. Ask PostgreSQL only for scalar type
// semantics (e.g. collation, ILIKE and JSONB comparisons), never for the segment.
final class SegmentReference
{
    private array $comparisons = [];
    private array $statements = [];

    /** Use fixture rows and PostgreSQL comparison semantics to compute expected segment results. */
    public function __construct(private PDO $db, private RandomSegment $fixture) {}

    /** Compare fixture values using the specified PostgreSQL type and preserve SQL NULL semantics. */
    private function compare(mixed $left, string $op, mixed $right, string $type): ?bool
    {
        if ($left === null || $right === null) {
            return null;
        }
        $cache = serialize([$type, $op, $left, $right]);
        if (!isset($this->comparisons[$cache])) {
            $sqlOp = match ($op) { '=' => '=', '>' => '>', '<' => '<', 'ilike' => 'ILIKE' };
            $cast = 'pg_catalog."' . str_replace('"', '""', $type) . '"';
            $sql = "SELECT CAST(? AS $cast) $sqlOp CAST(? AS $cast)";
            $stmt = $this->statements[$sql] ??= $this->db->prepare($sql);
            $stmt->execute(array_map(fn($v) => is_bool($v) ? ($v ? 'true' : 'false') : $v, [$left, $right]));
            $this->comparisons[$cache] = $stmt->fetchColumn();
            $stmt->closeCursor();
        }
        return $this->comparisons[$cache];
    }

    // Return true, false, or null (SQL UNKNOWN); a filter keeps only true.
    /** Evaluate a predicate against a fixture row, including nested predicates and correlated queries. */
    private function matches(array $condition, array $row): ?bool
    {
        if (isset($condition['not'])) {
            $truth = $this->matches($condition['not'], $row);
            return $truth === null ? null : !$truth;
        }
        foreach (['and', 'or'] as $op) {
            if (isset($condition[$op])) {
                // One true child settles OR; one false child settles AND, even if another child is unknown.
                $decisive = $op === 'or';
                $result = !$decisive;
                foreach ($condition[$op] as $child) {
                    $truth = $this->matches($child, $row);
                    if ($truth === $decisive) {
                        return $truth;
                    }
                    if ($truth === null) {
                        $result = null;
                    }
                }
                return $result;
            }
        }
        if (isset($condition['column']['query'])) {
            $query = $condition['column']['query'];
            $rows = $this->evaluate($query, $row);
            if (count($rows) > 1) {
                throw new RuntimeException('Scalar subquery returned multiple rows.');
            }
            $value = $rows ? reset($rows[0]) : null;
            $type = 'int8';
            if (!isset($query['select'][0]['count']) && !isset($query['select'][0]['column']['count'])) {
                $item = ($query['select']['columns'] ?? $query['select'])[0];
                $type = $this->fixture->types[$item['column'] ?? $item];
            }
            $rhs = $condition['value'];
            return $this->compare($value, $condition['op'], is_array($rhs) ? $row[$rhs['column']] : $rhs, $type);
        }
        $column = $condition['column'];
        $rhs = $condition['value'];
        return $this->compare($row[$column], $condition['op'], is_array($rhs) ? $row[$rhs['column']] : $rhs, $this->fixture->types[$column]);
    }

    /** Join fixture rows with visible outer values and retain those satisfying the filter. */
    private function filteredRows(array $query, array $outer = []): array
    {
        $rows = array_map(fn($row) => array_replace($outer, $row), $this->fixture->rows[$query['from']]);
        foreach ($query['join'] ?? [] as $join) {
            $joined = [];
            foreach ($rows as $row) {
                foreach ($this->fixture->rows[$join['from']] as $other) {
                    // Evaluate ON for each candidate pair, preserving one result row per match.
                    $candidate = array_replace($row, $other);
                    if ($this->matches($join['on'], $candidate)) {
                        $joined[] = $candidate;
                    }
                }
            }
            $rows = $joined;
        }
        if (isset($query['where'])) {
            $rows = array_filter($rows, fn($row) => $this->matches($query['where'], $row));
        }
        return array_values($rows);
    }

    /** Apply the requested ordering to fixture rows using the fixture column types. */
    private function sortedRows(array $rows, array $order): array
    {
        if (!$order) {
            return $rows;
        }
        usort($rows, function ($a, $b) use ($order) {
            foreach ($order as $item) {
                $k = $item['column'];
                if ($a[$k] === $b[$k]) {
                    continue;
                }
                $type = $this->fixture->types[$k];
                if ($this->compare($a[$k], '=', $b[$k], $type)) {
                    continue;
                }
                $less = $b[$k] === null || $this->compare($a[$k], '<', $b[$k], $type);
                $sign = $less ? -1 : 1;
                return $item['direction'] === 'asc' ? $sign : -$sign;
            }
            return 0;
        });
        return $rows;
    }

    /** Compute the expected projection, counts, ordering, and limit for a generated segment. */
    public function evaluate(array $query, array $outer = []): array
    {
        $rows = is_array($query['from'])
            ? $this->evaluate($query['from']['query'], $outer)
            : $this->filteredRows($query, $outer);
        $select = $query['select'];
        $first = $select[0];
        $expr = $first['column'] ?? $first;
        if (isset($expr['count'])) {
            $arg = $expr['count'];
            if (is_array($arg)) {
                $values = array_filter(array_column($rows, $arg['distinct']), fn($v) => $v !== null);
                $rows = array_unique($values, SORT_REGULAR);
            }
            return ($query['limit'] ?? null) === 0 ? [] : [[$first['as'] ?? 'count' => count($rows)]];
        }
        $projection = [];
        foreach ($select['columns'] ?? $select as $item) {
            $name = $item['column'] ?? $item;
            $projection[$item['as'] ?? explode('.', $name, 2)[1]] = $name;
        }
        $order = $query['order'] ?? [];
        foreach ($order as $i => $key) {
            $order[$i]['column'] = $projection[$key['column']['as'] ?? $key['column']] ?? $key['column'];
        }
        $result = [];
        foreach ($this->sortedRows($rows, $order) as $row) {
            $result[] = array_map(fn($name) => $row[$name], $projection);
        }
        if ($select['distinct'] ?? false) {
            $result = array_values(array_unique($result, SORT_REGULAR));
        }
        return array_slice($result, 0, $query['limit'] ?? null);
    }
}
