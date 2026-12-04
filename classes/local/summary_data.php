<?php
// This file is part of Moodle - https://moodle.org/
// SPDX-License-Identifier: GPL-3.0-or-later

namespace mod_seledascorm\local;

defined('MOODLE_INTERNAL') || die();
require_once(__DIR__ . '/../../report/seleda_usage.php');

/** Bounded cached facts and aggregate-only dashboard projections. Never writes tracking or grades. */
final class summary_data {
    /** Active enrolled cohort and progress-only track stream. Query count is independent of learner count. */
    public static function facts($activity, bool $fresh = false, bool $named = false): array {
        global $DB;
        $cache = \cache::make('mod_seledascorm', 'summary');
        $key = 'v2accuracy' . $activity->id . 'c' . $activity->company . 't' . (int)$activity->timemodified;
        [$cohortsql, $params] = report_cohort::sql($activity->cm, 0, $named, $activity->company);
        $roster = $DB->get_records_sql($cohortsql, $params);
        if (!$fresh && !$named && ($saved = $cache->get($key)) !== false) {
            $saved['people'] = array_intersect_key($saved['people'], $roster);
            foreach ($roster as $id => $person) {
                $saved['people'][$id] = ($saved['people'][$id] ?? ['attempts' => [], 'gradepercent' => null, 'gradetime' => 0]);
                $saved['people'][$id]['enrolled'] = (int)$person->enrolled;
            }
            return $saved;
        }
        $cohort = ' FROM (' . $cohortsql . ') u';
        $pages = $DB->get_records('seledascorm_scoes', ['seledascorm' => $activity->id], 'sortorder, id');
        $trackparams = $params + ['activity' => $activity->id, 'usage' => seleda_usage::PREFIX . '%'];
        // No interaction responses, question catalogues, suspend data or account profile fields are queried.
        $tracks = $DB->get_recordset_sql('SELECT t.* FROM {seledascorm_scoes_track} t
            JOIN (SELECT DISTINCT u.id' . $cohort . ') cohort ON cohort.id = t.userid
            WHERE t.seledascormid = :activity AND (t.element IN (\'cmi.core.lesson_status\',
                \'cmi.completion_status\', \'cmi.success_status\', \'cmi.core.score.raw\', \'cmi.score.raw\', \'x.start.time\')
                OR t.element LIKE :usage) ORDER BY t.userid, t.attempt, t.scoid, t.id', $trackparams);
        $dates = [];
        $completed = [];
        $fields = \core_user\fields::get_name_fields();
        $stream = (function() use ($tracks, &$dates, &$completed, $fields) {
            foreach ($tracks as $track) {
                foreach ($fields as $field) {
                    $track->$field = '';
                }
                $seen = false;
                if ($track->element === 'x.start.time' && is_numeric($track->value) && $track->value > 0) {
                    $dates[$track->userid][$track->attempt][(int)$track->value] = true;
                    $seen = true;
                } else if (strpos($track->element, seleda_usage::PREFIX) === 0) {
                    $usage = json_decode($track->value, true);
                    if (is_array($usage) && (!empty($usage['visits']) || !empty($usage['ms']))) {
                        $seen = true;
                        if (!empty($usage['started'])) {
                            $dates[$track->userid][$track->attempt][(int)$usage['started']] = true;
                            foreach ($usage['events'] ?? [] as $event) {
                                $dates[$track->userid][$track->attempt][(int)$usage['started'] +
                                    (int)floor(($event['at'] ?? 0) / 1000)] = true;
                            }
                        }
                    }
                } else if (!in_array($track->value, ['', 'unknown', 'not attempted'], true)) {
                    $seen = true;
                }
                if ($seen && $track->timemodified > 0) {
                    $dates[$track->userid][$track->attempt][(int)$track->timemodified] = true;
                }
                if (in_array($track->element, ['cmi.core.lesson_status', 'cmi.completion_status', 'cmi.success_status'], true)
                        && in_array($track->value, ['completed', 'passed'], true)) {
                    $completed[$track->userid][$track->attempt][$track->scoid] = (int)$track->timemodified;
                }
                yield $track;
            }
        })();
        try {
            $insights = new learning_insights($pages, $activity);
            foreach ($insights->observe($stream) as $unused) {
                // Consume an ordered attempt at a time, without retaining the raw stream.
            }
            $nameless = [];
            foreach ($roster as $id => $person) {
                $nameless[$id] = clone $person;
                foreach ($fields as $field) $nameless[$id]->$field = '';
            }
            $learning = report_grading::apply($insights->report($nameless), $activity);
        } finally {
            $tracks->close();
        }
        $people = [];
        foreach ($roster as $id => $person) {
            $attempts = [];
            foreach ($learning['learners'][$id]['attempts'] ?? [] as $number => $attempt) {
                $timestamps = array_keys($dates[$id][$number] ?? []);
                if (!$timestamps) {
                    continue;
                }
                sort($timestamps);
                $attempts[$number] = ['status' => $attempt['status'], 'percent' => $attempt['percent'],
                    'first' => reset($timestamps), 'last' => max($attempt['last'], max($timestamps)),
                    'dates' => $timestamps, 'completedat' => $attempt['status'] === 'completed' &&
                        !empty($completed[$id][$number]) ? max($completed[$id][$number]) : null];
            }
            $people[$id] = ['enrolled' => (int)$person->enrolled, 'attempts' => $attempts,
                'gradepercent' => $learning['learners'][$id]['percent'] ?? null,
                'gradetime' => max($learning['learners'][$id]['gradetime'] ?? 0,
                    $attempts ? max(array_column($attempts, 'last')) : 0)];
        }
        $facts = ['people' => $people];
        if (!$named) {
            $cache->set($key, $facts);
        }
        return $facts;
    }

    /** Historical progress is unknown when the selected attempt was updated after the cutoff. */
    public static function state(array $person, int $end): array {
        $chosen = null;
        foreach ($person['attempts'] as $number => $attempt) {
            if ($attempt['first'] <= $end && ($chosen === null || $number > $chosen['number'])) {
                $chosen = $attempt + ['number' => $number];
            }
        }
        if (!$chosen) {
            return ['status' => 'notstarted', 'score' => ($person['gradetime'] ?? PHP_INT_MAX) <= $end ?
                ($person['gradepercent'] ?? null) : null];
        }
        return ['status' => $chosen['last'] > $end ? 'unknown' : $chosen['status'],
            'score' => $chosen['last'] > $end ? null : (array_key_exists('gradepercent', $person) ?
                (($person['gradetime'] ?? 0) <= $end ? $person['gradepercent'] : null) : $chosen['percent'])];
    }

    /** Gather user-level intermediate values privately. Only project() may expose aggregates. */
    public static function courses(array $activities, array $facts, int $end, int $start): array {
        $courses = [];
        foreach ($activities as $id => $activity) {
            $course = &$courses[$activity->course];
            if (!$course) {
                $course = ['id' => (int)$activity->course, 'name' => $activity->coursename,
                    'company' => (int)$activity->company, 'companyname' => $activity->companyname,
                    'people' => [], 'activities' => []];
            }
            $activitypeople = [];
            foreach ($facts[$id]['people'] as $userid => $person) {
                if ($person['enrolled'] > $end) {
                    continue;
                }
                $state = self::state($person, $end);
                $active = false;
                $dates = [];
                $completions = [];
                foreach ($person['attempts'] as $attempt) {
                    foreach ($attempt['dates'] as $date) {
                        if ($date >= $start && $date <= $end) {
                            $active = true;
                            $dates[$date] = true;
                        }
                    }
                    if ($attempt['completedat'] !== null && $attempt['completedat'] >= $start && $attempt['completedat'] <= $end) {
                        $completions[$attempt['completedat']] = true;
                    }
                }
                $row = ['states' => [$state['status']], 'scores' => $state['score'] === null ? [] : [$state['score']],
                    'active' => $active, 'dates' => $dates, 'completions' => $completions, 'enrolled' => $person['enrolled']];
                $activitypeople[$userid] = $row;
                self::merge_person($course['people'], $userid, $row);
            }
            $course['activities'][$id] = ['id' => (int)$id, 'name' => $activity->name,
                'course' => $activity->coursename, 'companyname' => $activity->companyname, 'people' => $activitypeople];
            unset($course);
        }
        return $courses;
    }

    private static function merge_person(array &$people, int $userid, array $row): void {
        if (!isset($people[$userid])) {
            $people[$userid] = $row;
            return;
        }
        $p = &$people[$userid];
        $p['states'] = array_merge($p['states'], $row['states']);
        $p['scores'] = array_merge($p['scores'], $row['scores']);
        $p['active'] = $p['active'] || $row['active'];
        $p['dates'] += $row['dates'];
        $p['completions'] += $row['completions'];
        $p['enrolled'] = min($p['enrolled'], $row['enrolled']);
    }

    public static function person_status(array $person): string {
        if (count(array_unique($person['states'])) === 1 && reset($person['states']) === 'completed') {
            return 'completed';
        }
        if (count(array_unique($person['states'])) === 1 && reset($person['states']) === 'notstarted') {
            return 'notstarted';
        }
        return in_array('unknown', $person['states'], true) ? 'unknown' : 'inprogress';
    }

    /** No identifying keys or individual submissions leave this aggregate. */
    public static function aggregate(array $people, int $minimum = 0): array {
        $n = count($people);
        if ($minimum && $n < $minimum) {
            return ['small' => true, 'participants' => null, 'active' => null, 'completed' => null,
                'inprogress' => null, 'notstarted' => null, 'unknown' => null, 'completion' => null,
                'average' => null, 'scored' => null];
        }
        $counts = array_fill_keys(['completed', 'inprogress', 'notstarted', 'unknown'], 0);
        $active = 0;
        $scores = [];
        foreach ($people as $p) {
            $counts[self::person_status($p)]++;
            $active += (int)$p['active'];
            if ($p['scores']) {
                $scores[] = array_sum($p['scores']) / count($p['scores']);
            }
        }
        $known = $n - $counts['unknown'];
        return ['small' => false, 'participants' => $n, 'active' => $active,
            'completion' => $known && (!$minimum || $known >= $minimum) ? 100.0 * $counts['completed'] / $known : null,
            'average' => $scores && (!$minimum || count($scores) >= $minimum) ? array_sum($scores) / count($scores) : null,
            'scored' => $minimum && count($scores) < $minimum ? null : count($scores)] + $counts;
    }

    /** Apply suppression before combining parents, charts, trends or CSV. */
    public static function project(array $courses, int $minimum, int $start, int $end): array {
        $rows = [];
        $activities = [];
        $companies = [];
        $global = [];
        $withheld = false;
        foreach ($courses as $course) {
            if (!isset($companies[$course['company']])) {
                $companies[$course['company']] = ['id' => $course['company'], 'name' => $course['companyname'], 'people' => []];
            }
            $publicpeople = [];
            foreach ($course['activities'] as $activity) {
                $metric = self::aggregate($activity['people'], $minimum);
                $withheld = $withheld || $metric['small'];
                $activities[] = ['id' => $activity['id'], 'name' => $activity['name'], 'course' => $activity['course'],
                    'companyname' => $activity['companyname']] + $metric;
                if (!$metric['small']) {
                    foreach ($activity['people'] as $userid => $person) {
                        self::merge_person($publicpeople, $userid, $person);
                    }
                }
            }
            $metric = self::aggregate($publicpeople, $minimum);
            $rows[] = ['id' => $course['id'], 'name' => $course['name'], 'company' => $course['company'],
                'companyname' => $course['companyname']] + $metric;
            if ($metric['small']) {
                continue;
            }
            if (!isset($companies[$course['company']])) {
                $companies[$course['company']] = ['id' => $course['company'], 'name' => $course['companyname'], 'people' => []];
            }
            foreach ($publicpeople as $userid => $person) {
                self::merge_person($companies[$course['company']]['people'], $userid, $person);
                self::merge_person($global, $userid, $person);
            }
        }
        $companyrows = [];
        foreach ($companies as $company) {
            $companyrows[] = ['id' => $company['id'], 'name' => $company['name']] + self::aggregate($company['people'], $minimum);
        }
        $weeks = [];
        $months = [];
        $timezone = class_exists('core_date') ? \core_date::get_user_timezone_object() : new \DateTimeZone('UTC');
        $from = (new \DateTimeImmutable('@' . $end))->setTimezone($timezone);
        for ($i = 7; $i >= 0; $i--) {
            $week = $from->modify('-' . $i . ' weeks')->format('o-W');
            if ($from->modify('-' . $i . ' weeks')->modify('sunday this week')->setTime(23,59,59)->getTimestamp() >= $start) $weeks[$week] = [];
        }
        for ($i = 5; $i >= 0; $i--) {
            $month = $from->modify('first day of this month')->modify('-' . $i . ' months')->format('Y-m');
            if ($from->modify('first day of this month')->modify('-' . $i . ' months')->modify('last day of this month')->setTime(23,59,59)->getTimestamp() >= $start) $months[$month] = [];
        }
        foreach ($global as $userid => $person) {
            foreach (array_keys($person['dates']) as $date) {
                $key = (new \DateTimeImmutable('@' . $date))->setTimezone($timezone)->format('o-W');
                if (isset($weeks[$key]) && $date >= $start && $date <= $end) {
                    $weeks[$key][$userid] = true;
                }
            }
            foreach (array_keys($person['completions']) as $date) {
                $key = (new \DateTimeImmutable('@' . $date))->setTimezone($timezone)->format('Y-m');
                if (isset($months[$key]) && $date >= $start && $date <= $end) {
                    $months[$key][$userid] = true;
                }
            }
        }
        $series = function($bins) use ($minimum) {
            return array_map(function($people) use ($minimum) {
                return $people && (!$minimum || count($people) >= $minimum) ? count($people) : null;
            }, $bins);
        };
        $summary = self::aggregate($global, $minimum);
        $summary['coursesinuse'] = $summary['small'] ? null : count(array_filter($rows, function($c) { return $c['active'] > 0; }));
        return ['withheld' => $withheld, 'summary' => $summary, 'courses' => $rows, 'companies' => $companyrows, 'activities' => $activities,
            'weeks' => $series($weeks), 'months' => $series($months)];
    }

    /** Always authorise and filter before reading a reusable cached activity. */
    public static function load(array $scope, array $filters): array {
        $catalogue = summary_access::catalogue($scope);
        if ($scope['mode'] === 'school' && !$scope['company'] && !$catalogue['activities']) {
            throw new \moodle_exception('nopermissiontoshow');
        }
        $activities = $catalogue['activities'];
        $courseids = array_unique(array_map(function($a) { return (int)$a->course; }, $activities));
        $companyids = array_map('intval', array_keys($catalogue['companies']));
        if (($filters['course'] && !in_array($filters['course'], $courseids, true)) ||
                ($filters['company'] && !in_array($filters['company'], $companyids, true))) {
            throw new \moodle_exception('nopermissiontoshow');
        }
        $selected = array_filter($activities, function($a) use ($filters) {
            return (!$filters['course'] || $a->course == $filters['course']) &&
                (!$filters['company'] || $a->company == $filters['company']);
        });
        $facts = [];
        foreach ($selected as $id => $activity) {
            $facts[$id] = self::facts($activity);
        }
        $minimum = $scope['mode'] === 'management' ? max(1, (int)(get_config('seledascorm', 'summaryminimum') ?: 5)) : 0;
        $current = self::courses($selected, $facts, $filters['end'], $filters['start']);
        $model = self::project($current, $minimum, $filters['start'], $filters['end']);
        // Monthly rates use the current eligible cohort at each cutoff; overwritten historical states stay missing.
        foreach ($scope['mode'] === 'management' && $filters['tab'] === 'overview' ? $model['months'] : [] as $month => $unused) {
            $date = new \DateTimeImmutable($month . '-01', \core_date::get_user_timezone_object());
            $cutoff = min($filters['end'], $date->modify('last day of this month')->setTime(23,59,59)->getTimestamp());
            $historical = self::project(self::courses($selected, $facts, $cutoff, $filters['start']), $minimum, $filters['start'], $cutoff);
            $model['months'][$month] = $historical['summary']['completion'];
        }
        $model['companychoices'] = array_values($catalogue['companies']);
        if ($scope['mode'] === 'management' && $scope['iomad']) {
            $known = array_column($model['companies'], 'id');
            foreach ($catalogue['companies'] as $company) {
                if ((!$filters['company'] || (int)$company->id === $filters['company']) &&
                        !in_array((int)$company->id, $known, true)) {
                    // An available company with no reportable activity has no measured result.
                    $missing = array_fill_keys(array_keys(self::aggregate([])), null);
                    $model['companies'][] = ['id' => (int)$company->id, 'name' => $company->name,
                        'small' => false] + $missing;
                }
            }
        }
        $model['previous'] = null;
        if ($filters['start'] > 0) {
            $end = $filters['start'] - 1;
            $start = max(0, $end - ($filters['end'] - $filters['start']));
            $previous = self::courses($selected, $facts, $end, $start);
            $model['previous'] = self::project($previous, $minimum, $start, $end)['summary'];
        }
        $model['choices'] = array_values(array_map(function($a) {
            return ['course' => (int)$a->course, 'coursename' => $a->coursename,
                'company' => (int)$a->company, 'companyname' => $a->companyname];
        }, $activities));
        $model['shared'] = $catalogue['shared'];
        $model['minimum'] = $minimum;
        $model['iomad'] = $scope['iomad'];
        $model['followup'] = $scope['mode'] === 'school' && $selected &&
            !array_filter($selected, function($a) { return !$a->followup; });
        return $model;
    }

    /** Names are queried only for the independently authorised, live Not started view. */
    public static function followup(array $scope, array $filters): array {
        global $DB;
        if ($scope['mode'] !== 'school') {
            throw new \moodle_exception('nopermissiontoshow');
        }
        $catalogue = summary_access::catalogue($scope);
        $activities = array_filter($catalogue['activities'], function($a) use ($filters) {
            return (!$filters['course'] || $a->course == $filters['course']) &&
                (!$filters['company'] || $a->company == $filters['company']);
        });
        if (!$activities || array_filter($activities, function($a) { return !$a->followup; })) {
            throw new \moodle_exception('nopermissiontoshow');
        }
        $facts = [];
        foreach ($activities as $id => $activity) {
            $facts[$id] = self::facts($activity, true, true);
        }
        $courses = self::courses($activities, $facts, $filters['end'], $filters['start']);
        $ids = [];
        foreach ($courses as $course) {
            foreach ($course['people'] as $userid => $person) {
                if (self::person_status($person) === 'notstarted') {
                    $ids[$userid] = $userid;
                }
            }
        }
        if (!$ids) {
            return [];
        }
        [$in, $params] = $DB->get_in_or_equal(array_values($ids), SQL_PARAMS_NAMED, 'follow');
        $fields = implode(', ', array_map(function($field) { return 'u.' . $field; }, \core_user\fields::get_name_fields()));
        $users = $DB->get_records_sql('SELECT u.id, ' . $fields . ' FROM {user} u WHERE u.id ' . $in .
            ' AND u.deleted = 0 AND u.suspended = 0', $params);
        $members = $DB->get_records_sql('SELECT gm.id, gm.userid, g.id AS groupid, g.courseid, g.name
            FROM {groups_members} gm JOIN {groups} g ON g.id = gm.groupid WHERE gm.userid ' . $in, $params);
        $membership = [];
        foreach ($members as $member) {
            $membership[$member->courseid][$member->userid][$member->groupid] = $member->name;
        }
        $rows = [];
        foreach ($courses as $course) {
            $allowed = [];
            $allgroups = false;
            foreach ($activities as $activity) {
                if ($activity->course == $course['id']) {
                    [$groups] = reporting_dashboard::group_scope($activity->cm, 0);
                    $allowed += $groups;
                    $allgroups = $allgroups || groups_get_activity_groupmode($activity->cm) != SEPARATEGROUPS ||
                        has_capability('moodle/site:accessallgroups', $activity->cm->context);
                }
            }
            foreach ($course['people'] as $userid => $person) {
                if (!isset($users[$userid]) || self::person_status($person) !== 'notstarted') {
                    continue;
                }
                $classes = [];
                foreach ($membership[$course['id']][$userid] ?? [] as $groupid => $name) {
                    if ($allgroups || isset($allowed[$groupid])) {
                        $classes[] = $name;
                    }
                }
                $rows[] = ['name' => fullname($users[$userid]), 'course' => $course['name'],
                    'class' => implode(', ', array_unique($classes)), 'enrolled' => $person['enrolled'] ?: null];
            }
        }
        usort($rows, function($a, $b) { return [$a['course'], $a['name']] <=> [$b['course'], $b['name']]; });
        return $rows;
    }
}
