<?php
// This file is part of Moodle - https://moodle.org/
// SPDX-License-Identifier: GPL-3.0-or-later

namespace mod_seledascorm\local;

defined('MOODLE_INTERNAL') || die();
require_once(__DIR__ . '/../../report/timhirt_reporting.php');
require_once(__DIR__ . '/../../report/seleda_usage.php');

/** Designer projection. Identity-bearing records never leave this class. */
final class designer_data {
    /** Stable activity-scoped HMAC codes; length is chosen across the complete activity. */
    public static function codes(array $ids, int $activity, string $secret, ?callable $digest = null): array {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        sort($ids);
        $hashes = [];
        foreach ($ids as $id) {
            $hashes[$id] = strtoupper($digest ? $digest($activity . ':' . $id, $secret) :
                hash_hmac('sha256', $activity . ':' . $id, $secret));
        }
        // Normally five characters. A collision extends every label, not just one user.
        for ($length = 5; $length <= 64; $length++) {
            $codes = array_map(function($hash) use ($length) { return substr($hash, 0, $length); }, $hashes);
            if (count(array_unique($codes)) === count($codes)) {
                return $codes;
            }
        }
        throw new \coding_exception('Unable to allocate unique report codes');
    }

    /** Fixed query count regardless of learners; package reads depend only on SCO count. */
    public static function load($activity, $cm, bool $technical = false): array {
        global $DB;
        require_capability('mod/seledascorm:viewdesignanalytics', $cm->context);
        if ($technical) {
            require_capability('mod/seledascorm:viewtechnical', $cm->context);
        }
        $pages = $DB->get_records('seledascorm_scoes', ['seledascorm' => $activity->id], 'sortorder, id');
        $pages = array_filter($pages, function($p) { return $p->seledascormtype === 'sco' && !empty($p->launch); });
        $catalogues = [];
        foreach ($pages as $id => $page) {
            $catalogues[$id] = timhirt_reporting::packagecatalog($cm->context, $activity, $id);
        }
        [$cohort, $cohortparams] = report_cohort::sql($cm);
        $ids = $DB->get_fieldset_sql('SELECT r.id FROM (' . $cohort . ') r', $cohortparams);
        $codes = self::codes($ids, $activity->id, get_site_identifier());
        $records = $DB->get_recordset_sql('SELECT t.* FROM {seledascorm_scoes_track} t
            JOIN {user} u ON u.id = t.userid WHERE t.seledascormid = :activity AND u.deleted = 0 AND t.userid IN (SELECT r.id FROM (' . $cohort . ') r)
            ORDER BY t.userid, t.attempt, t.scoid, t.id', ['activity' => $activity->id] + $cohortparams);
        try {
            return self::project($records, $pages, $catalogues, $codes, $technical);
        } finally {
            $records->close();
        }
    }

    /** SCORM latency is a duration, never inferred from save timestamps or cumulative block time. */
    public static function latency(string $value): ?float {
        if (preg_match('/^(\d+):(\d{2}):(\d{2}(?:\.\d+)?)$/D', $value, $m)) {
            return ((int)$m[1] * 3600 + (int)$m[2] * 60 + (float)$m[3]) * 1000;
        }
        if (preg_match('/^PT(?:(\d+(?:\.\d+)?)H)?(?:(\d+(?:\.\d+)?)M)?(?:(\d+(?:\.\d+)?)S)?$/D', $value, $m)
                && strlen($value) > 2) {
            return ((float)($m[1] ?? 0) * 3600 + (float)($m[2] ?? 0) * 60 + (float)($m[3] ?? 0)) * 1000;
        }
        return null;
    }

    /** Exported metadata provides question coverage even before an answer exists. */
    private static function universe(array $catalogues, array $pages): array {
        $out = teacher_data::universe($catalogues, $pages);
        foreach ($catalogues as $sco => $catalogue) {
            foreach ($catalogue as $id => $definition) {
                $key = hash('sha256', $sco . ':native:' . $id);
                if (isset($out[$key])) {
                    $out[$key]['type'] = $definition['type'] ?? 'performance';
                    $out[$key]['options'] = array_values(array_filter($definition['options'] ?? [], 'is_string'));
                }
            }
        }
        return $out;
    }

    /** Project one ordered attempt at a time; no names, user ids, sessions or raw JSON in returned data. */
    public static function project(iterable $records, array $pages, array $catalogues, array $codes, bool $technical): array {
        $latest = [];
        $attempts = [];
        $events = [];
        $raw = [];
        $universe = self::universe($catalogues, $pages);
        $consume = function(array $batch) use (&$latest, &$attempts, &$events, &$raw, &$universe,
                $pages, $catalogues, $codes, $technical) {
            if (!$batch || !isset($codes[(int)$batch[0]->userid])) {
                return;
            }
            $code = $codes[(int)$batch[0]->userid];
            $number = (int)$batch[0]->attempt;
            $answers = [];
            $latencies = [];
            $reach = [];
            $complete = [];
            $definitions = $catalogues;
            foreach ($batch as $track) {
                $sco = (int)$track->scoid;
                if (!isset($pages[$sco])) {
                    continue;
                }
                if ($track->element === timhirt_reporting::SNAPSHOT) {
                    $snapshot = json_decode($track->value, true);
                    if (is_array($snapshot)) {
                        $definitions[$sco] = $snapshot + ($definitions[$sco] ?? []);
                    }
                    continue;
                }
                if (preg_match('/^cmi\.interactions[._](\d+)\.latency$/D', $track->element, $m)) {
                    $latencies[$sco][(int)$m[1]] = self::latency($track->value);
                }
                if (in_array($track->element, ['x.start.time', 'cmi.core.lesson_status', 'cmi.completion_status'], true)) {
                    if ($track->value !== '' && !in_array($track->value, ['not attempted', 'unknown'], true)) {
                        $reach[$sco] = true;
                    }
                }
                if (in_array($track->element, ['cmi.core.lesson_status', 'cmi.completion_status', 'cmi.success_status'], true)
                        && in_array($track->value, ['completed', 'passed'], true)) {
                    $complete[$sco] = true;
                }
                // Explicit safe raw-element allowlist. Never return learner_id/name, suspend_data or arbitrary values.
                if ($technical && (preg_match('/^cmi\.(?:core\.)?(?:score\.(?:raw|min|max|scaled)|total_time|session_time)$/D',
                        $track->element) || in_array($track->element,
                        ['cmi.core.lesson_status', 'cmi.completion_status', 'cmi.success_status'], true))) {
                    $valid = preg_match('/^[0-9.:PTDHMS+\-]+$/D', $track->value) ||
                        in_array($track->value, ['passed', 'failed', 'completed', 'incomplete', 'not attempted',
                            'unknown', 'browsed'], true);
                    $raw[] = ['learner' => $code, 'attempt' => $number, 'page' => $pages[$sco]->title,
                        'element' => $track->element, 'value' => $valid ? $track->value : '—'];
                }
            }
            $universe = self::universe($definitions, $pages) + $universe;
            foreach (timhirt_reporting::rows($batch, $catalogues) as $row) {
                if (!$row['resolved'] || !isset($pages[$row['scoid']])) {
                    continue;
                }
                $id = preg_replace('/-a[1-9][0-9]*$/', '', $row['id']);
                $key = hash('sha256', $row['scoid'] . ':native:' . $id);
                $definition = $definitions[$row['scoid']][$id] ?? [];
                $reach[$row['scoid']] = true;
                if ($technical) {
                    $events[] = ['learner' => $code, 'attempt' => $number, 'page' => $pages[$row['scoid']]->title,
                        'block' => $row['block'], 'action' => 'answer', 'value' => $row['response'], 'time' => null];
                }
                $answers[$key][] = ['learner' => $code, 'attempt' => $number, 'question' => $row['prompt'],
                    'page' => $pages[$row['scoid']]->title, 'scoid' => (int)$row['scoid'], 'type' => $row['type'], 'response' => $row['response'],
                    'expected' => $row['correct'], 'credit' => $row['graded'] ? $row['credit'] : null,
                    'ms' => $latencies[$row['scoid']][$row['index']] ?? null,
                    'try' => $row['activityAttempt'] ?: null,
                    'options' => array_values(array_filter($definition['options'] ?? [], 'is_string'))];
            }
            $blocks = [];
            foreach (seleda_usage::summary($batch)['blocks'] as $block) {
                if (!isset($pages[$block['scoid']])) {
                    continue;
                }
                if ($block['visits'] || $block['ms']) {
                    $reach[$block['scoid']] = true;
                }
                $blocks[$block['scoid'] . ':' . $block['id']] = ['page' => $pages[$block['scoid']]->title,
                    'block' => $block['title'], 'ms' => $block['ms']];
                foreach ($block['events'] as $event) {
                    if ($technical) {
                        $events[] = ['learner' => $code, 'attempt' => $number, 'page' => $pages[$block['scoid']]->title,
                            'block' => $block['title'], 'action' => $event['action'],
                            'value' => $event['value'], 'time' => $event['started'] ?
                                $event['started'] + (int)floor($event['at'] / 1000) : null];
                    }
                    if ($event['action'] !== 'answer') {
                        continue;
                    }
                    $reach[$block['scoid']] = true;
                    $key = hash('sha256', $block['scoid'] . ':custom:' . json_encode([$block['id'], $event['label']]));
                    $answers[$key][] = ['learner' => $code, 'attempt' => $number, 'question' => $event['label'],
                        'page' => $pages[$block['scoid']]->title, 'scoid' => (int)$block['scoid'], 'type' => 'custom', 'response' => $event['value'],
                        'expected' => $event['expected'] ?? '',
                        'credit' => ['correct' => 1, 'incorrect' => 0][$event['result'] ?? ''] ?? null,
                        'ms' => null, 'options' => []];
                }
            }
            foreach ($answers as $key => &$rows) {
                foreach ($rows as $i => &$row) {
                    $row['try'] = $row['try'] ?? $i + 1;
                }
                unset($row);
                usort($rows, function($a, $b) { return $a['try'] <=> $b['try']; });
            }
            unset($rows);
            $latest[$code] = ['answers' => $answers, 'reach' => $reach, 'blocks' => $blocks];
            $attempts[$number]['total'] = ($attempts[$number]['total'] ?? 0) + 1;
            $attempts[$number]['completed'] = ($attempts[$number]['completed'] ?? 0) +
                (int)(count($pages) > 0 && count($complete) === count($pages));
        };
        $batch = [];
        $previous = null;
        foreach ($records as $record) {
            $key = $record->userid . ':' . $record->attempt;
            if ($previous !== null && $key !== $previous) {
                $consume($batch);
                $batch = [];
            }
            $previous = $key;
            $batch[] = $record;
        }
        $consume($batch);
        foreach ($codes as $code) {
            if (!isset($latest[$code])) $latest[$code] = ['answers' => [], 'reach' => [], 'blocks' => []];
        }
        $questions = [];
        foreach ($universe as $key => $definition) {
            $questions[$key] = ['key' => $key, 'question' => $definition['question'], 'page' => $definition['page'],
                'type' => $definition['type'] ?? 'performance', 'rows' => [], 'options' => $definition['options'] ?? [],
                'correct' => 0, 'submitted' => 0,
                'firstcredits' => [], 'retrycredits' => [], 'times' => [], 'split' => [],
                'assessable' => !empty($definition['assessable']), 'unassessed' => 0, 'scoid' => $definition['scoid']];
        }
        foreach ($latest as $person) {
            foreach ($person['answers'] as $key => $rows) {
                $last = end($rows);
                if (!isset($questions[$key])) {
                    $questions[$key] = ['key' => $key, 'question' => $last['question'], 'page' => $last['page'],
                        'rows' => [], 'correct' => 0, 'submitted' => 0, 'firstcredits' => [], 'retrycredits' => [],
                        'times' => [], 'split' => [], 'assessable' => false, 'unassessed' => 0, 'scoid' => $last['scoid']];
                }
                $q = &$questions[$key];
                $q['type'] = $last['type'];
                $q['options'] = array_values(array_unique(array_merge($q['options'] ?? [], $last['options'])));
                $q['submitted']++;
                $q['assessable'] = $q['assessable'] || $last['credit'] !== null;
                $q['unassessed'] += (int)($last['credit'] === null);
                $q['correct'] += (int)($last['credit'] === 1 || $last['credit'] === 1.0);
                $response = $last['response'];
                $q['split'][$response]['count'] = ($q['split'][$response]['count'] ?? 0) + 1;
                $q['split'][$response]['correct'] = !empty($q['split'][$response]['correct']) || $last['credit'] == 1;
                $q['split'][$response]['wrong'] = ($q['split'][$response]['wrong'] ?? 0) +
                    (int)($last['credit'] !== null && $last['credit'] < 1);
                foreach ($rows as $row) {
                    $q['rows'][] = $row;
                    if ($row['credit'] !== null) {
                        $q[$row['try'] === 1 ? 'firstcredits' : 'retrycredits'][] = $row['credit'];
                    }
                    if ($row['ms'] !== null) {
                        $q['times'][] = $row['ms'];
                    }
                }
                unset($q);
            }
        }
        foreach ($questions as &$q) {
            usort($q['rows'], function($a, $b) { return [$a['learner'], $a['try']] <=> [$b['learner'], $b['try']]; });
            $graded = count($q['firstcredits']);
            $q['reached'] = count(array_filter($latest, function($person) use ($q) { return !empty($person['reach'][$q['scoid']]); }));
            $denominator = $q['submitted'] - $q['unassessed'];
            $q['accuracy'] = $q['assessable'] && $denominator ? 100.0 * $q['correct'] / $denominator : null;
            $q['first'] = $graded ? 100.0 * count(array_filter($q['firstcredits'], function($v) { return $v == 1; })) / $graded : null;
            $q['retry'] = $q['retrycredits'] ? 100.0 * count(array_filter($q['retrycredits'], function($v) { return $v == 1; })) /
                count($q['retrycredits']) : null;
            $q['ms'] = $q['times'] ? array_sum($q['times']) / count($q['times']) : null;
            $q['answerrate'] = $q['reached'] ? 100 * $q['submitted'] / $q['reached'] : null;
            $q['skipped'] = $q['reached'] ? 100 * max(0, $q['reached'] - $q['submitted']) / $q['reached'] : null;
            $q['wrongmax'] = $q['split'] ? max(array_column($q['split'], 'wrong')) : 0;
            $q['flags'] = designer_rules::flags($q);
            unset($q['times'], $q['firstcredits'], $q['retrycredits']);
        }
        unset($q);
        uasort($questions, function($a, $b) {
            return [$a['accuracy'] === null, $a['accuracy'], $a['question']] <=>
                [$b['accuracy'] === null, $b['accuracy'], $b['question']];
        });
        $flow = [];
        $blocktimes = [];
        $previous = null;
        foreach ($pages as $id => $page) {
            $reached = count(array_filter($latest, function($p) use ($id) { return isset($p['reach'][$id]); }));
            $drop = $previous ? max(0, 100 * ($previous - $reached) / $previous) : null;
            $flow[] = ['page' => $page->title, 'reached' => $reached, 'drop' => $drop,
                'warning' => $drop !== null && $drop > designer_rules::PAGE_DROP];
            $previous = $reached;
        }
        foreach ($latest as $person) {
            foreach ($person['blocks'] as $key => $block) {
                $blocktimes[$key]['page'] = $block['page'];
                $blocktimes[$key]['block'] = $block['block'];
                $blocktimes[$key]['times'][] = $block['ms'];
            }
        }
        foreach ($blocktimes as &$block) {
            $block['ms'] = learning_insights::median($block['times']);
            unset($block['times']);
        }
        unset($block);
        ksort($attempts);
        usort($events, function($a, $b) {
            return [$a['time'] === null, $a['time'], $a['learner'], $a['attempt']] <=>
                [$b['time'] === null, $b['time'], $b['learner'], $b['attempt']];
        });
        usort($raw, function($a, $b) { return [$a['learner'], $a['attempt']] <=> [$b['learner'], $b['attempt']]; });
        $publiccodes = array_values($codes);
        sort($publiccodes);
        return ['questions' => $questions, 'flow' => $flow, 'blocks' => array_values($blocktimes),
            'attempts' => $attempts, 'events' => $events, 'raw' => $raw, 'participants' => count($latest),
            'codes' => $publiccodes];
    }
}
