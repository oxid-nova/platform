-- 10,000 clients and one valid token for each, for AuthOverheadBench. Test data only.
INSERT INTO kernel_clients (id, certificate_fingerprint, scopes, created_at)
SELECT 'bench-' || i, encode(sha256(('bench-client-' || i)::bytea), 'hex'), '["plugins:read"]', now() AT TIME ZONE 'utc'
FROM generate_series(1, 10000) AS i;

INSERT INTO kernel_tokens (id, token_hash, client_id, scopes, expires_at, created_at)
SELECT md5(id), encode(sha256(('bench-token-' || id)::bytea), 'hex'), id, scopes,
       (now() AT TIME ZONE 'utc') + interval '1 hour', now() AT TIME ZONE 'utc'
FROM kernel_clients WHERE id LIKE 'bench-%';

SELECT 'seeded clients: ' || COUNT(*) FROM kernel_clients WHERE id LIKE 'bench-%';
