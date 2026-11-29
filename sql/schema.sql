-- =============================================================================
-- sql/schema.sql  (MariaDB 10.2.1+ / MySQL 8.0.16+, InnoDB)
-- Applied automatically by src/db.php on first use. To install by hand in
-- phpMyAdmin: create/select the database, open the SQL tab, paste, run.
-- Timestamps are UTC DATETIME(3). Image bytes live in uploads/; the database
-- stores metadata only.
-- =============================================================================

-- One row per person who consented at the kiosk.
-- Returning visitor = name_norm + ident_last4. PII held: a name and, optionally,
-- the last 4 digits of a phone number.
CREATE TABLE IF NOT EXISTS visitors (
  id            CHAR(36)     NOT NULL,        -- random UUID; not guessable
  name_display  VARCHAR(60)  NOT NULL,        -- name as typed
  name_norm     VARCHAR(60)  NOT NULL,        -- normalized name; matching only
  ident_last4   CHAR(4)      NULL,            -- optional; NULL never matches (always a new visitor)
  consent       TINYINT(1)   NOT NULL,        -- 0/1; uploads are refused unless consent is given
  consent_at    DATETIME(3)  NULL,            -- UTC; set exactly when consent = 1 (first consent)
  created_at    DATETIME(3)  NOT NULL DEFAULT (UTC_TIMESTAMP(3)),
  last_seen_at  DATETIME(3)  NOT NULL DEFAULT (UTC_TIMESTAMP(3)),

  PRIMARY KEY (id),

  -- UNIQUE is safe: MySQL/MariaDB allow many NULLs in a unique index, so visitors
  -- without ident_last4 never collide, while two simultaneous first uploads with
  -- the same name + digits cannot create duplicate visitors.
  UNIQUE KEY uq_visitors_identity (name_norm, ident_last4),

  CONSTRAINT chk_visitors_name_display CHECK (CHAR_LENGTH(TRIM(name_display)) BETWEEN 1 AND 60),
  CONSTRAINT chk_visitors_name_norm    CHECK (CHAR_LENGTH(name_norm) BETWEEN 1 AND 60),
  CONSTRAINT chk_visitors_ident_last4  CHECK (ident_last4 IS NULL OR ident_last4 REGEXP '^[0-9]{4}$'),
  CONSTRAINT chk_visitors_consent      CHECK (consent IN (0, 1)),
  CONSTRAINT chk_visitors_consent_at   CHECK ((consent = 0 AND consent_at IS NULL)
                                           OR (consent = 1 AND consent_at IS NOT NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Metadata for each uploaded image. Deleting a visitor deletes their photo rows;
-- the PHP service removes the files in uploads/ itself.
CREATE TABLE IF NOT EXISTS photos (
  id           INT UNSIGNED  NOT NULL AUTO_INCREMENT,
  visitor_id   CHAR(36)      NOT NULL,
  filename     VARCHAR(64)   NOT NULL,        -- "<uuid>.<ext>"; never contains names
  mime         VARCHAR(100)  NOT NULL,
  bytes        INT UNSIGNED  NOT NULL,
  uploaded_at  DATETIME(3)   NOT NULL DEFAULT (UTC_TIMESTAMP(3)),

  PRIMARY KEY (id),
  UNIQUE KEY uq_photos_filename (filename),
  KEY idx_photos_visitor_uploaded (visitor_id, uploaded_at),  -- a visitor's photos in time order + FK lookup
  KEY idx_photos_uploaded_at (uploaded_at),                   -- retention cleanup and admin listing

  CONSTRAINT fk_photos_visitor FOREIGN KEY (visitor_id)
    REFERENCES visitors (id) ON DELETE CASCADE,
  CONSTRAINT chk_photos_mime  CHECK (mime LIKE 'image/%'),
  CONSTRAINT chk_photos_bytes CHECK (bytes > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Slideshow queue (PHP keeps no state between requests, so the FIFO queue lives here).
-- One job per upload: the photo ids to play (new photos first, then prior oldest->newest).
CREATE TABLE IF NOT EXISTS jobs (
  seq           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,   -- FIFO order
  id            CHAR(36)        NOT NULL,                  -- public job id
  photo_ids     TEXT            NOT NULL,                  -- JSON array of photos.id
  created_at    DATETIME(3)     NOT NULL,
  completed_at  DATETIME(3)     NULL,                      -- set when played or dropped as stale
  PRIMARY KEY (seq),
  UNIQUE KEY uq_jobs_id (id),
  KEY idx_jobs_pending (completed_at, seq)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Failed-attempt / request counters for rate limiting (admin PIN, visitor lookups).
CREATE TABLE IF NOT EXISTS rate_limits (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  bucket      VARCHAR(32)     NOT NULL,
  ip          VARCHAR(45)     NOT NULL,
  created_at  DATETIME        NOT NULL,
  PRIMARY KEY (id),
  KEY idx_rate_bucket (bucket, ip, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
