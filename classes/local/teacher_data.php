<?php
// This file is part of Moodle - https://moodle.org/
// SPDX-License-Identifier: GPL-3.0-or-later

namespace mod_seledascorm\local;

defined('MOODLE_INTERNAL') || die();
require_once(__DIR__ . '/../../report/timhirt_reporting.php');
require_once(__DIR__ . '/../../report/seleda_usage.php');

/** Activity-scoped teacher read model. No writes, per-person queries or raw output. */
final class teacher_data {
    /** Load a class in a fixed number of queries, independent of participant count. */
    public static function load($activity, $cm, int $group = 0, int $userid = 0, int $attempt = 0): array {
        global $DB;
        require_capability('mod/seledascorm:viewreport', $cm->context);
        [$groups, $where, $params] = reporting_dashboard::group_scope($cm, $group);
        if ($userid && !groups_user_groups_visible(get_course($cm->course), $userid, $cm)) {
            throw new \moodle_exception('nopermissiontoshow');
        }
        [$cohort, $cohortparams] = report_cohort::sql($cm, $group);
        $roster = $DB->get_records_sql('SELECT u.* FROM {user} u WHERE u.id IN
            (SELECT r.id FROM (' . $cohort . ') r)', $cohortparams);
        $pages = $DB->get_records('seledascorm_scoes', ['seledascorm' => $activity->id], 'sortorder, id');
        $catalogues = [];
        foreach ($pages as $id => $page) {
            if (!empty($page->launch) && $page->seledascormtype === 'sco') {
                $catalogues[$id] = timhirt_reporting::packagecatalog($cm->context, $activity, $id);
            }
        }
        $names = implode(', ', array_map(function($name) { return 'u.' . $name; }, \core_user\fields::get_name_fields()));
        $tracks = $DB->get_recordset_sql('SELECT t.*, ' . $names . ' FROM {seledascorm_scoes_track} t
            JOIN {user} u ON u.id = t.userid WHERE t.seledascormid = :activity AND u.deleted = 0 AND t.userid IN (SELECT r.id FROM (' . $cohort . ') r)' . '
            ORDER BY t.userid, t.attempt, t.scoid, t.id', ['activity' => $activity->id] + $cohortparams);
        $latest = [];
        $selected = [];
        $selecteduniverse = [];
        $decode = function(array $batch) use (&$latest, &$selected, &$selecteduniverse, $catalogues, $pages, $userid, $attempt) {
            if (!$batch) {
                return;
            }
            $person = (int)$batch[0]->userid;
            $number = (int)$batch[0]->attempt;
            $answers = self::decode($batch, $catalogues, $pages);
            $latest[$person] = $answers;
            if ($person === $userid && (!$attempt || $number === $attempt)) {
                $selected = $answers;
                $historical = [];
                foreach ($batch as $track) {
                    if ($track->element === timhirt_reporting::SNAPSHOT) {
                        $catalogue = json_decode($track->value, true);
                        if (is_array($catalogue)) {
                            $historical[$track->scoid] = $catalogue;
                        }
                    }
                }
                $selecteduniverse = self::universe($historical, $pages);
                foreach ($answers as $key => $answer) {
                    $selecteduniverse[$key] = $answer + ($selecteduniverse[$key] ?? []);
                }
            }
        };
        $stream = (function() use ($tracks, $decode) {
            $batch = [];
            $key = null;
            foreach ($tracks as $track) {
                $next = $track->userid . ':' . $track->attempt;
                if ($key !== null && $next !== $key) {
                    $decode($batch);
                    yield from $batch;
                    $batch = [];
                }
                $key = $next;
                $batch[] = $track;
            }
            $decode($batch);
            yield from $batch;
        })();
        try {
            $insights = new learning_insights($pages, $activity);
            foreach ($insights->observe($stream) as $unused) {
                // Consume one attempt at a time; never retain raw class events.
            }
            $learning = report_grading::apply($insights->report($roster), $activity);
        } finally {
            $tracks->close();
        }
        if ($userid && !isset($learning['learners'][$userid])) {
            throw new \moodle_exception('nopermissiontoshow');
        }
        $universe = self::universe($catalogues, $pages);
        foreach ($latest as $answers) {
            foreach ($answers as $key => $answer) {
                $assessable = !empty($universe[$key]['assessable']) || $answer['credit'] !== null;
                $universe[$key] = $answer + ($universe[$key] ?? []);
                $universe[$key]['assessable'] = $assessable;
            }
        }
        $questions = self::aggregate($universe, $latest, array_keys($learning['learners']), $learning['learners']);
        $person = $userid ? $learning['learners'][$userid] : null;
        $number = $person ? ($attempt ?: $person['latest']) : 0;
        if ($person && $number && !isset($person['attempts'][$number])) {
            throw new \moodle_exception('nopermissiontoshow');
        }
        return ['activity' => $activity, 'cm' => $cm, 'groups' => $groups, 'learning' => $learning,
            'pages' => $pages, 'questions' => $questions, 'person' => $person, 'attempt' => $number,
            'answers' => $person ? self::complete($number !== $person['latest'] ? $selecteduniverse : $universe, $selected) : [],
            'technical' => has_capability('mod/seledascorm:viewtechnical', $cm->context)];
    }

    /** Stable question identity; display text is never an identifier or CSS state. */
    public static function decode(array $tracks, array $catalogues, array $pages): array {
        $answers = [];
        foreach (timhirt_reporting::rows($tracks, $catalogues) as $row) {
            if (!$row['resolved']) {
                continue;
            }
            $id = preg_replace('/-a[1-9][0-9]*$/', '', $row['id']);
            $key = hash('sha256', $row['scoid'] . ':native:' . $id);
            $answers[$key] = ['key' => $key, 'scoid' => $row['scoid'], 'page' => $pages[$row['scoid']]->title ?? '',
                'question' => $row['prompt'], 'response' => $row['response'], 'expected' => $row['correct'],
                'credit' => $row['graded'] ? $row['credit'] : null, 'submitted' => true];
        }
        foreach (seleda_usage::summary($tracks)['blocks'] as $block) {
            foreach ($block['events'] as $event) {
                if ($event['action'] !== 'answer') {
                    continue;
                }
                $key = hash('sha256', $block['scoid'] . ':custom:' . json_encode([$block['id'], $event['label']]));
                $answers[$key] = ['key' => $key, 'scoid' => $block['scoid'], 'page' => $pages[$block['scoid']]->title ?? '',
                    'question' => $event['label'], 'response' => $event['value'], 'expected' => $event['expected'] ?? '',
                    'credit' => ['correct' => 1, 'incorrect' => 0][$event['result'] ?? ''] ?? null, 'submitted' => true];
            }
        }
        return $answers;
    }

    /** Only exported question metadata can establish an unanswered item. */
    public static function universe(array $catalogues, array $pages): array {
        $out = [];
        foreach ($catalogues as $scoid => $catalogue) {
            foreach ($catalogue as $id => $definition) {
                if (!is_array($definition) || empty($definition['prompt']) ||
                        ($definition['tracking']['mode'] ?? '') !== 'graded') {
                    continue;
                }
                $key = hash('sha256', $scoid . ':native:' . $id);
                $out[$key] = ['key' => $key, 'scoid' => $scoid, 'page' => $pages[$scoid]->title ?? '',
                    'question' => $definition['prompt'], 'response' => '', 'expected' => '', 'credit' => null,
                    'submitted' => false, 'assessable' => true];
            }
        }
        return $out;
    }

    /** Missing submissions are explicit; never give missing results a zero grade. */
    public static function complete(array $universe, array $answers): array {
        $out = [];
        foreach ($universe as $key => $definition) {
            $answer = $answers[$key] ?? array_replace($definition, ['response' => '', 'credit' => null, 'submitted' => false]);
            $assessable = !empty($definition['assessable']) || ($definition['credit'] ?? null) !== null || $answer['credit'] !== null;
            $answer['state'] = !$assessable ? 'recorded' : (!$answer['submitted'] || trim($answer['response']) === '' ? 'unanswered' :
                ($answer['credit'] === null ? 'recorded' : ($answer['credit'] >= 1 ? 'correct' :
                    ($answer['credit'] > 0 ? 'partial' : 'incorrect'))));
            $out[$key] = $answer;
        }
        return $out;
    }

    /** Latest submitted answer per question in each participant's latest attempt. */
    public static function aggregate(array $universe, array $latest, array $people, array $learners = []): array {
        $questions = [];
        foreach ($universe as $key => $definition) {
            foreach ($people as $userid) {
                if (isset($latest[$userid][$key]) && $latest[$userid][$key]['credit'] !== null) {
                    $definition['assessable'] = true;
                    break;
                }
            }
            $q = $definition + ['correct' => 0, 'incorrect' => 0, 'unanswered' => 0, 'recorded' => 0,
                'wrong' => [], 'review' => [], 'credits' => [], 'reached' => 0, 'submittedcount' => 0, 'assessed' => 0];
            foreach ($people as $userid) {
                $answer = self::complete([$key => $definition], $latest[$userid] ?? [])[$key];
                $state = $answer['state'] === 'partial' ? 'incorrect' : $answer['state'];
                $sco = (int)($definition['scoid'] ?? 0);
                $person = $learners[$userid] ?? [];
                $last = $person['attempts'][$person['latest'] ?? 0] ?? [];
                $reached = !empty($last['reached'][$sco]) || isset($latest[$userid][$key]);
                $q['reached'] += (int)$reached;
                $q['submittedcount'] += (int)$answer['submitted'];
                $q['assessed'] += (int)($answer['submitted'] && $answer['credit'] !== null);
                if ($state !== 'unanswered' || $reached) $q[$state]++;
                if ($answer['credit'] !== null) {
                    $q['credits'][] = $answer['credit'];
                }
                if ($state === 'incorrect' || ($state === 'unanswered' && $reached)) {
                    $q['review'][] = $userid;
                }
                if ($state === 'incorrect') {
                    $q['wrong'][$answer['response']] = ($q['wrong'][$answer['response']] ?? 0) + 1;
                }
            }
            $denominator = $q['assessed'];
            $q['accuracy'] = $denominator ? 100 * $q['correct'] / $denominator : null;
            $q['answerrate'] = $q['reached'] ? 100 * $q['submittedcount'] / $q['reached'] : null;
            arsort($q['wrong']);
            $q['common'] = $q['wrong'] ? array_key_first($q['wrong']) : null;
            $q['share'] = $q['wrong'] && $denominator ? reset($q['wrong']) * 100 / $denominator : null;
            $questions[$key] = $q;
        }
        uasort($questions, function($a, $b) {
            return [$a['accuracy'] === null, $a['accuracy'], $a['question']] <=>
                [$b['accuracy'] === null, $b['accuracy'], $b['question']];
        });
        return $questions;
    }

    /** Five agreed assessment-score bands. Completion-count grades are excluded. */
    public static function bins(array $people): array {
        $bins = [0, 0, 0, 0, 0];
        foreach ($people as $person) {
            $value = $person['percent'];
            if ($value === null || $person['grading'] === 'completion') {
                continue;
            }
            $index = $value < 40 ? 0 : ($value < 55 ? 1 : ($value < 70 ? 2 : ($value < 85 ? 3 : 4)));
            $bins[$index]++;
        }
        return $bins;
    }
}
