-- 5,000,000 users, 10,000,000 addresses and 1,000 groups for the user benchmarks (sprint 11). Each user has
-- two addresses and a main group; each second user has a second group. The public ID of the user i is the
-- MD5 text of i. Test data only: the users have no password.
SET SESSION cte_max_recursion_depth = 5000001;

INSERT INTO user_groups (group_key, name)
WITH RECURSIVE numbers (i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM numbers WHERE i < 1000)
SELECT CONCAT('bench-', i), CONCAT('Group ', i) FROM numbers;

INSERT INTO user_users
    (public_id, external_id, email, first_name, last_name, company, vat_id, price_list, active, created_at, updated_at)
WITH RECURSIVE numbers (i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM numbers WHERE i < 5000000)
SELECT MD5(i), CONCAT('BENCH-', i), CONCAT('bench-', i, '@example.com'), CONCAT('First ', i), CONCAT('Last ', i),
       CASE WHEN i MOD 10 = 0 THEN CONCAT('Company ', i) END, NULL, CASE WHEN i MOD 10 = 0 THEN 'wholesale' END, TRUE,
       TIMESTAMP '2026-01-01 00:00:00' + INTERVAL i SECOND, TIMESTAMP '2026-01-01 00:00:00' + INTERVAL i SECOND
FROM numbers;

INSERT INTO user_addresses
    (user_id, address_key, first_name, last_name, company, street, street_2, postal_code, city, region, country,
     phone, vat_id, default_billing, default_shipping)
SELECT u.id, k.address_key, u.first_name, u.last_name, u.company, CONCAT('Street ', u.id), NULL,
       LPAD(u.id MOD 100000, 5, '0'), CONCAT('City ', u.id MOD 5000), NULL, 'DE', NULL, NULL,
       k.address_key = 'home', k.address_key = 'work'
FROM user_users u CROSS JOIN (SELECT 'home' AS address_key UNION ALL SELECT 'work') AS k
WHERE u.external_id LIKE 'BENCH-%';

INSERT INTO user_group_members (user_id, group_id, is_main)
SELECT u.id, g.id, TRUE FROM user_users u
JOIN user_groups g ON g.group_key = CONCAT('bench-', u.id MOD 1000 + 1)
WHERE u.external_id LIKE 'BENCH-%';

INSERT INTO user_group_members (user_id, group_id, is_main)
SELECT u.id, g.id, FALSE FROM user_users u
JOIN user_groups g ON g.group_key = CONCAT('bench-', (u.id + 500) MOD 1000 + 1)
WHERE u.external_id LIKE 'BENCH-%' AND u.id MOD 2 = 0;

-- A bulk load leaves the tables with statistics of a part of the rows. An installation in operation has them.
ANALYZE TABLE user_users, user_addresses, user_groups, user_group_members;

SELECT CONCAT('seeded users: ', COUNT(*)) FROM user_users WHERE external_id LIKE 'BENCH-%';
SELECT CONCAT('seeded addresses: ', COUNT(*)) FROM user_addresses;
SELECT CONCAT('seeded groups: ', COUNT(*)) FROM user_groups WHERE group_key LIKE 'bench-%';
SELECT CONCAT('seeded memberships: ', COUNT(*)) FROM user_group_members;
