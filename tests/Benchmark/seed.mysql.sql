-- 1,000 enabled plugins, 10,000 clients (1,000 of them clients of a plugin) and one valid token for each
-- client, for AuthOverheadBench; 100,000 events in the table of each transport, for OutboxThroughputBench
-- and for the queue metrics of the health endpoint. Test data only.
SET SESSION cte_max_recursion_depth = 200000;

INSERT INTO kernel_plugins (id, name, version, state, base_url, manifest, created_at, revision)
WITH RECURSIVE numbers (i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM numbers WHERE i < 1000)
SELECT MD5(CONCAT('bench-plugin-', i)), CONCAT('bench/plugin-', i), '1.0.0', 'enabled',
       'https://merchant.internal', '{"api":"v1"}', UTC_TIMESTAMP(), 0 FROM numbers;

INSERT INTO kernel_clients (id, certificate_fingerprint, scopes, plugin_name, created_at)
WITH RECURSIVE numbers (i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM numbers WHERE i < 10000)
SELECT CONCAT('bench-', i), SHA2(CONCAT('bench-client-', i), 256), '["plugins:read"]',
       CASE WHEN i <= 1000 THEN CONCAT('bench/plugin-', i) END, UTC_TIMESTAMP() FROM numbers;

INSERT INTO kernel_tokens (id, token_hash, client_id, scopes, expires_at, created_at)
SELECT MD5(id), SHA2(CONCAT('bench-token-', id), 256), id, scopes, UTC_TIMESTAMP() + INTERVAL 1 HOUR, UTC_TIMESTAMP()
FROM kernel_clients WHERE id LIKE 'bench-%' AND id <> 'bench-module';

-- The events of one hour, one hour old. The workers processed each one: the delivery worker those of the
-- database transport, the relay worker those of the RabbitMQ transport. The rows stay for 24 hours.
INSERT INTO kernel_messages (body, headers, queue_name, created_at, available_at, delivered_at)
WITH RECURSIVE numbers (i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM numbers WHERE i < 100000)
SELECT '{}', '{}', 'events', UTC_TIMESTAMP() - INTERVAL 2 HOUR + INTERVAL (i * 36000) MICROSECOND,
       UTC_TIMESTAMP() - INTERVAL 2 HOUR + INTERVAL (i * 36000) MICROSECOND,
       UTC_TIMESTAMP() - INTERVAL 2 HOUR + INTERVAL (i * 36000) MICROSECOND FROM numbers;

INSERT INTO kernel_outbox (body, created_at, sent_at)
SELECT body, created_at, created_at FROM kernel_messages WHERE body = '{}';

SELECT CONCAT('seeded events: ', COUNT(*)) FROM kernel_messages WHERE body = '{}';
SELECT CONCAT('seeded clients: ', COUNT(*)) FROM kernel_clients WHERE id LIKE 'bench-%';
SELECT CONCAT('seeded plugins: ', COUNT(*)) FROM kernel_plugins WHERE name LIKE 'bench/%';
