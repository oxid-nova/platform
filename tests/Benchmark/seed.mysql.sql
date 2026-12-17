-- 1,000 enabled plugins, 10,000 clients (1,000 of them clients of a plugin) and one valid token for each
-- client, for AuthOverheadBench. Test data only. The client "operator" exists: it owns the plugins.
SET SESSION cte_max_recursion_depth = 20000;

INSERT INTO kernel_plugins (id, client_id, name, version, state, base_url, manifest, created_at, revision)
WITH RECURSIVE numbers (i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM numbers WHERE i < 1000)
SELECT MD5(CONCAT('bench-plugin-', i)), 'operator', CONCAT('bench/plugin-', i), '1.0.0', 'enabled',
       'https://merchant.internal', '{"api":"v1"}', UTC_TIMESTAMP(), 0 FROM numbers;

INSERT INTO kernel_clients (id, certificate_fingerprint, scopes, plugin_name, created_at)
WITH RECURSIVE numbers (i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM numbers WHERE i < 10000)
SELECT CONCAT('bench-', i), SHA2(CONCAT('bench-client-', i), 256), '["plugins:read"]',
       CASE WHEN i <= 1000 THEN CONCAT('bench/plugin-', i) END, UTC_TIMESTAMP() FROM numbers;

INSERT INTO kernel_tokens (id, token_hash, client_id, scopes, expires_at, created_at)
SELECT MD5(id), SHA2(CONCAT('bench-token-', id), 256), id, scopes, UTC_TIMESTAMP() + INTERVAL 1 HOUR, UTC_TIMESTAMP()
FROM kernel_clients WHERE id LIKE 'bench-%' AND id <> 'bench-module';

SELECT CONCAT('seeded clients: ', COUNT(*)) FROM kernel_clients WHERE id LIKE 'bench-%';
SELECT CONCAT('seeded plugins: ', COUNT(*)) FROM kernel_plugins WHERE name LIKE 'bench/%';
