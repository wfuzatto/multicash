ALTER TABLE customers ADD COLUMN sex TEXT CHECK (sex IS NULL OR sex IN ('feminino','masculino','outro','nao_informar'));
ALTER TABLE settings ADD COLUMN survey_intro TEXT NOT NULL DEFAULT 'Conte como foi sua estadia.';
ALTER TABLE settings ADD COLUMN survey_question TEXT NOT NULL DEFAULT 'Qual a chance de recomendar o hotel?';
ALTER TABLE settings ADD COLUMN survey_comment_label TEXT NOT NULL DEFAULT 'Comentário opcional';
ALTER TABLE settings ADD COLUMN wa_app_id TEXT NOT NULL DEFAULT '';
ALTER TABLE settings ADD COLUMN wa_config_id TEXT NOT NULL DEFAULT '';
ALTER TABLE settings ADD COLUMN wa_app_secret TEXT NOT NULL DEFAULT '';
UPDATE notification_templates SET body='Olá, {nome}. Você recebeu {valor} de cashback. Saldo disponível {saldo}. Consulte {portal}'
WHERE event='credit' AND body='Olá, {nome}. Sua estadia gerou {valor} de cashback. Saldo disponível {saldo}. Consulte {portal}';
PRAGMA user_version=7;
