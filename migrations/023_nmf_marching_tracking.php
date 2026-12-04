<?php
/** Migration 023: add NMF-only marching as a tracking category, not an OPA input. */
return static function (PDO $db): void {
    $now = date('c');
    $stmt = $db->prepare('INSERT INTO scoring_categories
        (category_key,display_name,description,ranking_direction,is_active,sort_order,created_at,updated_at,military_weight)
        VALUES(?,?,?,?,1,?,?,?,0)
        ON CONFLICT(category_key) DO UPDATE SET
            display_name=excluded.display_name,
            description=excluded.description,
            ranking_direction=excluded.ranking_direction,
            is_active=1,
            sort_order=excluded.sort_order,
            military_weight=0,
            updated_at=excluded.updated_at');
    $stmt->execute([
        'nmfmarching',
        'NMF Marching',
        'NMF Marching average; tracked for change only and excluded from OPA until an approved weight is configured.',
        'higher',
        25,
        $now,
        $now,
    ]);
};
