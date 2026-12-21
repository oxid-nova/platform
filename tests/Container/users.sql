-- Users for the container suite. The module has no caller for a registration in the runtime yet (the
-- storefront API is a later sprint), so the test writes the rows. One file for MySQL and PostgreSQL.
-- Test data only: the users have no password.
INSERT INTO user_groups (group_key, name) VALUES ('test-retail', 'Retail'), ('test-b2b', 'Business');

INSERT INTO user_users
    (public_id, external_id, email, first_name, last_name, company, vat_id, price_list, active, created_at, updated_at)
VALUES
    ('aaaaaaaaaaaaaaaaaaaaaaaaaaaa0001', 'TEST-ERP-1', 'test.ada@example.com', 'Ada', 'Müller', 'Acme GmbH',
     'DE123456789', 'wholesale', TRUE, '2026-12-01 10:00:00', '2026-12-01 10:00:00'),
    ('aaaaaaaaaaaaaaaaaaaaaaaaaaaa0002', NULL, 'test.plain@example.com', NULL, 'Plain', NULL,
     NULL, NULL, FALSE, '2026-12-02 10:00:00', '2026-12-02 10:00:00');

INSERT INTO user_addresses
    (user_id, address_key, first_name, last_name, company, street, street_2, postal_code, city, region, country,
     phone, vat_id, default_billing, default_shipping)
SELECT id, 'home', 'Ada', 'Müller', NULL, 'Hauptstraße 1', NULL, '79098', 'Freiburg', 'BW', 'DE',
       '+49 761 1234', NULL, TRUE, FALSE
FROM user_users WHERE email = 'test.ada@example.com';
INSERT INTO user_addresses
    (user_id, address_key, first_name, last_name, company, street, street_2, postal_code, city, region, country,
     phone, vat_id, default_billing, default_shipping)
SELECT id, 'work', NULL, 'Müller', 'Acme GmbH', 'Factory Road 5', 'Gate 2', '1010', 'Wien', NULL, 'AT',
       NULL, 'ATU12345678', FALSE, TRUE
FROM user_users WHERE email = 'test.ada@example.com';

INSERT INTO user_group_members (user_id, group_id, is_main)
SELECT u.id, g.id, g.group_key = 'test-b2b' FROM user_users u CROSS JOIN user_groups g
WHERE u.email = 'test.ada@example.com' AND g.group_key IN ('test-retail', 'test-b2b');
