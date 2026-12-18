-- 1,000 enabled plugins, 10,000 clients (1,000 of them clients of a plugin) and one valid token for each
-- client, for AuthOverheadBench; 100,000 events in the table of each transport, for OutboxThroughputBench
-- and for the queue metrics of the health endpoint. Test data only.
INSERT INTO kernel_plugins (id, name, version, state, base_url, manifest, created_at, revision)
SELECT md5('bench-plugin-' || i), 'bench/plugin-' || i, '1.0.0', 'enabled',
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

-- The events of one hour, one hour old. The workers processed each one: the delivery worker those of the
-- database transport, the relay worker those of the RabbitMQ transport. The rows stay for 24 hours.
INSERT INTO kernel_messages (body, headers, queue_name, created_at, available_at, delivered_at)
SELECT '{}', '{}', 'events', (now() AT TIME ZONE 'utc') - interval '2 hours' + i * interval '36 milliseconds',
       (now() AT TIME ZONE 'utc') - interval '2 hours' + i * interval '36 milliseconds',
       (now() AT TIME ZONE 'utc') - interval '2 hours' + i * interval '36 milliseconds'
FROM generate_series(1, 100000) AS i;

INSERT INTO kernel_outbox (body, created_at, sent_at)
SELECT body, created_at, created_at FROM kernel_messages WHERE body = '{}';

-- A bulk load leaves the tables without statistics until the next automatic analysis. An installation in
-- operation has them.
ANALYZE kernel_messages;
ANALYZE kernel_outbox;

SELECT 'seeded events: ' || COUNT(*) FROM kernel_messages WHERE body = '{}';
SELECT 'seeded clients: ' || COUNT(*) FROM kernel_clients WHERE id LIKE 'bench-%';
SELECT 'seeded plugins: ' || COUNT(*) FROM kernel_plugins WHERE name LIKE 'bench/%';
