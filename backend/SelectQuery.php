<?php
declare(strict_types=1);

// Compile a user segment into a SELECT statement and its ordered PDO parameters.
final class SelectQuery
{
    private const ROOT = 'users';
    private const OUTPUT = ['users.phone', 'users.email'];
    private const REQUIRED = ['from', 'select'];
    private const OPTIONAL = ['join', 'where', 'order', 'limit'];
    private const COMPARISONS = ['=', '<', '>'];
    private const OPS = [...self::COMPARISONS, 'ilike'];
    private const LOGIC = ['and', 'or', 'not'];

    private array $columns = [];
    private array $links = [];

    public function __construct(PDO $db)
    {
        $columns = $db->query(<<<'SQL'
            SELECT c.table_name, c.column_name
            FROM information_schema.columns c
            JOIN information_schema.tables t USING (table_schema, table_name)
            WHERE c.table_schema = 'public' AND t.table_type = 'BASE TABLE'
            ORDER BY c.table_name, c.ordinal_position
            SQL);
        foreach ($columns as $row) {
            $this->columns[$row['table_name']][] = $row['table_name'] . '.' . $row['column_name'];
        }
        if (!$this->columns) {
            throw new RuntimeException('No readable tables found in the public schema.');
        }

        // Index each single-column foreign key in both directions for correlated counts.
        $keys = $db->query(<<<'SQL'
            SELECT t.relname AS src, a.attname AS src_key, r.relname AS dst, b.attname AS dst_key
            FROM pg_constraint k
            JOIN pg_class t ON t.oid = k.conrelid
            JOIN pg_class r ON r.oid = k.confrelid
            JOIN pg_attribute a ON a.attrelid = t.oid AND a.attnum = k.conkey[1]
            JOIN pg_attribute b ON b.attrelid = r.oid AND b.attnum = k.confkey[1]
            WHERE k.contype = 'f' AND cardinality(k.conkey) = 1
              AND t.relnamespace = 'public'::regnamespace AND r.relnamespace = 'public'::regnamespace
            SQL);
        foreach ($keys as $key) {
            $a = $key['src'];
            $b = $key['dst'];
            $pair = [$a . '.' . $key['src_key'], $b . '.' . $key['dst_key']];
            $this->links[$a][$b][] = $pair;
            $this->links[$b][$a][] = $pair;
        }
    }

    private static function id(string $name): string
    {
        return '"' . str_replace('"', '""', $name) . '"';
    }

    private static function qualified(string $name): string
    {
        return implode('.', array_map(self::id(...), explode('.', $name, 2)));
    }

    private static function fields(mixed $node, array $required, array $optional = []): void
    {
        if (!$node instanceof stdClass) {
            throw new InvalidArgumentException('Expected a JSON object.');
        }
        $keys = array_keys(get_object_vars($node));
        if (array_diff($required, $keys) || array_diff($keys, $required, $optional)) {
            throw new InvalidArgumentException('Missing or unknown query field.');
        }
    }

    // Capture the columns visible at this point in the query so later joins cannot be referenced early.
    private function columnResolver(array $tables): callable
    {
        $allowed = array_merge(...array_map(fn($table) => $this->columns[$table], $tables));
        return static function (mixed $name) use ($allowed): string {
            if (!is_string($name) || !in_array($name, $allowed, true)) {
                throw new InvalidArgumentException('Column not found in the query tables.');
            }
            return self::qualified($name);
        };
    }

    private function source(string $tableName, array $joins, array &$params, ?string $outer = null): array
    {
        $tables = [$tableName];
        // A correlated subquery can also reference the outer root table in its ON conditions.
        $visible = $outer === null ? [$tableName] : [$outer, $tableName];
        $from = 'public.' . self::id($tableName);
        foreach ($joins as $join) {
            self::fields($join, ['table', 'on']);
            $table = $join->table;
            if (!is_string($table) || !isset($this->columns[$table]) || in_array($table, $visible, true)) {
                throw new InvalidArgumentException('Invalid or duplicate JOIN table.');
            }
            $tables[] = $table;
            $visible[] = $table;
            $on = $this->condition($join->on, $this->columnResolver($visible), $tableName, $params);
            $from .= ' JOIN public.' . self::id($table) . ' ON ' . $on;
        }
        return [$from, $this->columnResolver($tables)];
    }

    // Compile one predicate recursively. ON and WHERE share the same operators and parameter list.
    private function condition(mixed $w, callable $column, string $root, array &$params): string
    {
        foreach (self::LOGIC as $operator) {
            if (!($w instanceof stdClass) || !property_exists($w, $operator)) {
                continue;
            }
            self::fields($w, [$operator]);
            if ($operator === 'not') {
                return '(NOT ' . $this->condition($w->not, $column, $root, $params) . ')';
            }
            $children = $w->$operator;
            if (!is_array($children) || count($children) < 2) {
                throw new InvalidArgumentException('and/or requires at least two conditions.');
            }
            $parts = [];
            foreach ($children as $child) {
                $parts[] = $this->condition($child, $column, $root, $params);
            }
            return '(' . implode(' ' . strtoupper($operator) . ' ', $parts) . ')';
        }

        if ($w instanceof stdClass && property_exists($w, 'query')) {
            return $this->countCondition($w, $root, $params);
        }

        self::fields($w, ['column', 'op', 'value']);
        $left = $column($w->column);
        if (!in_array($w->op, self::OPS, true)) {
            throw new InvalidArgumentException('Invalid filter operator.');
        }
        if ($w->value instanceof stdClass) {
            self::fields($w->value, ['column']);
            return $left . ' ' . strtoupper($w->op) . ' ' . $column($w->value->column);
        }
        if (!is_scalar($w->value)) {
            throw new InvalidArgumentException('Expected a scalar filter value.');
        }
        $params[] = is_bool($w->value) ? ($w->value ? 'true' : 'false') : $w->value;
        return $left . ' ' . strtoupper($w->op) . ' ?';
    }

    private function countCondition(stdClass $comparison, string $root, array &$params): string
    {
        self::fields($comparison, ['query', 'op', 'value']);
        $query = $comparison->query;
        self::fields($query, ['select', 'from'], ['join', 'where']);
        self::fields($query->select, ['count']);
        if (!is_string($query->from) || !isset($this->links[$root][$query->from])
            || (property_exists($query, 'join') && !is_array($query->join))) {
            throw new InvalidArgumentException('The count source must be linked to an outer table.');
        }
        if (!in_array($comparison->op, self::COMPARISONS, true) || !is_int($comparison->value)) {
            throw new InvalidArgumentException('Invalid count comparison.');
        }
        [$source, $innerColumn] = $this->source($query->from, $query->join ?? [], $params, $root);
        $arg = $query->select->count;
        $target = '*';
        if ($arg !== '*') {
            self::fields($arg, ['distinct']);
            $target = 'DISTINCT ' . $innerColumn($arg->distinct);
        }
        $links = $this->links[$root][$query->from];
        $correlated = $this->hasCorrelation($query->where ?? null, $links);
        foreach ($query->join ?? [] as $join) {
            $correlated = $correlated || $this->hasCorrelation($join->on, $links);
        }
        if (!$correlated) {
            throw new InvalidArgumentException('Count conditions must reference an outer table.');
        }
        $column = function (mixed $name) use ($innerColumn, $root): string {
            return in_array($name, $this->columns[$root], true) ? self::qualified($name) : $innerColumn($name);
        };
        $filter = property_exists($query, 'where')
            ? ' WHERE ' . $this->condition($query->where, $column, $query->from, $params)
            : '';
        $params[] = $comparison->value;
        return "(SELECT COUNT($target) FROM $source$filter) $comparison->op ?";
    }

    // An equality directly in the filter or under AND must hold for every matching row.
    private function hasCorrelation(mixed $where, array $links): bool
    {
        if (is_array($where->and ?? null)) {
            foreach ($where->and as $child) {
                if ($this->hasCorrelation($child, $links)) {
                    return true;
                }
            }
        }
        $pair = [$where->column ?? null, $where->value->column ?? null];
        return ($where->op ?? null) === '='
            && (in_array($pair, $links, true) || in_array(array_reverse($pair), $links, true));
    }

    // Aliases change output labels while the underlying contact columns and their order stay fixed.
    private function projection(mixed $columns, callable $column): array
    {
        $distinct = false;
        if ($columns instanceof stdClass) {
            self::fields($columns, ['columns', 'distinct']);
            if (!is_bool($columns->distinct)) {
                throw new InvalidArgumentException('distinct must be a boolean.');
            }
            $distinct = $columns->distinct;
            $columns = $columns->columns;
        }
        if (!is_array($columns) || count($columns) !== count(self::OUTPUT)) {
            throw new InvalidArgumentException('Segment output must include both contact columns.');
        }
        $projection = [];
        foreach ($columns as $index => $name) {
            $alias = $name;
            if ($name instanceof stdClass) {
                self::fields($name, ['column', 'as']);
                $alias = $name->as;
                if (!is_string($alias) || !preg_match('/^[a-z_][a-z0-9_]{0,62}$/D', $alias)) {
                    throw new InvalidArgumentException('Invalid output name.');
                }
                $name = $name->column;
            }
            if ($name !== self::OUTPUT[$index]) {
                throw new InvalidArgumentException('Segment output must contain users.phone followed by users.email.');
            }
            if (is_string($alias) && isset($projection[$alias])) {
                throw new InvalidArgumentException('Duplicate output name.');
            }
            $expression = $column($name);
            $projection[$alias] = $expression . ' AS ' . self::id($alias);
        }
        return [implode(', ', $projection), $distinct];
    }

    public function compileSelect(string $json): array
    {
        $q = json_decode($json, false, 64, JSON_THROW_ON_ERROR);
        self::fields($q, self::REQUIRED, self::OPTIONAL);
        if ($q->from !== self::ROOT) {
            throw new InvalidArgumentException('The segment query must select from users.');
        }
        foreach (['join', 'order'] as $key) {
            if (property_exists($q, $key) && !is_array($q->$key)) {
                throw new InvalidArgumentException("$key must be an array.");
            }
        }
        // Append values in SQL order: placeholders in JOIN conditions precede those in WHERE and LIMIT.
        $params = [];
        [$from, $column] = $this->source(self::ROOT, $q->join ?? [], $params);
        [$projection, $distinct] = $this->projection($q->select, $column);
        $sql = ($distinct ? 'SELECT DISTINCT ' : 'SELECT ') . $projection . ' FROM ' . $from;
        if (property_exists($q, 'where')) {
            $sql .= ' WHERE ' . $this->condition($q->where, $column, $q->from, $params);
        }
        $order = [];
        foreach ($q->order ?? [] as $item) {
            self::fields($item, ['column', 'direction']);
            if (!in_array($item->direction, ['asc', 'desc'], true)) {
                throw new InvalidArgumentException('Invalid sort direction.');
            }
            if ($distinct && !in_array($item->column, self::OUTPUT, true)) {
                throw new InvalidArgumentException('With distinct, sorting must use a selected column.');
            }
            $order[] = $column($item->column) . ' ' . strtoupper($item->direction);
        }
        if ($order) {
            $sql .= ' ORDER BY ' . implode(', ', $order);
        }
        if (property_exists($q, 'limit')) {
            if (!$order) {
                throw new InvalidArgumentException('limit requires at least one sort key in order.');
            }
            if (!is_int($q->limit) || $q->limit < 0) {
                throw new InvalidArgumentException('limit must be a nonnegative integer.');
            }
            $sql .= ' LIMIT ?';
            $params[] = $q->limit;
        }
        return [$sql, $params];
    }
}

