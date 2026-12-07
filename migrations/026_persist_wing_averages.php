<?php
/** Migration 026: persist all imported wing averages so partial workbook updates can recalculate overall wing performance ranks. */
return static function (PDO $db): void {
    $db->exec("CREATE TABLE IF NOT EXISTS scoring_publication_wing_averages (
        publication_id INTEGER NOT NULL,
        category_key TEXT NOT NULL,
        squadron_id INTEGER NOT NULL CHECK (squadron_id BETWEEN 1 AND 40),
        category_score REAL NOT NULL CHECK (category_score >= 0 AND category_score <= 100),
        PRIMARY KEY (publication_id, category_key, squadron_id)
    )");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_scoring_publication_wing_averages_publication
        ON scoring_publication_wing_averages(publication_id, category_key, squadron_id)");

    // Backfill the Group 1 wing averages already retained by migration 024.
    // Historical averages for CS11-CS40 cannot be reconstructed from old
    // publication snapshots; future imports will accumulate those records.
    $db->exec("INSERT OR IGNORE INTO scoring_publication_wing_averages
        (publication_id, category_key, squadron_id, category_score)
        SELECT publication_id, category_key, squadron_id, wing_score
        FROM scoring_publication_scores
        WHERE wing_score IS NOT NULL");
};
