\set ON_ERROR_STOP on
BEGIN;

-- Test the freshly seeded database, not the developer's existing data.
DO $$
DECLARE
    invalid_cities text;
BEGIN
    IF (SELECT count(*) FROM users) <> 5000 OR
       (SELECT count(*) FROM products) <> 100 OR
       (SELECT count(*) FROM user_events) <> 10000 OR
       (SELECT count(*) FROM campaigns) <> 100 THEN
        RAISE EXCEPTION 'Unexpected seed row counts';
    END IF;
    RAISE NOTICE 'PASS: seed row counts';

    IF (SELECT count(DISTINCT product_type) FROM products) <> 11 THEN
        RAISE EXCEPTION 'Expected 11 product categories';
    END IF;
    RAISE NOTICE 'PASS: product category count';

    IF (SELECT count(*) FROM user_events WHERE event_type = 'product_viewed') <> 5000 OR
       (SELECT count(*) FROM user_events WHERE event_type = 'cart_added') <> 3500 OR
       (SELECT count(*) FROM user_events WHERE event_type = 'purchase_completed') <> 1500 THEN
        RAISE EXCEPTION 'Unexpected event distribution';
    END IF;
    RAISE NOTICE 'PASS: event distribution';
-- check if there exists an entry such that it doesnt have any entry coming before it in the chain
    IF EXISTS (
        SELECT 1 FROM user_events e
        WHERE e.event_type IN ('cart_added', 'purchase_completed')
          AND NOT EXISTS (
              SELECT 1 FROM user_events previous
              WHERE previous.transaction_id = e.transaction_id
                AND previous.user_id = e.user_id
                AND previous.product_id = e.product_id
                AND previous.event_type = CASE e.event_type
                    WHEN 'cart_added' THEN 'product_viewed' ELSE 'cart_added' END
                AND previous.occurred_at < e.occurred_at
          )
    ) THEN
        RAISE EXCEPTION 'Invalid event chain';
    END IF;
    IF EXISTS (
        SELECT 1 FROM user_events
        GROUP BY transaction_id, event_type HAVING count(*) > 1
    ) THEN
        RAISE EXCEPTION 'Duplicate event in transaction';
    END IF;
    RAISE NOTICE 'PASS: event chains and transaction uniqueness';

    IF EXISTS (
        SELECT 1 FROM user_events e JOIN users u ON u.id = e.user_id
        WHERE e.occurred_at < u.created_at OR e.occurred_at > CURRENT_TIMESTAMP
    ) THEN
        RAISE EXCEPTION 'Invalid event date';
    END IF;
    RAISE NOTICE 'PASS: event dates';

    -- Each user behavior group must contain at least one user.
    IF NOT EXISTS (
        SELECT 1 FROM users u
        WHERE NOT EXISTS (
            SELECT 1 FROM user_events e WHERE e.user_id = u.id
        )
    ) OR NOT EXISTS (
        SELECT 1 FROM user_events GROUP BY user_id
        HAVING bool_or(event_type = 'product_viewed')
           AND NOT bool_or(event_type = 'cart_added')
    ) OR NOT EXISTS (
        SELECT 1 FROM user_events GROUP BY user_id
        HAVING bool_or(event_type = 'cart_added')
           AND NOT bool_or(event_type = 'purchase_completed')
    ) OR NOT EXISTS (
        SELECT 1 FROM user_events WHERE event_type = 'purchase_completed'
    ) THEN
        RAISE EXCEPTION 'Missing expected user behavior group';
    END IF;
    RAISE NOTICE 'PASS: user behavior groups';

    IF NOT EXISTS (
        SELECT 1 FROM user_events WHERE event_type = 'purchase_completed'
        GROUP BY user_id, product_id HAVING count(DISTINCT transaction_id) > 1
    ) THEN
        RAISE EXCEPTION 'No repeat purchase of the same product';
    END IF;
    RAISE NOTICE 'PASS: repeated purchases';

    -- Each negative insert must be rejected by the relevant constraint.
    -- Nested exception blocks roll back failed inserts. Explicit IDs avoid
    -- advancing identity sequences, even if run manually on a seeded DB.
    BEGIN
        INSERT INTO products (id, product_name, product_type)
        VALUES (-1, 'Test Product', 'invalid_category');
        RAISE EXCEPTION 'Product category CHECK did not reject invalid value';
    EXCEPTION WHEN check_violation THEN
        RAISE NOTICE 'PASS: product category CHECK';
    END;

    BEGIN
        INSERT INTO user_events (id, transaction_id, user_id, product_id, event_type, occurred_at)
        VALUES (-1, gen_random_uuid(), 1, 1, 'invalid_event', CURRENT_TIMESTAMP);
        RAISE EXCEPTION 'Event type CHECK did not reject invalid value';
    EXCEPTION WHEN check_violation THEN
        RAISE NOTICE 'PASS: event type CHECK';
    END;

    BEGIN
        INSERT INTO user_events (id, transaction_id, user_id, product_id, event_type, occurred_at)
        VALUES (-1, gen_random_uuid(), -1, 1, 'product_viewed', CURRENT_TIMESTAMP);
        RAISE EXCEPTION 'User foreign key did not reject invalid value';
    EXCEPTION WHEN foreign_key_violation THEN
        RAISE NOTICE 'PASS: user foreign key';
    END;

    BEGIN
        INSERT INTO user_events (id, transaction_id, user_id, product_id, event_type, occurred_at)
        VALUES (-1, gen_random_uuid(), 1, -1, 'product_viewed', CURRENT_TIMESTAMP);
        RAISE EXCEPTION 'Product foreign key did not reject invalid value';
    EXCEPTION WHEN foreign_key_violation THEN
        RAISE NOTICE 'PASS: product foreign key';
    END;

    BEGIN
        INSERT INTO user_events (id, transaction_id, user_id, product_id, event_type, occurred_at)
        SELECT -1, transaction_id, user_id, product_id, event_type, occurred_at
        FROM user_events LIMIT 1;
        RAISE EXCEPTION 'Transaction/event UNIQUE did not reject duplicate';
    EXCEPTION WHEN unique_violation THEN
        RAISE NOTICE 'PASS: transaction/event UNIQUE';
    END;

    BEGIN
        INSERT INTO users (id, first_name, last_name, email, city)
        SELECT -1, 'Test', 'User', email, city FROM users WHERE email IS NOT NULL LIMIT 1;
        RAISE EXCEPTION 'Email UNIQUE did not reject duplicate';
    EXCEPTION WHEN unique_violation THEN
        RAISE NOTICE 'PASS: email UNIQUE';
    END;

    BEGIN
        INSERT INTO users (id, first_name, last_name, phone, city)
        SELECT -1, 'Test', 'User', phone, city FROM users WHERE phone IS NOT NULL LIMIT 1;
        RAISE EXCEPTION 'Phone UNIQUE did not reject duplicate';
    EXCEPTION WHEN unique_violation THEN
        RAISE NOTICE 'PASS: phone UNIQUE';
    END;

    BEGIN
        INSERT INTO products (id, product_name, product_type)
        VALUES (-1, NULL, 'stationery');
        RAISE EXCEPTION 'NOT NULL did not reject invalid value';
    EXCEPTION WHEN not_null_violation THEN
        RAISE NOTICE 'PASS: product name NOT NULL';
    END;

    -- A useful seed should contain both allowed and denied users for each
    -- channel in every city. This is a seed quality test, not a schema rule.
    SELECT string_agg(city, ', ' ORDER BY city) INTO invalid_cities
    FROM (
        SELECT city FROM users GROUP BY city
        HAVING NOT bool_or(sms_consent) OR bool_and(sms_consent)
            OR NOT bool_or(email_consent) OR bool_and(email_consent)
    ) cities;
    IF invalid_cities IS NOT NULL THEN
        RAISE EXCEPTION 'Consent distribution: missing allowed/denied users in cities: %', invalid_cities;
    END IF;
    RAISE NOTICE 'PASS: mixed channel consent in every city';
END $$;

ROLLBACK;
\echo All database tests passed.
