ALTER TABLE external_reviews RENAME TO external_reviews_v4;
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
INSERT INTO external_reviews(id,source,external_id,review_date,rating_hundredths,rating_scale,body,updated_at)
SELECT id,source,external_id,review_date,rating*100,5,body,updated_at FROM external_reviews_v4;
DROP TABLE external_reviews_v4;
PRAGMA user_version=5;
