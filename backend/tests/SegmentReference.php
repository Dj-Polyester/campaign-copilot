<?php
declare(strict_types=1);

// Evaluate the query tree over fixture rows. Ask PostgreSQL only for scalar type
// semantics (e.g. collation, ILIKE and JSONB comparisons), never for the segment.
final class SegmentReference
{
    private array $comparisons = [];
    private array $statements = [];

    public function __construct(private PDO $db, private RandomSegment $fixture) {}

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
        if (isset($condition['query'])) {
            $query = $condition['query'];
            $rows = $this->filteredRows($query, $row);
            $arg = $query['select']['count'];
            $count = count($rows);
            if (is_array($arg)) {
                $values = array_filter(array_column($rows, $arg['distinct']), fn($v) => $v !== null);
                $count = count(array_unique($values, SORT_REGULAR));
            }
            return $this->compare($count, $condition['op'], $condition['value'], 'int8');
        }
        $column = $condition['column'];
        $rhs = $condition['value'];
        return $this->compare($row[$column], $condition['op'], is_array($rhs) ? $row[$rhs['column']] : $rhs, $this->fixture->types[$column]);
    }

    private function filteredRows(array $query, array $outer = []): array
    {
        $rows = array_map(fn($row) => array_replace($outer, $row), $this->fixture->rows[$query['from']]);
        foreach ($query['join'] ?? [] as $join) {
            $joined = [];
            foreach ($rows as $row) {
                foreach ($this->fixture->rows[$join['table']] as $other) {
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

    public function evaluate(array $query): array
    {
        $rows = $this->filteredRows($query);
        if (isset($query['order'])) {
            usort($rows, function ($a, $b) use ($query) {
                foreach ($query['order'] as $item) {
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
        }
        $result = [];
        // Apply the limit to the ordered rows before mapping contact columns to their output labels.
        foreach (array_slice($rows, 0, $query['limit'] ?? null) as $row) {
            $output = [];
            foreach ($query['select'] as $item) {
                $name = is_array($item) ? $item['column'] : $item;
                $label = is_array($item) ? $item['as'] : explode('.', $name, 2)[1];
                $output[$label] = $row[$name];
            }
            $result[] = $output;
        }
        return $result;
    }
}
