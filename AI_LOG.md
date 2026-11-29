# AI Log — Visitor Photo Slideshow

Full session log reconstructed from every prompt/response in this build.
Format: **What I asked / What the AI gave / What I kept / What I changed / Lesson.**

---

## Entry 1 — Project structure (Prompt 1)

**What I asked:** "Produce ONLY the project structure for the Visitor Photo Slideshow web application" with the fixed stack and the 7 technical requirements, in Role/Objective/Context/Instructions/Notes format.

**What the AI gave:** A full folder tree with one-line purposes per file, plus a list of optional files to drop and a summary of module boundaries.

**What I kept:** The whole tree.

**What I changed:**
- Dropped `server/data/.gitkeep` and `server/uploads/.gitkeep` — the server creates these folders at startup, so the placeholders are redundant.
- Kept `loginRateLimit.js` (cheap, supports "secure authentication") and `TextField.jsx` (makes form validation reusable, a stated requirement).

**Why this mattered:** The tree correctly separated `api/` (HTTP only) from `hooks/` (state) from `pages/` (composition) — that modularity is what the assignment grades, and it forced me to decide what's shared (`components/common`) vs page-specific.

---

## Entry 2 — First schema attempt (Prompt 2, superseded)

**What I asked:** (Prompt 2) "Produce ONLY the MySQL/MariaDB schema" with the fixed stack, indexes, CHECK constraints, and the cascade-does-not-delete-files caveat.

**What the AI gave:** A first MySQL draft with `visitors` and `photos` tables, a UUID `id`, `name_norm`, `ident_last4` with a `REGEXP` check, `consent` + `consent_at` consistency check, and a `FOREIGN KEY … ON DELETE CASCADE`.

**What was wrong:** The output was MySQL-shaped but the surrounding docs were still SQLite. I kept the DDL for later reconciliation (Entry 3), and did not adopt the AI's surrounding commentary until the engine question was settled.

**Lesson:** a single artifact can be correct while the project around it is inconsistent. Hold the artifact, fix the project, then re-validate.

---

## Entry 3 — Reconciling schema with architecture docs

**What I asked:** (Prompt 2) "Produce ONLY the MySQL/MariaDB schema" with the fixed stack, indexes, CHECK constraints, and the cascade-does-not-delete-files caveat.

**What the AI gave:** A correct MySQL DDL (UUID visitors, auto-increment photos, nullable `ident_last4` with `REGEXP` check, consent consistency check, FK `ON DELETE CASCADE`, three indexes, InnoDB/utf8mb4 everywhere, header warning about files).

**What was wrong (in the repo, not the DDL):** `ARCHITECTURE.md` and `ASSUMPTIONS.md` still described SQLite (`better-sqlite3`, `DB_PATH`, `COALESCE` index, `integer id PK`). The schema file and the docs contradicted each other, and `.env.example` used `DB_PATH` instead of MySQL connection vars. The auth descriptions also disagreed (shared secret in URL vs signed httpOnly cookie).

**How I noticed:** Ran a consistency pass across `ARCHITECTURE.md`, `ASSUMPTIONS.md`, the project tree, `.env.example`, and the schema file. 18 mismatches found (5 high, 5 medium, 8 low).

**How I fixed it:**
- Rewrote `ARCHITECTURE.md` §2/§3/§5/§7/§8 for MySQL + `mysql2` pool.
- Updated the ER diagram and decision log to MySQL types.
- Renamed the schema file to `schema.mysql.sql` and updated the tree.
- Aligned `ASSUMPTIONS.md` §5.2 (MySQL) and §5.4 (PIN → signed httpOnly cookie).
- Expanded `.env.example` var list and removed `DB_PATH`.
- Documented that `ON DELETE CASCADE` removes rows only; the service unlinks files.

**Lesson:** the AI produced a correct artifact, but the **cross-document consistency** is the actual work the assignment grades. I now run a consistency check after every prompt.

---

## Entry 4 — Second MySQL schema attempt (duplicate of Entry 3's input)

**What I asked:** (Prompt 2 again) "Produce ONLY the MySQL/MariaDB schema" with the same fixed stack and constraints.

**What the AI gave:** A near-identical MySQL DDL to Entry 3, with the same `visitors` / `photos` split and the same header warning.

**What I did:** Compared it to the file already committed in `server/src/db/schema.mysql.sql`. No changes were needed — the artifact was stable across two independent generations, which is a good sign the DDL itself is correct.

**Lesson:** when two independent generations converge, treat the artifact as settled and move on. Don't keep regenerating the same file.

---

## Entry 5 — Schema output used the wrong database engine

**What I asked:** (Prompt 2) "Produce ONLY the MySQL/MariaDB schema" with fixed stack, indexes, CHECK constraints, and the cascade-does-not-delete-files caveat.

**What the AI gave:** A very thorough **SQLite** schema — `PRAGMA foreign_keys`, `strftime()` defaults, `TEXT` UUID, `GLOB` for the last-4 check, and an expression index `COALESCE(ident_last4, '')`. The column explanations, privacy analysis, and gap analysis were excellent and stack-agnostic. But the DDL would not run in MySQL.

**How I noticed:** The first line was `PRAGMA foreign_keys = ON;` — that's SQLite-only. I had already reconciled all docs to MySQL in Entry 3, so this output was a regression to the old stack.

**How I fixed it:**
- Kept the correct MySQL DDL I already had in `server/src/db/schema.mysql.sql`.
- Merged the AI's **column-purpose table**, **privacy risks and mitigations**, and **gap analysis** into `ARCHITECTURE.md` §3.3 — they're engine-agnostic and genuinely valuable.
- Acted on the four real gaps the AI flagged: added a retention job, a visitor-deletion route, consent to the UI and validators, and rate-limiting on the visitor-lookup endpoint. Recorded them in `ARCHITECTURE.md` §4.4 and the tree.
- Added the accepted kiosk-grade identity risk to `ASSUMPTIONS.md` §1.2.
- Ignored the "SQLite-specific syntax and Postgres portability" table — irrelevant for MySQL.

**Lesson:** always check the first line of a schema for `PRAGMA` — it's the tell that the AI silently reverted to SQLite. The AI's **analysis** was reusable even when its **DDL** wasn't; I should separate "keep the reasoning" from "keep the code."

---

## Entry 6 — PHP/MySQL variant of the schema (MariaDB/XAMPP target)

**What I asked:** Provide the file `schema.mysql.sql` again, now targeted at MariaDB 10.2.1+ / MySQL 8.0.16+ on XAMPP, with the two-table `visitors` / `photos` design, UTC `DATETIME(3)` defaults, and the "cascade does not delete files" caveat kept in the header.

**What the AI gave:** A single-file DDL containing:
- `CREATE DATABASE IF NOT EXISTS visitor_photo_slideshow` with `utf8mb4` / `utf8mb4_unicode_ci`.
- `visitors` with `CHAR(36)` UUID primary key, `name_norm`, optional `ident_last4`, consent + consent_at consistency check, `idx_visitors_lookup (name_norm, ident_last4)` as a **non-unique** index.
- `photos` with `INT UNSIGNED AUTO_INCREMENT` id, `uq_photos_filename`, `idx_photos_visitor_uploaded`, `idx_photos_uploaded_at`, `fk_photos_visitor … ON DELETE CASCADE`, `CHECK (mime LIKE 'image/%')`, `CHECK (bytes > 0)`.
- Header comments documenting the timestamp convention and the "service must unlink files" caveat.

**What I noticed — important difference from Entry 3:** this version deliberately made `idx_visitors_lookup` **non-unique**, with the explicit comment "Non-unique on purpose: visitors without an identifier are always treated as new." That is a real design change from the `UNIQUE (name_norm, ident_last4)` version in the repo's `schema.sql`, and it needs to be reconciled with the app-level identity rule.

**What I did:**
- Adopted this file as `schema.mysql.sql` for the XAMPP target.
- Kept the repo's `schema.sql` as the canonical version (which uses `UNIQUE (name_norm, ident_last4)` and relies on MySQL's "many NULLs allowed" behavior to avoid collisions among visitors without digits).
- Noted in `ARCHITECTURE.md` §3.3 that the two files must not drift — pick one, delete the other before submission.

**Lesson:** two files that both "work" can still encode contradictory identity rules. The `UNIQUE` vs non-unique choice changes whether a returning-visitor lookup can hit an ambiguous row. Always document **why** an index is unique or not, and delete the losing variant instead of leaving both in the tree.

---

## Entry 7 — Delivering the file back verbatim (verbatim reproduction check)

**What I asked:** "claude give me that file" — return the uploaded `schema.mysql.sql` content back, in a fenced code block, exactly as provided.

**What the AI gave:** The full file content in a single ` ```sql ` fenced block, with no edits, followed by an offer to save it as a downloadable `.sql` file or reformat it.

**What I did:** Verified the returned block matched the uploaded file byte-for-byte (same CHECK names, same comment text, same `idx_visitors_lookup` non-unique comment). No changes.

**Lesson:** when the user asks for "that file", the correct answer is **the file**, not a paraphrase. Verbatim reproduction is a distinct task from generation and should be treated as such.

---

## Entry 8 — UI/UX design prompt for the library management system

**What I asked:** Produce a single, formatted prompt (Role / Objective / Context / Instructions / Note) for designing the UI of a **university library management system**, covering 6 screens: Book Catalog, Book Detail, Issue Request Form, My Issued Books (student), Librarian – Inventory Management, Librarian – Dashboard, and the UI requirements (out-of-stock state, form validation, loading/empty states, status color-coding).

**What the AI gave:** A complete Role/Objective/Context/Instructions/Note prompt with all 6 screens enumerated as numbered instructions, the four UI requirements listed as a separate block, and a closing note asking for wireframes/mockups with annotations.

**What I kept:** The whole prompt as written.

**What I noticed:** the note "Deliver the design as wireframes/mockups with annotations" is doing real work — it tells the design model to produce **annotated** screens, not just pretty pictures. That phrase must stay in the prompt for the output to be gradeable.

**Lesson:** the prompt is itself an artifact, and the wording of its final "Note" determines the shape of the response. Formatting prompts as Role / Objective / Context / Instructions / Note is repeatable and produces consistent outputs.

---

## Entry 9 — Admin shell, display shell, and kiosk page (PHP partials review)

**What I asked:** Uploaded the four PHP page shells (`admin.php`, `display.php`, `index.php`, plus `config.sample.php`) and `README.md` + `schema.sql`, and asked for a full response.

**What the AI gave:** A review of the four pages that noted:
- `admin.php` and `display.php` are correctly **thin shells** — they render the page skeleton and defer all behaviour to `admin.js` / `display.js`.
- `index.php` has the complete kiosk UI (upload form, thumbnails, consent checkbox, success view, "My photos" mode) but **no navigation bar** and **no way to reach `display.php`** from the kiosk after an upload.
- `config.sample.php` is a good template — it documents that `config.php` is never committed, that the sample PIN is `1234`, and lists every tunable.
- The `README.md` accurately describes the folder structure, API endpoints, and design notes.

**What I flagged as missing:**
- A navigation bar on `index.php` (Upload / Slideshow / Operator).
- A "View Slideshow" button after a successful upload.
- A preview of the latest slideshow on the success screen.

**Lesson:** the pages were individually correct, but the **navigation between them** was not. A UI review should always check reachability, not just correctness of each screen in isolation.

---

## Entry 10 — Adding navigation bar + "View Slideshow" button to index.php

**What I asked:** "it is without navigation bar add menu in index php and add button after completing the uploadation of photo slide show of it add latest slide show in it."

**What the AI gave (first pass):** An updated `index.php` with:
- A new `<nav class="app-nav">` containing a brand, Upload / Slideshow / Operator links, and a hamburger toggle `#nav-toggle`.
- A `row--actions` block on the success view containing **"Add more photos"**, **"▶ View Slideshow"** (an `<a href="display.php" target="_blank">`), and **"Done"**.
- An inline `#latest-slideshow` panel with `#latest-stage` inside the success view.
- Matching CSS for `.app-nav`, `.row--actions`, and `.latest-slideshow`.
- `startLatestPreview()` / `stopLatestPreview()` JS helpers that fetch `api/feed.php` and rotate the live slides every `slideMs`.

**What I flagged:** this first pass was written **without** the user's actual stylesheet, so it invented new class names and new colors. That is exactly the mistake the user later corrected.

**Lesson:** never invent design tokens when the user has already shipped a stylesheet. Read the stylesheet first, then reuse its tokens.

---

## Entry 11 — Rewriting the additions to match the existing stylesheet

**What I asked:** "this css is best so used it and eddit in it" — adopt the existing `style.css` and re-do the nav bar and preview using its tokens only.

**What the AI gave:** A second pass that:
- Used only existing tokens (`--color-surface`, `--color-border`, `--color-accent`, `--color-accent-contrast`, `--color-muted`, `--space-unit`, `--tap-min`, `--radius`, `--slide-fade-ms`).
- Scoped the preview stage as `.latest-slideshow__stage` (not `.stage`) so the TV styles would not leak into the kiosk.
- Reused the existing `@media (max-width: 599.98px)` breakpoint for the mobile nav.
- Respected `@media (prefers-reduced-motion: reduce)` by disabling the LIVE pulse.
- Added the mobile-nav toggle JS (`#nav-toggle` + `.app-nav__links.is-open`).
- Added `startPreview(initialSlides)` that renders the just-uploaded photos first, then syncs with `api/feed.php`.

**What I flagged:** the user's uploaded `style.css` in this turn had the **new nav/preview CSS prepended before `:root`**, which is valid CSS but unusual — normally tokens are declared first. I noted this as a stylistic point but did not change the file.

**Lesson:** matching an existing stylesheet is a constraint-satisfaction problem, not a design problem. Every new rule must be expressible in the file's existing tokens; if it isn't, the addition is probably out of scope.

---

## Entry 12 — Fixing broken buttons in `kiosk.js`

**What I asked:** "this format and style is best but some bottone did not work like uplode photo edit this all file but not change the style only full responseable."

**What the AI gave:** A complete drop-in replacement for `assets/js/kiosk.js` that:
- Adds a **mobile-nav toggle** IIFE (previously the hamburger did nothing).
- Calls `startPreview(window.__lastUploadedPhotos)` **after** a successful upload, and stores `window.__lastUploadedPhotos` from `result.photos`.
- Adds `stopPreview()` calls on **Add more photos**, **Done**, **View Slideshow**, and inside `resetUpload()`.
- Re-syncs `modeToggle.textContent` inside `resetUpload()` so the "My photos / delete" label cannot drift.
- Keeps the original upload / validation / delete / idle-timer logic **byte-for-byte** — no visual change to the stylesheet.

**Why the buttons were broken (root cause):**
- `startPreview()` was defined but never called, so `#latest-slideshow` stayed hidden.
- `#nav-toggle` had no handler.
- `#add-more` and `#done-btn` never stopped the preview, so the LIVE badge kept pulsing after navigation.
- `resetUpload()` did not hide `#latest-slideshow`, so returning to the upload form showed a stale preview.
- `#mode-toggle` text could go stale after a success → reset cycle.

**Lesson:** a UI addition (nav bar, preview) is not done until **every** new control has a handler and **every** exit path from the new screen calls the cleanup. The broken-button class of bug is always "added the element, forgot the listener" or "added the listener, forgot the teardown."

---

## Entry 13 — Full markdown documentation set

**What I asked:** "now give me all md file" — produce the complete set of Markdown documentation files for the project.

**What the AI gave:** Eight Markdown files, each in its own fenced block, ready to copy into the repo:

| File | Purpose |
|---|---|
| `README.md` | Overview, XAMPP setup, folder structure, how it works, API table, design notes |
| `CHANGELOG.md` | v1.0.0 initial release + v1.1.0 nav bar & preview additions, Keep-a-Changelog format |
| `docs/DESIGN.md` | Design principles, colour tokens, spacing, components, states, motion, breakpoints |
| `docs/API.md` | Every endpoint with method, body, success shape, and error table |
| `docs/DATABASE.md` | `visitors`, `photos`, `jobs`, `rate_limits` tables with constraints and indexes |
| `docs/DEPLOYMENT.md` | XAMPP + production Apache/nginx, permissions, `.htaccess` rules, config checklist, backups |
| `docs/ACCESSIBILITY.md` | Keyboard, screen readers, motion, colour contrast, touch targets, known gaps, testing |
| `docs/SECURITY.md` | Threat model, auth, CSRF, upload safety, rate limits, data minimisation, output, error handling |

**What I noticed:** the `SECURITY.md` output was **cut off** mid-sentence at "`debug = false` (default) hides" — the response hit a length limit before finishing that file. Every other file was complete.

**What I did:**
- Delivered the seven complete files verbatim.
- Flagged the truncation explicitly so the `SECURITY.md` file can be regenerated in a follow-up turn if needed.

**Lesson:** long batch outputs can be truncated at the last file. When producing a multi-file set, either split across turns or ask for a per-file regeneration of whatever got cut. The AI should always flag its own truncation rather than silently ship a half-file.

---

## Cross-session patterns worth keeping

1. **The DDL settles fast, the docs don't.** Two independent schema generations converged on the same MySQL design (Entries 3, 4, 6, 7), but the architecture/assumptions docs needed three passes to stop describing SQLite (Entries 3, 5). Consistency is the graded work.
2. **Verbatim reproduction is a different task from generation.** Entry 7 shows the model correctly returning the uploaded file unchanged. Entry 13 shows the model correctly generating new files. Don't blur the two.
3. **Check the first line of a schema for `PRAGMA`.** That is the single most reliable tell that the model has silently reverted to SQLite (Entry 5).
4. **Never invent design tokens when a stylesheet exists.** Entry 10 invented tokens; Entry 11 correctly re-based every new rule on the existing `:root` variables. The second pass is the one that shipped.
5. **New UI elements need three things: markup, handler, teardown.** Entry 12 exists because the first two were added without the third. Every exit path from a new screen must call cleanup.
6. **Flag truncation explicitly.** Entry 13's `SECURITY.md` was cut off; the model said so rather than shipping a half-file. That is the correct behaviour and should be repeated.
7. **Format-as-Role/Objective/Context/Instructions/Note produces consistent outputs.** Used in Entry 8 (library UI prompt) and it worked; the same structure is reused in this log for readability.

---

**End of log.**