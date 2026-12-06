INSERT INTO users (id, first_name, last_name, city, phone, email) VALUES
    (101, 'Ada', 'Ak', 'İstanbul', '+12025550101', 'user101@example.test'),
    (102, 'Can', 'Ay', 'Ankara', '+12025550102', 'user102@example.test'),
    (103, 'Ece', 'Öz', 'İstanbul', '+12025550103', 'user103@example.test'),
    (104, 'Mert', 'Er', 'İzmir', '+12025550104', 'user104@example.test'),
    (105, 'Deniz', 'Akın', 'İstanbul', '+12025550105', 'user105@example.test'),
    (106, 'Oya', 'Gül', 'Bursa', '+12025550106', 'user106@example.test'),
    (107, 'Bora', 'Kaya', 'Ankara', '+12025550107', 'user107@example.test'),
    (108, 'Ela', 'Aydın', 'İstanbul', '+12025550108', 'user108@example.test'),
    (109, 'Ali', 'Dal', 'İzmir', '+12025550109', 'user109@example.test'),
    (110, 'Nil', 'Soy', 'İstanbul', '+12025550110', 'user110@example.test');

-- Cover all four permission combinations in the random-query fixture.
UPDATE users SET sms_consent = id % 2 = 1, email_consent = id % 4 IN (1, 2);

INSERT INTO products (id, product_name, product_type)
VALUES
    (201, 'Kalem', 'stationery'),
    (202, 'Ayakkabı', 'footwear'),
    (203, 'Kulaklık', 'consumer_electronics'),
    (204, 'Gömlek', 'clothing'),
    (205, 'Tava', 'kitchenware'),
    (206, 'Havlu', 'home_textiles'),
    (207, 'Kahve', 'food_and_beverages'),
    (208, 'Sandalye', 'furniture'),
    (209, 'Top', 'sports_equipment'),
    (210, 'Tarak', 'personal_care');

-- Ada has two events, Can has one, Ece has none.
INSERT INTO user_events (transaction_id, user_id, product_id, event_type, occurred_at) VALUES
    ('00000000-0000-0000-0000-000000000001', 101, 201, 'product_viewed', '2025-01-01 09:00Z'),
    ('00000000-0000-0000-0000-000000000001', 101, 201, 'cart_added', '2025-01-01 09:01Z'),
    ('00000000-0000-0000-0000-000000000002', 102, 201, 'product_viewed', '2025-01-02 09:00Z'),
    ('00000000-0000-0000-0000-000000000003', 104, 202, 'product_viewed', '2025-01-03 10:00Z'),
    ('00000000-0000-0000-0000-000000000003', 104, 202, 'purchase_completed', '2025-01-03 10:05Z'),
    ('00000000-0000-0000-0000-000000000004', 105, 203, 'product_viewed', '2025-01-04 11:00Z'),
    ('00000000-0000-0000-0000-000000000004', 105, 203, 'cart_added', '2025-01-04 11:01Z'),
    ('00000000-0000-0000-0000-000000000004', 105, 203, 'purchase_completed', '2025-01-04 11:02Z'),
    ('00000000-0000-0000-0000-000000000005', 106, 204, 'cart_added', '2025-01-05 12:00Z'),
    ('00000000-0000-0000-0000-000000000006', 107, 205, 'purchase_completed', '2025-01-06 13:00Z'),
    ('00000000-0000-0000-0000-000000000007', 108, 209, 'product_viewed', '2025-01-07 14:00Z'),
    ('00000000-0000-0000-0000-000000000008', 109, 207, 'product_viewed', '2025-01-08 15:00Z');

INSERT INTO campaigns (brief) VALUES
    ('Kırtasiye ürünlerini tanıt'), ('Ayakkabı indirimini duyur'),
    ('Elektronik ürünleri tanıt'), ('Yeni giyim koleksiyonunu duyur'),
    ('Mutfak ürünlerini tanıt'), ('Ev tekstili kampanyasını duyur'),
    ('Kahve çeşitlerini tanıt'), ('Mobilya indirimini duyur'),
    ('Spor ürünlerini tanıt'), ('Kişisel bakım ürünlerini tanıt');

-- Keep sampled timestamps reproducible when rebuilding this fixture with the same seed.
UPDATE users SET created_at = TIMESTAMPTZ '2025-01-01 00:00Z' + id * INTERVAL '1 minute';
UPDATE campaigns SET created_at = TIMESTAMPTZ '2025-01-02 00:00Z' + id * INTERVAL '1 day',
    updated_at = TIMESTAMPTZ '2025-02-02 00:00Z' + id * INTERVAL '1 day';
