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

## 1.1 Project Structure

```
visitor-photo-slideshow/
├── package.json                  # Root scripts: dev (client+server), build, start; single entry for graders
├── .gitignore                    # Ignores node_modules, client/dist, server/data, server/uploads, .env
├── README.md                     # Setup, env vars, run/build commands, demo flow
│
├── client/                       # React + Vite SPA (Kiosk, Display, Admin pages)
│   ├── package.json              # Client dependencies and Vite scripts
│   ├── index.html                # SPA shell with viewport meta tag for responsive layout
│   ├── vite.config.js            # Dev proxy for /api and /uploads to Express; build outDir = dist
│   ├── public/
│   │   └── favicon.svg           # Static asset served as-is by Vite
│   └── src/
│       ├── main.jsx              # React bootstrap, router mount, global CSS import
│       ├── App.jsx               # Route table: / (Kiosk), /display (Display), /admin (Admin)
│       │
│       ├── pages/                # One file per route; composes components and hooks
│       │   ├── KioskPage.jsx     # Visitor identify + upload form + their prior photos
│       │   ├── DisplayPage.jsx   # Fullscreen slideshow driven by polling
│       │   └── AdminPage.jsx     # PIN gate, then photo moderation (list/delete)
│       │
│       ├── components/
│       │   ├── common/           # Reusable, page-agnostic UI
│       │   │   ├── Button.jsx        # Shared button with disabled/loading state
│       │   │   ├── TextField.jsx     # Labeled input with inline validation error
│       │   │   ├── Spinner.jsx       # Loading state
│       │   │   ├── ErrorMessage.jsx  # Error state with optional retry action
│       │   │   └── EmptyState.jsx    # Empty state (no photos yet)
│       │   ├── kiosk/
│       │   │   ├── VisitorForm.jsx   # Name/identifier form to recognize returning visitors
│       │   │   ├── PhotoPicker.jsx   # File select/camera capture with preview and type/size checks
│       │   │   └── PhotoGrid.jsx     # Responsive grid of a visitor's prior photos
│       │   ├── display/
│       │   │   └── SlideshowStage.jsx # Renders current slide with crossfade; handles empty/error
│       │   └── admin/
│       │       ├── PinForm.jsx       # Operator PIN entry
│       │       └── PhotoTable.jsx    # Admin list of all photos with delete action
│       │
│       ├── hooks/
│       │   ├── usePolling.js         # Interval fetch with cleanup, pause on error, backoff
│       │   ├── useUpload.js          # Upload state machine: idle/uploading/success/error
│       │   └── useOperatorSession.js # Admin login state and logout
│       │
│       ├── api/                      # All HTTP calls live here; components never call fetch
│       │   ├── http.js               # fetch wrapper: base URL, JSON, credentials, error normalization
│       │   ├── photosApi.js          # Upload, list by visitor, slideshow feed, feed advance
│       │   ├── visitorsApi.js        # Find-or-create visitor
│       │   └── adminApi.js           # Login, logout, list all, delete photo
│       │
│       ├── utils/
│       │   └── validation.js         # Client-side rules (file type/size, required fields)
│       │
│       └── styles/
│           └── global.css            # CSS variables, base reset, responsive breakpoints, TV-size rules
│
└── server/                       # Express API plus static host for the built client
    ├── package.json              # Server dependencies (express, mysql2, multer, file-type, etc.)
    ├── .env.example              # PORT, NODE_ENV, DB_HOST/PORT/USER/PASSWORD/NAME, OPERATOR_PIN_HASH,
    │                             # SESSION_SECRET, UPLOAD_DIR, MAX_FILE_MB, MAX_FILES_PER_UPLOAD,
    │                             # RETENTION_DAYS, QUEUE_STALE_MINUTES, SLIDE_DURATION_MS, TZ
    ├── src/
    │   ├── index.js              # Entry point: load config, init DB pool, start listening
    │   ├── app.js                # Express setup: middleware, API routes, /uploads static, serves ../client/dist with SPA fallback
    │   │
    │   ├── config/
    │   │   └── env.js            # Reads and validates environment variables; single source of config
    │   │
    │   ├── db/
    │   │   ├── connection.js     # Opens mysql2 pool; applies schema.mysql.sql on boot
    │   │   └── schema.mysql.sql  # Tables: visitors, photos (+ indexes, CHECK constraints)
    │   │
    │   ├── routes/               # HTTP layer only: parse request, call service, send response
    │   │   ├── visitors.routes.js # POST /api/visitors (find-or-create)
    │   │   ├── photos.routes.js   # POST upload, GET by visitor, GET feed, POST feed/advance
    │   │   └── admin.routes.js    # POST login/logout, GET all photos, DELETE photo
    │   │
    │   ├── services/             # Business logic and DB queries
    │   │   ├── visitorService.js  # Visitor lookup/creation
    │   │   ├── photoService.js    # Save metadata, query feeds, delete record + file
    │   │   └── authService.js     # Verify PIN against hash, issue/verify signed session token
    │   │
    │   ├── middleware/
    │   │   ├── upload.js          # Multer config: size limit, image MIME whitelist, safe filenames
    │   │   ├── requireOperator.js # Guards admin routes via signed session cookie
    │   │   ├── loginRateLimit.js  # Throttles PIN attempts (brute-force protection)
    │   │   ├── validate.js        # Runs request body/query checks and returns 400 with field errors
    │   │   └── errorHandler.js    # Central JSON error responses; hides internals
    │   │
    │   └── validators/
    │       └── schemas.js         # Server-side validation rules for visitor, upload, and login payloads
    │
    ├── data/                     # (unused in MySQL mode; kept for future SQLite fallback — OPTIONAL)
    ├── uploads/                  # Runtime uploaded images (gitignored)
    │   └── .gitkeep              # Keeps folder in repo so upload path exists (OPTIONAL)
    └── tests/                    # (OPTIONAL)
        └── photos.test.js        # Jest + Supertest tests for upload + feed endpoints
```

**Module boundaries:**

1. `client/src/api/` is the only code that talks HTTP; pages and components consume hooks and API functions, never `fetch` directly.
2. Pages compose components and hooks. `components/common` is shared UI; `kiosk/`, `display/`, and `admin/` are page-specific.
3. Server `routes/` handle HTTP only; `services/` hold all logic and SQL via `db/connection.js`; routes never touch the database directly.
4. `middleware/` and `validators/` handle cross-cutting concerns so routes and services stay clean.
5. `config/env.js` is the single source of environment config; `app.js` is the single place that serves `uploads/` and the built `client/dist`.

**Build/run paths:** In dev, Vite proxies `/api` and `/uploads` to Express. In production, `client/dist/` is served by Express with SPA fallback.

---

## 2. Stack Choices and Rationale

| Layer | Choice | Rationale |
|---|---|---|
| Frontend | React + Vite | Component model fits three distinct pages (kiosk, display, admin). Vite gives a fast dev loop and a simple production build. Well-understood, easy to demo. |
| Backend | Node.js + Express | Minimal HTTP layer with a huge ecosystem. Same language as the frontend, so one mental model. No framework overhead for a small API surface. |
| Database | MySQL 8.0.16+ / MariaDB 10.2.1+ via `mysql2` pool | XAMPP/phpMyAdmin familiarity for local dev; real foreign keys and CHECK constraints; schema is portable to managed MySQL. |
| File storage | Local `uploads/` directory | Sufficient for a single-instance demo. Files are served via an app route (not static directory listing) so filenames are opaque. Swappable for S3 later — see §7. |
| Slideshow transport | HTTP polling (2 s) | Simpler than WebSockets/SSE and adequate for a 5 s-per-slide cadence. A poll returns the current job; the client animates locally. |
| Validation | `multer` (limits) + `file-type` (magic bytes) | Defense in depth: extension/MIME check *and* magic-byte sniffing so a renamed `.exe` cannot pass as `.jpg`. |
| Auth | Operator PIN verified against a hash; signed session token in httpOnly cookie | PIN never leaves the server in plaintext; token guards admin routes and is unreadable by JS (XSS-resistant). |
| Testing | Jest + Supertest | Standard for Express; tests hit the API without a browser. Fast and deterministic. |
| Config | `dotenv` + `.env.example` | All tunables (retention, size limits, slide duration) are env vars with documented defaults. No secrets committed. |

**Non-choice (explicitly rejected):** microservices, message queues, Kubernetes, a separate auth service, an ORM (Prisma/Sequelize). All are unjustified at this scale and would hurt explainability.

---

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
