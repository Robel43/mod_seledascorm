<?php
// This file is part of Moodle - https://moodle.org/
// SPDX-License-Identifier: GPL-3.0-or-later

namespace mod_seledascorm\local;

defined('MOODLE_INTERNAL') || die();

/** Exports accept only the anonymised projection, never database records. */
final class designer_export {
    /** Keep summaries, individual answers and technical events in separate files. */
    public static function rows(array $model, string $kind, string $question = ''): array {
        $rows = [];
        if ($kind === 'events') {
            foreach ($model['events'] as $event) {
                $rows[] = [$event['learner'], $event['attempt'], $event['time'] ? userdate($event['time']) : '—',
                    $event['page'], $event['block'], get_string('dra' . $event['action'], 'mod_seledascorm'), $event['value']];
            }
        } else {
            $people = [];
            foreach ($model['questions'] as $key => $q) {
                foreach ($q['rows'] as $row) {
                    $people[$row['learner']][$key] = $row;
                    if ($kind === 'detail' && ($question === '' || $question === $key)) {
                        $rows[] = [$row['learner'], $row['attempt'], $row['try'], $q['page'], $q['question'],
                            $row['response'], $row['expected'], self::result($row['credit']),
                            \mod_seledascorm\output\teacher_renderer::duration($row['ms'])];
                    }
                }
            }
            if ($kind === 'summary') {
                foreach ($model['codes'] as $code) {
                    $answers = $people[$code] ?? [];
                    $graded = array_filter($answers, function($row) { return $row['credit'] !== null; });
                    $correct = count(array_filter($graded, function($row) { return $row['credit'] == 1; }));
                    $rows[] = [$code, count($answers), count($graded), $correct,
                        $graded ? format_float(100 * $correct / count($graded), 1) . '%' : '—'];
                }
            }
        }
        // CSV spreadsheet formula protection at the final output boundary.
        return array_map(function($row) {
            return array_map(function($value) {
                $value = (string)$value;
                return preg_match('/^\s*[=+@\-]/u', $value) ? "'" . $value : $value;
            }, $row);
        }, $rows);
    }

    /** Assessment state is based on numeric credit, never translated text. */
    public static function result($credit): string {
        return get_string($credit === null ? 'drunassessed' : ($credit == 1 ? 'trcorrect' :
            ($credit == 0 ? 'trincorrect' : 'trpartial')), 'mod_seledascorm');
    }

    /** Moodle's dataformat API owns CSV formatting and response headers. */
    public static function download(array $model, string $kind, string $question): void {
        $columns = $kind === 'summary' ? ['learner', 'answers', 'assessed', 'correct', 'accuracy'] :
            ($kind === 'events' ? ['learner', 'attempt', 'time', 'page', 'block', 'event', 'value'] :
            ['learner', 'attempt', 'try', 'page', 'question', 'response', 'expected', 'result', 'time']);
        $columns = array_map(function($key) { return get_string('dr' . $key, 'mod_seledascorm'); }, $columns);
        \core\dataformat::download_data('seleda-designer-' . $kind, 'csv', $columns,
            new \ArrayIterator(self::rows($model, $kind, $question)));
    }
}
