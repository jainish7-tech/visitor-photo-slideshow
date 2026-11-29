## 1.1 Project Structure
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

**Module boundaries:**
1. `client/src/api/` is the only code that talks HTTP; pages and components consume hooks and API functions, never `fetch` directly.
2. Pages compose components and hooks. `components/common` is shared UI; `kiosk/`, `display/`, and `admin/` are page-specific.
3. Server `routes/` handle HTTP only; `services/` hold all logic and SQL via `db/connection.js`; routes never touch the database directly.
4. `middleware/` and `validators/` handle cross-cutting concerns so routes and services stay clean.
5. `config/env.js` is the single source of environment config; `app.js` is the single place that serves `uploads/` and the built `client/dist`.

**Build/run paths:** In dev, Vite proxies `/api` and `/uploads` to Express. In production, `client/dist/` is served by Express with SPA fallback.
