-- 5,000,000 users, 10,000,000 addresses and 1,000 groups for the user benchmarks (sprint 11). Each user has
-- two addresses and a main group; each second user has a second group. The public ID of the user i is the
-- MD5 text of i. Test data only: the users have no password.
INSERT INTO user_groups (group_key, name)
SELECT 'bench-' || i, 'Group ' || i FROM generate_series(1, 1000) AS i;

INSERT INTO user_users
    (public_id, external_id, email, first_name, last_name, company, vat_id, price_list, active, created_at, updated_at)
SELECT md5(i::text), 'BENCH-' || i, 'bench-' || i || '@example.com', 'First ' || i, 'Last ' || i,
       CASE WHEN i % 10 = 0 THEN 'Company ' || i END, NULL, CASE WHEN i % 10 = 0 THEN 'wholesale' END, TRUE,
       timestamp '2026-01-01 00:00:00' + i * interval '1 second',
       timestamp '2026-01-01 00:00:00' + i * interval '1 second'
FROM generate_series(1, 5000000) AS i;

INSERT INTO user_addresses
    (user_id, address_key, first_name, last_name, company, street, street_2, postal_code, city, region, country,
     phone, vat_id, default_billing, default_shipping)
SELECT u.id, k.address_key, u.first_name, u.last_name, u.company, 'Street ' || u.id, NULL,
       lpad((u.id % 100000)::text, 5, '0'), 'City ' || (u.id % 5000), NULL, 'DE', NULL, NULL,
       k.address_key = 'home', k.address_key = 'work'
FROM user_users u CROSS JOIN (VALUES ('home'), ('work')) AS k (address_key)
WHERE u.external_id LIKE 'BENCH-%';

INSERT INTO user_group_members (user_id, group_id, is_main)
SELECT u.id, g.id, TRUE FROM user_users u
JOIN user_groups g ON g.group_key = 'bench-' || (u.id % 1000 + 1)
WHERE u.external_id LIKE 'BENCH-%';

INSERT INTO user_group_members (user_id, group_id, is_main)
SELECT u.id, g.id, FALSE FROM user_users u
JOIN user_groups g ON g.group_key = 'bench-' || ((u.id + 500) % 1000 + 1)
WHERE u.external_id LIKE 'BENCH-%' AND u.id % 2 = 0;

-- A bulk load leaves the tables without statistics until the next automatic analysis. An installation in
-- operation has them.
ANALYZE user_users;
ANALYZE user_addresses;
ANALYZE user_groups;
ANALYZE user_group_members;

SELECT 'seeded users: ' || COUNT(*) FROM user_users WHERE external_id LIKE 'BENCH-%';
SELECT 'seeded addresses: ' || COUNT(*) FROM user_addresses;
SELECT 'seeded groups: ' || COUNT(*) FROM user_groups WHERE group_key LIKE 'bench-%';
SELECT 'seeded memberships: ' || COUNT(*) FROM user_group_members;
