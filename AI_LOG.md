## Entry 1 — Project structure (Prompt 1)

**What I asked:** "Produce ONLY the project structure for the Visitor Photo Slideshow web application" with the fixed stack and the 7 technical requirements, in Role/Objective/Context/Instructions/Notes format.

**What the AI gave:** A full folder tree with one-line purposes per file, plus a list of optional files to drop and a summary of module boundaries.

**What I kept:** The whole tree.

**What I changed:**
- Dropped `server/data/.gitkeep` and `server/uploads/.gitkeep` — the server creates these folders at startup, so the placeholders are redundant.
- Kept `loginRateLimit.js` (cheap, supports "secure authentication") and `TextField.jsx` (makes form validation reusable, a stated requirement).

**Why this mattered:** The tree correctly separated `api/` (HTTP only) from `hooks/` (state) from `pages/` (composition) — that modularity is what the assignment grades, and it forced me to decide what's shared (`components/common`) vs page-specific.
