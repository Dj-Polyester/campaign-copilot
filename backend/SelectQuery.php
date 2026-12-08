<?php
declare(strict_types=1);

use Opis\JsonSchema\CompliantValidator;
use Opis\JsonSchema\Errors\ErrorFormatter;

require_once __DIR__ . '/vendor/autoload.php';

final class SelectQuery
{
    private array $params = [];
    private array $aliasReferences = [];
    private array $columnsByTable = [];
    private int $derivedTables = 0;

    /** Use this PostgreSQL connection to check each compiled segment. */
    public function __construct(private PDO $db) {}

    /** Quote a PostgreSQL identifier, escaping embedded double quotes. */
    private static function id(string $name): string
    {
        return '"' . str_replace('"', '""', $name) . '"';
    }

    /** Quote the components of a qualified or unqualified column reference. */
    private static function column(string $name): string
    {
        return implode('.', array_map(self::id(...), explode('.', $name, 2)));
    }

    /**
     * Validate the JSON segment and ask PostgreSQL to plan its parameterized SELECT.
     * @return array{0: string, 1: array} SQL followed by its positional parameter values.
     */
    public function compileSelect(string $json): array
    {
        $doc = json_decode($json, false, 512, JSON_THROW_ON_ERROR);
        static $schema = null, $validator = null;
        $schema ??= json_decode(file_get_contents(__DIR__ . '/segment-query.schema.json'), false, 512, JSON_THROW_ON_ERROR);
        $validator ??= new CompliantValidator();
        $result = $validator->validate($doc, $schema);
        if ($result->hasError()) {
            $details = (new ErrorFormatter())->format($result->error());
            throw new InvalidArgumentException('Segment schema: ' . json_encode($details, JSON_UNESCAPED_UNICODE));
        }

        $this->params = [];
        $this->aliasReferences = [];
        $this->derivedTables = 0;
        $this->columnsByTable = [];
        foreach ($schema->{'$defs'}->columnName->enum as $column) {
            if (str_contains($column, '.')) {
                [$table, $field] = explode('.', $column, 2);
                $this->columnsByTable[$table][] = $field;
            }
        }
        $sql = $this->select($doc);
        // Let the server resolve scopes, types and aggregate ownership using the actual parameters.
        $plan = $this->db->prepare('EXPLAIN ' . $sql);
        $plan->execute($this->params);
        $plan->closeCursor();
        return [$sql, $this->params];
    }

    /** List the fields exposed by a physical table or a derived SELECT for alias resolution. */
    private function sourceFields(string|stdClass $source): array
    {
        if (is_string($source) || isset($source->table)) {
            return $this->columnsByTable[$source->table ?? $source];
        }
        $fields = [];
        foreach ($source->query->select as $item) {
            if ($item === '*') {
                foreach ($this->sources($source->query) as $input) {
                    array_push($fields, ...$this->sourceFields($input));
                }
            } elseif (isset($item->as)) {
                $parts = explode('.', $item->as);
                $fields[] = isset($item->column) ? $item->as : end($parts);
            } elseif (isset($item->count)) {
                $fields[] = 'count';
            } elseif (is_string($item) || isset($item->column) && is_string($item->column)) {
                $parts = explode('.', $item->column ?? $item);
                $fields[] = end($parts);
            }
        }
        return $fields;
    }

    /** List the FROM source followed by each JOIN source in declaration order. */
    private function sources(stdClass $query): array
    {
        $sources = isset($query->from) ? [$query->from] : [];
        foreach ($query->join ?? [] as $join) {
            $sources[] = $join->from;
        }
        return $sources;
    }

    /** Render a table or derived SELECT as a quoted SQL source with its alias. */
    private function source(string|stdClass $source): string
    {
        if (is_string($source)) {
            return 'public.' . self::id($source);
        }
        if (isset($source->table)) {
            return 'public.' . self::id($source->table) . ' AS ' . self::id($source->as);
        }
        $alias = $source->as ?? '__segment_source_' . ++$this->derivedTables;
        return '(' . $this->select($source->query) . ') AS ' . self::id($alias);
    }

    /** Compile one SELECT scope, restoring the enclosing alias bindings when it finishes. */
    private function select(stdClass $query): string
    {
        $outerReferences = $this->aliasReferences;
        foreach ($this->sources($query) as $source) {
            if (isset($source->as)) {
                foreach ($this->sourceFields($source) as $field) {
                    $this->aliasReferences[$source->as . '.' . $field] = self::id($source->as) . '.' . self::id($field);
                }
            }
            if (isset($source->query)) {
                foreach ($this->sourceFields($source) as $field) {
                    $this->aliasReferences[$field] = self::id($field);
                }
            }
        }
        $items = [];
        foreach ($query->select as $item) {
            if ($item === '*') {
                $items[] = '*';
            } elseif (isset($item->column, $item->as)) {
                $items[] = $this->expr($item->column) . ' AS ' . self::id($item->as);
            } else {
                $items[] = $this->expr($item);
            }
        }
        $sql = (($query->distinct ?? false) ? 'SELECT DISTINCT ' : 'SELECT ') . implode(', ', $items);
        if (isset($query->from)) {
            $sql .= ' FROM ' . $this->source($query->from);
        }
        foreach ($query->join ?? [] as $join) {
            $sql .= ' JOIN ' . $this->source($join->from) . ' ON ' . $this->expr($join->on);
        }
        if (isset($query->where)) {
            $sql .= ' WHERE ' . $this->expr($query->where);
        }
        foreach ($query->select as $item) {
            if (isset($item->column, $item->as)) {
                $this->aliasReferences[$item->as] = self::id($item->as);
            }
        }
        $order = [];
        foreach ($query->order ?? [] as $item) {
            $order[] = $this->expr($item->column) . (isset($item->direction) ? ' ' . strtoupper($item->direction) : '');
        }
        if ($order) {
            $sql .= ' ORDER BY ' . implode(', ', $order);
        }
        if (property_exists($query, 'limit')) {
            $sql .= ' LIMIT ' . $this->expr($query->limit);
        }
        $this->aliasReferences = $outerReferences;
        return $sql;
    }

    /** Render a literal and append its bound value when a placeholder is needed. */
    private function literal(mixed $value, bool $inferString = false): string
    {
        if ($value === null) {
            return 'NULL';
        }
        $this->params[] = is_bool($value) ? ($value ? 'true' : 'false') : $value;
        return match (true) {
            is_bool($value) => 'CAST(? AS boolean)',
            is_int($value) => 'CAST(? AS bigint)',
            is_float($value) => 'CAST(? AS numeric)',
            $inferString => '?',
            default => 'CAST(? AS text)',
        };
    }

    /** Compile a segment expression, treating a bare string on the right of a comparison as a literal. */
    private function expr(mixed $value, bool $operand = false): string
    {
        if (!$value instanceof stdClass) {
            return !$operand && is_string($value) ? self::column($value) : $this->literal($value, $operand);
        }
        if (isset($value->op)) {
            return '(' . $this->expr($value->column) . ' ' . strtoupper($value->op) . ' '
                . $this->expr($value->value, true) . ')';
        }
        foreach (['and', 'or'] as $key) {
            if (isset($value->$key)) {
                // Compile every operand in order so all bound values match their placeholders.
                $conditions = array_map($this->expr(...), $value->$key);
                return '(' . implode(' ' . strtoupper($key) . ' ', $conditions) . ')';
            }
        }
        if (isset($value->not)) {
            return '(NOT ' . $this->expr($value->not) . ')';
        }
        if (isset($value->query)) {
            return '(' . $this->select($value->query) . ')';
        }
        if (isset($value->count)) {
            $arg = $value->count;
            if ($arg === '*') {
                return 'COUNT(*)';
            }
            if (isset($arg->distinct)) {
                return 'COUNT(DISTINCT ' . $this->expr($arg->distinct) . ')';
            }
            return 'COUNT(' . $this->expr($arg) . ')';
        }
        if (isset($value->column)) {
            return self::column($value->column);
        }
        if (isset($value->as)) {
            return $this->aliasReferences[$value->as]
                ?? throw new InvalidArgumentException('Undeclared alias reference: ' . $value->as);
        }
        return $this->literal($value->value, $operand);
    }
}
