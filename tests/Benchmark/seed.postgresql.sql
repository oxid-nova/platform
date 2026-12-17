-- 1,000 enabled plugins, 10,000 clients (1,000 of them clients of a plugin) and one valid token for each
-- client, for AuthOverheadBench. Test data only. The client "operator" exists: it owns the plugins.
INSERT INTO kernel_plugins (id, client_id, name, version, state, base_url, manifest, created_at, revision)
SELECT md5('bench-plugin-' || i), 'operator', 'bench/plugin-' || i, '1.0.0', 'enabled',
       'https://merchant.internal', '{"api":"v1"}', now() AT TIME ZONE 'utc', 0
FROM generate_series(1, 1000) AS i;

INSERT INTO kernel_clients (id, certificate_fingerprint, scopes, plugin_name, created_at)
SELECT 'bench-' || i, encode(sha256(('bench-client-' || i)::bytea), 'hex'), '["plugins:read"]',
       CASE WHEN i <= 1000 THEN 'bench/plugin-' || i END, now() AT TIME ZONE 'utc'
FROM generate_series(1, 10000) AS i;

INSERT INTO kernel_tokens (id, token_hash, client_id, scopes, expires_at, created_at)
SELECT md5(id), encode(sha256(('bench-token-' || id)::bytea), 'hex'), id, scopes,
       (now() AT TIME ZONE 'utc') + interval '1 hour', now() AT TIME ZONE 'utc'
FROM kernel_clients WHERE id LIKE 'bench-%' AND id <> 'bench-module';

SELECT 'seeded clients: ' || COUNT(*) FROM kernel_clients WHERE id LIKE 'bench-%';
SELECT 'seeded plugins: ' || COUNT(*) FROM kernel_plugins WHERE name LIKE 'bench/%';
