CREATE TABLE platform_api_keys (
    key_hash TEXT PRIMARY KEY,
    tenant_id TEXT NOT NULL UNIQUE REFERENCES tenants(id)
);
PRAGMA user_version=3;
