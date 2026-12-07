<?php
/**
 * Category-based OPA scoring and Excel workbook inspection.
 *
 * The event/intramural tables remain intact for historical event cards, but
 * none of these functions reads event points when producing official standings.
 */

function opaNow(): string {
    return date('c');
}

function opaGetCategories(PDO $db, bool $activeOnly = true): array {
    $sql = 'SELECT * FROM scoring_categories';
    if ($activeOnly) $sql .= ' WHERE is_active = 1';
    $sql .= ' ORDER BY sort_order, display_name, id';
    return $db->query($sql)->fetchAll(PDO::FETCH_ASSOC);
}

function opaCreateDraft(PDO $db, string $username, string $title = 'Scoring update'): int {
    $now = opaNow();
    $stmt = $db->prepare("INSERT INTO scoring_drafts(title,status,created_by,updated_by,created_at,updated_at)
        VALUES(?, 'draft', ?, ?, ?, ?)");
    $stmt->execute([$title, $username, $username, $now, $now]);
    $draftId = (int)$db->lastInsertId();
    opaEnsureDraftRows($db, $draftId);
    return $draftId;
}

function opaEnsureDraftRows(PDO $db, int $draftId): void {
    $now = opaNow();
    $insert = $db->prepare("INSERT OR IGNORE INTO scoring_draft_scores
        (draft_id,category_id,squadron_id,entry_source,updated_at) VALUES(?,?,?,'manual',?)");
    $squadrons = $db->query('SELECT id FROM squadrons WHERE id BETWEEN 1 AND 10 ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
    $categories = opaGetCategories($db);
    foreach ($categories as $category) {
        foreach ($squadrons as $squadronId) {
            $insert->execute([$draftId, (int)$category['id'], (int)$squadronId, $now]);
        }
    }

    // A new or partially completed draft inherits the latest published baseline.
    // Existing non-null draft values always win, so only missing fields are carried forward.
    $latestPublicationId = opaGetLatestPublicationId($db);
    if ($latestPublicationId === null) return;
    $wingRankStmt = $db->prepare('SELECT squadron_id,wing_rank FROM scoring_publication_squadrons WHERE publication_id=?');
    $wingRankStmt->execute([$latestPublicationId]);
    $wingRanks = [];
    foreach ($wingRankStmt->fetchAll(PDO::FETCH_ASSOC) as $rankRow) if ($rankRow['wing_rank'] !== null) $wingRanks[(int)$rankRow['squadron_id']] = (int)$rankRow['wing_rank'];
    if (count($wingRanks) === 10) $db->prepare("UPDATE scoring_drafts SET overall_wing_ranks=? WHERE id=? AND (overall_wing_ranks IS NULL OR overall_wing_ranks='' OR overall_wing_ranks='{}')")->execute([json_encode($wingRanks, JSON_THROW_ON_ERROR), $draftId]);
    $snapshotStmt = $db->prepare("SELECT category_key,squadron_id,category_rank,category_score,source_rank,source_measurement
        FROM scoring_publication_scores WHERE publication_id=?");
    $snapshotStmt->execute([$latestPublicationId]);
    $snapshot = [];
    foreach ($snapshotStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $snapshot[$row['category_key']][(int)$row['squadron_id']] = $row;
    }

    $inherit = $db->prepare("UPDATE scoring_draft_scores
        SET category_rank=COALESCE(category_rank,?),
            category_score=COALESCE(category_score,?),
            source_rank=COALESCE(source_rank,?),
            source_measurement=COALESCE(source_measurement,?)
        WHERE draft_id=? AND category_id=? AND squadron_id=?
          AND (category_rank IS NULL OR category_score IS NULL)");
    foreach ($categories as $category) {
        $categoryId = (int)$category['id'];
        foreach ($squadrons as $squadronId) {
            $previous = $snapshot[$category['category_key']][(int)$squadronId] ?? null;
            if (!$previous) continue;
            $inherit->execute([
                $previous['category_rank'],
                $previous['category_score'],
                $previous['source_rank'],
                $previous['source_measurement'],
                $draftId,
                $categoryId,
                (int)$squadronId,
            ]);
        }
    }
}

function opaGetDraft(PDO $db, int $draftId): ?array {
    $stmt = $db->prepare("SELECT * FROM scoring_drafts WHERE id = ? AND status = 'draft' LIMIT 1");
    $stmt->execute([$draftId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

function opaGetDraftRows(PDO $db, int $draftId): array {
    $stmt = $db->prepare("SELECT ds.*, s.name AS squadron_name, c.category_key, c.display_name AS category_name,
            c.ranking_direction, c.is_active, c.sort_order
        FROM scoring_draft_scores ds
        JOIN squadrons s ON s.id = ds.squadron_id
        JOIN scoring_categories c ON c.id = ds.category_id
        WHERE ds.draft_id = ? AND s.id BETWEEN 1 AND 10
        ORDER BY c.sort_order, c.display_name, s.id");
    $stmt->execute([$draftId]);
    $rows = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $rows[(int)$row['category_id']][(int)$row['squadron_id']] = $row;
    }
    return $rows;
}

function opaCategoryPoints(?int $rank): ?int {
    return ($rank !== null && $rank >= 1 && $rank <= 10) ? 11 - $rank : null;
}

function opaRecalculateDraftRanks(PDO $db, int $draftId, int $categoryId): void {
    $categoryStmt = $db->prepare('SELECT ranking_direction,display_name FROM scoring_categories WHERE id=? AND is_active=1');
    $categoryStmt->execute([$categoryId]);
    $category = $categoryStmt->fetch(PDO::FETCH_ASSOC);
    if (!$category) throw new RuntimeException('Choose an active category before recalculating ranks.');
    $direction = (string)$category['ranking_direction'];
    if (!in_array($direction, ['higher', 'lower'], true)) throw new RuntimeException('Set this category ranking direction to higher-is-better or lower-is-better before recalculating.');
    $stmt = $db->prepare('SELECT squadron_id,category_score FROM scoring_draft_scores WHERE draft_id=? AND category_id=? AND squadron_id BETWEEN 1 AND 10 ORDER BY squadron_id');
    $stmt->execute([$draftId, $categoryId]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    if (count($rows) !== 10) throw new RuntimeException($category['display_name'] . ': all ten Group 1 squadrons must have percentage scores before ranks can be recalculated.');
    foreach ($rows as $row) {
        if ($row['category_score'] === null || !is_numeric($row['category_score']) || (float)$row['category_score'] < 0 || (float)$row['category_score'] > 100) {
            throw new RuntimeException($category['display_name'] . ': each squadron needs a percentage score from 0–100 before ranks can be recalculated.');
        }
    }
    usort($rows, static function (array $a, array $b) use ($direction): int {
        $comparison = (float)$a['category_score'] <=> (float)$b['category_score'];
        if ($comparison === 0) return (int)$a['squadron_id'] <=> (int)$b['squadron_id'];
        return $direction === 'higher' ? -$comparison : $comparison;
    });
    // Competition ranking preserves genuine ties: 1, 1, 3 (not an arbitrary 1, 2, 3).
    $update = $db->prepare("UPDATE scoring_draft_scores SET category_rank=?,rank_source=CASE WHEN rank_source IN ('import','modified') THEN 'modified' ELSE 'manual' END,entry_source=CASE WHEN entry_source IN ('import','modified') THEN 'modified' ELSE 'manual' END,updated_at=? WHERE draft_id=? AND category_id=? AND squadron_id=?");
    $rank = 0; $previousScore = null;
    foreach ($rows as $index => $row) {
        $score = (float)$row['category_score'];
        if ($previousScore === null || abs($score - $previousScore) >= 0.0000001) $rank = $index + 1;
        $update->execute([$rank, opaNow(), $draftId, $categoryId, (int)$row['squadron_id']]);
        $previousScore = $score;
    }
}

function opaGetDraftPreview(PDO $db, int $draftId): array {
    $categories = opaGetCategories($db);
    $rows = opaGetDraftRows($db, $draftId);
    $squadrons = $db->query('SELECT id,name FROM squadrons WHERE id BETWEEN 1 AND 10 ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    $preview = [];
    foreach ($squadrons as $squadron) {
        $scoreTotal = 0.0;
        $scoreCount = 0;
        $points = [];
        $complete = true;
        foreach ($categories as $category) {
            $categoryId = (int)$category['id'];
            $record = $rows[$categoryId][(int)$squadron['id']] ?? [];
            $rank = isset($record['category_rank']) ? (int)$record['category_rank'] : null;
            $score = ($record['category_score'] ?? null) !== null ? (float)$record['category_score'] : null;
            $points[$categoryId] = opaCategoryPoints($rank);
            $weight = (float)($category['military_weight'] ?? 0);
            if ($weight > 0) {
                if ($score === null) $complete = false;
                else { $scoreTotal += $score; $scoreCount++; }
            }
        }
        $opa = ($complete && $scoreCount === 5) ? ($scoreTotal / $scoreCount) : null;
        $preview[] = [
            'squadron_id' => (int)$squadron['id'],
            'name' => $squadron['name'],
            'opa' => $opa,
            'category_points' => $points,
            'complete' => $complete,
        ];
    }
    usort($preview, static function (array $a, array $b): int {
        if ($a['opa'] === null && $b['opa'] === null) return $a['squadron_id'] <=> $b['squadron_id'];
        if ($a['opa'] === null) return 1;
        if ($b['opa'] === null) return -1;
        $diff = (float)$b['opa'] - (float)$a['opa'];
        return abs($diff) < 0.0000001 ? ($a['squadron_id'] <=> $b['squadron_id']) : ($diff < 0 ? -1 : 1);
    });
    $rank = 0;
    $lastOpa = null;
    foreach ($preview as $index => &$row) {
        if ($row['opa'] === null) {
            $row['rank'] = null;
            continue;
        }
        if ($lastOpa === null || abs((float)$row['opa'] - (float)$lastOpa) >= 0.0000001) {
            $rank = $index + 1;
            $lastOpa = (float)$row['opa'];
        }
        $row['rank'] = $rank;
    }
    unset($row);
    return $preview;
}

function opaValidateDraft(PDO $db, int $draftId): array {
    $categories = opaGetCategories($db);
    $rows = opaGetDraftRows($db, $draftId);
    $squadrons = $db->query('SELECT id,name FROM squadrons WHERE id BETWEEN 1 AND 10 ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    $errors = [];
    $warnings = [];
    if (!$categories) $errors[] = 'At least one scoring category must be active.';
    if (count($squadrons) !== 10) $errors[] = 'The database must contain Squadrons 1–10 before publishing.';

    foreach ($categories as $category) {
        $categoryId = (int)$category['id'];
        $seenRanks = [];
        $rankScoreRows = [];
        foreach ($squadrons as $squadron) {
            $sid = (int)$squadron['id'];
            $row = $rows[$categoryId][$sid] ?? null;
            $rank = $row && $row['category_rank'] !== null ? (int)$row['category_rank'] : null;
            $score = $row && $row['category_score'] !== null ? (float)$row['category_score'] : null;
            $weighted = (float)($category['military_weight'] ?? 0) > 0;
            if ($weighted && $rank === null) $errors[] = $category['display_name'] . ': Squadron ' . $sid . ' is missing a rank.';
            elseif ($rank !== null && ($rank < 1 || $rank > 10)) $errors[] = $category['display_name'] . ': Squadron ' . $sid . ' rank must be between 1 and 10.';
            elseif ($rank !== null) $seenRanks[$rank][] = ['squadron_id'=>$sid,'score'=>$score];
            if ($weighted && ($score === null || $score < 0 || $score > 100)) $errors[] = $category['display_name'] . ': Squadron ' . $sid . ' needs a percentage score from 0–100.';
            if ($weighted && $score !== null && $rank !== null) $rankScoreRows[] = ['rank' => $rank, 'score' => $score];
        }
        if ($weighted) {
            $rankByScore = [];
            foreach ($rankScoreRows as $rankScore) {
                $scoreKey = number_format((float)$rankScore['score'], 7, '.', '');
                if (isset($rankByScore[$scoreKey]) && $rankByScore[$scoreKey] !== (int)$rankScore['rank']) {
                    $errors[] = $category['display_name'] . ': squadrons with tied percentage scores must share the same competition rank.';
                    break;
                }
                $rankByScore[$scoreKey] = (int)$rankScore['rank'];
            }
            foreach ($seenRanks as $rankValue => $members) {
                if (count($members) < 2) continue;
                $firstScore = $members[0]['score'];
                foreach ($members as $member) {
                    if ($firstScore === null || $member['score'] === null || abs($member['score'] - $firstScore) >= 0.0000001) {
                        $errors[] = $category['display_name'] . ': duplicate rank #' . $rankValue . ' is only valid when all tied squadrons have the same percentage score.';
                        break;
                    }
                }
            }
        }
        if (count($rankScoreRows) === 10 && in_array($category['ranking_direction'], ['higher', 'lower'], true)) {
            usort($rankScoreRows, static fn($a, $b) => $a['rank'] <=> $b['rank']);
            for ($i = 1; $i < count($rankScoreRows); $i++) {
                $previous = $rankScoreRows[$i - 1]['score'];
                $current = $rankScoreRows[$i]['score'];
                $inconsistent = $category['ranking_direction'] === 'higher'
                    ? ($current > $previous + 0.0000001)
                    : ($current < $previous - 0.0000001);
                if ($inconsistent) {
                    $warnings[] = $category['display_name'] . ': the entered rank order may conflict with the configured score direction. Review the percentage scores and rankings.';
                    break;
                }
            }
        }
    }
    return ['errors' => array_values(array_unique($errors)), 'warnings' => array_values(array_unique($warnings))];
}

/**
 * Describe whether each active draft category differs from the latest publication.
 * Categories with no prior snapshot need an initial complete entry.
 */
function opaGetDraftCategoryStatuses(PDO $db, int $draftId): array {
    $categories = opaGetCategories($db);
    $draftRows = opaGetDraftRows($db, $draftId);
    $latestPublicationId = opaGetLatestPublicationId($db);
    if ($latestPublicationId === null) {
        $statuses = [];
        foreach ($categories as $category) $statuses[(int)$category['id']] = 'initial';
        return $statuses;
    }

    $previousStmt = $db->prepare('SELECT category_key,squadron_id,category_rank,category_score
        FROM scoring_publication_scores WHERE publication_id=?');
    $previousStmt->execute([$latestPublicationId]);
    $previousRows = [];
    foreach ($previousStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $previousRows[$row['category_key']][(int)$row['squadron_id']] = $row;
    }

    $statuses = [];
    foreach ($categories as $category) {
        $categoryId = (int)$category['id'];
        $status = 'unchanged';
        for ($squadronId = 1; $squadronId <= 10; $squadronId++) {
            $previous = $previousRows[$category['category_key']][$squadronId] ?? null;
            if ($previous === null) {
                $status = 'new';
                break;
            }
            $current = $draftRows[$categoryId][$squadronId] ?? [];
            $currentRank = ($current['category_rank'] ?? null) !== null ? (int)$current['category_rank'] : null;
            $currentScore = ($current['category_score'] ?? null) !== null ? (float)$current['category_score'] : null;
            if ($currentRank !== (int)$previous['category_rank']
                || $currentScore === null
                || abs($currentScore - (float)$previous['category_score']) > 0.0000001) {
                $status = 'updated';
                break;
            }
        }
        $statuses[$categoryId] = $status;
    }
    return $statuses;
}

function opaPublishDraft(PDO $db, int $draftId, string $username, string $description = ''): array {
    $description = trim($description);
    $descriptionLength = function_exists('mb_strlen') ? mb_strlen($description, 'UTF-8') : strlen($description);
    if ($descriptionLength > 240) throw new RuntimeException('Publication descriptions must be 240 characters or fewer.');
    $draft = opaGetDraft($db, $draftId);
    if (!$draft) throw new RuntimeException('The selected draft is no longer available.');
    $validation = opaValidateDraft($db, $draftId);
    if ($validation['errors']) throw new RuntimeException(implode("\n", $validation['errors']));
    $categories = opaGetCategories($db);
    $rows = opaGetDraftRows($db, $draftId);
    $squadrons = $db->query('SELECT id,name FROM squadrons WHERE id BETWEEN 1 AND 10 ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    $previousPublication = $db->query('SELECT id FROM scoring_publications ORDER BY id DESC LIMIT 1')->fetchColumn();
    $previousId = $previousPublication !== false ? (int)$previousPublication : null;

    $opaRows = [];
    foreach ($squadrons as $squadron) {
        $sid = (int)$squadron['id'];
        $scoreTotal = 0.0;
        $scoreCount = 0;
        foreach ($categories as $category) {
            if ((float)($category['military_weight'] ?? 0) <= 0) continue;
            $scoreTotal += (float)$rows[(int)$category['id']][$sid]['category_score'];
            $scoreCount++;
        }
        if ($scoreCount !== 5) throw new RuntimeException('Exactly five scored category percentages are required for the overall average.');
        $opaRows[] = ['squadron_id' => $sid, 'opa' => $scoreTotal / $scoreCount];
    }
    usort($opaRows, static function (array $a, array $b): int {
        $diff = $b['opa'] - $a['opa'];
        return abs($diff) < 0.0000001 ? ($a['squadron_id'] <=> $b['squadron_id']) : ($diff < 0 ? -1 : 1);
    });

    $rankBySquadron = [];
    $lastOpa = null;
    $rank = 0;
    foreach ($opaRows as $index => $row) {
        if ($lastOpa === null || abs($row['opa'] - $lastOpa) >= 0.0000001) {
            $rank = $index + 1;
            $lastOpa = $row['opa'];
        }
        $rankBySquadron[$row['squadron_id']] = $rank;
    }

    $methodRows = $db->prepare("SELECT category_rank,category_score,rank_source,score_source FROM scoring_draft_scores
        WHERE draft_id = ? AND category_id IN (SELECT id FROM scoring_categories WHERE is_active=1)");
    $methodRows->execute([$draftId]);
    $hasManualValues = false;
    foreach ($methodRows->fetchAll(PDO::FETCH_ASSOC) as $row) {
        if ($row['category_rank'] !== null && in_array($row['rank_source'], ['manual', 'modified'], true)) $hasManualValues = true;
        if ($row['category_score'] !== null && in_array($row['score_source'], ['manual', 'modified'], true)) $hasManualValues = true;
    }
    $importCountStmt = $db->prepare('SELECT COUNT(*) FROM scoring_imports WHERE draft_id=?');
    $importCountStmt->execute([$draftId]);
    $hasImports = (int)$importCountStmt->fetchColumn() > 0;
    $method = $hasImports && $hasManualValues ? 'mixed' : ($hasImports ? 'excel' : 'manual');
    $filenameStmt = $db->prepare('SELECT file_name FROM scoring_imports WHERE draft_id=? ORDER BY id DESC LIMIT 1');
    $filenameStmt->execute([$draftId]);
    $filename = $filenameStmt->fetchColumn();
    // Non-weighted categories are tracking-only. Publish them when all ten
    // squadrons have a rank and score, but do not let a not-yet-populated
    // tracking category block an otherwise complete OPA publication.
    $publicationCategories = [];
    $publicationWarnings = $validation['warnings'];
    foreach ($categories as $category) {
        $categoryId = (int)$category['id'];
        $complete = true;
        foreach ($squadrons as $squadron) {
            $snapshotRow = $rows[$categoryId][(int)$squadron['id']] ?? [];
            if (($snapshotRow['category_rank'] ?? null) === null
                || ($snapshotRow['category_score'] ?? null) === null) {
                $complete = false;
                break;
            }
        }
        if (!$complete) {
            if ((float)($category['military_weight'] ?? 0) > 0) {
                throw new RuntimeException($category['display_name'] . ': all ten squadron ranks and percentage scores are required before publication.');
            }
            $publicationWarnings[] = $category['display_name'] . ': incomplete non-weighted tracking data was omitted from this publication.';
            continue;
        }
        $publicationCategories[] = $category;
    }
    $now = opaNow();

    $db->beginTransaction();
    try {
        $insertPub = $db->prepare("INSERT INTO scoring_publications
            (source_draft_id,published_at,published_by,description,data_entry_method,source_filename,records_processed,categories_json)
            VALUES(?,?,?,?,?,?,?,?)");
        $insertPub->execute([$draftId, $now, $username, $description, $method, $filename ?: null, count($squadrons) * count($publicationCategories), json_encode(array_map(static fn($category) => $category['display_name'], $publicationCategories))]);
        $publicationId = (int)$db->lastInsertId();

        $previousSquadronStmt = $previousId ? $db->prepare('SELECT opa,overall_rank FROM scoring_publication_squadrons WHERE publication_id=? AND squadron_id=?') : null;
        $overallWingRanks = json_decode((string)($draft['overall_wing_ranks'] ?? '{}'), true);
        if (!is_array($overallWingRanks)) $overallWingRanks = [];
        $insertSquadron = $db->prepare("INSERT INTO scoring_publication_squadrons
            (publication_id,squadron_id,opa,overall_rank,wing_rank,previous_opa,opa_change,previous_rank,rank_change)
            VALUES(?,?,?,?,?,?,?,?,?)");
        foreach ($opaRows as $row) {
            $sid = (int)$row['squadron_id'];
            $previousOpa = null;
            $previousRank = null;
            if ($previousSquadronStmt) {
                $previousSquadronStmt->execute([$previousId, $sid]);
                $previous = $previousSquadronStmt->fetch(PDO::FETCH_ASSOC);
                if ($previous) {
                    $previousOpa = (float)$previous['opa'];
                    $previousRank = (int)$previous['overall_rank'];
                }
            }
            $insertSquadron->execute([
                $publicationId, $sid, $row['opa'], $rankBySquadron[$sid],
                isset($overallWingRanks[$sid]) && (int)$overallWingRanks[$sid] >= 1 && (int)$overallWingRanks[$sid] <= 40 ? (int)$overallWingRanks[$sid] : null,
                $previousOpa, $previousOpa !== null ? $row['opa'] - $previousOpa : null,
                $previousRank, $previousRank !== null ? $previousRank - $rankBySquadron[$sid] : null,
            ]);
        }

        $previousCategoryStmt = $previousId ? $db->prepare('SELECT category_rank,category_score FROM scoring_publication_scores WHERE publication_id=? AND category_key=? AND squadron_id=?') : null;
        $insertScore = $db->prepare("INSERT INTO scoring_publication_scores
            (publication_id,category_id,category_key,category_name,squadron_id,category_rank,category_score,category_points,source_rank,source_measurement,previous_rank,rank_change,previous_score,score_change)
            VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?)");
        foreach ($publicationCategories as $category) {
            $categoryId = (int)$category['id'];
            foreach ($squadrons as $squadron) {
                $sid = (int)$squadron['id'];
                $draftRow = $rows[$categoryId][$sid];
                $currentRank = (int)$draftRow['category_rank'];
                $currentScore = (float)$draftRow['category_score'];
                $previousRank = null;
                $previousScore = null;
                if ($previousCategoryStmt) {
                    $previousCategoryStmt->execute([$previousId, $category['category_key'], $sid]);
                    $previous = $previousCategoryStmt->fetch(PDO::FETCH_ASSOC);
                    if ($previous) {
                        $previousRank = (int)$previous['category_rank'];
                        $previousScore = (float)$previous['category_score'];
                    }
                }
                $insertScore->execute([
                    $publicationId, $categoryId, $category['category_key'], $category['display_name'],
                    $sid, $currentRank, $currentScore, 11 - $currentRank,
                    $draftRow['source_rank'] !== null ? (int)$draftRow['source_rank'] : null,
                    $draftRow['source_measurement'],
                    $previousRank, $previousRank !== null ? $previousRank - $currentRank : null,
                    $previousScore, $previousScore !== null ? $currentScore - $previousScore : null,
                ]);
            }
        }

        $db->prepare("UPDATE scoring_drafts SET status='published',updated_by=?,updated_at=? WHERE id=?")
            ->execute([$username, $now, $draftId]);
        $db->commit();
        return ['publication_id' => $publicationId, 'published_at' => $now, 'warnings' => array_values(array_unique($publicationWarnings))];
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

function opaGetLatestPublicationId(PDO $db): ?int {
    $value = $db->query('SELECT id FROM scoring_publications ORDER BY id DESC LIMIT 1')->fetchColumn();
    return $value === false ? null : (int)$value;
}

/**
 * Return a short, publication-ordered OPA history for every Group 1 squadron.
 * The returned trail is oldest-to-newest and labels use the full P1, P2, ... sequence.
 */
function opaGetRecentOpaHistoryBySquadron(PDO $db, int $limit = 4): array {
    $limit = max(1, min(12, $limit));
    $stmt = $db->query('SELECT p.id AS publication_id,p.published_at,ps.squadron_id,ps.opa,ps.overall_rank
        FROM scoring_publications p
        JOIN scoring_publication_squadrons ps ON ps.publication_id = p.id
        ORDER BY p.id ASC, ps.squadron_id ASC');
    $history = [];
    $publicationNumber = 0;
    $lastPublicationId = null;
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $publicationId = (int)$row['publication_id'];
        if ($publicationId !== $lastPublicationId) {
            $publicationNumber++;
            $lastPublicationId = $publicationId;
        }
        $squadronId = (int)$row['squadron_id'];
        if (!isset($history[$squadronId])) $history[$squadronId] = [];
        $history[$squadronId][] = [
            'publication_id' => $publicationId,
            'label' => 'P' . $publicationNumber,
            'published_at' => $row['published_at'],
            'opa' => (float)$row['opa'],
            'rank' => (int)$row['overall_rank'],
        ];
        if (count($history[$squadronId]) > $limit) array_shift($history[$squadronId]);
    }
    return $history;
}

function opaGetPublishedLeaderboard(PDO $db, ?int $publicationId = null): array {
    if ($publicationId === null) $publicationId = opaGetLatestPublicationId($db);
    if ($publicationId === null) return [];
    $stmt = $db->prepare("SELECT ps.squadron_id, s.name, ps.opa, ps.overall_rank AS rank, ps.wing_rank,
            ps.previous_opa, ps.opa_change, ps.previous_rank, ps.rank_change
        FROM scoring_publication_squadrons ps
        JOIN squadrons s ON s.id = ps.squadron_id
        WHERE ps.publication_id = ?
        ORDER BY ps.overall_rank, s.id");
    $stmt->execute([$publicationId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Compare official OPA standings for any two published periods across all
 * Group 1 squadrons. Positive rank movement means places gained from A to B.
 */
function opaGetPublicationLeaderboardComparison(PDO $db, int $publicationAId, int $publicationBId): array {
    $publicationStmt = $db->prepare('SELECT id,published_at,published_by,description
        FROM scoring_publications WHERE id=?');
    $publicationStmt->execute([$publicationAId]);
    $publicationA = $publicationStmt->fetch(PDO::FETCH_ASSOC);
    $publicationStmt->execute([$publicationBId]);
    $publicationB = $publicationStmt->fetch(PDO::FETCH_ASSOC);
    if (!$publicationA || !$publicationB) {
        throw new InvalidArgumentException('Choose two valid published scoring periods.');
    }

    $numberStmt = $db->prepare('SELECT COUNT(*) FROM scoring_publications WHERE id<=?');
    foreach (['a' => $publicationA, 'b' => $publicationB] as $key => $publication) {
        $numberStmt->execute([(int)$publication['id']]);
        $number = (int)$numberStmt->fetchColumn();
        $publication[$key . '_number'] = $number;
        $publication['label'] = 'P' . $number;
        if ($key === 'a') $publicationA = $publication;
        else $publicationB = $publication;
    }

    $rowsStmt = $db->prepare('SELECT a.squadron_id,s.name,
            a.opa AS opa_a,a.overall_rank AS rank_a,a.wing_rank AS wing_rank_a,
            b.opa AS opa_b,b.overall_rank AS rank_b,b.wing_rank AS wing_rank_b
        FROM scoring_publication_squadrons a
        JOIN scoring_publication_squadrons b
            ON b.squadron_id=a.squadron_id AND b.publication_id=?
        JOIN squadrons s ON s.id=a.squadron_id
        WHERE a.publication_id=?
        ORDER BY b.overall_rank,s.id');
    $rowsStmt->execute([$publicationBId, $publicationAId]);
    $rows = [];
    foreach ($rowsStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $opaA = (float)$row['opa_a'];
        $opaB = (float)$row['opa_b'];
        $rankA = (int)$row['rank_a'];
        $rankB = (int)$row['rank_b'];
        $wingRankA = $row['wing_rank_a'] !== null ? (int)$row['wing_rank_a'] : null;
        $wingRankB = $row['wing_rank_b'] !== null ? (int)$row['wing_rank_b'] : null;
        $rows[] = [
            'squadron_id' => (int)$row['squadron_id'],
            'name' => $row['name'],
            'opa_a' => $opaA,
            'rank_a' => $rankA,
            'opa_b' => $opaB,
            'rank_b' => $rankB,
            'wing_rank_a' => $wingRankA,
            'wing_rank_b' => $wingRankB,
            'opa_change' => $opaB - $opaA,
            'rank_movement' => $rankA - $rankB,
            'wing_rank_movement' => ($wingRankA !== null && $wingRankB !== null) ? $wingRankA - $wingRankB : null,
        ];
    }

    return [
        'publication_a' => $publicationA,
        'publication_b' => $publicationB,
        'squadrons' => $rows,
    ];
}

/**
 * Compare every published category across all Group 1 squadrons for any two
 * selected periods. All deltas are B minus A; positive rank movement means
 * places gained.
 */
function opaGetPublicationCategoryComparison(PDO $db, int $publicationAId, int $publicationBId): array {
    $publicationCheck = $db->prepare('SELECT COUNT(*) FROM scoring_publications WHERE id IN (?,?)');
    $publicationCheck->execute([$publicationAId, $publicationBId]);
    $expectedCount = $publicationAId === $publicationBId ? 1 : 2;
    if ((int)$publicationCheck->fetchColumn() !== $expectedCount) {
        throw new InvalidArgumentException('Choose two valid published scoring periods.');
    }

    $byCategory = [];
    $rowsStmt = $db->prepare('SELECT category_key,category_name,squadron_id,category_rank,category_score,category_points,source_rank,source_measurement
        FROM scoring_publication_scores WHERE publication_id=? ORDER BY category_name,squadron_id');
    foreach (['a' => $publicationAId, 'b' => $publicationBId] as $period => $publicationId) {
        $rowsStmt->execute([$publicationId]);
        foreach ($rowsStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $key = (string)$row['category_key'];
            if (!isset($byCategory[$key])) {
                $byCategory[$key] = ['key' => $key, 'name_a' => null, 'name_b' => null, 'a' => [], 'b' => []];
            }
            $byCategory[$key]['name_' . $period] = (string)$row['category_name'];
            $byCategory[$key][$period][(int)$row['squadron_id']] = $row;
        }
    }

    $squadrons = $db->query('SELECT id,name FROM squadrons WHERE id BETWEEN 1 AND 10 ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    $categories = [];
    foreach ($byCategory as $category) {
        $name = $category['name_b'] ?? $category['name_a'] ?? $category['key'];
        $comparisonRows = [];
        foreach ($squadrons as $squadron) {
            $squadronId = (int)$squadron['id'];
            $rowA = $category['a'][$squadronId] ?? null;
            $rowB = $category['b'][$squadronId] ?? null;
            $toValue = static function (?array $row): ?array {
                if ($row === null) return null;
                return [
                    'rank' => (int)$row['category_rank'],
                    'score' => (float)$row['category_score'],
                    'points' => (float)$row['category_points'],
                    'source_rank' => $row['source_rank'] !== null ? (int)$row['source_rank'] : null,
                    'source_measurement' => $row['source_measurement'],
                ];
            };
            $valueA = $toValue($rowA);
            $valueB = $toValue($rowB);
            $comparisonRows[] = [
                'squadron_id' => $squadronId,
                'name' => $squadron['name'],
                'a' => $valueA,
                'b' => $valueB,
                'change' => [
                    'rank_movement' => ($valueA !== null && $valueB !== null) ? $valueA['rank'] - $valueB['rank'] : null,
                    'wing_rank_movement' => ($valueA !== null && $valueB !== null && $valueA['source_rank'] !== null && $valueB['source_rank'] !== null) ? $valueA['source_rank'] - $valueB['source_rank'] : null,
                    'score' => ($valueA !== null && $valueB !== null) ? $valueB['score'] - $valueA['score'] : null,
                    'points' => ($valueA !== null && $valueB !== null) ? $valueB['points'] - $valueA['points'] : null,
                ],
            ];
        }
        $categories[] = ['key' => $category['key'], 'name' => $name, 'squadrons' => $comparisonRows];
    }

    usort($categories, static fn(array $a, array $b): int => strcasecmp($a['name'], $b['name']));
    return $categories;
}

function opaGetSquadronBreakdown(PDO $db, int $squadronId): ?array {
    $stmt = $db->prepare('SELECT id,published_at FROM scoring_publications ORDER BY id DESC LIMIT 2');
    $stmt->execute();
    $publications = $stmt->fetchAll(PDO::FETCH_ASSOC);
    if (!$publications) return null;
    $latestId = (int)$publications[0]['id'];
    $previousId = isset($publications[1]) ? (int)$publications[1]['id'] : null;
    $latestStmt = $db->prepare('SELECT * FROM scoring_publication_squadrons WHERE publication_id=? AND squadron_id=?');
    $latestStmt->execute([$latestId, $squadronId]);
    $latest = $latestStmt->fetch(PDO::FETCH_ASSOC);
    if (!$latest) return null;

    $previous = null;
    if ($previousId !== null) {
        $latestStmt->execute([$previousId, $squadronId]);
        $previous = $latestStmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }
    $categoryStmt = $db->prepare('SELECT s.* FROM scoring_publication_scores s JOIN scoring_categories c ON c.category_key=s.category_key WHERE s.publication_id=? AND s.squadron_id=? AND COALESCE(c.military_weight,0)>0 ORDER BY s.category_name');
    $categoryStmt->execute([$latestId, $squadronId]);
    $categories = $categoryStmt->fetchAll(PDO::FETCH_ASSOC);
    $historyStmt = $db->prepare('SELECT p.id,p.published_at,ps.opa,ps.overall_rank,ps.wing_rank
        FROM scoring_publication_squadrons ps JOIN scoring_publications p ON p.id=ps.publication_id
        WHERE ps.squadron_id=? ORDER BY p.id DESC');
    $historyStmt->execute([$squadronId]);
    return [
        'publication' => $publications[0],
        'current' => $latest,
        'previous' => $previous,
        'categories' => $categories,
        'history' => $historyStmt->fetchAll(PDO::FETCH_ASSOC),
    ];
}

/**
 * Compare any two immutable publication snapshots for one squadron.
 * Change convention: positive rank movement means the squadron improved;
 * score, points, and OPA changes are Publication B minus Publication A.
 */
function opaGetSquadronPublicationComparison(PDO $db, int $squadronId, ?int $publicationAId = null, ?int $publicationBId = null): ?array {
    $publicationRows = $db->query('SELECT id,published_at,published_by,description,data_entry_method,source_filename,records_processed,categories_json
        FROM scoring_publications ORDER BY id ASC')->fetchAll(PDO::FETCH_ASSOC);
    if (!$publicationRows) return null;

    $publications = [];
    $byId = [];
    foreach ($publicationRows as $index => $publication) {
        $publication['publication_number'] = $index + 1;
        $publication['label'] = 'P' . ($index + 1);
        $publications[] = $publication;
        $byId[(int)$publication['id']] = $publication;
    }

    $latest = $publications[count($publications) - 1];
    $defaultA = count($publications) > 1 ? $publications[count($publications) - 2] : $latest;
    $publicationAId = $publicationAId ?? (int)$defaultA['id'];
    $publicationBId = $publicationBId ?? (int)$latest['id'];
    if (!isset($byId[$publicationAId]) || !isset($byId[$publicationBId])) {
        throw new InvalidArgumentException('Choose two valid published scoring periods.');
    }
    $publicationA = $byId[$publicationAId];
    $publicationB = $byId[$publicationBId];

    $overallStmt = $db->prepare('SELECT opa,overall_rank,wing_rank FROM scoring_publication_squadrons WHERE publication_id=? AND squadron_id=?');
    $overallStmt->execute([$publicationAId, $squadronId]);
    $overallA = $overallStmt->fetch(PDO::FETCH_ASSOC);
    $overallStmt->execute([$publicationBId, $squadronId]);
    $overallB = $overallStmt->fetch(PDO::FETCH_ASSOC);
    if (!$overallA || !$overallB) return null;

    $categoryStmt = $db->prepare('SELECT s.category_key,s.category_name,s.category_rank,s.category_score,s.source_rank,s.source_measurement
        FROM scoring_publication_scores s
        WHERE s.publication_id=? AND s.squadron_id=? ORDER BY s.category_name');
    $categoryStmt->execute([$publicationAId, $squadronId]);
    $categoryA = [];
    foreach ($categoryStmt->fetchAll(PDO::FETCH_ASSOC) as $row) $categoryA[$row['category_key']] = $row;
    $categoryStmt->execute([$publicationBId, $squadronId]);
    $categoryB = [];
    foreach ($categoryStmt->fetchAll(PDO::FETCH_ASSOC) as $row) $categoryB[$row['category_key']] = $row;

    $categoryKeys = array_values(array_unique(array_merge(array_keys($categoryA), array_keys($categoryB))));
    $categories = [];
    foreach ($categoryKeys as $key) {
        $a = $categoryA[$key] ?? null;
        $b = $categoryB[$key] ?? null;
        $name = $b['category_name'] ?? ($a['category_name'] ?? $key);
        $toValue = static function (?array $row): ?array {
            if ($row === null) return null;
            return [
                'rank' => (int)$row['category_rank'],
                'score' => (float)$row['category_score'],
                'source_rank' => $row['source_rank'] !== null ? (int)$row['source_rank'] : null,
                'source_measurement' => $row['source_measurement'],
            ];
        };
        $valueA = $toValue($a);
        $valueB = $toValue($b);
        $categories[] = [
            'key' => $key,
            'name' => $name,
            'a' => $valueA,
            'b' => $valueB,
            'change' => [
                'rank_movement' => ($valueA !== null && $valueB !== null) ? $valueA['rank'] - $valueB['rank'] : null,
                'wing_rank_movement' => ($valueA !== null && $valueB !== null && $valueA['source_rank'] !== null && $valueB['source_rank'] !== null) ? $valueA['source_rank'] - $valueB['source_rank'] : null,
                'score' => ($valueA !== null && $valueB !== null) ? $valueB['score'] - $valueA['score'] : null,
            ],
        ];
    }
    usort($categories, static fn(array $a, array $b): int => strcasecmp($a['name'], $b['name']));

    $opaA = (float)$overallA['opa'];
    $opaB = (float)$overallB['opa'];
    $rankA = (int)$overallA['overall_rank'];
    $rankB = (int)$overallB['overall_rank'];
    $wingRankA = $overallA['wing_rank'] !== null ? (int)$overallA['wing_rank'] : null;
    $wingRankB = $overallB['wing_rank'] !== null ? (int)$overallB['wing_rank'] : null;
    return [
        'publications' => $publications,
        'publication_a' => $publicationA,
        'publication_b' => $publicationB,
        'overall' => [
            'a' => ['opa' => $opaA, 'rank' => $rankA, 'wing_rank' => $wingRankA],
            'b' => ['opa' => $opaB, 'rank' => $rankB, 'wing_rank' => $wingRankB],
            'change' => [
                'opa' => $opaB - $opaA,
                'rank_movement' => $rankA - $rankB,
                'wing_rank_movement' => ($wingRankA !== null && $wingRankB !== null) ? $wingRankA - $wingRankB : null,
            ],
        ],
        'categories' => $categories,
        'category_count' => count($categories),
    ];
}

/** Read an .xlsx workbook using PHP's ZipArchive and SimpleXML extensions. */
function opaReadXlsxWorkbook(string $filePath): array {
    if (!class_exists('ZipArchive') || !function_exists('simplexml_load_string')) {
        throw new RuntimeException('This server cannot inspect .xlsx files because ZipArchive and SimpleXML support are required. Manual score entry remains available.');
    }
    $zip = new ZipArchive();
    if ($zip->open($filePath) !== true) throw new RuntimeException('The workbook could not be opened as a valid .xlsx file.');
    try {
        if ($zip->numFiles > 500) throw new RuntimeException('The workbook contains too many ZIP entries to inspect safely.');
        $expandedBytes = 0;
        for ($entryIndex = 0; $entryIndex < $zip->numFiles; $entryIndex++) {
            $stat = $zip->statIndex($entryIndex);
            $expandedBytes += (int)($stat['size'] ?? 0);
            if ($expandedBytes > 30000000) throw new RuntimeException('The expanded workbook is too large to inspect safely (30 MB limit).');
        }
        $mainNs = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
        $relNs = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
        $pkgRelNs = 'http://schemas.openxmlformats.org/package/2006/relationships';
        $workbookXml = $zip->getFromName('xl/workbook.xml');
        $relsXml = $zip->getFromName('xl/_rels/workbook.xml.rels');
        if ($workbookXml === false || $relsXml === false) throw new RuntimeException('The workbook is missing required worksheet metadata.');
        $workbook = @simplexml_load_string($workbookXml, 'SimpleXMLElement', LIBXML_NONET | LIBXML_NOBLANKS);
        $relationships = @simplexml_load_string($relsXml, 'SimpleXMLElement', LIBXML_NONET | LIBXML_NOBLANKS);
        if (!$workbook || !$relationships) throw new RuntimeException('The workbook metadata is malformed.');
        $percentageStyles = [];
        $stylesXml = $zip->getFromName('xl/styles.xml');
        if ($stylesXml !== false) {
            $styles = @simplexml_load_string($stylesXml, 'SimpleXMLElement', LIBXML_NONET | LIBXML_NOBLANKS);
            if ($styles) {
                $styles->registerXPathNamespace('m', $mainNs);
                $percentFormatIds = [9, 10];
                foreach (($styles->xpath('//m:numFmts/m:numFmt') ?: []) as $format) {
                    if (strpos((string)$format['formatCode'], '%') !== false) $percentFormatIds[] = (int)$format['numFmtId'];
                }
                foreach (($styles->xpath('//m:cellXfs/m:xf') ?: []) as $styleIndex => $format) {
                    if (in_array((int)$format['numFmtId'], $percentFormatIds, true)) $percentageStyles[(int)$styleIndex] = true;
                }
            }
        }
        $strings = [];
        $sharedXml = $zip->getFromName('xl/sharedStrings.xml');
        if ($sharedXml !== false) {
            $shared = @simplexml_load_string($sharedXml, 'SimpleXMLElement', LIBXML_NONET | LIBXML_NOBLANKS);
            if ($shared) {
                $shared->registerXPathNamespace('m', $mainNs);
                foreach (($shared->xpath('//m:si') ?: []) as $item) {
                    // SimpleXML XPath namespace registrations are node-local.
                    // Register the prefix on each shared-string item before
                    // querying its rich-text nodes; otherwise Excel's shared
                    // string headers can be read as empty strings.
                    $item->registerXPathNamespace('m', $mainNs);
                    $parts = $item->xpath('.//m:t') ?: [];
                    $value = '';
                    foreach ($parts as $part) $value .= (string)$part;
                    $strings[] = $value;
                }
            }
        }
        $relationships->registerXPathNamespace('r', $pkgRelNs);
        $targets = [];
        foreach (($relationships->xpath('//r:Relationship') ?: []) as $relationship) {
            $targets[(string)$relationship['Id']] = (string)$relationship['Target'];
        }
        $workbook->registerXPathNamespace('m', $mainNs);
        $sheets = [];
        foreach (($workbook->xpath('//m:sheets/m:sheet') ?: []) as $sheet) {
            $rid = (string)$sheet->attributes($relNs)['id'];
            $target = $targets[$rid] ?? '';
            if ($target === '') continue;
            $target = str_replace('\\', '/', ltrim($target, '/'));
            if (strpos($target, '../') !== false || $target === '') continue;
            if (strpos($target, 'xl/') !== 0) $target = 'xl/' . $target;
            $sheetXml = $zip->getFromName($target);
            if ($sheetXml === false) continue;
            $xml = @simplexml_load_string($sheetXml, 'SimpleXMLElement', LIBXML_NONET | LIBXML_NOBLANKS);
            if (!$xml) continue;
            $xml->registerXPathNamespace('m', $mainNs);
            $rows = [];
            foreach (($xml->xpath('//m:sheetData/m:row') ?: []) as $row) {
                // Namespace registrations on the worksheet root do not carry
                // over to SimpleXML child nodes used for their own XPath calls.
                $row->registerXPathNamespace('m', $mainNs);
                $rowValues = [];
                foreach (($row->xpath('./m:c') ?: []) as $cell) {
                    $cell->registerXPathNamespace('m', $mainNs);
                    $reference = (string)$cell['r'];
                    if (!preg_match('/^([A-Z]+)/i', $reference, $match)) continue;
                    $column = 0;
                    foreach (str_split(strtoupper($match[1])) as $letter) $column = $column * 26 + ord($letter) - 64;
                    $column--;
                    $type = (string)$cell['t'];
                    $styleIndex = (int)$cell['s'];
                    $valueNode = $cell->xpath('./m:v');
                    $value = $valueNode ? (string)$valueNode[0] : '';
                    if ($type === 's') $value = $strings[(int)$value] ?? '';
                    elseif ($type === 'inlineStr') {
                        $parts = $cell->xpath('.//m:is//m:t') ?: [];
                        $value = '';
                        foreach ($parts as $part) $value .= (string)$part;
                    }
                    if ($type !== 's' && $type !== 'inlineStr' && isset($percentageStyles[$styleIndex]) && is_numeric($value)) {
                        $value = (string)((float)$value * 100) . '%';
                    }
                    if ($value !== '') $rowValues[$column] = $value;
                }
                if ($rowValues) {
                    ksort($rowValues);
                    $rows[] = ['row_number' => (int)$row['r'], 'cells' => $rowValues];
                }
            }
            $sheets[] = ['name' => (string)$sheet['name'], 'rows' => $rows];
        }
        if (!$sheets) throw new RuntimeException('No readable worksheets were found in the workbook.');
        return $sheets;
    } finally {
        $zip->close();
    }
}

function opaNormalizeHeader(string $value): string {
    $value = strtolower(trim($value));
    $value = str_replace('%', ' percent ', $value);
    return preg_replace('/[^a-z0-9]+/', '', $value) ?? '';
}

function opaFindHeaderColumn(array $headers, array $aliases, bool $contains = false): ?int {
    foreach ($headers as $index => $header) {
        $normalized = opaNormalizeHeader((string)$header);
        foreach ($aliases as $alias) {
            if ($normalized === $alias || ($contains && $alias !== '' && strpos($normalized, $alias) !== false)) return (int)$index;
        }
    }
    return null;
}

function opaParseSquadronIdentifier($value): ?int {
    $value = trim((string)$value);
    if ($value === '') return null;
    if (preg_match('/^\d{1,2}$/', $value)) return (int)$value;
    // Raw Group 1 exports use CS01-CS10 unit identifiers.
    if (preg_match('/^CS0*(\\d{1,2})(?:\\b|[\\s_-])/i', $value, $match)) return (int)$match[1];
    if (preg_match('/(?:squadron|sq)\s*#?\s*0*(\d{1,2})\b/i', $value, $match)) return (int)$match[1];
    if (preg_match('/\b0*(\d{1,2})(?:st|nd|rd|th)?\s+(?:squadron|sq)\b/i', $value, $match)) return (int)$match[1];
    return null;
}

function opaParseNumericValue($value): ?float {
    if ($value === null || trim((string)$value) === '') return null;
    $text = str_replace([',', chr(36)], '', trim((string)$value));
    $text = ltrim($text, '#');
    $text = preg_replace('/\s+/', '', $text) ?? $text;
    $text = preg_replace('/(st|nd|rd|th)$/i', '', $text) ?? $text;
    if (!is_numeric(rtrim($text, '%'))) return null;
    return (float)rtrim($text, '%');
}

/** Scores representing non-participation are never included in an average. */
function opaIsExcludedScoreValue($value): bool {
    if ($value === null) return true;
    $text = strtoupper(trim((string)$value));
    if ($text === '' || preg_match('/\\b(EXCUSED|EXEMPT|ABSENT|N\\/A|NA)\\b/', $text)) return true;
    $numeric = opaParseNumericValue($value);
    return $numeric === null || abs($numeric) < 0.0000001 || abs($numeric + 500.0) < 0.0000001;
}

function opaMatchCategory(string $label, array $categories): ?array {
    $needle = opaNormalizeHeader($label);
    if ($needle === '') return null;

    // Worksheet names often include unit, clothing, and reporting-period
    // prefixes (for example "NMF Blues PAI 1"). Resolve those explicit
    // assessment aliases before falling back to exact category-name matching.
    $embeddedAliases = [
        'nmfmarching' => ['nmfmarching', 'nmfmarch'],
        'ami' => ['nnamispotcheck', 'amispotcheck'],
        'ppnonoticeami' => ['ppnonoticeami', 'ppnonotice', 'nonoticeami'],
        'pai' => ['pai'],
    ];
    foreach ($embeddedAliases as $canonical => $aliases) {
        foreach ($aliases as $alias) {
            if (strpos($needle, $alias) === false) continue;
            $category = opaMatchWideCategory($canonical, $categories);
            if ($category && (int)$category['is_active'] === 1) return $category;
        }
    }

    $matches = [];
    foreach ($categories as $category) {
        $key = opaNormalizeHeader((string)$category['category_key']);
        $name = opaNormalizeHeader((string)$category['display_name']);
        if ($needle === $key || $needle === $name || ($key !== '' && strpos($needle, $key) === 0)) $matches[] = $category;
    }
    return count($matches) === 1 ? $matches[0] : null;
}

/**
 * Identify a table by its header labels, rather than assuming a worksheet name,
 * fixed column order, or fixed row number. Unknown layouts are reported, not guessed.
 */
function opaMatchWideCategory(string $label, array $categories): ?array {
    $needle = opaNormalizeHeader($label);
    if ($needle === '') return null;

    // Normalize both spreadsheet labels and configured database categories
    // through the same alias groups. This is deliberately symmetric so the
    // workbook's "MAE Ranking" and "Major Assessment Event Avg" columns map
    // to the same category even when its configured key is simply "mae".
    $aliasGroups = [
        'mae' => ['mae', 'majorassessmentevent'],
        'nmfmarching' => ['nmfmarching', 'nmfmarch'],
        'marching' => ['marching'],
        'sami' => ['sami'],
        'ami' => ['ami', 'nnamispotcheck', 'amispotcheck'],
        'pai' => ['pai'],
        'cai' => ['cai'],
        'ppnonoticeami' => ['ppnonoticeami', 'ppnonotice', 'nonoticeami'],
        'commissioningeducation' => ['commissioningeducation'],
        'knowledgetesting' => ['knowledgetesting'],
        'groupcommander' => ['groupcommander'],
        'spotdiscrepancies' => ['spotdiscrepancies'],
    ];
    $canonicalize = static function (string $value) use ($aliasGroups): string {
        foreach ($aliasGroups as $canonical => $aliases) {
            if ($value === $canonical || in_array($value, $aliases, true)) return $canonical;
            foreach ($aliases as $alias) {
                if (strlen($alias) >= 4 && strpos($value, $alias) === 0) return $canonical;
            }
        }
        return $value;
    };

    $canonicalNeedle = $canonicalize($needle);
    $matches = [];
    foreach ($categories as $category) {
        $key = opaNormalizeHeader((string)($category['category_key'] ?? ''));
        $name = opaNormalizeHeader((string)($category['display_name'] ?? ''));
        $candidateValues = array_values(array_filter([$key, $name], static fn($value) => $value !== ''));
        $canonicalCandidates = array_map($canonicalize, $candidateValues);
        $matched = in_array($canonicalNeedle, $canonicalCandidates, true);

        // Retain safe prefix matching for long, custom category labels. Short
        // abbreviations are resolved only through the explicit alias groups,
        // so AMI cannot accidentally collide with SAMI.
        if (!$matched && strlen($needle) >= 4) {
            foreach ($candidateValues as $candidate) {
                if (strpos($candidate, $needle) === 0) {
                    $matched = true;
                    break;
                }
            }
        }

        if ($matched) $matches[] = $category;
    }

    // Do not guess when two active categories resolve to the same source label.
    return count($matches) === 1 ? $matches[0] : null;
}

/**
 * Compute an unweighted average across the five scored category averages and
 * rank all forty squadrons. No overall wing rank is returned for partial data.
 */
function opaCalculateOverallWingRanks(array $categoryScores, array $categories): array {
    $scored=array_values(array_filter($categories,static fn(array $c):bool=>(float)($c['military_weight']??0)>0));
    if(count($scored)!==5)return ['scores'=>[],'ranks'=>[],'coverage'=>0];
    $scores=[];
    for($sid=1;$sid<=40;$sid++){
        $total=0.0;$count=0;
        foreach($scored as $category){
            $id=(int)$category['id'];
            if(!isset($categoryScores[$id][$sid])||!is_numeric($categoryScores[$id][$sid]))continue;
            $score=(float)$categoryScores[$id][$sid];
            if(!is_finite($score)||$score<0||$score>100)continue;
            $total+=$score;$count++;
        }
        if($count===5)$scores[$sid]=round($total/5,2);
    }
    $ranks=[];
    if(count($scores)===40)foreach($scores as $sid=>$score){
        $rank=1;
        foreach($scores as $otherSid=>$otherScore)if((int)$otherSid!==(int)$sid&&(float)$otherScore>(float)$score+0.0000001)$rank++;
        $ranks[$sid]=$rank;
    }
    return ['scores'=>$scores,'ranks'=>$ranks,'coverage'=>count($scores)];
}

/** Pool raw student-level assessment scores into each unit/category average. */
function opaBuildPooledAverageImportPreview(array $sheets, array $categories, bool $includeInactive = false): array {
    $sums = []; $counts = []; $warnings = []; $records = []; $allCategoryScores = []; $wingCounts = [];
    $master = null;
    foreach ($sheets as $sheet) if (strcasecmp(trim((string)$sheet['name']), 'CG01') === 0) { $master = $sheet; break; }

    $mapCategory = static function (string $label) use ($categories, $includeInactive): ?array {
        $normalized = opaNormalizeHeader($label);
        if ($normalized === '') return null;

        // More-specific worksheet families must win before their broader
        // assessment names. NN AMI spot checks are AMI data, while PP
        // No-Notice AMI remains its own historical category.
        $rules = [
            'nmfmarching' => ['nmfmarching'],
            'ppnonoticeami' => ['ppnonoticeami', 'ppnonotice', 'nonoticeami'],
            'commissioningeducation' => ['commissioningeducation'],
            'knowledgetesting' => ['knowledgetesting', 'ktest'],
            'mae' => ['majorassessmentevent', 'commschallenge', 'bagdrag', 'mae'],
            'groupcommander' => ['groupcommander'],
            'spotdiscrepancies' => ['spotdiscrepancies'],
            'sami' => ['sami'],
            'pai' => ['pai'],
            'pft' => ['physicalfitnesstest', 'pft'],
            'cai' => ['cai'],
            'ami' => ['nnamispotcheck', 'ami'],
            'marching' => ['marching'],
        ];

        foreach ($rules as $canonical => $terms) {
            foreach ($terms as $term) {
                $matched = $canonical === 'mae' && $term === 'mae'
                    ? ($normalized === 'mae' || strpos($normalized, 'mae') === 0)
                    : strpos($normalized, $term) !== false;
                if (!$matched) continue;

                $category = opaMatchWideCategory($canonical, $categories);
                return $category && ($includeInactive || (int)$category['is_active'] === 1) ? $category : null;
            }
        }
        return null;
    };

    // The source workbook contains CS01-CS40. Aggregate all forty squadrons
    // before filtering output to Group 1's CS01-CS10 records.
    $collect = static function ($unitValue, $scoreValue, array $category) use (&$sums, &$counts, &$warnings): void {
        $sid = opaParseSquadronIdentifier($unitValue);
        if ($sid === null && preg_match('/^CS0*(\d{1,2})$/i', trim((string)$unitValue), $m)) $sid = (int)$m[1];
        if ($sid === null || $sid < 1 || $sid > 40) return;
        $score = opaParseNumericValue($scoreValue);
        if ($score === null) return;
        if ($score < 0 || $score > 100) { $warnings[] = $category['display_name'] . ': out-of-range score ignored for Squadron ' . $sid . '.'; return; }
        $id = (int)$category['id'];
        $sums[$id][$sid] = ($sums[$id][$sid] ?? 0.0) + $score;
        $counts[$id][$sid] = ($counts[$id][$sid] ?? 0) + 1;
    };

    $identified = 0;
    if ($master !== null) {
        $hi = null; $headers = [];
        foreach (array_slice($master['rows'], 0, 25) as $i => $row) {
            $unitCol = opaFindHeaderColumn($row['cells'], ['unit']);
            if ($unitCol !== null) { $hi = $i; $headers = $row['cells']; break; }
        }
        if ($hi === null) $warnings[] = 'CG01 master sheet was found but its Unit header could not be identified.';
        else {
            $unitCol = opaFindHeaderColumn($headers, ['unit']); $columns = [];
            foreach ($headers as $col => $label) {
                if ((int)$col === $unitCol) continue;
                $cat = $mapCategory((string)$label);
                if ($cat) $columns[(int)$col] = $cat;
            }
            if (!$columns) $warnings[] = 'CG01 master sheet has no assessment columns matching the selected OPA categories.';
            foreach (array_slice($master['rows'], $hi + 1) as $row) {
                foreach ($columns as $col => $cat) $collect($row['cells'][$unitCol] ?? '', $row['cells'][$col] ?? null, $cat);
            }
            $identified = 1;
        }
    } else {
        foreach ($sheets as $sheet) {
            $hi = null; $unitCol = null; $scoreCol = null;
            foreach (array_slice($sheet['rows'], 0, 25) as $i => $row) {
                $u = opaFindHeaderColumn($row['cells'], ['unit']); $score = opaFindHeaderColumn($row['cells'], ['score']);
                if ($u !== null && $score !== null) { $hi = $i; $unitCol = $u; $scoreCol = $score; break; }
            }
            if ($hi === null) continue;
            $cat = $mapCategory((string)$sheet['name']);
            if (!$cat) { $warnings[] = 'Worksheet "' . $sheet['name'] . '" was skipped: assessment category could not be mapped.'; continue; }
            $identified++;
            foreach (array_slice($sheet['rows'], $hi + 1) as $row) $collect($row['cells'][$unitCol] ?? '', $row['cells'][$scoreCol] ?? null, $cat);
        }
    }

    foreach ($sums as $categoryId => $bySid) {
        $cat = null;
        foreach ($categories as $candidate) if ((int)$candidate['id'] === (int)$categoryId) $cat = $candidate;
        if (!$cat) continue;

        $wingScores = [];
        foreach ($bySid as $sid => $sum) {
            $count = (int)$counts[$categoryId][$sid];
            if ($count > 0) $wingScores[(int)$sid] = round((float)$sum / $count, 2);
        }
        if (!$wingScores) continue;
        $allCategoryScores[(int)$categoryId] = $wingScores;
        $wingCounts[(int)$categoryId] = count($wingScores);

        // Wing rank uses the per-squadron mean across the complete wing pool.
        // Ties use competition ranking (1, 1, 3), matching ordinary Excel RANK.
        $wingRanks = [];
        foreach ($wingScores as $sid => $score) {
            $rank = 1;
            foreach ($wingScores as $otherSid => $otherScore) {
                if ((int)$otherSid === (int)$sid) continue;
                if ((float)$otherScore > (float)$score + 0.0000001) $rank++;
            }
            $wingRanks[$sid] = $rank;
        }

        $categoryRecords = [];
        foreach ($wingScores as $sid => $wingScore) {
            if ($sid < 1 || $sid > 10) continue;
            $count = (int)$counts[$categoryId][$sid];
            $categoryRecords[$sid] = [
                'category_id' => (int)$categoryId,
                'squadron_id' => (int)$sid,
                // A category wing rank is meaningful only with the full
                // forty-squadron comparison set; do not publish a partial rank.
                'source_rank' => count($wingScores) === 40 ? ($wingRanks[$sid] ?? null) : null,
                'category_rank' => null,
                'category_score' => $wingScore,
                'source_measurement' => 'Pooled mean of ' . $count . ' individual scores',
            ];
        }

        if (count($wingScores) < 40) {
            $warnings[] = $cat['display_name'] . ': wing score/rank uses ' . count($wingScores) . ' of 40 squadrons with reported data.';
        }
        if (count($categoryRecords) === 10 && in_array($cat['ranking_direction'], ['higher','lower'], true)) {
            $ordered = array_values($categoryRecords);
            usort($ordered, static function($a,$b) use($cat) {
                $cmp = (float)$a['category_score'] <=> (float)$b['category_score'];
                if (abs($cmp) < 0.0000001) return (int)$a['squadron_id'] <=> (int)$b['squadron_id'];
                return $cat['ranking_direction'] === 'higher' ? -$cmp : $cmp;
            });
            $tie = false;
            for ($i=1; $i<count($ordered); $i++) {
                if (abs((float)$ordered[$i-1]['category_score']-(float)$ordered[$i]['category_score'])<0.0000001) {$tie=true;break;}
            }
            $competitionRank = 0; $previousScore = null;
            foreach ($ordered as $i=>$row) {
                $score = (float)$row['category_score'];
                if ($previousScore === null || abs($score - $previousScore) >= 0.0000001) $competitionRank = $i + 1;
                $categoryRecords[$row['squadron_id']]['category_rank'] = $competitionRank;
                $previousScore = $score;
            }
            if ($tie) $warnings[] = $cat['display_name'] . ': tied pooled averages were imported with competition ranks; equal ranks receive equal category points.';
        } elseif (count($categoryRecords) !== 10) {
            $warnings[] = $cat['display_name'] . ': Group 1 raw scores found for ' . count($categoryRecords) . ' of ten squadrons; Group 1 ranks not inferred.';
        } else {
            $warnings[] = $cat['display_name'] . ': Group 1 ranking direction is manual; Group 1 ranks not inferred.';
        }

        if ($categoryRecords) $records[$categoryId] = $categoryRecords;
    }
    if (!$identified || !$records) $warnings[] = 'No raw assessment scores mapped to the selected OPA categories.';
    $overallWing=opaCalculateOverallWingRanks($allCategoryScores,$categories);
    $groupWingRanks=[];
    foreach($overallWing['ranks'] as $sid=>$rank)if((int)$sid<=10)$groupWingRanks[(int)$sid]=(int)$rank;
    if($overallWing['coverage']!==40)$warnings[]='Overall wing ranking requires all 40 squadrons to have averages in all five scored categories; '.$overallWing['coverage'].' of 40 currently qualify.';
    return ['records'=>$records,'warnings'=>array_values(array_unique($warnings)),'identified_sheets'=>$identified,'wing_counts'=>$wingCounts,'wing_scores'=>$allCategoryScores,'overall_wing_ranks'=>$groupWingRanks,'overall_wing_coverage'=>$overallWing['coverage'],'scoring_algorithm_version'=>2];
}

/**
 * Import both normalized tables (Squadron / Category / Rank / Percentage)
 * and the Group 1 wide workbook: one row per squadron, with category-specific
 * "<category> Ranking" and "<category> Avg" columns.
 */
function opaBuildImportPreview(array $sheets, array $categories): array {
    $records = [];
    $warnings = [];
    $identifiedSheets = 0;
    $allCategoryScores = [];

    foreach ($sheets as $sheet) {
        $headerIndex = null;
        $columns = null;
        foreach (array_slice($sheet['rows'], 0, 25) as $index => $row) {
            $headers = $row['cells'];
            $squadronColumn = opaFindHeaderColumn($headers, ['squadron', 'squadronid', 'squadronnumber', 'squadronno', 'squadronname', 'sq', 'sqnumber', 'unit'], true);
            // Normalized-layout fields must match complete header labels. A
            // contains-match for "rank" incorrectly treats every wide-layout
            // header ending in "Ranking" (for example "MAE Ranking") as the
            // generic Rank column and prevents the wide-layout importer running.
            $rankColumn = opaFindHeaderColumn($headers, ['rank', 'sourcerank', 'overallrank', 'placement', 'place', 'position', 'standing']);
            $percentColumn = opaFindHeaderColumn($headers, ['categoryscore', 'percentagescore', 'percent', 'percentage', 'scorepercent', 'scorepct', 'pctscore']);
            $rawColumn = opaFindHeaderColumn($headers, ['rawmeasurement', 'measurement', 'performancemeasurement', 'performancevalue', 'metricvalue', 'resultvalue']);
            $categoryColumn = opaFindHeaderColumn($headers, ['category', 'scoringcategory']);

            $wideColumns = [];
            foreach ($headers as $columnIndex => $header) {
                $normalized = opaNormalizeHeader((string)$header);
                if (preg_match('/ranking$/', $normalized)) {
                    $categoryLabel = preg_replace('/ranking$/', '', $normalized) ?? '';
                    $category = opaMatchWideCategory($categoryLabel, $categories);
                    if ($category && (int)$category['is_active'] === 1) {
                        $wideColumns[(int)$category['id']]['rank'] = (int)$columnIndex;
                    }
                } elseif (preg_match('/avg$/', $normalized)) {
                    $categoryLabel = preg_replace('/avg$/', '', $normalized) ?? '';
                    $category = opaMatchWideCategory($categoryLabel, $categories);
                    if ($category && (int)$category['is_active'] === 1) {
                        $wideColumns[(int)$category['id']]['percent'] = (int)$columnIndex;
                    }
                }
            }

            $normalizedLayout = $squadronColumn !== null
                && ($rankColumn !== null || $percentColumn !== null || $rawColumn !== null);
            if ($squadronColumn !== null && ($normalizedLayout || $wideColumns)) {
                $headerIndex = $index;
                $columns = [
                    'squadron' => $squadronColumn, 'rank' => $rankColumn,
                    'percent' => $percentColumn, 'raw' => $rawColumn,
                    'category' => $categoryColumn, 'wide' => $wideColumns,
                    'normalized' => $normalizedLayout,
                ];
                break;
            }
        }

        if ($headerIndex === null || $columns === null) {
            $warnings[] = 'Worksheet "' . $sheet['name'] . '" was skipped because its header row could not be reliably identified.';
            continue;
        }
        $identifiedSheets++;
        $sheetCategory = opaMatchCategory((string)$sheet['name'], $categories);
        $sheetRecords = [];

        foreach (array_slice($sheet['rows'], $headerIndex + 1) as $row) {
            $cells = $row['cells'];
            $squadronId = opaParseSquadronIdentifier($cells[$columns['squadron']] ?? '');
            if ($squadronId === null || $squadronId < 1 || $squadronId > 40) continue;

            $rowValues = [];
            if ($columns['normalized']) {
                $category = $sheetCategory;
                if ($columns['category'] !== null) {
                    $rowCategory = opaMatchCategory((string)($cells[$columns['category']] ?? ''), $categories);
                    if ($rowCategory) $category = $rowCategory;
                }
                if (!$category || (int)$category['is_active'] !== 1) {
                    $warnings[] = 'Worksheet "' . $sheet['name'] . '" includes Group 1 data but its category could not be matched to an active scoring category.';
                    continue;
                }
                $rowValues[(int)$category['id']] = [
                    'rank' => $columns['rank'] !== null ? opaParseNumericValue($cells[$columns['rank']] ?? null) : null,
                    'score' => $columns['percent'] !== null ? opaParseNumericValue($cells[$columns['percent']] ?? null) : null,
                    'raw' => $columns['raw'] !== null ? opaParseNumericValue($cells[$columns['raw']] ?? null) : null,
                    'fraction_score' => false,
                ];
            }

            foreach ($columns['wide'] as $categoryId => $wide) {
                $rank = isset($wide['rank']) ? opaParseNumericValue($cells[$wide['rank']] ?? null) : null;
                $score = isset($wide['percent']) ? opaParseNumericValue($cells[$wide['percent']] ?? null) : null;
                // The supplied workbook stores averages as Excel fractions (e.g. 0.9746 = 97.46%).
                if ($score !== null && $score >= 0 && $score <= 1) $score *= 100;
                $rowValues[(int)$categoryId] = [
                    'rank' => $rank, 'score' => $score, 'raw' => null,
                    'fraction_score' => true,
                ];
            }

            foreach ($rowValues as $categoryId => $values) {
                $category = null;
                foreach ($categories as $candidate) {
                    if ((int)$candidate['id'] === (int)$categoryId) { $category = $candidate; break; }
                }
                if (!$category || (int)$category['is_active'] !== 1) continue;

                $sourceRank = $values['rank'];
                $score = $values['score'];
                $rawValue = $values['raw'];
                if ($score !== null && ($score < 0 || $score > 100)) {
                    $warnings[] = $category['display_name'] . ': a percentage outside 0–100 was found for Squadron ' . $squadronId . '; that score was not imported.';
                    $score = null;
                }
                if ($sourceRank === null && $score === null && $rawValue === null) continue;

                if (isset($sheetRecords[$categoryId][$squadronId])) {
                    $warnings[] = $category['display_name'] . ': duplicate source rows were found for Squadron ' . $squadronId . ' in worksheet "' . $sheet['name'] . '". The duplicate row was ignored.';
                    continue;
                }
                if($score!==null&&!isset($allCategoryScores[(int)$categoryId][$squadronId]))$allCategoryScores[(int)$categoryId][$squadronId]=(float)$score;
                if($squadronId<=10)$sheetRecords[$categoryId][$squadronId]=[
                    'category_id'=>(int)$categoryId,'squadron_id'=>$squadronId,
                    'source_rank'=>($sourceRank!==null&&$sourceRank>=1&&$sourceRank<=1000&&floor($sourceRank)==$sourceRank)?(int)$sourceRank:null,
                    'category_rank'=>null,'category_score'=>$score,'source_measurement'=>$rawValue!==null?(string)$rawValue:null,
                ];
            }
        }

        foreach ($sheetRecords as $categoryId => $categoryRecords) {
            $category = null;
            foreach ($categories as $candidate) if ((int)$candidate['id'] === (int)$categoryId) $category = $candidate;
            if (!$category) continue;
            $ids = array_keys($categoryRecords);
            $hasAllTen = count($ids) === 10;
            $rankValues = array_filter(array_column($categoryRecords, 'source_rank'), static fn($v) => $v !== null);

            if (count($rankValues) === 10 && $hasAllTen) {
                // Source ranks may be wing-wide (1–40). Re-rank only the ten Group 1
                // squadrons while preserving ties as competition ranks (1, 1, 3).
                $ordered = array_values($categoryRecords);
                usort($ordered, static function ($a, $b) {
                    $comparison = (int)$a['source_rank'] <=> (int)$b['source_rank'];
                    return $comparison !== 0 ? $comparison : ((int)$a['squadron_id'] <=> (int)$b['squadron_id']);
                });
                $competitionRank = 0;
                $previousSourceRank = null;
                foreach ($ordered as $index => $record) {
                    $sourceRank = (int)$record['source_rank'];
                    if ($previousSourceRank === null || $sourceRank !== $previousSourceRank) {
                        $competitionRank = $index + 1;
                    }
                    $categoryRecords[$record['squadron_id']]['category_rank'] = $competitionRank;
                    $previousSourceRank = $sourceRank;
                }
                if (count(array_unique($rankValues)) < 10) {
                    $warnings[] = $category['display_name'] . ': tied source rankings were converted to Group 1 competition ranks; equal source ranks share points.';
                }
            } elseif ($hasAllTen && in_array($category['ranking_direction'], ['higher', 'lower'], true)) {
                $basisKey = 'category_score';
                $values = array_map(static fn($record) => $record[$basisKey], array_values($categoryRecords));
                $numericValues = array_filter($values, static fn($v) => $v !== null && is_numeric($v));
                if (count($numericValues) === 10) {
                    $normalized = array_map(static fn($v) => (string)(float)$v, $numericValues);
                    $counts = array_count_values($normalized);
                    $ordered = array_values($categoryRecords);
                    usort($ordered, static function ($a, $b) use ($category, $basisKey) {
                        $comparison = (float)$a[$basisKey] <=> (float)$b[$basisKey];
                        if (abs($comparison) < 0.0000001) return (int)$a['squadron_id'] <=> (int)$b['squadron_id'];
                        return $category['ranking_direction'] === 'higher' ? -$comparison : $comparison;
                    });
                    $competitionRank = 0; $previousValue = null;
                    foreach ($ordered as $index => $record) {
                        $value = (float)$record[$basisKey];
                        if ($previousValue === null || abs($value - $previousValue) >= 0.0000001) $competitionRank = $index + 1;
                        $categoryRecords[$record['squadron_id']]['category_rank'] = $competitionRank;
                        $previousValue = $value;
                    }
                    if (count($counts) < 10) $warnings[] = $category['display_name'] . ': tied performance values were imported with competition ranks; equal ranks receive equal category points.';
                } else {
                    $warnings[] = $category['display_name'] . ': performance measurements were incomplete or non-numeric, so ranks were not inferred.';
                }
            } elseif ($category['ranking_direction'] === 'manual' && count($rankValues) !== 10) {
                $warnings[] = $category['display_name'] . ': source ranks were incomplete and ranking direction is manual, so Group 1 ranks were left blank.';
            }

            foreach ($categoryRecords as $record) {
                $sid = (int)$record['squadron_id'];
                if (isset($records[$categoryId][$sid])) {
                    $warnings[] = $category['display_name'] . ': repeated Squadron ' . $sid . ' records were found across worksheets or reporting periods. The later record was ignored; select one reporting period before import.';
                    continue;
                }
                $records[$categoryId][$sid] = $record;
            }
        }
    }

    if (!$identifiedSheets) $warnings[] = 'No worksheet contained a recognizable Squadron plus category-specific Ranking or Avg headers, or a normalized Squadron plus rank, percentage, or raw-measurement header. The workbook was not applied.';
    $overallWing=opaCalculateOverallWingRanks($allCategoryScores,$categories);
    $groupWingRanks=[];
    foreach($overallWing['ranks'] as $sid=>$rank)if((int)$sid<=10)$groupWingRanks[(int)$sid]=(int)$rank;
    if($overallWing['coverage']!==40)$warnings[]='Overall wing ranking requires all 40 squadrons to have averages in all five scored categories; '.$overallWing['coverage'].' of 40 currently qualify.';
    return ['records'=>$records,'warnings'=>array_values(array_unique($warnings)),'identified_sheets'=>$identifiedSheets,'overall_wing_ranks'=>$groupWingRanks,'overall_wing_coverage'=>$overallWing['coverage']];
}
function opaApplyImportPreview(PDO $db, int $draftId, array $preview, string $fileName, string $fileHash, string $username, array $sourceSheets = []): int {
    $records = $preview['records'] ?? [];
    if (!$records) throw new RuntimeException('The workbook did not contain any importable Group 1 records.');
    $db->beginTransaction();
    try {
        $now = opaNow();
        $update = $db->prepare("UPDATE scoring_draft_scores SET
            category_rank=CASE WHEN CAST(? AS INTEGER)=1 THEN NULL WHEN ? IS NULL THEN category_rank ELSE ? END,
            rank_source=CASE WHEN CAST(? AS INTEGER)=1 THEN 'import' WHEN ? IS NULL THEN rank_source ELSE 'import' END,
            category_score=COALESCE(?,category_score),
            score_source=CASE WHEN ? IS NULL THEN score_source ELSE 'import' END,
            source_rank=?,
            source_measurement=?,
            entry_source='import', validation_note=?, updated_at=?
            WHERE draft_id=? AND category_id=? AND squadron_id=?");
        $recordCount = 0;
        $categoryNames = [];
        foreach ($records as $categoryId => $squadronRecords) {
            $categoryStmt = $db->prepare('SELECT display_name,is_active FROM scoring_categories WHERE id=?');
            $categoryStmt->execute([(int)$categoryId]);
            $category = $categoryStmt->fetch(PDO::FETCH_ASSOC);
            if (!$category || (int)$category['is_active'] !== 1) continue;
            $categoryNames[] = $category['display_name'];
            foreach ($squadronRecords as $squadronId => $record) {
                $clearRank = !empty($record['clear_rank']) ? 1 : 0;
                $update->execute([
                    $clearRank, $record['category_rank'], $record['category_rank'],
                    $clearRank, $record['category_rank'],
                    $record['category_score'], $record['category_score'],
                    $record['source_rank'],
                    $record['source_measurement'], '', $now, $draftId, (int)$categoryId, (int)$squadronId,
                ]);
                $recordCount++;
            }
        }
        if ($recordCount === 0) throw new RuntimeException('No supported category rows could be applied to this draft.');
        $insert = $db->prepare('INSERT OR REPLACE INTO scoring_imports(draft_id,file_name,file_sha256,records_processed,categories_json,imported_by,imported_at,source_workbook_json,scoring_algorithm_version)
            VALUES(?,?,?,?,?,?,?,?,?)');
        $insert->execute([$draftId, basename($fileName), $fileHash, $recordCount, json_encode(array_values(array_unique($categoryNames))), $username, $now, $sourceSheets ? json_encode($sourceSheets, JSON_THROW_ON_ERROR) : null, (int)($preview['scoring_algorithm_version'] ?? 2)]);
        $overallWingRanks = (int)($preview['overall_wing_coverage'] ?? 0) === 40
            && isset($preview['overall_wing_ranks']) && count($preview['overall_wing_ranks']) === 10
            ? json_encode($preview['overall_wing_ranks'], JSON_THROW_ON_ERROR)
            : '{}';
        $db->prepare('UPDATE scoring_drafts SET overall_wing_ranks=? WHERE id=?')->execute([$overallWingRanks, $draftId]);
        $db->prepare('UPDATE scoring_drafts SET updated_by=?,updated_at=? WHERE id=?')->execute([$username,$now,$draftId]);
        $db->commit();
        return $recordCount;
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}


/**
 * Read a published snapshot in the shape needed by the administrator correction
 * screen. Historical category values come from the snapshot itself, not current
 * active category settings.
 */
function opaGetPublicationEditData(PDO $db, int $publicationId): ?array {
    $publicationStmt = $db->prepare('SELECT * FROM scoring_publications WHERE id=? LIMIT 1');
    $publicationStmt->execute([$publicationId]);
    $publication = $publicationStmt->fetch(PDO::FETCH_ASSOC);
    if (!$publication) return null;

    $rowsStmt = $db->prepare('SELECT ps.*,s.name AS squadron_name
        FROM scoring_publication_scores ps
        JOIN squadrons s ON s.id=ps.squadron_id
        WHERE ps.publication_id=?
        ORDER BY ps.category_name,ps.squadron_id');
    $rowsStmt->execute([$publicationId]);
    $categories = [];
    foreach ($rowsStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $key = (string)$row['category_key'];
        if (!isset($categories[$key])) {
            $categories[$key] = [
                'category_key' => $key,
                'category_name' => (string)$row['category_name'],
                'rows' => [],
            ];
        }
        $categories[$key]['rows'][(int)$row['squadron_id']] = $row;
    }
    return ['publication' => $publication, 'categories' => array_values($categories)];
}


/**
 * Validate a complete historical workbook reimport before any published rows change.
 * The five scored categories need ten Group 1 averages/ranks and forty wing averages.
 */
function opaValidateHistoricalPublicationImport(PDO $db,int $publicationId,array $preview):array{
    $errors=[];$pub=$db->prepare('SELECT id FROM scoring_publications WHERE id=?');$pub->execute([$publicationId]);
    if(!$pub->fetchColumn())return ['errors'=>['The selected historical publication no longer exists.'],'records'=>[]];
    $stmt=$db->prepare('SELECT DISTINCT category_key FROM scoring_publication_scores WHERE publication_id=?');$stmt->execute([$publicationId]);
    $existingKeys=array_fill_keys($stmt->fetchAll(PDO::FETCH_COLUMN),true);$categories=[];
    foreach(opaGetCategories($db,false) as $category)$categories[(int)$category['id']]=$category;
    // Historical workbook uploads are incremental: validate only scored
    // categories actually present in this workbook. Omitted categories retain
    // their previously published values (for example, Commissioning Education
    // or Knowledge Testing may not be included in every export).
    $records=$preview['records']??[];
    $providedScored=[];
    foreach($records as $id=>$rows){
        $id=(int)$id;
        if(!isset($categories[$id]) || !isset($existingKeys[$categories[$id]['category_key']])) continue;
        if((float)($categories[$id]['military_weight']??0)>0) $providedScored[]=$id;
    }
    foreach($providedScored as $id){
        $category=$categories[$id];$rows=$records[$id]??[];
        if(count($rows)!==10){$errors[]=$category['display_name'].': workbook must contain all ten Group 1 squadron averages for a category it updates.';continue;}
        $seen=[];
        foreach(range(1,10) as $sid){
            $row=$rows[$sid]??$rows[(string)$sid]??null;
            if(!$row){$errors[]=$category['display_name'].': Squadron '.$sid.' is missing.';continue;}
            $score=$row['category_score']??null;$rank=$row['category_rank']??null;
            if($score===null||!is_numeric($score)||!is_finite((float)$score)||(float)$score<0||(float)$score>100)$errors[]=$category['display_name'].': Squadron '.$sid.' needs a valid average.';
            if($rank===null||!is_numeric($rank)||(int)$rank<1||(int)$rank>10||floor((float)$rank)!=(float)$rank)$errors[]=$category['display_name'].': Squadron '.$sid.' needs a Group 1 rank.';
            else {
                $rankInt=(int)$rank;
                if(isset($seen[$rankInt]) && abs((float)$seen[$rankInt]-(float)$score)>=0.0000001)$errors[]=$category['display_name'].': duplicate Group 1 rank #'.$rankInt.' is only valid for equal percentage scores.';
                else $seen[$rankInt]=(float)$score;
            }
        }
        if(count($seen)<1)$errors[]=$category['display_name'].': no valid Group 1 ranks were supplied.';
        $rankByScore=[];
        foreach(range(1,10) as $sid){
            $row=$rows[$sid]??$rows[(string)$sid]??null;if(!$row)continue;
            $score=(float)$row['category_score'];$rank=(int)$row['category_rank'];
            $scoreKey=number_format($score,7,'.','');
            if(isset($rankByScore[$scoreKey]) && $rankByScore[$scoreKey]!==$rank){
                $errors[]=$category['display_name'].': squadrons with tied percentage scores must share the same competition rank.';
                break;
            }
            $rankByScore[$scoreKey]=$rank;
        }
    }
    if(!$records)$errors[]='The workbook did not contain any category averages that match this publication.';

    // Overall wing ranks are performance-derived when the workbook contains
    // complete five-category data for all forty squadrons. A partial import
    // must not fail or erase the previously published ranks just because it
    // omitted categories; those ranks are left unchanged in that case.
    $overallRanks=$preview['overall_wing_ranks']??[];
    $hasCompleteOverallRanks=(int)($preview['overall_wing_coverage']??0)===40 && count($overallRanks)===10;
    if($hasCompleteOverallRanks){
        foreach(range(1,10) as $sid){
            $rank=$overallRanks[$sid]??$overallRanks[(string)$sid]??null;
            if($rank===null||!is_numeric($rank)||(int)$rank<1||(int)$rank>40||floor((float)$rank)!=(float)$rank)$errors[]='Calculated overall wing rank is invalid for Squadron '.$sid.'.';
        }
    }
    return ['errors'=>array_values(array_unique($errors)),'records'=>$records,'categories'=>$categories];
}

/**
 * Full historical reimport: replace workbook averages and category/wing ranks,
 * then recalculate the overall percentage, Group 1 rank, and subsequent deltas.
 */
function opaApplyHistoricalPublicationImport(PDO $db,int $publicationId,array $preview,string $fileName,string $fileHash,string $reason,string $username,array $sourceSheets=[]):int{
    $reason=trim($reason);$length=function_exists('mb_strlen')?mb_strlen($reason,'UTF-8'):strlen($reason);
    if($length<3||$length>240)throw new RuntimeException('Enter an import reason between 3 and 240 characters.');
    $validation=opaValidateHistoricalPublicationImport($db,$publicationId,$preview);
    if($validation['errors'])throw new RuntimeException(implode("\n",$validation['errors']));
    $stmt=$db->prepare('SELECT id,category_key,squadron_id,category_rank,category_score,category_points,source_rank,source_measurement FROM scoring_publication_scores WHERE publication_id=?');
    $stmt->execute([$publicationId]);$existing=[];
    foreach($stmt->fetchAll(PDO::FETCH_ASSOC) as $row)$existing[$row['category_key']][(int)$row['squadron_id']]=$row;
    $updates=[];$names=[];
    foreach($validation['records'] as $categoryId=>$rows){
        $category=$validation['categories'][(int)$categoryId]??null;if(!$category)continue;
        $key=(string)$category['category_key'];if(!isset($existing[$key]))continue;
        foreach($rows as $sidValue=>$record){
            $sid=(int)$sidValue;if($sid<1||$sid>10||!isset($existing[$key][$sid]))continue;
            $old=$existing[$key][$sid];$score=$record['category_score']??null;
            if($score===null||!is_numeric($score)||!is_finite((float)$score)||(float)$score<0||(float)$score>100)continue;
            $rank=$record['category_rank']??$old['category_rank'];if($rank===null||!is_numeric($rank)||(int)$rank<1||(int)$rank>10)continue;
            // Category-level wing rank is calculated from the wing performance
            // pool when available; retain the previous value on a partial export.
            $wingRank=array_key_exists('source_rank',$record)&&$record['source_rank']!==null?$record['source_rank']:$old['source_rank'];
            $updates[]=['id'=>(int)$old['id'],'category_key'=>$key,'squadron_id'=>$sid,
                'before'=>['category_rank'=>(int)$old['category_rank'],'category_score'=>(float)$old['category_score'],'category_points'=>(float)$old['category_points'],'source_rank'=>$old['source_rank']!==null?(int)$old['source_rank']:null,'source_measurement'=>$old['source_measurement']],
                'rank'=>(int)$rank,'score'=>(float)$score,'points'=>11-(int)$rank,'wing_rank'=>$wingRank!==null?(int)$wingRank:null,
                'measurement'=>$record['source_measurement']??$old['source_measurement']];
            $names[$key]=(string)$category['display_name'];
        }
    }
    if(!$updates)throw new RuntimeException('No workbook records matched this publication.');
    $db->beginTransaction();
    try{
        $before=[];$after=[];opaDisablePublicationImmutability($db);
        $update=$db->prepare('UPDATE scoring_publication_scores SET category_rank=?,category_score=?,category_points=?,source_rank=?,source_measurement=? WHERE id=?');
        foreach($updates as $item){
            $before[]=['category_key'=>$item['category_key'],'squadron_id'=>$item['squadron_id']]+$item['before'];
            $after[]=['category_key'=>$item['category_key'],'squadron_id'=>$item['squadron_id'],'category_rank'=>$item['rank'],'category_score'=>$item['score'],'category_points'=>$item['points'],'source_rank'=>$item['wing_rank'],'source_measurement'=>$item['measurement']];
            $update->execute([$item['rank'],$item['score'],$item['points'],$item['wing_rank'],$item['measurement'],$item['id']]);
        }
        // Merge the imported 40-squadron category averages with previously stored
        // averages. This lets a later workbook update only SAMI/AMI/etc. while
        // retaining the other categories needed for the overall performance rank.
        $storedWingStmt=$db->prepare('SELECT category_key,squadron_id,category_score FROM scoring_publication_wing_averages WHERE publication_id=?');
        $storedWingStmt->execute([$publicationId]);
        $mergedWingScores=[];
        $categoryIdByKey=[];
        foreach($validation['categories'] as $categoryId=>$category)$categoryIdByKey[(string)$category['category_key']]=(int)$categoryId;
        foreach($storedWingStmt->fetchAll(PDO::FETCH_ASSOC) as $stored){
            $categoryId=$categoryIdByKey[(string)$stored['category_key']]??null;
            if($categoryId!==null)$mergedWingScores[$categoryId][(int)$stored['squadron_id']]=(float)$stored['category_score'];
        }
        foreach(($preview['wing_scores']??[]) as $categoryId=>$squadronScores){
            foreach($squadronScores as $sid=>$score)$mergedWingScores[(int)$categoryId][(int)$sid]=(float)$score;
        }
        $saveWing=$db->prepare('INSERT INTO scoring_publication_wing_averages(publication_id,category_key,squadron_id,category_score) VALUES(?,?,?,?) ON CONFLICT(publication_id,category_key,squadron_id) DO UPDATE SET category_score=excluded.category_score');
        foreach(($preview['wing_scores']??[]) as $categoryId=>$squadronScores){
            $category=$validation['categories'][(int)$categoryId]??null;if(!$category)continue;
            foreach($squadronScores as $sid=>$score)$saveWing->execute([$publicationId,(string)$category['category_key'],(int)$sid,(float)$score]);
        }
        $overallWing=opaCalculateOverallWingRanks($mergedWingScores,array_values($validation['categories']));
        $ranks=[];
        foreach($overallWing['ranks'] as $sid=>$rank)if((int)$sid<=10)$ranks[(int)$sid]=(int)$rank;
        if($overallWing['coverage']===40 && count($ranks)===10){
            $updateRank=$db->prepare('UPDATE scoring_publication_squadrons SET wing_rank=? WHERE publication_id=? AND squadron_id=?');
            foreach(range(1,10) as $sid)$updateRank->execute([$ranks[$sid],$publicationId,$sid]);
        }
        $db->prepare("UPDATE scoring_publications SET data_entry_method='excel',source_filename=?,records_processed=? WHERE id=?")->execute([basename($fileName),count($updates),$publicationId]);
        opaRecalculatePublicationSnapshots($db);opaEnablePublicationImmutability($db);
        $audit=$db->prepare('INSERT INTO scoring_publication_imports (publication_id,file_name,file_sha256,records_processed,categories_json,reason,imported_by,imported_at,before_json,after_json,source_workbook_json,scoring_algorithm_version) VALUES(?,?,?,?,?,?,?,?,?,?,?,?)');
        $audit->execute([$publicationId,basename($fileName),$fileHash,count($updates),json_encode(array_values($names),JSON_THROW_ON_ERROR),$reason,$username,opaNow(),json_encode(['scores'=>$before],JSON_THROW_ON_ERROR),json_encode(['scores'=>$after,'overall_wing_ranks'=>$ranks],JSON_THROW_ON_ERROR),$sourceSheets ? json_encode($sourceSheets, JSON_THROW_ON_ERROR) : null, (int)($preview['scoring_algorithm_version'] ?? 2)]);
        $db->commit();return count($updates);
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
}

/** Legacy function name retained as a full reimport, never a wing-only update. */
function opaApplyHistoricalWingImport(PDO $db,int $publicationId,array $preview,string $fileName,string $fileHash,string $reason,string $username):int{
    return opaApplyHistoricalPublicationImport($db,$publicationId,$preview,$fileName,$fileHash,$reason,$username);
}

/** Return the import audit trail for one historical publication. */
function opaGetPublicationImportHistory(PDO $db, int $publicationId): array {
    $stmt = $db->prepare('SELECT * FROM scoring_publication_imports WHERE publication_id=? ORDER BY id DESC');
    $stmt->execute([$publicationId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/** Return the administrator audit trail, including corrections to deleted publications. */
function opaGetPublicationCorrectionHistory(PDO $db, int $limit = 50): array {
    $limit = max(1, min(200, $limit));
    $stmt = $db->query('SELECT * FROM scoring_publication_corrections ORDER BY id DESC LIMIT ' . $limit);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Snapshot all publication records so a correction audit entry can explain
 * exactly what was changed or removed.
 */
function opaGetPublicationAuditSnapshot(PDO $db, int $publicationId): array {
    $publicationStmt = $db->prepare('SELECT * FROM scoring_publications WHERE id=?');
    $publicationStmt->execute([$publicationId]);
    $publication = $publicationStmt->fetch(PDO::FETCH_ASSOC);
    if (!$publication) throw new RuntimeException('The selected publication no longer exists.');

    $scoresStmt = $db->prepare('SELECT * FROM scoring_publication_scores WHERE publication_id=? ORDER BY category_key,squadron_id');
    $scoresStmt->execute([$publicationId]);
    $squadronsStmt = $db->prepare('SELECT * FROM scoring_publication_squadrons WHERE publication_id=? ORDER BY squadron_id');
    $squadronsStmt->execute([$publicationId]);
    return [
        'publication' => $publication,
        'scores' => $scoresStmt->fetchAll(PDO::FETCH_ASSOC),
        'squadrons' => $squadronsStmt->fetchAll(PDO::FETCH_ASSOC),
    ];
}

/**
 * Publication rows remain protected by SQLite immutability triggers at rest.
 * The correction functions drop those triggers only inside a transaction and
 * restore them before commit. A failure rolls the transaction back, restoring
 * the original triggers and every affected row.
 */
function opaDisablePublicationImmutability(PDO $db): void {
    foreach (['scoringpublications', 'scoringpublicationscores', 'scoringpublicationsquadrons'] as $tableKey) {
        $db->exec('DROP TRIGGER IF EXISTS trg_' . $tableKey . '_no_update');
        $db->exec('DROP TRIGGER IF EXISTS trg_' . $tableKey . '_no_delete');
    }
}

function opaEnablePublicationImmutability(PDO $db): void {
    $tables = [
        'scoringpublications' => 'scoring_publications',
        'scoringpublicationscores' => 'scoring_publication_scores',
        'scoringpublicationsquadrons' => 'scoring_publication_squadrons',
    ];
    foreach ($tables as $triggerKey => $table) {
        $db->exec("CREATE TRIGGER IF NOT EXISTS trg_{$triggerKey}_no_update
            BEFORE UPDATE ON {$table}
            BEGIN SELECT RAISE(ABORT, 'Published scoring snapshots are immutable'); END");
        $db->exec("CREATE TRIGGER IF NOT EXISTS trg_{$triggerKey}_no_delete
            BEFORE DELETE ON {$table}
            BEGIN SELECT RAISE(ABORT, 'Published scoring snapshots are immutable'); END");
    }
}

/**
 * Rebuild derived points, OPA, overall ranks, and period-over-period movement
 * for every surviving publication. This is necessary when an older publication
 * is corrected or removed, because every later snapshot references its
 * immediately preceding publication.
 *
 * The caller must have started a transaction and temporarily disabled the
 * snapshot immutability triggers.
 */
function opaRecalculatePublicationSnapshots(PDO $db): void {
    $publicationIds = $db->query('SELECT id FROM scoring_publications ORDER BY id ASC')->fetchAll(PDO::FETCH_COLUMN);
    $previousCategoryRows = [];
    $previousSquadronRows = [];

    $updateScore = $db->prepare('UPDATE scoring_publication_scores
        SET category_points=?,previous_rank=?,rank_change=?,previous_score=?,score_change=?
        WHERE id=?');
    $updateSquadron = $db->prepare('UPDATE scoring_publication_squadrons
        SET opa=?,overall_rank=?,previous_opa=?,opa_change=?,previous_rank=?,rank_change=?
        WHERE id=?');

    foreach ($publicationIds as $publicationIdValue) {
        $publicationId = (int)$publicationIdValue;
        $scoreStmt = $db->prepare('SELECT * FROM scoring_publication_scores WHERE publication_id=? ORDER BY category_key,squadron_id');
        $scoreStmt->execute([$publicationId]);
        $scoreRows = $scoreStmt->fetchAll(PDO::FETCH_ASSOC);
        if (!$scoreRows) throw new RuntimeException('Publication #' . $publicationId . ' has no category records and cannot be recalculated safely.');

        $categories = [];
        $scoresBySquadron = [];
        $currentCategoryRows = [];
        $weightStmt = $db->query('SELECT category_key,military_weight FROM scoring_categories');
        $militaryWeights = [];
        foreach ($weightStmt->fetchAll(PDO::FETCH_ASSOC) as $weightRow) {
            $militaryWeights[(string)$weightRow['category_key']] = (float)$weightRow['military_weight'];
        }
        foreach ($scoreRows as $row) {
            $categoryKey = (string)$row['category_key'];
            $squadronId = (int)$row['squadron_id'];
            $rank = (int)$row['category_rank'];
            $score = (float)$row['category_score'];
            if ($squadronId < 1 || $squadronId > 10 || $rank < 1 || $rank > 10 || !is_finite($score) || $score < 0 || $score > 100) {
                throw new RuntimeException('Publication #' . $publicationId . ' contains invalid values and cannot be recalculated safely.');
            }
            // Competition ranking permits duplicate ranks only for identical scores.
            if (isset($categories[$categoryKey]['ranks'][$rank])
                && abs((float)$categories[$categoryKey]['ranks'][$rank] - $score) >= 0.0000001) {
                throw new RuntimeException('Publication #' . $publicationId . ', category ' . $row['category_name'] . ' has duplicate ranks with different percentage scores.');
            }
            if (isset($categories[$categoryKey]['scores'][$score])
                && (int)$categories[$categoryKey]['scores'][$score] !== $rank) {
                throw new RuntimeException('Publication #' . $publicationId . ', category ' . $row['category_name'] . ' assigns different ranks to tied percentage scores.');
            }
            $categories[$categoryKey]['ranks'][$rank] = $score;
            $categories[$categoryKey]['scores'][$score] = $rank;
            $categories[$categoryKey]['rows'][$squadronId] = $row;
             $weight = (float)($militaryWeights[$categoryKey] ?? 0);
            if ($weight > 0) {
                $scoresBySquadron[$squadronId]['score_total'] = (float)($scoresBySquadron[$squadronId]['score_total'] ?? 0) + $score;
                $scoresBySquadron[$squadronId]['score_count'] = (int)($scoresBySquadron[$squadronId]['score_count'] ?? 0) + 1;
            }
            $currentCategoryRows[$categoryKey][$squadronId] = ['rank' => $rank, 'score' => $score];
        }

        $categoryCount = count($categories);
        if ($categoryCount < 1) throw new RuntimeException('Publication #' . $publicationId . ' has no scoring categories.');
        foreach ($categories as $categoryKey => $category) {
            if (count($category['rows']) !== 10) {
                throw new RuntimeException('Publication #' . $publicationId . ' category ' . $categoryKey . ' must contain all ten Group 1 squadrons.');
            }
            for ($sid = 1; $sid <= 10; $sid++) {
                if (!isset($category['rows'][$sid])) {
                    throw new RuntimeException('Publication #' . $publicationId . ' category ' . $categoryKey . ' is missing Squadron ' . $sid . '.');
                }
            }
        }

        $opaRows = [];
        for ($sid = 1; $sid <= 10; $sid++) {
            if ((int)($scoresBySquadron[$sid]['score_count'] ?? 0) !== 5) throw new RuntimeException('Publication #' . $publicationId . ' must have all five scored category averages for Squadron ' . $sid . '.');
            $opaRows[] = ['squadron_id' => $sid, 'opa' => (float)$scoresBySquadron[$sid]['score_total'] / 5];
        }
        usort($opaRows, static function (array $a, array $b): int {
            $difference = (float)$b['opa'] - (float)$a['opa'];
            return abs($difference) < 0.0000001
                ? ((int)$a['squadron_id'] <=> (int)$b['squadron_id'])
                : ($difference < 0 ? -1 : 1);
        });

        $rankBySquadron = [];
        $lastOpa = null;
        $rank = 0;
        foreach ($opaRows as $index => $row) {
            if ($lastOpa === null || abs((float)$row['opa'] - (float)$lastOpa) >= 0.0000001) {
                $rank = $index + 1;
                $lastOpa = (float)$row['opa'];
            }
            $rankBySquadron[(int)$row['squadron_id']] = $rank;
        }

        foreach ($scoreRows as $row) {
            $categoryKey = (string)$row['category_key'];
            $squadronId = (int)$row['squadron_id'];
            $rank = (int)$row['category_rank'];
            $score = (float)$row['category_score'];
            $previous = $previousCategoryRows[$categoryKey][$squadronId] ?? null;
            $updateScore->execute([
                11 - $rank,
                $previous['rank'] ?? null,
                $previous !== null ? (int)$previous['rank'] - $rank : null,
                $previous['score'] ?? null,
                $previous !== null ? $score - (float)$previous['score'] : null,
                (int)$row['id'],
            ]);
        }

        $squadronStmt = $db->prepare('SELECT * FROM scoring_publication_squadrons WHERE publication_id=? ORDER BY squadron_id');
        $squadronStmt->execute([$publicationId]);
        $squadronRows = $squadronStmt->fetchAll(PDO::FETCH_ASSOC);
        if (count($squadronRows) !== 10) {
            throw new RuntimeException('Publication #' . $publicationId . ' must contain all ten Group 1 overall standings records.');
        }
        $currentSquadronRows = [];
        foreach ($squadronRows as $row) {
            $sid = (int)$row['squadron_id'];
            if (!isset($rankBySquadron[$sid])) {
                throw new RuntimeException('Publication #' . $publicationId . ' is missing an overall result for Squadron ' . $sid . '.');
            }
            $opa = (float)$scoresBySquadron[$sid]['score_total'] / 5;
            $previous = $previousSquadronRows[$sid] ?? null;
            $updateSquadron->execute([
                $opa,
                $rankBySquadron[$sid],
                $previous['opa'] ?? null,
                $previous !== null ? $opa - (float)$previous['opa'] : null,
                $previous['rank'] ?? null,
                $previous !== null ? (int)$previous['rank'] - (int)$rankBySquadron[$sid] : null,
                (int)$row['id'],
            ]);
            $currentSquadronRows[$sid] = ['opa' => $opa, 'rank' => (int)$rankBySquadron[$sid]];
        }

        $previousCategoryRows = $currentCategoryRows;
        $previousSquadronRows = $currentSquadronRows;
    }
}

/** Correct the scores/ranks/description of an existing published snapshot. */
function opaCorrectPublication(PDO $db, int $publicationId, array $submitted, string $description, string $reason, string $username): void {
    $reason = trim($reason);
    $reasonLength = function_exists('mb_strlen') ? mb_strlen($reason, 'UTF-8') : strlen($reason);
    if ($reasonLength < 3 || $reasonLength > 240) {
        throw new RuntimeException('Enter a correction reason between 3 and 240 characters.');
    }
    $description = trim($description);
    $descriptionLength = function_exists('mb_strlen') ? mb_strlen($description, 'UTF-8') : strlen($description);
    if ($descriptionLength > 240) throw new RuntimeException('Publication descriptions must be 240 characters or fewer.');

    $db->beginTransaction();
    try {
        $before = opaGetPublicationAuditSnapshot($db, $publicationId);
        $editData = opaGetPublicationEditData($db, $publicationId);
        if (!$editData) throw new RuntimeException('The selected publication no longer exists.');

        $updates = [];
        $afterRows = [];
        $scoredKeys = array_fill_keys($db->query('SELECT category_key FROM scoring_categories WHERE military_weight>0')->fetchAll(PDO::FETCH_COLUMN), true);
        $overallScoreChanged = false;
        foreach ($editData['categories'] as $category) {
            $key = $category['category_key'];
            $ranks = [];
            foreach ($category['rows'] as $squadronId => $existing) {
                $input = $submitted[$key][$squadronId] ?? [];
                $rankRaw = trim((string)($input['rank'] ?? ''));
                $scoreRaw = trim((string)($input['score'] ?? ''));
                $rank = $rankRaw === '' ? false : filter_var($rankRaw, FILTER_VALIDATE_INT);
                $score = $scoreRaw === '' ? false : filter_var($scoreRaw, FILTER_VALIDATE_FLOAT);
                if ($rank === false || $rank < 1 || $rank > 10) {
                    throw new RuntimeException($category['category_name'] . ': Squadron ' . $squadronId . ' rank must be an integer from 1–10.');
                }
                if ($score === false || !is_finite((float)$score) || $score < 0 || $score > 100) {
                    throw new RuntimeException($category['category_name'] . ': Squadron ' . $squadronId . ' score must be between 0–100%.');
                }
                if (isset($ranks[$rank]) && abs((float)$ranks[$rank] - (float)$score) >= 0.0000001) {
                    throw new RuntimeException($category['category_name'] . ': duplicate ranks are allowed only for equal percentage scores.');
                }
                $ranks[$rank] = (float)$score;
                if (isset($scoredKeys[$key]) && abs((float)$existing['category_score'] - (float)$score) > 0.0000001) {
                    $overallScoreChanged = true;
                }
                $updates[] = [
                    'id' => (int)$existing['id'],
                    'rank' => (int)$rank,
                    'score' => (float)$score,
                ];
                $afterRows[] = [
                    'category_key' => $key,
                    'squadron_id' => (int)$squadronId,
                    'category_rank' => (int)$rank,
                    'category_score' => (float)$score,
                ];
            }
            if (count($category['rows']) !== 10 || count($ranks) < 1) {
                throw new RuntimeException($category['category_name'] . ': all ten Group 1 squadrons need valid ranks and scores.');
            }
            $rankByScore = [];
            foreach ($category['rows'] as $squadronId => $existing) {
                $input = $submitted[$key][$squadronId] ?? [];
                $rank = (int)($input['rank'] ?? 0);
                $score = (float)($input['score'] ?? 0);
                $scoreKey = number_format($score, 7, '.', '');
                if (isset($rankByScore[$scoreKey]) && $rankByScore[$scoreKey] !== $rank) {
                    throw new RuntimeException($category['category_name'] . ': squadrons with tied percentage scores must share the same competition rank.');
                }
                $rankByScore[$scoreKey] = $rank;
            }
        }
        if (!$updates) throw new RuntimeException('The publication has no editable category records.');

        opaDisablePublicationImmutability($db);
        $updateStmt = $db->prepare('UPDATE scoring_publication_scores
            SET category_rank=?,category_score=? WHERE id=?');
        foreach ($updates as $update) {
            $updateStmt->execute([$update['rank'], $update['score'], $update['id']]);
        }
        $descriptionStmt = $db->prepare('UPDATE scoring_publications SET description=? WHERE id=?');
        $descriptionStmt->execute([$description, $publicationId]);
        if ($overallScoreChanged) {
            $db->prepare('UPDATE scoring_publication_squadrons SET wing_rank=NULL WHERE publication_id=?')->execute([$publicationId]);
        }
        opaRecalculatePublicationSnapshots($db);
        opaEnablePublicationImmutability($db);

        $after = opaGetPublicationAuditSnapshot($db, $publicationId);
        $audit = $db->prepare("INSERT INTO scoring_publication_corrections
            (publication_id,operation,reason,performed_by,performed_at,before_json,after_json)
            VALUES(?,'edit',?,?,?,?,?)");
        $audit->execute([
            $publicationId, $reason, $username, opaNow(),
            json_encode($before, JSON_THROW_ON_ERROR),
            json_encode($after, JSON_THROW_ON_ERROR),
        ]);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

/** Permanently remove a published snapshot while preserving an audit record. */
function opaDeletePublication(PDO $db, int $publicationId, string $reason, string $username): void {
    $reason = trim($reason);
    $reasonLength = function_exists('mb_strlen') ? mb_strlen($reason, 'UTF-8') : strlen($reason);
    if ($reasonLength < 3 || $reasonLength > 240) {
        throw new RuntimeException('Enter a deletion reason between 3 and 240 characters.');
    }

    $db->beginTransaction();
    try {
        $before = opaGetPublicationAuditSnapshot($db, $publicationId);
        opaDisablePublicationImmutability($db);
        $db->prepare('DELETE FROM scoring_publication_scores WHERE publication_id=?')->execute([$publicationId]);
        $db->prepare('DELETE FROM scoring_publication_squadrons WHERE publication_id=?')->execute([$publicationId]);
        $db->prepare('DELETE FROM scoring_publications WHERE id=?')->execute([$publicationId]);
        opaRecalculatePublicationSnapshots($db);
        opaEnablePublicationImmutability($db);

        $audit = $db->prepare("INSERT INTO scoring_publication_corrections
            (publication_id,operation,reason,performed_by,performed_at,before_json,after_json)
            VALUES(?,'delete',?,?,?,?,?)");
        $audit->execute([
            $publicationId, $reason, $username, opaNow(),
            json_encode($before, JSON_THROW_ON_ERROR),
            json_encode(['deleted' => true], JSON_THROW_ON_ERROR),
        ]);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}
