CREATE TABLE commercial_requests (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    name TEXT NOT NULL,
    hotel TEXT NOT NULL,
    email TEXT NOT NULL,
    phone TEXT NOT NULL DEFAULT '',
    status TEXT NOT NULL DEFAULT 'new' CHECK (status IN ('new','contacted')),
    created_at TEXT NOT NULL,
    contacted_at TEXT
);
CREATE INDEX commercial_requests_email ON commercial_requests(email,created_at);
PRAGMA user_version=6;
