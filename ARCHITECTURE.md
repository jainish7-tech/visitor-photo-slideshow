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

flowchart LR
    subgraph Visitors
        P1[Phone / browser<br/>index.php kiosk]
        P2[Desktop browser<br/>index.php kiosk]
    end

    subgraph Apache["Apache + PHP application"]
        PAGE[PHP page shells<br/>index.php, display.php,<br/>admin.php]
        API[JSON API endpoints<br/>api/*.php]
        LOGIC[src PHP modules<br/>validation, visitors,<br/>photos, jobs, auth]
        PDO[PDO database layer<br/>src/db.php]
    end

    DB[(MySQL / MariaDB<br/>visitors, photos,<br/>jobs, rate_limits)]
    FS[(Local disk<br/>uploads/<uuid>.<ext>)]
    TV[TV / computer browser<br/>display.php]
    OP[Operator browser<br/>admin.php]

    P1 --> PAGE
    P2 --> PAGE
    PAGE --> API
    API --> LOGIC --> PDO --> DB
    LOGIC --> FS
    TV -->|GET api/feed.php<br/>polling| API
    TV -->|GET api/file.php?f=...| API
    TV -->|POST api/advance.php| API
    OP -->|PIN login / photo list / delete| API
```

## Stack choices

| Choice | Why | Alternatives considered |
| --- | --- | --- |
| **PHP 8.1+** | Runs the page shells and server-side application logic in the existing Apache/XAMPP environment. The project uses PHP modules and does not require a framework. | Laravel or Symfony would provide more framework facilities, but would add dependencies and conventions beyond this small application. |
| **Apache + XAMPP** | Provides the local web server and PHP runtime used by the documented setup. `.htaccess` disables directory listing and blocks access to private project directories. | Nginx or another Apache/PHP hosting setup could also run the application with suitable configuration. |
| **MySQL / MariaDB through PDO** | Stores visitor identity, photo metadata, persistent slideshow jobs and rate-limit counters. PDO uses prepared statements and exception mode. | SQLite could reduce setup for a single-user local installation, but the supplied project schema and connection layer use MySQL/MariaDB. |
| **Photos on local disk** | Image bytes are stored in `uploads/`; database rows store metadata and opaque filenames. This keeps binary files out of database rows and makes deletion direct. | Object storage would be more suitable if the application were deployed across multiple web servers. |
| **Vanilla JavaScript modules** | Handles upload interactions, visitor photo lookup/deletion, operator actions and slideshow polling without a frontend build step. | A frontend framework could be used, but is not required for the current pages and interactions. |
| **Polling with JSON endpoints** | The display periodically requests `api/feed.php`, plays a returned job and posts to `api/advance.php`. This works with ordinary HTTP requests and requires no persistent connection. | Server-Sent Events or WebSockets could push updates, but the current implementation uses polling. |
| **PHP sessions + password hashing** | Operator access uses `password_verify()` and a server-side session with an HttpOnly, SameSite=Strict cookie. | A separate identity provider or role-based account system would be needed for multiple operator accounts. |

## Data model

```mermaid
erDiagram
    VISITORS ||--o{ PHOTOS : owns
    VISITORS {
        char id PK "UUID"
        varchar name_display "Name as entered"
        varchar name_norm "Normalized name for matching"
        char ident_last4 "Optional last 4 phone digits"
        tinyint consent "Consent flag"
        datetime consent_at "UTC consent timestamp"
        datetime created_at
        datetime last_seen_at
    }
    PHOTOS {
        int id PK "Auto increment"
        char visitor_id FK
        varchar filename UK "UUID plus image extension"
        varchar mime
        int bytes
        datetime uploaded_at
    }
    JOBS {
        bigint seq PK "FIFO order"
        char id UK "UUID job id"
        text photo_ids "JSON array of photo IDs"
        datetime created_at
        datetime completed_at "Null while pending"
    }
    RATE_LIMITS {
        bigint id PK
        varchar bucket "login or lookup"
        varchar ip
        datetime created_at
    }
```

- `visitors` stores a UUID, the displayed name, a normalized name for matching, optional last-four digits, and consent timestamps.
- A returning visitor is matched by `name_norm + ident_last4`. A missing last-four value does not match an existing visitor, so that upload is treated as a new visitor.
- `photos` stores metadata only. The image bytes are kept in `uploads/` and filenames are generated UUIDs with an allowed extension.
- `photos.visitor_id` references `visitors.id` with `ON DELETE CASCADE`. The PHP photo service also removes the corresponding disk files when photos are deleted.
- `jobs` persists the slideshow FIFO queue because PHP requests do not share in-memory state. `seq` determines queue order; `photo_ids` is a JSON array containing the photos for that upload.
- `rate_limits` stores request attempts by bucket and IP address so limits continue to work across separate PHP requests.
- Indexes support visitor-photo lookup, newest-first operator listings, retention cleanup, pending queue lookup and rate-limit counting.

## Upload flow

```mermaid
sequenceDiagram
    participant Browser as Visitor browser
    participant API as api/upload.php
    participant Validate as PHP validation / photos
    participant Disk as uploads/
    participant DB as MySQL via PDO
    participant Queue as jobs table
    participant Display as display.php browser

    Browser->>API: POST multipart (name, last4?, consent, files[])
    API->>API: Check POST method and X-Requested-With header
    API->>API: Require consent = true
    API->>Validate: Validate visitor fields and file count
    Validate->>Validate: Check upload errors, size, MIME and image readability
    Validate->>Disk: Move files using UUID filenames
    Validate->>DB: Begin transaction
    DB->>DB: Find or create visitor
    DB->>DB: Insert photo metadata rows
    DB->>DB: Read capped earlier photos, if any
    DB->>Queue: Insert one FIFO job (new photos, then earlier photos)
    DB-->>Validate: Commit transaction
    Validate-->>API: Visitor and photo result
    API-->>Browser: 201 JSON success response
    Display->>API: GET api/feed.php (poll)
    API->>Queue: Read oldest pending job
    Queue-->>Display: Job and slide URLs
    Display->>API: GET api/file.php?f=UUID.ext
    Display->>API: POST api/advance.php after playback
```

If saving or inserting metadata fails, the upload handler rolls back an open database transaction and removes files already written during that request. The endpoint returns a structured JSON error through the shared API helper.

## Slideshow flow

```mermaid
sequenceDiagram
    participant TV as Display browser
    participant JS as assets/js/display.js
    participant Feed as api/feed.php
    participant Jobs as src/jobs.php
    participant DB as MySQL jobs/photos
    participant File as api/file.php
    participant Advance as api/advance.php

    JS->>Feed: GET feed.php (repeated polling)
    Feed->>Jobs: current_job()
    Jobs->>DB: Mark old pending jobs stale
    Jobs->>DB: Select oldest pending job by seq
    Jobs->>DB: Resolve photo IDs still present
    DB-->>Jobs: Job and existing photo records
    Jobs-->>Feed: Job with slide URLs, or null
    Feed-->>JS: JSON {job}
    loop Each slide in the job
        JS->>File: Load image by opaque UUID filename
        File-->>JS: Image bytes
        JS->>JS: Display for configured slide duration
    end
    JS->>Advance: POST {jobId}
    Advance->>DB: Set completed_at if still pending
    Advance-->>JS: 204
    JS->>Feed: Poll immediately for next job
```

- The display page is a browser page intended for a TV or computer screen. It does not require a keyboard.
- `display.js` polls at the configured `poll_interval_ms`. If requests fail, it increases the delay up to 30 seconds and retries.
- The server returns the oldest uncompleted job ordered by the auto-increment `seq` value.
- A job contains newly uploaded photos first, followed by up to `max_prior_slides` earlier photos for the same returning visitor, ordered oldest to newest.
- Photos deleted after a job was created are skipped when the job is resolved.
- The display preloads the next image, uses two image layers for transitions, skips images that fail to load, and calls `advance.php` after the job finishes.
- The advance operation is idempotent: updating an already completed or unknown job has no further effect.
- Jobs older than `queue_stale_minutes` are marked completed when the feed is read.

## Visitor photo management

The kiosk page (`index.php`) has two modes: upload and “My photos / delete”.

```mermaid
flowchart TD
    A[Visitor opens index.php] --> B{Choose mode}
    B -->|Upload| C[Enter name, optional last 4,<br/>select photos and consent]
    C --> D[POST api/upload.php]
    D --> E[Success view and queued photo preview]
    B -->|My photos / delete| F[Enter name and last 4 digits]
    F --> G[POST api/my-photos.php]
    G --> H{Matching photos found?}
    H -->|No| I[Show not-found message]
    H -->|Yes| J[Select photos]
    J --> K[DELETE api/my-photos.php<br/>with selected photo IDs]
    K --> L[Delete database rows and disk files]
```

- Looking up and deleting photos requires both the visitor name and the same last four digits used at upload.
- The server checks that the selected photo IDs belong to the matched visitor before deleting them.
- If the visitor's final photo is deleted, the visitor row is also removed.
- The kiosk resets the upload success view after 30 seconds and resets an idle photo-management view after 60 seconds.

## Operator flow

- `admin.php` provides the operator page shell.
- `api/admin-login.php` verifies the configured PIN with `password_verify()` and creates a PHP session.
- `api/admin-photos.php` requires an active operator session to list all uploaded photos or delete one photo.
- `api/admin-logout.php` clears and destroys the operator session.
- Failed PIN attempts are rate-limited to 5 attempts per 15 minutes per IP.

## Concurrency and persistence

- **Request state:** PHP handles each HTTP request independently. The slideshow queue and rate-limit counters are stored in MySQL rather than relying on PHP process memory.
- **Photo names:** Uploaded files use random UUID filenames, preventing ordinary filename collisions and avoiding visitor names in public image URLs.
- **Database writes:** Upload metadata and the corresponding slideshow job are inserted inside a PDO transaction. If the transaction fails, the handler rolls it back and removes files written for that upload.
- **Visitor creation:** The unique index on `(name_norm, ident_last4)` prevents duplicate identities when concurrent first uploads use the same name and last-four digits. The visitor service handles a duplicate-key race by re-reading the matching row.
- **Queue order:** `jobs.seq` is an auto-increment value and pending jobs are selected in ascending order. A single upload creates one job containing its complete ordered photo list, so photos from separate jobs are not intentionally mixed.
- **Display polling:** The browser ignores the job it has already finished locally until the server confirms the advance request. If advancing fails, the browser retries with backoff.
- **Multiple display clients:** The project has a shared database queue, but it does not implement a separate per-display queue or an exclusive display lease. The documented flow is one display client consuming the queue.

## Privacy and security controls

| Risk | Control |
| --- | --- |
| Photos shown without permission | Consent is required in the browser and independently enforced by `api/upload.php` before validation or storage. Consent state and timestamp are stored with the visitor record. |
| Visitor names exposed in filenames | Stored filenames are random UUIDs with an allowed extension; names are not used as file paths. |
| Direct browsing of uploaded files | `uploads/.htaccess` denies direct web access; images are served through `api/file.php`. |
| Path traversal through image requests | `api/file.php` accepts only a UUID filename with `.jpg`, `.png` or `.webp`, then checks that the file exists. |
| Spoofed image extensions or MIME types | The server checks MIME using `finfo` and verifies readability with `getimagesize`; only JPEG, PNG and WebP are accepted. |
| Oversized uploads | Per-file and per-request limits are checked in PHP configuration and application settings (`max_file_mb`, `max_files`). |
| SQL injection | Database queries use PDO prepared statements for user-supplied values. |
| Cross-site request forgery on state-changing API calls | State-changing endpoints require the `X-Requested-With: fetch` header. |
| Operator access by unauthorised users | Operator PIN is checked with `password_verify`; protected endpoints require an unexpired server-side session. |
| Session theft / script access to session cookie | Session cookie is HttpOnly and SameSite=Strict; Secure is enabled when HTTPS is detected. |
| Brute-force PIN and visitor lookup attempts | Failed login attempts and visitor lookup/delete requests are rate-limited by IP and time window. |
| Stored script injection through visitor names | Browser UI uses `textContent` and DOM construction for user-provided display text rather than inserting visitor names as HTML. |
| Visitor changes their mind | Visitors can find and delete selected photos; operator can also delete photos. Deleting the last photo removes the visitor identity row. |
| Indefinite retention of old photos | `retention_days` controls periodic cleanup of old photos, idle visitor rows and completed queue records. |
| Private source/configuration files exposed | `.htaccess` blocks web access to `src/`, `sql/`, `partials/`, `uploads/` and `config*.php`; directory listing is disabled. |

## Configuration and deployment notes

- Copy `config.sample.php` to `config.php` and set the database credentials and a private operator PIN hash.
- The sample configuration uses the XAMPP default MySQL account and includes a demo PIN. These values must be changed before a public deployment.
- `src/db.php` connects through PDO MySQL. If the configured database does not exist, it attempts to create it using the configured database account, then creates the schema when the expected tables are absent.
- `sql/schema.sql` defines the MySQL/MariaDB tables and indexes. The schema comments specify MariaDB 10.2.1+ / MySQL 8.0.16+ with InnoDB.
- Required PHP extensions documented by the project are `pdo_mysql`, `fileinfo` and `mbstring`.
- PHP's `upload_max_filesize` and `post_max_size` must be compatible with the application's configured upload limits.
- Uploaded image files are stored locally in `uploads/`; this design assumes one application host and a writable uploads directory.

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
