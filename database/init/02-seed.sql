\set ON_ERROR_STOP on
BEGIN;

-- All people and contact details are synthetic. .test is reserved for testing;
-- the phone numbers intentionally use a non-routable Turkish number pattern.
INSERT INTO users (first_name, last_name, email, phone, city, sms_consent, email_consent, created_at)
SELECT
    (ARRAY['Deniz','Ece','Mert','Zeynep','Ali','Elif','Can','Selin','Arda','Duru','Emre','Sude','Eren','Ada','Burak','Defne','Kerem','Aslı','Bora','İrem'])[((i * 7) % 20) + 1],
    (ARRAY['Yılmaz','Kaya','Demir','Çelik','Şahin','Yıldız','Aydın','Öztürk','Arslan','Doğan','Kılıç','Aslan','Koç','Kurt','Özdemir','Polat','Güneş','Akın','Özer'])[((i * 11) % 19) + 1],
    'user' || i || '@example.test',
    '+90000' || lpad(i::text, 7, '0'),
    (ARRAY['İstanbul','Ankara','İzmir','Bursa','Antalya','Adana','Konya','Eskişehir','Gaziantep','Samsun'])[(floor(random() * 10)::integer) + 1],
    i % 5 NOT IN (0, 1),
    i % 7 NOT IN (0, 1, 2),
    CURRENT_TIMESTAMP - (120 + i % 245) * INTERVAL '1 day'
FROM generate_series(1, 5000) AS s(i)
ORDER BY i;

INSERT INTO products (product_type, product_name)
SELECT category, item
FROM (VALUES
    (1, 'consumer_electronics', ARRAY['Smartphone','Laptop','Tablet','Wireless Headphones','Bluetooth Speaker','Monitor','Keyboard','Printer','Television','Calculator']),
    (2, 'home_appliances', ARRAY['Robot Vacuum','Refrigerator','Washing Machine','Iron','Electric Kettle','Coffee Maker','Blender','Microwave Oven','Dishwasher']),
    (3, 'clothing', ARRAY['T-Shirt','Jeans','Sweatshirt','Hoodie','Jacket','Shirt','Dress','Trousers','Sports Leggings']),
    (4, 'footwear', ARRAY['Running Shoes','Sneakers','Boots','Sandals','Loafers','Slippers','Hiking Shoes','Tennis Shoes','Formal Shoes']),
    (5, 'furniture', ARRAY['Dining Table','Dining Chair','Sofa','Bookshelf','Office Desk','Office Chair','Wardrobe','Bed Frame','Coffee Table']),
    (6, 'kitchenware', ARRAY['Frying Pan','Cooking Pot','Cutting Board','Kitchen Knife','Dinner Plate','Mug','Food Container','Fork Set','Mixing Bowl']),
    (7, 'home_textiles', ARRAY['Curtains','Bed Linen','Bath Towel','Blanket','Cushion Cover','Rug','Tablecloth','Pillowcase','Duvet Cover']),
    (8, 'food_and_beverages', ARRAY['Pasta','Rice','Ground Coffee','Black Tea','Olive Oil','Chocolate','Orange Juice','Lentils','Oats']),
    (9, 'personal_care', ARRAY['Moisturizer','Shampoo','Conditioner','Soap','Sunscreen','Lip Balm','Hand Cream','Perfume','Toothpaste']),
    (10, 'sports_equipment', ARRAY['Yoga Mat','Dumbbell','Resistance Band','Football','Basketball','Tennis Racket','Jump Rope','Exercise Ball','Kettlebell']),
    (11, 'stationery', ARRAY['Ballpoint Pen','Pencil','Notebook','Eraser','Ruler','Binder','Highlighter','Drawing Paper','Stapler'])
) AS p(category_order, category, items)
CROSS JOIN LATERAL unnest(items) WITH ORDINALITY AS t(item, item_order)
ORDER BY category_order, item_order;

-- 4,000 users have an initial view. 1,000 have no events.
-- An additional 1,000 independent journeys create repeat/mixed behavior.
-- 5,000 viewed, 3,500 added, 1,500 purchased = 10,000 events.
WITH journeys AS (
    SELECT i AS journey_id, i AS user_id,
           ((i * 37 + i / 10) % 100) + 1 AS product_id,
           CASE WHEN i >= 3801 THEN 3 WHEN i >= 2001 THEN 2 ELSE 1 END AS stages
    FROM generate_series(1001, 5000) AS g(i)
    UNION ALL
    SELECT 5000 + i AS journey_id, i AS user_id,
           ((i * 37 + i / 10) % 100) + 1 AS product_id,
           CASE WHEN i BETWEEN 3801 AND 4100 THEN 3
                WHEN i BETWEEN 4101 AND 4300 THEN 2 ELSE 1 END AS stages
    FROM generate_series(1, 5000) AS g(i)
    WHERE i BETWEEN 1001 AND 1500 OR i BETWEEN 3801 AND 4300
), dated_journeys AS (
    SELECT *, md5('insider-one-journey-' || journey_id)::uuid AS tx,
           CURRENT_TIMESTAMP - (1 + (journey_id * 13) % 90) * INTERVAL '1 day'
                             - ((journey_id * 7) % 20) * INTERVAL '1 hour' AS viewed_at
    FROM journeys
)
INSERT INTO user_events (transaction_id, user_id, product_id, event_type, occurred_at)
SELECT j.tx, j.user_id, j.product_id, e.event_type,
       j.viewed_at + (e.stage - 1) * INTERVAL '1 hour'
FROM dated_journeys j
CROSS JOIN (VALUES (1, 'product_viewed'), (2, 'cart_added'), (3, 'purchase_completed')) AS e(stage, event_type)
WHERE e.stage <= j.stages
ORDER BY j.journey_id, e.stage;

-- Sample briefs and illustrative rules, not actual Claude responses.
-- The exact segment JSON contract will be finalized during Step 1.
WITH samples AS (
    SELECT i, (ARRAY['İstanbul','Ankara','İzmir','Bursa','Antalya','Adana','Konya','Eskişehir','Gaziantep','Samsun'])[((i - 1) % 10) + 1] AS city,
           (ARRAY[3,7,14,21,30,40,45,60,75,90])[((i - 1) / 10) + 1] AS days
    FROM generate_series(1, 100) AS g(i)
)
INSERT INTO campaigns (brief, segment_rule, created_at, updated_at)
SELECT format('Son %s günde sepete ürün ekleyip alışveriş yapmayan %s şehrindeki kullanıcılara %%30 indirim hatırlatması gönder. Samimi ama kısa olsun.', days, city),
       jsonb_build_object('city', city, 'cart_added_last_days', days, 'no_purchase_last_days', days),
       CURRENT_TIMESTAMP - (i % 30) * INTERVAL '1 day',
       CURRENT_TIMESTAMP - (i % 30) * INTERVAL '1 day'
FROM samples ORDER BY i;

-- Fail initialization rather than silently seed invalid data.
DO $$
BEGIN
    IF (SELECT count(*) FROM users) <> 5000 OR
       (SELECT count(*) FROM products) <> 100 OR
       (SELECT count(*) FROM user_events) <> 10000 OR
       (SELECT count(*) FROM campaigns) <> 100 THEN
        RAISE EXCEPTION 'Unexpected seed row counts';
    END IF;
    IF EXISTS (
        SELECT 1 FROM user_events e
        WHERE e.event_type IN ('cart_added','purchase_completed')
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
        SELECT 1 FROM user_events e JOIN users u ON u.id = e.user_id
        WHERE e.occurred_at < u.created_at OR e.occurred_at > CURRENT_TIMESTAMP
    ) THEN
        RAISE EXCEPTION 'Invalid event date';
    END IF;
END $$;

COMMIT;
