# ARCHITECTURE

This document describes the stack, project structure, data model, and request/display flows for the **Visitor Photo Slideshow** web application. It is intended to be read alongside `ASSUMPTIONS.md` (requirement gaps) and `README.md` (setup/run).

---

## 1. System Overview

The application has three runtime surfaces sharing one backend:

1. **Kiosk page** (`/`) — a visitor enters their name, (optional) last-4 phone digits, ticks consent, and uploads up to 5 photos.
2. **Display page** (`/display`) — a full-screen slideshow on a TV/monitor. It polls the backend for the current slideshow job and plays each photo for a fixed duration.
3. **Admin page** (`/admin`) — PIN-gated operator area for photo moderation (list/delete).

It is a **single-instance web deployment**: one Node process, one MySQL database, one local `uploads/` directory. This is a deliberate demo-scale choice (see §2).

---

# Architecture

## Overview

The application is a plain PHP website backed by MySQL/MariaDB. PHP page files render the kiosk, display and operator page shells. Separate PHP API endpoints handle uploads, visitor photo management, slideshow jobs and operator actions. Uploaded image files are stored on disk in `uploads/`; MySQL stores visitor records, photo metadata, queue jobs and rate-limit records.

The slideshow display polls the API for the oldest pending job, plays its photos in order, and marks the job complete. The queue is database-backed rather than held in PHP memory, so it persists across individual PHP requests and normal server restarts.

```mermaid
flowchart LR
    subgraph Visitors
        P[Phone / browser\nindex.php kiosk]
    end
    subgraph PHP[Apache + PHP application]
        U[api/upload.php]
        V[src/validation.php\nFileinfo + image checks]
        S[src/photos.php\nmove uploaded files]
        M[Visitor / job services]
        F[api/feed.php]
        A[api/advance.php]
        L[api/my-photos.php]
        O[Admin APIs\nPIN session]
        IMG[api/file.php]
    end
    DB[(MySQL / MariaDB\nvisitors, photos, jobs, rate_limits)]
    FS[(uploads/\nUUID image files)]
    TV[TV / computer browser\ndisplay.php + display.js]
    ADM[Operator browser\nadmin.php]

    P -->|name, optional last4, consent, files| U --> V --> S
    S --> FS
    S --> M --> DB
    M -->|create one FIFO job| DB
    TV -->|poll feed| F --> DB
    F -->|job and slide URLs| TV
    TV -->|load image| IMG --> FS
    TV -->|mark job complete| A --> DB
    P -->|find / delete own photos| L --> DB
    L --> FS
    ADM --> O --> DB
    ADM -->|list / delete photos| O
```

## Stack choices

| Choice | Why it is used | Alternatives / notes |
|---|---|---|
| **PHP 8.1+** | Server-rendered page shells and standalone API endpoints; fits the supplied XAMPP setup. | A PHP framework could organize a larger application, but this project uses plain PHP. |
| **MySQL / MariaDB with PDO** | Stores visitors, photo metadata, queue jobs and rate-limit events. PDO uses prepared statements and transactions. | SQLite or PostgreSQL could be used in a redesign, but the supplied schema and setup target MySQL/MariaDB. |
| **Apache / XAMPP** | Local development and serving PHP pages/API endpoints from `htdocs`. | Production deployment may use another PHP-capable web server with equivalent access controls. |
| **Local filesystem (`uploads/`)** | Stores photo bytes separately from database metadata; filenames are UUID-based. | Object storage would be a possible future option for multi-server hosting. |
| **PHP Fileinfo + image inspection** | Detects the actual MIME type and checks that uploaded content is a readable image. | The current implementation does not re-encode, resize or strip EXIF metadata. |
| **Vanilla JavaScript** | Handles kiosk interactions, form validation, API calls, slideshow playback/polling and operator UI. | No frontend build system or framework is required. |
| **Database-backed FIFO jobs** | The `jobs` table preserves queue state between PHP requests. | An in-memory PHP queue would not be shared between requests and would be lost between executions. |

## Folder and request responsibilities

| Path | Responsibility |
|---|---|
| `index.php` | Visitor kiosk: upload form, success view and self-service photo management UI |
| `display.php` | TV/computer slideshow page shell and idle/error states |
| `admin.php` | Operator sign-in and photo-management page shell |
| `api/upload.php` | Validates consent and visitor input, receives files, stores photos and creates a slideshow job |
| `api/feed.php` | Returns the oldest pending slideshow job or `null` |
| `api/advance.php` | Marks a slideshow job complete so the next job can play |
| `api/my-photos.php` | Finds or deletes a visitor's selected photos using name + last four digits |
| `api/file.php` | Validates an opaque filename and serves the image bytes |
| `api/admin-*.php` | Operator PIN login/logout and protected photo listing/deletion |
| `src/bootstrap.php` | Loads configuration/modules and provides shared API helpers |
| `src/db.php` | Creates the PDO connection and ensures the schema exists |
| `src/validation.php` | Server-side validation and uploaded-file normalization |
| `src/visitors.php` | Visitor identity matching and visitor-record lifecycle |
| `src/photos.php` | Photo storage, lookup, deletion, admin listing and retention cleanup |
| `src/jobs.php` | Database-backed FIFO slideshow job creation and completion |
| `src/auth.php` | Operator session lifecycle and authorization checks |
| `src/rate_limit.php` | IP-based request-attempt limiting stored in MySQL |
| `sql/schema.sql` | Database table definitions |
| `uploads/` | Stored uploaded images; intended to be blocked from direct web access |
| `assets/css/`, `assets/js/` | Responsive styling and browser-side application logic |

## Data model

```mermaid
erDiagram
    VISITORS ||--o{ PHOTOS : owns
    VISITORS {
        char id PK "UUID"
        varchar name_display
        varchar name_norm
        char ident_last4 "nullable"
        boolean consent
        datetime consent_at
        datetime created_at
        datetime last_seen_at
    }
    PHOTOS {
        int id PK "auto increment"
        char visitor_id FK
        varchar filename UK
        varchar mime
        int bytes
        datetime uploaded_at
    }
    JOBS {
        bigint seq PK "FIFO sequence"
        char id UK "job UUID"
        text photo_ids "JSON array of photo IDs"
        datetime created_at
        datetime completed_at "nullable"
    }
    RATE_LIMITS {
        bigint id PK
        varchar bucket
        varchar ip
        datetime created_at
    }
```

- `visitors` identifies a visitor by normalized name and optional last four phone digits. The unique key on `(name_norm, ident_last4)` prevents duplicate identities where the optional digits are present; MySQL permits multiple `NULL` values in this unique key.
- `photos` stores metadata only. The image bytes are stored in `uploads/` under a UUID-based filename. A foreign key links each photo to its visitor and cascades the photo-row deletion when a visitor row is deleted.
- `jobs` stores one queue job per successful upload. `seq` determines FIFO order; `photo_ids` stores the ordered photo IDs for that job.
- `rate_limits` stores IP-based attempt records for visitor lookup/delete and operator PIN login.
- The schema uses InnoDB and `utf8mb4`; timestamps are stored in UTC.

## Upload flow

```mermaid
sequenceDiagram
    participant Browser as Visitor browser
    participant PHP as api/upload.php
    participant Files as PHP upload temp / uploads/
    participant DB as MySQL
    participant TV as display.php

    Browser->>PHP: POST multipart (name, last4?, consent, files[])
    PHP->>PHP: Check method, XHR header and consent
    PHP->>PHP: Validate name, optional last4 and file count
    PHP->>Files: PHP receives files in temporary upload area
    PHP->>PHP: Fileinfo MIME check + getimagesize()
    alt Any file invalid / too large
        PHP-->>Browser: JSON error (400 / 413 / 415)
    else Files pass validation
        PHP->>Files: Move files to UUID filenames in uploads/
        PHP->>DB: Begin transaction
        PHP->>DB: Find or create visitor
        PHP->>DB: Insert photo metadata rows
        PHP->>DB: Create FIFO job (new photos + prior photos)
        PHP->>DB: Commit
        PHP-->>Browser: 201 with visitor name, returning flag and photo URLs
        TV->>PHP: Poll api/feed.php
        PHP->>DB: Read oldest pending job
        PHP-->>TV: Job ID, slide duration and ordered slides
        TV->>PHP: GET api/file.php for each photo
        TV->>PHP: POST api/advance.php after job finishes
        PHP->>DB: Mark job completed
    end
```

## Queue and display behaviour

1. `save_upload()` validates and moves the uploaded image files into `uploads/`.
2. Within a MySQL transaction, the application finds or creates the visitor, inserts photo metadata and creates one job.
3. The job's photo order is new uploads first, followed by up to `max_prior_slides` earlier photos, oldest-to-newest among the selected earlier photos.
4. `api/feed.php` calls `current_job()`, which marks over-age pending jobs stale and returns the oldest remaining job.
5. `display.js` polls at `poll_interval_ms`, plays the slides for `slide_duration_ms`, and calls `api/advance.php` when the job finishes. The client retries advancing if needed and backs off when the server is unreachable.
6. If no job is pending, the display shows its idle state. Jobs whose photos have since been deleted are resolved without those missing photos; an empty job is completed and skipped.

## Concurrency and consistency

- **Upload requests:** PHP receives each request's uploaded files in its own temporary upload area. The application uses UUID filenames so different uploads do not intentionally overwrite each other's files.
- **Database writes:** visitor/photo/job changes are grouped in a PDO transaction. A unique visitor identity key handles a simultaneous first upload for the same normalized name and last-four combination.
- **Filesystem and database:** filesystem moves/deletes are not part of the MySQL transaction. The upload code attempts to remove newly moved files if the database transaction fails; a process or machine failure at the wrong moment can still leave an orphan file.
- **Queue ordering:** the `jobs.seq` auto-increment value defines FIFO order. Each upload creates a single job, keeping that upload's photos grouped together.
- **Display polling:** the display asks for the oldest pending job and later marks it complete. The implementation is intended for one display consumer; it does not implement a distributed claim/lease for several competing displays.

## Privacy and security controls

| Risk | Implemented control | Important limitation |
|---|---|---|
| Upload without consent | Consent is checked by the server before file storage. | Consent is recorded at visitor level, not as a separate per-photo event. |
| Fake file extension / MIME | Fileinfo detects actual MIME; `getimagesize()` checks image readability. | Files are not re-encoded or sanitized at the pixel/metadata level. |
| Direct filename disclosure | Random UUID-based filenames; photo bytes served through `api/file.php`. | Display/file access is not protected by a secret display key or visitor authentication. |
| Path traversal | File endpoint accepts only UUID plus an allowed extension. | Web-server directory protections should still be verified in deployment. |
| Visitor data lookup abuse | Name + last-four lookup is rate-limited by IP. | Name + last four is weak identity and can be known/shared. |
| Operator PIN guessing | 5 attempts per 15 minutes per IP; `password_verify()` checks the configured hash. | Change the sample PIN before real use and use HTTPS on deployed systems. |
| Operator session theft | HttpOnly, SameSite=Strict cookie; Secure flag when HTTPS is detected; session expiry. | Session lifetime defaults to 8 hours. |
| Cross-site state-changing requests | Mutating endpoints require `X-Requested-With: fetch`. | This is a basic request guard, not a substitute for a full CSRF-token design in every deployment. |
| Stored personal data | Minimal visitor identity fields; visitor can delete photos; retention cleanup is configurable. | Original image metadata, including possible EXIF/GPS, is not stripped by this implementation. |
| Old queue entries | Pending jobs older than configured age are marked complete when feed is read. | Cleanup depends on feed requests for stale queue processing. |

## Configuration

The application loads `config.php` when present; otherwise it falls back to `config.sample.php`.

| Configuration | Default | Description |
|---|---:|---|
| `db.host` | `127.0.0.1` | MySQL host |
| `db.port` | `3306` | MySQL port |
| `db.name` | `visitor_photo_slideshow` | Database name |
| `db.user` | `root` | XAMPP default database user |
| `db.password` | empty | XAMPP default password |
| `operator_pin_hash` | sample hash | Password hash for operator PIN (sample PIN: `1234`) |
| `session_hours` | `8` | Operator session duration |
| `max_file_mb` | `10` | Per-photo upload limit |
| `max_files` | `10` | Photos per upload |
| `max_prior_slides` | `30` | Number of earlier photos included in a returning visitor's job |
| `retention_days` | `30` | Retention period; `0` disables automatic deletion |
| `queue_stale_minutes` | `30` | Maximum age for pending jobs |
| `slide_duration_ms` | `5000` | Duration per slide |
| `poll_interval_ms` | `3000` | Display polling interval |
| `debug` | `false` | Whether API errors may expose exception messages |

## Local setup (XAMPP)

1. Start Apache and MySQL in the XAMPP Control Panel.
2. Copy the project folder into `C:\xampp\htdocs\visitor-photo-slideshow`.
3. Optionally copy `config.sample.php` to `config.php` and set the database credentials and a newly generated operator PIN hash.
4. Open `http://localhost/visitor-photo-slideshow/` in a browser. The application creates the database (if the configured MySQL user has permission) and tables on first use. Alternatively, import `sql/schema.sql` using phpMyAdmin after creating/selecting the database.
5. Open `display.php` on the TV/computer and `admin.php` for operator management. Change the sample operator PIN before using the system with real visitors.

Required PHP extensions listed by the project: `pdo_mysql`, `fileinfo` and `mbstring`.


## 3. Data Model

Two tables. `visitors` is keyed by a UUID; `photos` belongs to a visitor and uses an unsigned integer id for cheap admin operations.

### 3.1 Entity-Relationship (Mermaid)

```mermaid
erDiagram
    VISITORS ||--o{ PHOTOS : "has"
    VISITORS {
        char36 id PK "UUID"
        varchar60 name_display "as entered"
        varchar60 name_norm "lower/trim/collapse"
        char4 ident_last4 "nullable, 4 digits"
        tinyint consent "0/1"
        datetime3 consent_at "UTC ISO8601"
        datetime3 created_at "UTC"
        datetime3 last_seen_at "UTC"
    }
    PHOTOS {
        int_unsigned id PK "auto-increment"
        char36 visitor_id FK
        varchar64 filename "opaque uuid.ext"
        varchar100 mime "image/jpeg or image/png"
        int_unsigned bytes "size"
        datetime3 uploaded_at "UTC"
    }
```

### 3.2 SQL Schema (`server/src/db/schema.mysql.sql`)

```sql
-- =============================================================================
-- schema.mysql.sql
-- Visitor Photo Slideshow: MariaDB / MySQL version of the schema
-- (use in phpMyAdmin / XAMPP: open the "SQL" tab, paste, and run)
--
-- Requirements: MariaDB 10.2.1+ (or MySQL 8.0.16+) so CHECK constraints and
-- expression defaults work, and InnoDB so foreign keys work.
-- =============================================================================

CREATE DATABASE IF NOT EXISTS visitor_photo_slideshow
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

USE visitor_photo_slideshow;

CREATE TABLE IF NOT EXISTS visitors (
  id            CHAR(36)     NOT NULL,        -- random UUID from the app; not guessable/enumerable
  name_display  VARCHAR(60)  NOT NULL,        -- name as typed, shown back to the visitor
  name_norm     VARCHAR(60)  NOT NULL,        -- trimmed/lowercased/single-spaced; matching only
  ident_last4   CHAR(4)      NULL,            -- optional; NULL = no identifier given (treated as new each visit)
  consent       TINYINT(1)   NOT NULL,        -- 0/1; app refuses uploads unless 1
  consent_at    DATETIME(3)  NULL,            -- UTC; set exactly when consent = 1
  created_at    DATETIME(3)  NOT NULL DEFAULT (UTC_TIMESTAMP(3)),
  last_seen_at  DATETIME(3)  NOT NULL DEFAULT (UTC_TIMESTAMP(3)),

  PRIMARY KEY (id),
  KEY idx_visitors_lookup (name_norm, ident_last4),

  CONSTRAINT chk_visitors_name_display CHECK (CHAR_LENGTH(TRIM(name_display)) BETWEEN 1 AND 60),
  CONSTRAINT chk_visitors_name_norm    CHECK (CHAR_LENGTH(name_norm) BETWEEN 1 AND 60),
  CONSTRAINT chk_visitors_ident_last4  CHECK (ident_last4 IS NULL OR ident_last4 REGEXP '^[0-9]{4}$'),
  CONSTRAINT chk_visitors_consent      CHECK (consent IN (0, 1)),
  CONSTRAINT chk_visitors_consent_at   CHECK ((consent = 0 AND consent_at IS NULL)
                                           OR (consent = 1 AND consent_at IS NOT NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS photos (
  id           INT UNSIGNED  NOT NULL AUTO_INCREMENT,
  visitor_id   CHAR(36)      NOT NULL,
  filename     VARCHAR(64)   NOT NULL,                 -- "<uuid>.<ext>"; never contains names or original filenames
  mime         VARCHAR(100)  NOT NULL,
  bytes        INT UNSIGNED  NOT NULL,
  uploaded_at  DATETIME(3)   NOT NULL DEFAULT (UTC_TIMESTAMP(3)),

  PRIMARY KEY (id),
  UNIQUE KEY uq_photos_filename (filename),

  KEY idx_photos_visitor_uploaded (visitor_id, uploaded_at),
  KEY idx_photos_uploaded_at (uploaded_at),

  CONSTRAINT fk_photos_visitor FOREIGN KEY (visitor_id)
    REFERENCES visitors (id) ON DELETE CASCADE,
  CONSTRAINT chk_photos_mime  CHECK (mime LIKE 'image/%'),
  CONSTRAINT chk_photos_bytes CHECK (bytes > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

### 3.3 Notes on the Model

- **`visitors.id` is a UUID** — not guessable/enumerable, so a leaked id cannot be used to probe other visitors.
- **`photos.id` is `INT UNSIGNED AUTO_INCREMENT`** — cheap for admin list/delete; no PII.
- **`name_norm`** exists so lookups are case/whitespace insensitive without mutating the display name.
- **`ident_last4` is nullable** — matches the assumption that the identifier is optional (omitted → treated as new each visit). `NULL` rows are still indexed by MySQL; lookup is `WHERE name_norm = ? AND ident_last4 = ?`, and `NULL` never matches a supplied value, so null-identifier visitors are always treated as new.
- **`filename` is an opaque UUID** — no names or phone digits leak into filesystem paths or URLs.
- **`ON DELETE CASCADE`** deletes photo **rows** when a visitor is deleted. **It does not delete files** — `photoService` collects filenames first, deletes rows, then unlinks files.
- **Timestamps are `DATETIME(3)` in UTC** — millisecond precision, defaulted server-side via `UTC_TIMESTAMP(3)`. Cross-version safe; portable to managed MySQL.

---

## 4. Component and Request Flow

### 4.1 Components (Mermaid)

```mermaid
flowchart LR
    subgraph Client
      K[Kiosk page<br/>/]
      D[Display page<br/>/display]
      A[Admin page<br/>/admin]
    end

    subgraph Server["Express API (single instance)"]
      U[POST /api/photos]
      Q[GET /api/photos/feed]
      QA[POST /api/photos/feed/advance]
      Del[DELETE /api/admin/photos/:id]
      V[Validation<br/>multer + file-type]
      QS[Feed service<br/>DB-backed]
      Auth[requireOperator]
    end

    DB[(MySQL<br/>visitors, photos)]
    FS[(uploads/<br/>opaque files)]

    K -->|name, consent, files| U
    U --> V --> FS
    V --> DB
    D -->|poll every 2s| Q
    Q --> QS --> DB
    D -->|POST advance| QA --> QS
    D -->|GET /uploads/:file| FS
    A -->|PIN| Auth
    A -->|list/delete| Del --> DB
    Del --> FS
```

### 4.2 Upload Flow (sequence)

```mermaid
sequenceDiagram
    participant V as Visitor (Kiosk)
    participant API as Express
    participant Val as Validator
    participant DB as MySQL
    participant FS as uploads/
    participant Feed as Feed

    V->>API: POST /api/photos (name, last4?, consent, files[])
    API->>API: check consent (must be true) else 403
    API->>Val: per-file checks (type, size, magic bytes)
    Val-->>API: ok / reject (400/413/415)
    API->>DB: upsert visitor (find by name_norm+last4)
    API->>FS: write files under uuid names
    API->>DB: insert photo rows (one transaction)
    API->>Feed: enqueue slideshow job (new first, then prior)
    API-->>V: 201 {visitor_id, accepted, feed_position}
```

### 4.3 Display Flow (poll loop)

1. Display page calls `GET /api/photos/feed` every 2 s.
2. Server returns the **current job**: `{ job_id, visitor_name, returning, photos: [{url, duration_ms}] }` or `null` if idle.
3. Client plays each photo for `duration_ms` (default 5000), then advances.
4. When the job's photos are exhausted, the client calls `POST /api/photos/feed/advance` to mark it complete; the server promotes the next job.
5. If `null`, the client shows the idle "Welcome" screen.

This keeps **timing on the client** (smooth animation) while **ordering on the server** (authoritative FIFO). **Visitor ids are UUID strings; photo ids are unsigned integers.**

---

## 5. Concurrency Model

- **Uploads are validated before any write.** Files land in a temp path, then move to `uploads/` only after all checks pass and the DB transaction commits. Partial uploads never appear in the feed.
- **One visitor's set plays at a time (FIFO).** Concurrent uploads enqueue jobs; the display never interleaves two visitors' photos.
- **Self-append:** if a visitor uploads again while their own job is playing, new photos append to the **end** of their current job rather than interrupting.
- **`mysql2` pool with InnoDB.** Each upload's visitor upsert + photo inserts run inside a single transaction (`START TRANSACTION ... COMMIT`), so concurrent uploads cannot interleave partial writes. InnoDB row locks serialize FK writes; the feed service reads committed rows only.
- **Feed persistence:** the feed is derived from DB state plus an in-memory pointer; on restart it rebuilds from incomplete jobs. Jobs older than `QUEUE_STALE_MINUTES` (default 120) are dropped on resume.

---

## 6. Security and Privacy Posture (summary)

- Consent required server-side (not just client-side); recorded with timestamp and CHECK-constrained to be consistent with `consent`.
- Files served via an app route with opaque UUID names; no directory listing.
- Magic-byte validation prevents disguised executables.
- Retention job deletes photos older than `RETENTION_DAYS` (default 30); when a visitor has no remaining photos, the visitor row is deleted and files are unlinked by the service.
- Self-service deletion via name + last-4 hard-deletes photos and the visitor record.
- Admin routes guarded by `requireOperator` (signed session token in httpOnly cookie) + `loginRateLimit` on PIN attempts.
- No secrets in the repo; all tunables in `.env.example`.

Full privacy rationale lives in `ASSUMPTIONS.md` §2.

---

## 7. Known Limitations and Future Work

These are intentionally out of scope (see `ASSUMPTIONS.md` §7) but noted so the design's seams are explicit:

- **Horizontal scaling** would require object storage (S3) and a shared managed MySQL, plus a real queue (Redis) instead of in-memory pointer state.
- **Real user accounts** — currently a shared operator PIN.
- **Image moderation** (NSFW detection) before display.
- **Guardian consent flow** for minors.
- **Push transport** (SSE/WebSocket) instead of polling if slide cadence drops below ~2 s.

Each of these is a localized change: storage swaps behind the `/uploads/:file` route, DB swaps behind the service layer, transport swaps behind the feed endpoint contract.

---

## 8. Decision Log (quick reference)

| Decision | Alternative considered | Why chosen |
|---|---|---|
| MySQL | Postgres | XAMPP familiarity for local dev; real FK + CHECK support; schema ports cleanly. |
| `mysql2` pool + plain SQL | ORM (Prisma/Sequelize) | Plain SQL keeps queries explainable; no ORM abstraction to defend in the demo. |
| Local uploads | S3 | Single instance; swappable via one route. |
| Polling | WebSockets | Adequate for 5 s slides; far simpler. |
| Name + last-4 | Name only / email / code | Balances disambiguation vs PII minimization. |
| FIFO one-at-a-time | Interleaved | Keeps each visitor's story coherent on screen. |
| UUID visitor ids | Auto-increment | Not guessable/enumerable; photo ids stay `INT` for cheap admin ops. |
| httpOnly cookie session | localStorage token | Not readable by JS; mitigates XSS token theft. |

---
### 3.3 Notes on the Model

**Column purposes**

| Column | Purpose |
|---|---|
| `visitors.id` | Random UUID primary key, so visitor ids can't be guessed or enumerated. |
| `name_display` | Name exactly as typed, shown back to the visitor. |
| `name_norm` | Normalized name (trimmed, lowercased, single-spaced), used only for matching. |
| `ident_last4` | Last 4 digits of a phone number, stored as `CHAR(4)` to preserve format. `NULL` if the visitor skipped it. |
| `consent` | 0/1 flag for photo-use consent. |
| `consent_at` | UTC timestamp of consent. A CHECK requires it to be set exactly when `consent = 1`. |
| `created_at` | UTC time the visitor first registered. |
| `last_seen_at` | UTC time of the most recent visit, used for retention. |
| `photos.id` | Unsigned integer primary key, used for admin delete and slideshow ordering ties. |
| `photos.visitor_id` | Owner. Deleting the visitor deletes their photo rows (`ON DELETE CASCADE`). |
| `photos.filename` | Opaque `<uuid>.<ext>` name of the file in `uploads/`. Never contains the visitor's name or the original filename. |
| `photos.mime` | Validated image type, stored for response headers and admin display. |
| `photos.bytes` | File size, for admin display and sanity checks. |
| `photos.uploaded_at` | UTC upload time, used for feed ordering and retention. |

**Privacy risks and mitigations**

- **PII is minimal.** The only personal data is a name and an optional last-4 digits. No raw phone number, email, or original filename is stored, and file names are opaque UUIDs.
- **Weak identity check.** Anyone who knows a person's name and last 4 digits can load that person's prior photos, and there are only 10,000 possible values. The identifier is optional, so a visitor can stay anonymous, and a lookup returns only that one visitor's photos. The visitor-lookup endpoint is rate-limited (see §6). This is documented as an accepted, kiosk-grade risk in `ASSUMPTIONS.md` §1.2.
- **No enumeration.** Visitor ids are random UUIDs, so guessing `/api/.../visitor/1, 2, 3` doesn't work.
- **Indexes don't leak.** Indexes live inside the same MySQL database as the tables, protected by the same access controls. The database credentials are env vars, never committed.
- **Cascade deletes rows, not files.** `ON DELETE CASCADE` removes `photos` rows but leaves the images in `uploads/`. `photoService` collects the filenames first, deletes the rows, then unlinks the files.
- **Retention reaches visitors too.** Cleanup expires old photos **and** deletes visitors who have no remaining photos and are past retention, so the name and last-4 don't survive indefinitely. The `(visitor_id, uploaded_at)` index supports that check.
- **Consent is enforced by the app, not the database.** The CHECK ties `consent_at` to `consent`, but only `photoService` can refuse an upload without consent. A DB-level guard would need a trigger, left out to keep the schema easy to explain.
- **Uploads are public by design.** The display page needs unauthenticated image URLs, so UUID filenames are the only protection. Photo EXIF data (e.g., GPS) lives in the files, not the schema; stripping it is listed as a known limitation in §7.
### 4.4 API Endpoints

| Method | Path | Auth | Purpose |
|---|---|---|---|
| POST | `/api/visitors` | none (rate-limited) | Find-or-create visitor (name, last4?, consent) |
| POST | `/api/photos` | none (consent required) | Upload photos |
| GET | `/api/photos/feed` | none | Current slideshow job |
| POST | `/api/photos/feed/advance` | none | Mark current job complete |
| GET | `/uploads/:file` | none (opaque name) | Serve image file |
| POST | `/api/admin/login` | none (rate-limited) | Verify PIN, set session cookie |
| POST | `/api/admin/logout` | operator | Clear session cookie |
| GET | `/api/admin/photos` | operator | List all photos |
| DELETE | `/api/admin/photos/:id` | operator | Delete one photo + file |
| DELETE | `/api/admin/visitors/:id` | operator | Delete visitor + all photos + files |
