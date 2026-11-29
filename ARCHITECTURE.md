# ARCHITECTURE

This document describes the stack, project structure, data model, and request/display flows for the **Visitor Photo Slideshow** web application. It is intended to be read alongside `ASSUMPTIONS.md` (requirement gaps) and `README.md` (setup/run).

---

## 1. System Overview

The application has three runtime surfaces sharing one backend:

1. **Kiosk page** (`/`) — a visitor enters their name, (optional) last-4 phone digits, ticks consent, and uploads up to 5 photos.
2. **Display page** (`/display`) — a full-screen slideshow on a TV/monitor. It polls the backend for the current slideshow job and plays each photo for a fixed duration.
3. **Admin page** (`/admin`) — PIN-gated operator area for photo moderation (list/delete).

It is a **single-instance web deployment**: one Node process, one SQLite file, one local `uploads/` directory. This is a deliberate demo-scale choice (see §2).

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
│       │   ├── photosApi.js          # Upload, list by visitor, slideshow feed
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
    ├── package.json              # Server dependencies (express, better-sqlite3, multer, etc.)
    ├── .env.example              # PORT, OPERATOR_PIN_HASH, SESSION_SECRET, UPLOAD_DIR, DB_PATH, MAX_FILE_MB
    ├── src/
    │   ├── index.js              # Entry point: load config, init DB, start listening
    │   ├── app.js                # Express setup: middleware, API routes, /uploads static, serves ../client/dist with SPA fallback
    │   │
    │   ├── config/
    │   │   └── env.js            # Reads and validates environment variables; single source of config
    │   │
    │   ├── db/
    │   │   ├── connection.js     # Opens better-sqlite3 database and applies schema on startup
    │   │   └── schema.sql        # Tables: visitors, photos (+ indexes)
    │   │
    │   ├── routes/               # HTTP layer only: parse request, call service, send response
    │   │   ├── visitors.routes.js # POST /api/visitors (find-or-create)
    │   │   ├── photos.routes.js   # POST upload, GET by visitor, GET slideshow feed
    │   │   └── admin.routes.js    # POST login/logout, GET all photos, DELETE photo
    │   │
    │   ├── services/             # Business logic and DB queries
    │   │   ├── visitorService.js  # Visitor lookup/creation
    │   │   ├── photoService.js    # Save metadata, query feeds, delete record + file
    │   │   └── authService.js     # Verify PIN against hash, issue/verify signed session token
    │   │
    │   ├── middleware/
    │   │   ├── upload.js          # Multer config: size limit, image MIME whitelist, safe filenames
    │   │   ├── requireOperator.js # Guards admin routes via session cookie
    │   │   ├── loginRateLimit.js  # Throttles PIN attempts (brute-force protection)
    │   │   ├── validate.js        # Runs request body/query checks and returns 400 with field errors
    │   │   └── errorHandler.js    # Central JSON error responses; hides internals
    │   │
    │   └── validators/
    │       └── schemas.js         # Server-side validation rules for visitor, upload, and login payloads
    │
    ├── data/                     # Runtime SQLite file (gitignored)
    │   └── .gitkeep              # Keeps folder in repo so DB path exists (OPTIONAL)
    ├── uploads/                  # Runtime uploaded images (gitignored)
    │   └── .gitkeep              # Keeps folder in repo so upload path exists (OPTIONAL)
    └── tests/                    # (OPTIONAL)
        └── photos.test.js        # Smoke test for upload + slideshow feed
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
| Database | SQLite via `better-sqlite3` | Zero operational setup; the DB is a single file. Synchronous API removes async race complexity for a demo. Schema is plain SQL and ports to Postgres with minimal changes. |
| File storage | Local `uploads/` directory | Sufficient for a single-instance demo. Files are served via an app route (not static directory listing) so filenames are opaque. Swappable for S3 later — see §7. |
| Slideshow transport | HTTP polling (2 s) | Simpler than WebSockets/SSE and adequate for a 5 s-per-slide cadence. A poll returns the current job; the client animates locally. |
| Validation | `multer` (limits) + `file-type` (magic bytes) | Defense in depth: extension/MIME check *and* magic-byte sniffing so a renamed `.exe` cannot pass as `.jpg`. |
| Auth | Signed session token in httpOnly cookie | Operator PIN verified against a hash; token guards admin routes. Cheap and adequate for a demo. |
| Testing | Jest + Supertest | Standard for Express; tests hit the API without a browser. Fast and deterministic. |
| Config | `dotenv` + `.env.example` | All tunables (retention, size limits, slide duration) are env vars with documented defaults. No secrets committed. |

**Non-choice (explicitly rejected):** microservices, message queues, Kubernetes, a separate auth service. All are unjustified at this scale and would hurt explainability.

---

## 3. Data Model

Two tables. `visitors` is keyed by a normalized identifier; `photos` belongs to a visitor.

### 3.1 Entity-Relationship (Mermaid)

```mermaid
erDiagram
    VISITORS ||--o{ PHOTOS : "has"
    VISITORS {
        integer id PK
        text name_display "as entered"
        text name_norm "lower/trim/collapse"
        text ident_last4 "nullable, 4 digits"
        integer consent "0/1"
        text consent_at "ISO8601 UTC"
        text created_at "ISO8601 UTC"
        text last_seen_at "ISO8601 UTC"
    }
    PHOTOS {
        integer id PK
        integer visitor_id FK
        text filename "opaque uuid.ext"
        text mime "image/jpeg or image/png"
        integer bytes "size"
        text uploaded_at "ISO8601 UTC"
    }
```

### 3.2 SQL Schema (`server/src/db/schema.sql`)

```sql
PRAGMA foreign_keys = ON;

CREATE TABLE IF NOT EXISTS visitors (
  id            INTEGER PRIMARY KEY AUTOINCREMENT,
  name_display  TEXT    NOT NULL,
  name_norm     TEXT    NOT NULL,
  ident_last4   TEXT,                          -- nullable: identifier is optional
  consent       INTEGER NOT NULL DEFAULT 0,    -- 0/1
  consent_at    TEXT,                          -- ISO8601 UTC
  created_at    TEXT    NOT NULL,
  last_seen_at  TEXT    NOT NULL
);

-- Lookup key for returning-visitor detection.
CREATE INDEX IF NOT EXISTS idx_visitors_lookup
  ON visitors (name_norm, COALESCE(ident_last4, ''));

CREATE TABLE IF NOT EXISTS photos (
  id          INTEGER PRIMARY KEY AUTOINCREMENT,
  visitor_id  INTEGER NOT NULL REFERENCES visitors(id) ON DELETE CASCADE,
  filename    TEXT    NOT NULL UNIQUE,         -- opaque uuid.ext, no PII
  mime        TEXT    NOT NULL,
  bytes       INTEGER NOT NULL,
  uploaded_at TEXT    NOT NULL
);

CREATE INDEX IF NOT EXISTS idx_photos_visitor
  ON photos (visitor_id, uploaded_at);
```

### 3.3 Notes on the Model

- **`name_norm`** exists so lookups are case/whitespace insensitive without mutating the display name.
- **`ident_last4` is nullable** — matches the assumption that the identifier is optional (omitted → treated as new each visit).
- **`filename` is an opaque UUID** — no names or phone digits leak into filesystem paths or URLs.
- **`ON DELETE CASCADE`** implements the "delete my photos" action in one statement.
- **Timestamps are UTC ISO8601 strings** — SQLite has no native datetime; strings sort correctly and are portable.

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
      Del[DELETE /api/admin/photos/:id]
      V[Validation<br/>multer + file-type]
      QS[Feed service<br/>DB-backed]
      Auth[requireOperator]
    end

    DB[(SQLite<br/>visitors, photos)]
    FS[(uploads/<br/>opaque files)]

    K -->|name, consent, files| U
    U --> V --> FS
    V --> DB
    D -->|poll every 2s| Q
    Q --> QS --> DB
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
    participant DB as SQLite
    participant FS as uploads/
    participant Feed as Feed

    V->>API: POST /api/photos (name, last4?, consent, files[])
    API->>API: check consent (must be true) else 403
    API->>Val: per-file checks (type, size, magic bytes)
    Val-->>API: ok / reject (400/413/415)
    API->>DB: upsert visitor (find by name_norm+last4)
    API->>FS: write files under uuid names
    API->>DB: insert photo rows
    API->>Feed: enqueue slideshow job (new first, then prior)
    API-->>V: 201 {visitor_id, accepted, feed_position}
```

### 4.3 Display Flow (poll loop)

1. Display page calls `GET /api/photos/feed` every 2 s.
2. Server returns the **current job**: `{ job_id, visitor_name, returning, photos: [{url, duration_ms}] }` or `null` if idle.
3. Client plays each photo for `duration_ms` (default 5000), then advances.
4. When the job's photos are exhausted, the client calls `POST /api/photos/feed/advance` to mark it complete; the server promotes the next job.
5. If `null`, the client shows the idle "Welcome" screen.

This keeps **timing on the client** (smooth animation) while **ordering on the server** (authoritative FIFO).

---

## 5. Concurrency Model

- **Uploads are validated before any write.** Files land in a temp path, then move to `uploads/` only after all checks pass and the DB transaction commits. Partial uploads never appear in the feed.
- **One visitor's set plays at a time (FIFO).** Concurrent uploads enqueue jobs; the display never interleaves two visitors' photos.
- **Self-append:** if a visitor uploads again while their own job is playing, new photos append to the **end** of their current job rather than interrupting.
- **`better-sqlite3` is synchronous**, so within the single Node process, DB writes are serialized — no write-write races. This is a deliberate simplification justified by the single-instance assumption.
- **Feed persistence:** the feed is derived from DB state plus an in-memory pointer; on restart it rebuilds from incomplete jobs. Jobs older than `QUEUE_STALE_MINUTES` (default 120) are dropped on resume.

---

## 6. Security and Privacy Posture (summary)

- Consent required server-side (not just client-side); recorded with timestamp.
- Files served via an app route with opaque UUID names; no directory listing.
- Magic-byte validation prevents disguised executables.
- Retention job deletes photos older than `RETENTION_DAYS` (default 30) and cascades the visitor row when it has no photos.
- Self-service deletion via name + last-4 hard-deletes photos and the visitor record.
- Admin routes guarded by `requireOperator` (signed session token in httpOnly cookie) + `loginRateLimit` on PIN attempts.
- No secrets in the repo; all tunables in `.env.example`.

Full privacy rationale lives in `ASSUMPTIONS.md` §2.

---

## 7. Known Limitations and Future Work

These are intentionally out of scope (see `ASSUMPTIONS.md` §7) but noted so the design's seams are explicit:

- **Horizontal scaling** would require object storage (S3) and a shared DB (Postgres), and a real queue (Redis) instead of in-memory pointer state.
- **Real user accounts** — currently a shared operator PIN.
- **Image moderation** (NSFW detection) before display.
- **Guardian consent flow** for minors.
- **Push transport** (SSE/WebSocket) instead of polling if slide cadence drops below ~2 s.

Each of these is a localized change: storage swaps behind the `/uploads/:file` route, DB swaps behind the service layer, transport swaps behind the feed endpoint contract.

---

## 8. Decision Log (quick reference)

| Decision | Alternative considered | Why chosen |
|---|---|---|
| SQLite | Postgres | Zero ops at demo scale; schema ports cleanly. |
| Local uploads | S3 | Single instance; swappable via one route. |
| Polling | WebSockets | Adequate for 5 s slides; far simpler. |
| Name + last-4 | Name only / email / code | Balances disambiguation vs PII minimization. |
| FIFO one-at-a-time | Interleaved | Keeps each visitor's story coherent on screen. |
| Sync SQLite driver | Async driver | Removes write races in a single-process design. |

---

