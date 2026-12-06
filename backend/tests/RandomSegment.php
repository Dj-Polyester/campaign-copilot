<?php
declare(strict_types=1);

// Metadata and values come from the same isolated PostgreSQL fixture used by the compiler.
final class RandomSegment
{
    // Group fixture rows by table; each row uses qualified keys such as users.id.
    public array $rows = [];
    // Map each qualified column name to its PostgreSQL type.
    public array $types = [];
    // Keep non-null fixture values per column for literal comparisons.
    private array $samples = [];
    // Index foreign-key column pairs by the two tables they connect.
    private array $relations = [];

    public function __construct(PDO $db)
    {
        $columns = $db->query(<<<'SQL'
            SELECT c.table_name, c.column_name, c.udt_name
            FROM information_schema.columns c JOIN information_schema.tables t USING (table_schema, table_name)
            WHERE c.table_schema = 'public' AND t.table_type = 'BASE TABLE'
            ORDER BY c.table_name, c.ordinal_position
            SQL);
        foreach ($columns as $col) {
            $table = $col['table_name'];
            $this->rows[$table] = [];
            $this->types[$table . '.' . $col['column_name']] = $col['udt_name'];
        }
        foreach (array_keys($this->rows) as $table) {
            $quoted = '"' . str_replace('"', '""', $table) . '"';
            foreach ($db->query("SELECT * FROM public.$quoted ORDER BY 1", PDO::FETCH_ASSOC) as $record) {
                $row = [];
                foreach ($record as $name => $value) {
                    $key = "$table.$name";
                    $row[$key] = $value;
                    if ($value !== null) {
                        $this->samples[$key][] = $value;
                    }
                }
                $this->rows[$table][] = $row;
            }
        }
        $keys = $db->query(<<<'SQL'
            SELECT t.relname AS src, a.attname AS src_col, r.relname AS dst, b.attname AS dst_col
            FROM pg_constraint k
            JOIN pg_class t ON t.oid = k.conrelid JOIN pg_class r ON r.oid = k.confrelid
            JOIN pg_attribute a ON a.attrelid = t.oid AND a.attnum = k.conkey[1]
            JOIN pg_attribute b ON b.attrelid = r.oid AND b.attnum = k.confkey[1]
            WHERE k.contype = 'f' AND cardinality(k.conkey) = 1
              AND t.relnamespace = 'public'::regnamespace AND r.relnamespace = 'public'::regnamespace
            ORDER BY src, dst, src_col
            SQL);
        foreach ($keys as $key) {
            $a = $key['src'];
            $b = $key['dst'];
            $pair = [$a . '.' . $key['src_col'], $b . '.' . $key['dst_col']];
            $this->relations[$a][$b][] = $pair;
            $this->relations[$b][$a][] = $pair;
        }
    }

    private function columns(array $tables): array
    {
        return array_keys(array_filter($this->types, fn($name) =>
            in_array(explode('.', $name, 2)[0], $tables, true), ARRAY_FILTER_USE_KEY));
    }

    private function leaf(array $scope): array
    {
        $columns = $this->columns($scope);
        $left = pick($columns);
        $type = $this->types[$left];
        $text = in_array($type, ['text', 'varchar'], true);
        $op = pick($text ? ['=', '<', '>', 'ilike'] : ['=', '<', '>']);
        // The right operand can reference another visible column with a compatible type.
        $peers = array_values(array_filter($columns, fn($c) => $text
            ? in_array($this->types[$c], ['text', 'varchar'], true)
            : $this->types[$c] === $type));
        if (empty($this->samples[$left]) || coin()) {
            $value = ['column' => pick($peers)];
        } else {
            $value = pick($this->samples[$left]);
            if ($op === 'ilike') {
                $chars = preg_split('//u', $value, -1, PREG_SPLIT_NO_EMPTY);
                $start = mt_rand(0, count($chars));
                $piece = implode('', array_slice($chars, $start, mt_rand(0, count($chars) - $start)));
                $value = pick(['%', '_', '']) . $piece . pick(['%', '_', '']);
            }
        }
        return ['column' => $left, 'op' => $op, 'value' => $value];
    }

    // Scope determines which columns are visible. Root is the FROM table used to correlate a count.
    private function predicate(array $scope, string $root, int $depth): array
    {
        if (!branch($depth)) {
            return $this->leaf($scope);
        }
        $ops = ['and', 'or', 'not'];
        if (!empty($this->relations[$root])) {
            $ops[] = 'query';
        }
        $op = pick($ops);
        if ($op === 'not') {
            return ['not' => $this->predicate($scope, $root, $depth + 1)];
        }
        if ($op !== 'query') {
            return [$op => [$this->predicate($scope, $root, $depth + 1), $this->predicate($scope, $root, $depth + 1)]];
        }
        $from = pick(array_keys($this->relations[$root]));
        $pair = pick($this->relations[$root][$from]);
        if (coin()) {
            $pair = array_reverse($pair);
        }
        $link = ['column' => $pair[0], 'op' => '=', 'value' => ['column' => $pair[1]]];
        // Start a separate scope for the count so its joins do not expand the parent query.
        $inner = [$from];
        $query = ['select' => ['count' => '*'], 'from' => $from, 'where' => $link];
        $this->joins($query, $inner, $depth + 1, [$root]);
        if (branch($depth + 1)) {
            $query['select']['count'] = ['distinct' => pick($this->columns($inner))];
        }
        if (branch($depth + 1)) {
            $query['where'] = ['and' => [$link, $this->predicate([...$inner, $root], $from, $depth + 2)]];
        }
        return ['query' => $query, 'op' => pick(['=', '<', '>']), 'value' => mt_rand(0, count($this->rows[$from]))];
    }

    // Append joins to the caller’s query and local table list by reference.
    private function joins(array &$query, array &$local, int $depth, array $outer = []): void
    {
        while (branch($depth)) {
            $tables = array_values(array_diff(array_keys($this->rows), $local, $outer));
            if (!$tables) {
                break;
            }
            $table = pick($tables);
            // Expose the new table before generating its ON condition.
            $local[] = $table;
            $depth++;
            $query['join'][] = ['table' => $table, 'on' => $this->predicate([...$outer, ...$local], $query['from'], $depth)];
        }
    }

    public function generate(): array
    {
        $columns = [];
        foreach (['phone', 'email', 'sms_consent', 'email_consent', 'id'] as $field) {
            $name = "users.$field";
            $columns[] = branch(0) ? ['column' => $name, 'as' => $field . '_' . mt_rand(1, 9999)] : $name;
        }
        $query = ['from' => 'users', 'select' => $columns];
        // Start with users alone; joins extend this scope before WHERE and ORDER are generated.
        $scope = ['users'];
        $this->joins($query, $scope, 0);
        if (branch(0)) {
            $query['where'] = $this->predicate($scope, 'users', 0);
        }
        if (branch(0)) {
            $candidates = $this->columns($scope);
            $order = [];
            $depth = 1;
            do {
                $key = pick($candidates);
                $order[$key] = ['column' => $key, 'direction' => pick(['asc', 'desc'])];
                $candidates = array_values(array_diff($candidates, [$key]));
            } while ($candidates && branch($depth++));
            // Equal sort keys from different users must have a reproducible order.
            $order['users.id'] ??= ['column' => 'users.id', 'direction' => pick(['asc', 'desc'])];
            $query['order'] = array_values($order);
            if (branch(1)) {
                $query['limit'] = mt_rand(0, 2 * count($this->rows['users']));
            }
        }
        return $query;
    }
}
