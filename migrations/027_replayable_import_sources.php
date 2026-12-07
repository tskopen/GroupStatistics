<?php
/** Migration 027: retain parsed workbook source rows and scoring algorithm version for deterministic reprocessing. */
return static function (PDO $db): void {
    foreach (['scoring_imports', 'scoring_publication_imports'] as $table) {
        $columns = $db->query('PRAGMA table_info(' . $table . ')')->fetchAll(PDO::FETCH_COLUMN, 1);
        if (!in_array('source_workbook_json', $columns, true)) {
            $db->exec('ALTER TABLE ' . $table . ' ADD COLUMN source_workbook_json TEXT');
        }
        if (!in_array('scoring_algorithm_version', $columns, true)) {
            $db->exec('ALTER TABLE ' . $table . ' ADD COLUMN scoring_algorithm_version INTEGER NOT NULL DEFAULT 1');
        }
    }
};
