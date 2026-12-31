ALTER TABLE settings ADD COLUMN survey_questions TEXT;
ALTER TABLE surveys ADD COLUMN answers_json TEXT;
PRAGMA user_version=9;
