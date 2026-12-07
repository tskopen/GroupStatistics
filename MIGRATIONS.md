# Database migrations

GroupStatistics now treats SQLite as the runtime source of truth. The OPA scoring system keeps drafts separate from append-only published snapshots; public OPA reads must use the latest row in `scoring_publications`, never event totals.

## Runtime behavior

`config.php` loads `database-migrations.php`, which executes every numbered file in `migrations/` exactly once and records applied versions in `schema_migrations`.

Migrations are transactional. A failed migration is rolled back and is retried on the next startup.

## Rules

1. Never repair tables by dropping/recreating them during a normal web request.
2. Add a new numbered migration for every schema change.
3. Make migrations safe to run once and record them in `schema_migrations`.
4. Keep legacy imports one-time and archive their source files instead of reading them at runtime.
5. Back up `/data/squadron-tracker.db` before applying destructive production migrations.

## Current migrations

- `001_core_schema.php` — canonical application tables and indexes.
- `002_notifications.php` — SQLite notification subscriptions.
- `003_intramural_cleanup.php` — adds/backfills immutable `sport_id` for intramural games.
- `004_legacy_import.php` — one-time import/archive of legacy squadron, score, and bracket JSON.
- `005_cadet_of_month.php` — Cadet of the Month records.
- `006_group_announcements.php` — public group announcements.
- `007_engagement_awards.php` — flexible engagement awards, multi-squadron recipients, and optional photos.
- `008_meet_the_group.php` — configurable leadership and squadron directory sections, people, and role assignments.
- `009_opa_scoring.php` — category-based OPA drafts, scoring imports, and immutable publication snapshots.
- `010_scoring_immutability.php` — database triggers enforcing append-only published scoring snapshots.
- `011_publication_descriptions.php` — optional short descriptions attached to OPA publications.

- `012_publication_corrections.php` — controlled corrections and deletion audit for published OPA records.
- `013_challenges.php` — challenge posts and manually published submissions.
- `014_live_event_results.php` — temporary display-only event results, retired by migration 015.
- `015_retire_legacy_event_board.php` — removes retired generic event-board data and table.
- `016_flight_competitions.php` — squadron-scoped flights, competitions, and separately published results; composite foreign keys prevent cross-squadron result assignment.
- `023_nmf_marching_tracking.php` — adds NMF Marching as a separate, zero-weight category for change tracking without changing OPA.
- `024_wing_score_imports.php` — persists imported per-squadron wing averages and audited reimports into historical OPA publications.
- `026_persist_wing_averages.php` — retains all 40 squadron category averages per publication so partial historical imports can recalculate overall wing ranks.
- `027_replayable_import_sources.php` — retains parsed Excel source rows and scoring-algorithm versions so imported results can be recalculated after scoring logic changes.
