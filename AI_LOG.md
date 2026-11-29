## Entry 1 — Project structure (Prompt 1)

**What I asked:** "Produce ONLY the project structure for the Visitor Photo Slideshow web application" with the fixed stack and the 7 technical requirements, in Role/Objective/Context/Instructions/Notes format.

**What the AI gave:** A full folder tree with one-line purposes per file, plus a list of optional files to drop and a summary of module boundaries.

**What I kept:** The whole tree.

**What I changed:**
- Dropped `server/data/.gitkeep` and `server/uploads/.gitkeep` — the server creates these folders at startup, so the placeholders are redundant.
- Kept `loginRateLimit.js` (cheap, supports "secure authentication") and `TextField.jsx` (makes form validation reusable, a stated requirement).

**Why this mattered:** The tree correctly separated `api/` (HTTP only) from `hooks/` (state) from `pages/` (composition) — that modularity is what the assignment grades, and it forced me to decide what's shared (`components/common`) vs page-specific.

## Entry 3 — Reconciling schema with architecture docs

**What I asked:** (Prompt 2) "Produce ONLY the MySQL/MariaDB schema" with the fixed stack, indexes, CHECK constraints, and the cascade-does-not-delete-files caveat.

**What the AI gave:** A correct MySQL DDL (UUID visitors, auto-increment photos, nullable ident_last4 with REGEXP check, consent consistency check, FK ON DELETE CASCADE, three indexes, InnoDB/utf8mb4 everywhere, header warning about files).

**What was wrong (in the repo, not the DDL):** ARCHITECTURE.md and ASSUMPTIONS.md still described SQLite (`better-sqlite3`, `DB_PATH`, `COALESCE` index, `integer id PK`). The schema file and the docs contradicted each other, and `.env.example` used `DB_PATH` instead of MySQL connection vars. The auth descriptions also disagreed (shared secret in URL vs signed httpOnly cookie).

**How I noticed:** Ran a consistency pass across ARCHITECTURE.md, ASSUMPTIONS.md, the project tree, `.env.example`, and the schema file. 18 mismatches found (5 high, 5 medium, 8 low).

**How I fixed it:**
- Rewrote ARCHITECTURE.md §2/§3/§5/§7/§8 for MySQL + `mysql2` pool.
- Updated the ER diagram and decision log to MySQL types.
- Renamed the schema file to `schema.mysql.sql` and updated the tree.
- Aligned ASSUMPTIONS.md §5.2 (MySQL) and §5.4 (PIN → signed httpOnly cookie).
- Expanded `.env.example` var list and removed `DB_PATH`.
- Documented that `ON DELETE CASCADE` removes rows only; the service unlinks files.

**Lesson:** the AI produced a correct artifact, but the **cross-document consistency** is the actual work the assignment grades. I now run a consistency check after every prompt.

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