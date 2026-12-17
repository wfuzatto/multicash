ALTER TABLE customers ADD COLUMN email_opt_in INTEGER NOT NULL DEFAULT 0;
ALTER TABLE customers ADD COLUMN wa_opt_in INTEGER NOT NULL DEFAULT 0;
ALTER TABLE outbox RENAME TO outbox_v1;
CREATE TABLE outbox (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    customer_id INTEGER REFERENCES customers(id),
    event_key TEXT NOT NULL,
    channel TEXT NOT NULL,
    recipient TEXT NOT NULL,
    payload TEXT NOT NULL,
    available_at TEXT NOT NULL,
    status TEXT NOT NULL DEFAULT 'pending' CHECK (status IN ('pending','processing','sent','failed','skipped')),
    attempts INTEGER NOT NULL DEFAULT 0,
    lease_until TEXT,
    last_error TEXT,
    sent_at TEXT,
    UNIQUE (event_key,channel)
);
INSERT INTO outbox(id,customer_id,event_key,channel,recipient,payload,available_at,status,attempts,lease_until,last_error,sent_at)
SELECT o.id,
    (SELECT c.id FROM customers c WHERE (o.channel='email' AND c.email=o.recipient)
        OR (o.channel='whatsapp' AND c.phone=o.recipient) LIMIT 1),
    o.event_key,o.channel,o.recipient,o.payload,o.available_at,
    CASE WHEN o.status IN ('pending','processing') THEN 'skipped' ELSE o.status END,
    o.attempts,NULL,
    CASE WHEN o.status IN ('pending','processing') THEN 'Autorização precisa ser confirmada após atualização.' ELSE o.last_error END,
    o.sent_at FROM outbox_v1 o;
DROP TABLE outbox_v1;
CREATE INDEX outbox_ready ON outbox(status,available_at);
PRAGMA user_version=2;
