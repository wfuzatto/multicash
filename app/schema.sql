CREATE TABLE settings (
    id INTEGER PRIMARY KEY CHECK (id=1),
    program_name TEXT NOT NULL DEFAULT 'Multicash Hotel',
    rate_bps INTEGER NOT NULL DEFAULT 500 CHECK (rate_bps BETWEEN 0 AND 10000),
    min_redeem_cents INTEGER NOT NULL DEFAULT 1000 CHECK (min_redeem_cents>=0),
    max_redeem_cents INTEGER NOT NULL DEFAULT 50000 CHECK (max_redeem_cents>=0),
    purchase_limit_bps INTEGER NOT NULL DEFAULT 10000 CHECK (purchase_limit_bps BETWEEN 0 AND 10000),
    validity_months INTEGER NOT NULL DEFAULT 12 CHECK (validity_months BETWEEN 1 AND 120),
    survey_delay_hours INTEGER NOT NULL DEFAULT 24 CHECK (survey_delay_hours BETWEEN 0 AND 720),
    survey_intro TEXT NOT NULL DEFAULT 'Conte como foi sua estadia.',
    survey_question TEXT NOT NULL DEFAULT 'Qual a chance de recomendar o hotel?',
    survey_comment_label TEXT NOT NULL DEFAULT 'Comentário opcional',
    inactive_days INTEGER NOT NULL DEFAULT 365 CHECK (inactive_days BETWEEN 1 AND 3650),
    prearrival_days INTEGER NOT NULL DEFAULT 2 CHECK (prearrival_days BETWEEN 0 AND 30),
    points_per_real INTEGER NOT NULL DEFAULT 0 CHECK (points_per_real>=0),
    referral_cents INTEGER NOT NULL DEFAULT 0 CHECK (referral_cents>=0),
    public_url TEXT NOT NULL DEFAULT 'http://localhost/multicash/',
    api_key_hash TEXT,
    smtp_host TEXT NOT NULL DEFAULT '',
    smtp_port INTEGER NOT NULL DEFAULT 587,
    smtp_mode TEXT NOT NULL DEFAULT 'starttls' CHECK (smtp_mode IN ('starttls','tls')),
    smtp_user TEXT NOT NULL DEFAULT '',
    smtp_secret TEXT NOT NULL DEFAULT '',
    mail_from TEXT NOT NULL DEFAULT '',
    wa_phone_id TEXT NOT NULL DEFAULT '',
    wa_waba_id TEXT NOT NULL DEFAULT '',
    wa_version TEXT NOT NULL DEFAULT '',
    wa_secret TEXT NOT NULL DEFAULT '',
    wa_app_id TEXT NOT NULL DEFAULT '',
    wa_config_id TEXT NOT NULL DEFAULT '',
    wa_app_secret TEXT NOT NULL DEFAULT ''
);
INSERT INTO settings(id) VALUES (1);
CREATE TABLE users (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    name TEXT NOT NULL,
    email TEXT NOT NULL UNIQUE COLLATE NOCASE,
    password_hash TEXT NOT NULL,
    role TEXT NOT NULL CHECK (role IN ('admin','operator')),
    active INTEGER NOT NULL DEFAULT 1,
    created_at TEXT NOT NULL
);
CREATE TABLE login_attempts (ip_hash TEXT PRIMARY KEY, attempts INTEGER NOT NULL, since INTEGER NOT NULL);
CREATE TABLE categories (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    name TEXT NOT NULL UNIQUE COLLATE NOCASE,
    active INTEGER NOT NULL DEFAULT 1
);
CREATE TABLE customers (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    name TEXT NOT NULL,
    cpf TEXT UNIQUE,
    sex TEXT CHECK (sex IS NULL OR sex IN ('feminino','masculino','outro','nao_informar')),
    email TEXT,
    phone TEXT,
    email_opt_in INTEGER NOT NULL DEFAULT 0,
    wa_opt_in INTEGER NOT NULL DEFAULT 0,
    referred_by INTEGER REFERENCES customers(id),
    external_id TEXT UNIQUE,
    category_id INTEGER REFERENCES categories(id),
    portal_token TEXT NOT NULL UNIQUE,
    created_at TEXT NOT NULL
);
CREATE INDEX customers_name ON customers(name);
CREATE TABLE cashback_rules (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    name TEXT NOT NULL,
    category_id INTEGER REFERENCES categories(id),
    stay_type TEXT,
    rate_bps INTEGER NOT NULL CHECK (rate_bps BETWEEN 0 AND 10000),
    active INTEGER NOT NULL DEFAULT 1
);
CREATE TABLE campaigns (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    title TEXT NOT NULL,
    message TEXT NOT NULL,
    category_id INTEGER REFERENCES categories(id),
    scheduled_at TEXT NOT NULL,
    cost_cents INTEGER NOT NULL DEFAULT 0,
    status TEXT NOT NULL DEFAULT 'draft' CHECK (status IN ('draft','scheduled','queued'))
);
CREATE TABLE ledger (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    customer_id INTEGER NOT NULL REFERENCES customers(id),
    kind TEXT NOT NULL CHECK (kind IN ('credit','redeem','expire','reversal')),
    cents INTEGER NOT NULL CHECK (cents != 0),
    purchase_cents INTEGER NOT NULL DEFAULT 0,
    description TEXT NOT NULL,
    request_key TEXT UNIQUE,
    reversal_of INTEGER UNIQUE REFERENCES ledger(id),
    user_id INTEGER REFERENCES users(id),
    created_at TEXT NOT NULL
);
CREATE INDEX ledger_customer ON ledger(customer_id,id);
CREATE INDEX ledger_created ON ledger(created_at);
CREATE TABLE lots (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    customer_id INTEGER NOT NULL REFERENCES customers(id),
    ledger_id INTEGER NOT NULL UNIQUE REFERENCES ledger(id),
    original INTEGER NOT NULL CHECK (original>0),
    remaining INTEGER NOT NULL CHECK (remaining>=0 AND remaining<=original),
    expires_at TEXT NOT NULL
);
CREATE INDEX lots_customer ON lots(customer_id,expires_at);
CREATE TABLE allocations (
    debit_id INTEGER NOT NULL REFERENCES ledger(id),
    lot_id INTEGER NOT NULL REFERENCES lots(id),
    cents INTEGER NOT NULL CHECK (cents>0),
    PRIMARY KEY (debit_id,lot_id)
);
CREATE TABLE stays (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    external_id TEXT NOT NULL UNIQUE,
    customer_id INTEGER NOT NULL REFERENCES customers(id),
    stay_type TEXT NOT NULL,
    total_cents INTEGER NOT NULL CHECK (total_cents>0),
    checkout_date TEXT NOT NULL,
    rate_bps INTEGER NOT NULL,
    credit_cents INTEGER NOT NULL,
    ledger_id INTEGER UNIQUE REFERENCES ledger(id),
    campaign_id INTEGER REFERENCES campaigns(id),
    cancelled INTEGER NOT NULL DEFAULT 0,
    created_at TEXT NOT NULL
);
CREATE INDEX stays_customer ON stays(customer_id,checkout_date);
CREATE TABLE surveys (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    stay_id INTEGER NOT NULL UNIQUE REFERENCES stays(id),
    score INTEGER NOT NULL CHECK (score BETWEEN 0 AND 10),
    comment TEXT NOT NULL DEFAULT '',
    created_at TEXT NOT NULL
);
CREATE TABLE draws (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    title TEXT NOT NULL,
    starts_on TEXT NOT NULL,
    ends_on TEXT NOT NULL,
    winner_count INTEGER NOT NULL,
    created_at TEXT NOT NULL
);
CREATE TABLE draw_members (
    draw_id INTEGER NOT NULL REFERENCES draws(id),
    customer_id INTEGER NOT NULL REFERENCES customers(id),
    winner INTEGER NOT NULL,
    PRIMARY KEY (draw_id,customer_id)
);
CREATE TABLE notification_templates (
    event TEXT NOT NULL,
    channel TEXT NOT NULL CHECK (channel IN ('email','whatsapp')),
    enabled INTEGER NOT NULL DEFAULT 0,
    subject TEXT NOT NULL DEFAULT '',
    body TEXT NOT NULL,
    template_name TEXT NOT NULL DEFAULT '',
    language TEXT NOT NULL DEFAULT 'pt_BR',
    status TEXT NOT NULL DEFAULT 'draft',
    PRIMARY KEY (event,channel)
);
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
CREATE INDEX outbox_ready ON outbox(status,available_at);
CREATE TABLE audit (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER REFERENCES users(id),
    action TEXT NOT NULL,
    details TEXT NOT NULL,
    created_at TEXT NOT NULL
);
CREATE TABLE point_rewards (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    name TEXT NOT NULL,
    description TEXT NOT NULL DEFAULT '',
    cost INTEGER NOT NULL CHECK (cost>0),
    stock INTEGER CHECK (stock IS NULL OR stock>=0),
    active INTEGER NOT NULL DEFAULT 1
);
CREATE TABLE point_ledger (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    customer_id INTEGER NOT NULL REFERENCES customers(id),
    kind TEXT NOT NULL CHECK (kind IN ('earn','redeem','reversal')),
    points INTEGER NOT NULL CHECK (points!=0),
    stay_id INTEGER REFERENCES stays(id),
    reversal_of INTEGER UNIQUE REFERENCES point_ledger(id),
    description TEXT NOT NULL,
    created_at TEXT NOT NULL
);
CREATE UNIQUE INDEX points_stay_earn ON point_ledger(stay_id) WHERE kind='earn';
CREATE INDEX points_customer ON point_ledger(customer_id,id);
CREATE TABLE vouchers (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    customer_id INTEGER NOT NULL REFERENCES customers(id),
    reward_id INTEGER NOT NULL REFERENCES point_rewards(id),
    ledger_id INTEGER NOT NULL UNIQUE REFERENCES point_ledger(id),
    request_key TEXT NOT NULL UNIQUE,
    reward_name TEXT NOT NULL,
    code TEXT NOT NULL UNIQUE,
    reserved_stock INTEGER NOT NULL,
    status TEXT NOT NULL CHECK (status IN ('issued','used','cancelled')),
    created_at TEXT NOT NULL
);
INSERT INTO notification_templates(event,channel,subject,body)
SELECT 'credit',channel,'Seu cashback foi creditado','Olá, {nome}. Você recebeu {valor} de cashback. Saldo disponível {saldo}. Consulte {portal}'
FROM (SELECT 'email' AS channel UNION ALL SELECT 'whatsapp');
INSERT INTO notification_templates(event,channel,subject,body)
SELECT 'redeem',channel,'Cashback utilizado','Olá, {nome}. Você utilizou {valor} de cashback. Saldo disponível {saldo}. Consulte {portal}'
FROM (SELECT 'email' AS channel UNION ALL SELECT 'whatsapp');
INSERT INTO notification_templates(event,channel,subject,body)
SELECT 'survey',channel,'Conte como foi sua estadia','Olá, {nome}. Conte como foi sua estadia em {pesquisa}'
FROM (SELECT 'email' AS channel UNION ALL SELECT 'whatsapp');
INSERT INTO notification_templates(event,channel,subject,body)
SELECT 'reactivation',channel,'Sentimos sua falta','Olá, {nome}. Volte a nos visitar. Seu saldo é {saldo}. Consulte {portal}'
FROM (SELECT 'email' AS channel UNION ALL SELECT 'whatsapp');
INSERT INTO notification_templates(event,channel,subject,body)
SELECT 'draw',channel,'Resultado do sorteio','Olá, {nome}. Resultado do sorteio {premio}. Consulte {portal}'
FROM (SELECT 'email' AS channel UNION ALL SELECT 'whatsapp');
INSERT INTO notification_templates(event,channel,subject,body)
SELECT 'campaign',channel,'Novidades do hotel','Olá, {nome}. {mensagem} Consulte {portal}'
FROM (SELECT 'email' AS channel UNION ALL SELECT 'whatsapp');
INSERT INTO notification_templates(event,channel,subject,body)
SELECT 'reward',channel,'Seu voucher de prêmio','Olá, {nome}. Seu prêmio {premio} foi reservado. Código {voucher}.'
FROM (SELECT 'email' AS channel UNION ALL SELECT 'whatsapp');
INSERT INTO notification_templates(event,channel,subject,body)
SELECT 'referral',channel,'Bônus por indicação','Olá, {nome}. Você recebeu {valor} pela indicação. Saldo {saldo}. Consulte {portal}'
FROM (SELECT 'email' AS channel UNION ALL SELECT 'whatsapp');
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
    rating_hundredths INTEGER NOT NULL CHECK (rating_hundredths>0 AND rating_hundredths<=rating_scale*100),
    rating_scale INTEGER NOT NULL DEFAULT 5 CHECK (rating_scale IN (5,10)),
    body TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    UNIQUE (source,external_id)
);
INSERT INTO notification_templates(event,channel,subject,body)
SELECT 'prearrival',channel,'Sua chegada ao hotel','Olá, {nome}. Esperamos você em {chegada}. Reserva {reserva}.'
FROM (SELECT 'email' AS channel UNION ALL SELECT 'whatsapp');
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
PRAGMA user_version=7;
