-- 10,000 clients and one valid token for each, for AuthOverheadBench. Test data only.
SET SESSION cte_max_recursion_depth = 20000;

INSERT INTO kernel_clients (id, certificate_fingerprint, scopes, created_at)
WITH RECURSIVE numbers (i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM numbers WHERE i < 10000)
SELECT CONCAT('bench-', i), SHA2(CONCAT('bench-client-', i), 256), '["plugins:read"]', UTC_TIMESTAMP() FROM numbers;

INSERT INTO kernel_tokens (id, token_hash, client_id, scopes, expires_at, created_at)
SELECT MD5(id), SHA2(CONCAT('bench-token-', id), 256), id, scopes, UTC_TIMESTAMP() + INTERVAL 1 HOUR, UTC_TIMESTAMP()
FROM kernel_clients WHERE id LIKE 'bench-%';

SELECT CONCAT('seeded clients: ', COUNT(*)) FROM kernel_clients WHERE id LIKE 'bench-%';
