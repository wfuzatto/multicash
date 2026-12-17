ALTER TABLE settings ADD COLUMN points_per_real INTEGER NOT NULL DEFAULT 0;
ALTER TABLE settings ADD COLUMN referral_cents INTEGER NOT NULL DEFAULT 0;
ALTER TABLE customers ADD COLUMN referred_by INTEGER REFERENCES customers(id);
ALTER TABLE stays ADD COLUMN cancelled INTEGER NOT NULL DEFAULT 0;
UPDATE stays SET cancelled=1 WHERE ledger_id IN (SELECT reversal_of FROM ledger WHERE kind='reversal');
CREATE TABLE point_rewards (
    id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, description TEXT NOT NULL DEFAULT '',
    cost INTEGER NOT NULL CHECK (cost>0), stock INTEGER CHECK (stock IS NULL OR stock>=0), active INTEGER NOT NULL DEFAULT 1
);
CREATE TABLE point_ledger (
    id INTEGER PRIMARY KEY AUTOINCREMENT, customer_id INTEGER NOT NULL REFERENCES customers(id),
    kind TEXT NOT NULL CHECK (kind IN ('earn','redeem','reversal')), points INTEGER NOT NULL CHECK (points!=0),
    stay_id INTEGER REFERENCES stays(id), reversal_of INTEGER UNIQUE REFERENCES point_ledger(id),
    description TEXT NOT NULL, created_at TEXT NOT NULL
);
CREATE UNIQUE INDEX points_stay_earn ON point_ledger(stay_id) WHERE kind='earn';
CREATE INDEX points_customer ON point_ledger(customer_id,id);
CREATE TABLE vouchers (
    id INTEGER PRIMARY KEY AUTOINCREMENT, customer_id INTEGER NOT NULL REFERENCES customers(id),
    reward_id INTEGER NOT NULL REFERENCES point_rewards(id), ledger_id INTEGER NOT NULL UNIQUE REFERENCES point_ledger(id),
    request_key TEXT NOT NULL UNIQUE, reward_name TEXT NOT NULL, code TEXT NOT NULL UNIQUE, reserved_stock INTEGER NOT NULL,
    status TEXT NOT NULL CHECK (status IN ('issued','used','cancelled')), created_at TEXT NOT NULL
);
INSERT INTO notification_templates(event,channel,subject,body)
SELECT 'reward',channel,'Seu voucher de prêmio','Olá, {nome}. Seu prêmio {premio} foi reservado. Código {voucher}.'
FROM (SELECT 'email' AS channel UNION ALL SELECT 'whatsapp');
INSERT INTO notification_templates(event,channel,subject,body)
SELECT 'referral',channel,'Bônus por indicação','Olá, {nome}. Você recebeu {valor} pela indicação. Saldo {saldo}. Consulte {portal}'
FROM (SELECT 'email' AS channel UNION ALL SELECT 'whatsapp');
PRAGMA user_version=3;
