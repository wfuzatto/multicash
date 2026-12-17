ALTER TABLE settings ADD COLUMN prearrival_days INTEGER NOT NULL DEFAULT 2 CHECK (prearrival_days BETWEEN 0 AND 30);
CREATE TABLE reservations (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    external_id TEXT NOT NULL UNIQUE,
    customer_id INTEGER NOT NULL REFERENCES customers(id),
    arrival_date TEXT NOT NULL,
    status TEXT NOT NULL CHECK (status IN ('confirmed','cancelled','checked_in','checked_out')),
    revision INTEGER NOT NULL DEFAULT 1,
    updated_at TEXT NOT NULL
);
CREATE INDEX reservations_due ON reservations(status,arrival_date);
CREATE TABLE external_reviews (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    source TEXT NOT NULL,
    external_id TEXT NOT NULL,
    review_date TEXT NOT NULL,
    rating INTEGER NOT NULL CHECK (rating BETWEEN 1 AND 5),
    body TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    UNIQUE (source,external_id)
);
INSERT INTO notification_templates(event,channel,subject,body)
SELECT 'prearrival',channel,'Sua chegada ao hotel','Olá, {nome}. Esperamos você em {chegada}. Reserva {reserva}.'
FROM (SELECT 'email' AS channel UNION ALL SELECT 'whatsapp');
PRAGMA user_version=4;
