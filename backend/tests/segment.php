<?php
declare(strict_types=1);
require_once __DIR__ . '/support.php';

/** Check valid and invalid segment shapes against the compiler and the PostgreSQL test database. */
function checkPostgresSegments(PDO $db, SelectQuery $compiler): void
{
    $base = ['from' => 'users', 'select' => [
        'users.id', 'users.first_name', 'users.last_name', 'users.phone', 'users.email',
        'users.sms_consent', 'users.email_consent',
    ]];
    /** Wrap a fixture projection in a scalar subquery over user events. */
    $sub = static fn($item, array $clauses = []) =>
        ['query' => ['select' => [$item], 'from' => 'user_events'] + $clauses];
    /** Build a comparison node for a segment test case. */
    $compare = static fn($lhs, $rhs = 0, $op = '>') => ['column' => $lhs, 'op' => $op, 'value' => $rhs];
    $count = ['count' => '*'];
    $linked = $sub($count, ['where' => $compare('user_events.user_id', ['column' => 'users.id'], '=')]);
    $valid = [
        ['where' => ['query' => ['select' => ['users.sms_consent']]]],
        ['where' => $compare(['query' => ['select' => ['users.email']]], '%', 'ilike')],
        ['where' => $compare(['query' => ['select' => [['value' => 1]], 'limit' => 'users.id']])],
        ['limit' => ['query' => ['select' => [$count], 'from' => 'products']]],
        ['where' => $compare(['query' => ['select' => ['*'], 'from' => ['query' => ['select' => [['value' => 1]]]]]])],
        [], ['where' => $compare($linked)], ['limit' => null], ['limit' => 2],
        ['order' => [['column' => 'users.id']]],
        ['where' => ['and' => [$compare('users.city', 'A%', 'ilike'), ['not' => ['column' => 'users.sms_consent']]]]],
        ['where' => $compare($sub(['count' => ['distinct' => 'user_events.product_id']]))],
        ['where' => $compare($sub(['count' => $sub($count)]))],
        ['join' => [['from' => ['table' => 'user_events', 'as' => 'e'],
            'on' => $compare('users.id', ['as' => 'e.user_id'], '=')]]],
        ['where' => $compare(['query' => ['select' => [['as' => 'q.n']], 'from' => [
            'query' => ['select' => [['column' => $count, 'as' => 'n']], 'from' => 'products'], 'as' => 'q',
        ]]])],
    ];
    $invalid = [
        ['where' => $compare(['count' => $count])], ['where' => $compare($sub(['count' => $count]))],
        ['where' => $compare('users.id', 'abc', 'ilike')], ['where' => ['column' => 'users.city']],
        ['where' => $compare('products.id')], ['where' => $compare('users.fake')],
        ['where' => $compare(['as' => 'ghost'])],
        ['where' => $compare(['query' => ['select' => ['products.id', 'products.id'], 'from' => 'products']])],
        ['distinct' => true, 'order' => [['column' => 'users.city']]],
        ['where' => $compare($sub('user_events.id', ['order' => [['column' => $count]]]))],
        ['join' => [['from' => 'products', 'on' => $compare($count)]]],
        ['limit' => ['column' => 'users.id']], ['limit' => ['value' => -1]],
        ['join' => [['from' => 'products', 'on' => $compare('id')]]],
    ];
    // These errors must be caught by the schema before PostgreSQL plans the SQL.
    $schemaInvalid = [
        ['query' => $base],
        ['where' => ['and' => [$compare('users.id')]]],
        ['where' => ['or' => []]],
        ['where' => ['not' => ['column' => 'users.city']]],
        ['where' => $sub($count)],
        ['where' => $compare($linked, true)],
        ['where' => $compare('users.created_at', ['column' => 'users.id'])],
        ['distinct' => true, 'order' => [['column' => 'users.city']]],
        ['where' => $compare($sub($count), '%', 'ilike')],
        ['where' => $compare('users.city', 1, 'ilike')],
        ['join' => [['from' => 'products', 'on' => ['column' => 'products.id']]]],
        ['order' => [['column' => $count]]],
        ['limit' => $compare('users.id')], ['limit' => 'users.id'],
        ['limit' => ['query' => ['select' => [['column' => $compare('users.id'), 'as' => 'flag']]]]],
        ['where' => $compare(['query' => ['select' => ['*']]])],
        ['where' => $compare(['query' => ['select' => ['*'], 'from' => 'products']])],
    ];
    // Later operands must change the actual recipients for both WHERE and JOIN predicates.
    $recipientCases = [
        [['where' => ['and' => [$compare('users.id', 100), $compare('users.id', 105, '<'),
            $compare('users.city', 'İstanbul', '='), $compare('users.id', 101)]]], [103]],
        [['distinct' => true, 'join' => [['from' => 'products', 'on' => ['or' => [
            $compare('users.id', 101, '='), $compare('users.id', 102, '='), $compare('users.id', 103, '='),
        ]]]]], [101, 102, 103]],
    ];
    // Count completed cases, including expected rejections, even when a later case fails.
    $total = count($schemaInvalid) + count($valid) + count($invalid) + count($recipientCases);
    $passed = 0;
    register_shutdown_function(static function () use (&$passed, $total): void {
        echo "Segment sorguları: $passed/$total\n";
    });
    foreach ($schemaInvalid as $clauses) {
        $json = json_encode($base + $clauses, JSON_THROW_ON_ERROR);
        try {
            $compiler->compileSelect($json);
        } catch (InvalidArgumentException $e) {
            if (str_starts_with($e->getMessage(), 'Segment schema:')) {
                $passed++;
                continue;
            }
            throw $e;
        }
        throw new RuntimeException('Invalid segment passed schema validation: ' . $json);
    }
    foreach ($valid as $clauses) {
        [$sql, $params] = $compiler->compileSelect(json_encode($base + $clauses, JSON_THROW_ON_ERROR));
        $stmt = $db->prepare($sql);
        $stmt->execute($params);
        $stmt->closeCursor();
        $passed++;
    }
    foreach ($recipientCases as [$clauses, $expectedIds]) {
        [$sql, $params] = $compiler->compileSelect(json_encode($base + $clauses, JSON_THROW_ON_ERROR));
        $stmt = $db->prepare($sql);
        $stmt->execute($params);
        $ids = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
        sort($ids);
        if ($ids !== $expectedIds) throw new RuntimeException('Logical operands selected unexpected recipients');
        $passed++;
    }
    foreach ($invalid as $clauses) {
        $json = json_encode($base + $clauses, JSON_THROW_ON_ERROR);
        try {
            $compiler->compileSelect($json);
        } catch (InvalidArgumentException $e) {
            $passed++;
            continue;
        } catch (PDOException $e) {
            if (str_starts_with((string)$e->getCode(), '42')) {
                $passed++;
                continue;
            }
            throw $e;
        }
        throw new RuntimeException('Invalid segment compiled: ' . $json);
    }
}

checkPostgresSegments($db, new SelectQuery($db));
api('drafts', ['brief' => 'invalid segment'], 422);
