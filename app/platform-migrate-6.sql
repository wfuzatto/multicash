CREATE TABLE IF NOT EXISTS platform_public_ids (
    public_id TEXT NOT NULL PRIMARY KEY,
    tenant_id TEXT NOT NULL REFERENCES tenants(id),
    resource TEXT NOT NULL,
    record_id INTEGER NOT NULL CHECK (record_id > 0),
    UNIQUE (tenant_id, resource, record_id)
);
PRAGMA user_version=6;
