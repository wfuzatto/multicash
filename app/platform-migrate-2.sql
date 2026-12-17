CREATE TABLE platform_plans (
    slug TEXT PRIMARY KEY,
    title TEXT NOT NULL,
    description TEXT NOT NULL,
    price_cents INTEGER CHECK (price_cents IS NULL OR price_cents>=0),
    features TEXT NOT NULL,
    is_public INTEGER NOT NULL DEFAULT 1 CHECK (is_public IN (0,1)),
    active INTEGER NOT NULL DEFAULT 1 CHECK (active IN (0,1)),
    sort_order INTEGER NOT NULL
);
INSERT INTO platform_plans VALUES
 ('essencial','Essencial','Clientes, cashback, extratos e relatórios.',NULL,'[]',1,1,1),
 ('gestao','Gestão','Inclui comunicação, pesquisas, avaliações e integração PMS.',NULL,'["relationship","engagement","pms"]',1,1,2),
 ('completo','Completo','Inclui campanhas, sorteios, pontos e vouchers.',NULL,'["relationship","engagement","pms","advanced"]',1,1,3),
 ('legacy','Legado','Acesso integral preservado na migração.',NULL,'["relationship","engagement","pms","advanced"]',0,1,99);
CREATE TABLE platform_subscriptions (
    tenant_id TEXT PRIMARY KEY REFERENCES tenants(id),
    plan_slug TEXT NOT NULL REFERENCES platform_plans(slug),
    price_cents_snapshot INTEGER,
    status TEXT NOT NULL CHECK (status IN ('pending_activation','active','suspended','rejected')),
    created_at TEXT NOT NULL,
    activated_at TEXT
);
CREATE TABLE platform_accounts (
    tenant_id TEXT NOT NULL REFERENCES tenants(id),
    user_id INTEGER NOT NULL,
    email TEXT NOT NULL COLLATE NOCASE,
    PRIMARY KEY (tenant_id,user_id)
);
CREATE INDEX platform_accounts_email ON platform_accounts(email);
PRAGMA user_version=2;
