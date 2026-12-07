<?php
/** Migration 024: store category wing averages and audit historical Excel reimports. */
return static function (PDO $db): void {
    $addColumnIfMissing = static function (string $table, string $column, string $definition) use ($db): void {
        $existing = $db->query('PRAGMA table_info(' . $table . ')')->fetchAll(PDO::FETCH_COLUMN, 1);
        if (!in_array($column, $existing, true)) {
            $db->exec('ALTER TABLE ' . $table . ' ADD COLUMN ' . $column . ' ' . $definition);
        }
    };

    $addColumnIfMissing('scoring_draft_scores', 'wing_score', 'REAL CHECK (wing_score IS NULL OR (wing_score >= 0 AND wing_score <= 100))');
    $addColumnIfMissing('scoring_publication_scores', 'wing_score', 'REAL CHECK (wing_score IS NULL OR (wing_score >= 0 AND wing_score <= 100))');

    // Deliberately no FK to scoring_publications: this audit remains available
    // even when an administrator later deletes the associated publication.
    $db->exec("CREATE TABLE IF NOT EXISTS scoring_publication_imports (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        publication_id INTEGER NOT NULL,
        file_name TEXT NOT NULL,
        file_sha256 TEXT NOT NULL,
        records_processed INTEGER NOT NULL DEFAULT 0,
        categories_json TEXT NOT NULL DEFAULT '[]',
        reason TEXT NOT NULL,
        imported_by TEXT NOT NULL,
        imported_at TEXT NOT NULL,
        before_json TEXT NOT NULL DEFAULT '[]',
        after_json TEXT NOT NULL DEFAULT '[]'
    )");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_scoring_publication_imports_publication
        ON scoring_publication_imports(publication_id, id DESC)');
};
