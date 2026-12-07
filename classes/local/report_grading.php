<?php
// SPDX-License-Identifier: GPL-3.0-or-later
namespace mod_seledascorm\local;
defined('MOODLE_INTERNAL') || die();

/** Assessment scores and latest progress are independent; never writes Moodle grades. */
final class report_grading {
    public static function select(array $attempts, $activity): ?float {
        ksort($attempts);
        $limit = (int)($activity->maxattempt ?? 0);
        if ($limit) {
            $attempts = array_filter($attempts, function($number) use ($limit) { return $number <= $limit; }, ARRAY_FILTER_USE_KEY);
        }
        if (!$attempts || (string)($activity->grademethod ?? '1') === '0') {
            return null;
        }
        $rule = (string)($activity->whatgrade ?? '0');
        if ($rule === '2') {
            return reset($attempts)['percent'];
        }
        if ($rule === '3') {
            $completed = array_filter($attempts, function($a) {
                foreach ($a['statuses'] ?? [] as $status) {
                    if (array_intersect($status, ['completed', 'passed'])) return true;
                }
                return $a['status'] === 'completed';
            });
            return $completed ? end($completed)['percent'] : ($attempts[1]['percent'] ?? null);
        }
        $values = array_values(array_filter(array_column($attempts, 'percent'), function($v) { return $v !== null; }));
        if (!$values) {
            return null;
        }
        // Missing attempts are not zero grades. Persisted Moodle grades below take precedence.
        $maximum = (float)($activity->maxgrade ?? 100);
        return $rule === '1' && $maximum > 0 ?
            100 * round(array_sum($values) * $maximum / (100 * count($values))) / $maximum : max($values);
    }

    /** One scoped bulk read includes gradebook overrides and Moodle's actual attempt rules. */
    public static function apply(array $learning, $activity): array {
        global $DB;
        if ((string)($activity->grademethod ?? '1') === '0') {
            return $learning;
        }
        if (!$learning['learners']) return $learning;
        [$in, $params] = $DB->get_in_or_equal(array_keys($learning['learners']), SQL_PARAMS_NAMED, 'gradeperson');
        $grades = $DB->get_records_sql('SELECT gg.userid, gg.finalgrade, gg.timemodified, gg.overridden, gi.grademax
            FROM {grade_items} gi JOIN {grade_grades} gg ON gg.itemid=gi.id
            WHERE gi.itemmodule=:module AND gi.iteminstance=:instance AND gi.itemnumber=0 AND gi.itemtype=:type
                AND gg.userid ' . $in, $params + ['module' => 'seledascorm', 'instance' => $activity->id, 'type' => 'mod']);
        $values = [];
        foreach ($learning['learners'] as $id => &$person) {
            $person['latestpercent'] = $person['latestpercent'] ?? $person['percent'];
            $person['gradebook'] = isset($grades[$id]);
            $person['gradetime'] = isset($grades[$id]) ? (int)$grades[$id]->timemodified : 0;
            if (isset($grades[$id])) {
                $g = $grades[$id];
                $person['percent'] = $g->finalgrade !== null && $g->grademax > 0 &&
                    (!empty($person['latest']) || !empty($g->overridden)) ?
                    max(0, min(100, 100 * $g->finalgrade / $g->grademax)) : null;
            }
            if ($person['percent'] !== null) {
                $values[] = $person['percent'];
            }
        }
        unset($person);
        $learning['average'] = $values ? array_sum($values) / count($values) : null;
        $learning['scored'] = count($values);
        return $learning;
    }
}
