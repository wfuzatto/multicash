ALTER TABLE categories ADD COLUMN min_nights INTEGER CHECK (min_nights IS NULL OR min_nights>=0);
ALTER TABLE cashback_rules ADD COLUMN starts_on TEXT;
ALTER TABLE cashback_rules ADD COLUMN ends_on TEXT;
ALTER TABLE stays ADD COLUMN arrival_date TEXT;
ALTER TABLE stays ADD COLUMN reservation_external_id TEXT;
PRAGMA user_version=10;
