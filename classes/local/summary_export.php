<?php
// This file is part of Moodle - https://moodle.org/
// SPDX-License-Identifier: GPL-3.0-or-later

namespace mod_seledascorm\local;

defined('MOODLE_INTERNAL') || die();

/** Dashboard CSVs share the already scoped and suppressed public projection. */
final class summary_export {
    /** Summary is by course; detail is by activity, never by individual answer for aggregate audiences. */
    public static function rows(array $model, string $kind, array $followup = []): array {
        $rows = [];
        if ($kind === 'followup') {
            foreach ($followup as $row) {
                $rows[] = [$row['name'], $row['course'], $row['class'] ?: '—',
                    $row['enrolled'] ? userdate($row['enrolled']) : '—'];
            }
        } else {
            foreach ($model[$kind === 'summary' ? 'courses' : 'activities'] as $row) {
                $values = !empty($model['iomad']) ? [$row['companyname']] : [];
                $values[] = $kind === 'summary' ? $row['name'] : $row['course'];
                if ($kind !== 'summary') {
                    $values[] = $row['name'];
                }
                if ($row['small']) {
                    $values = array_merge($values, [get_string('srunder', 'mod_seledascorm', $model['minimum']),
                        '—', '—', '—', '—', '—', '—']);
                } else {
                    $values = array_merge($values, [$row['participants'], $row['active'], $row['completed'],
                        $row['inprogress'], $row['notstarted'], $row['completion'] === null ? '—' :
                            format_float($row['completion'], 1) . '%', $row['average'] === null ? '—' :
                            format_float($row['average'], 1) . '%']);
                }
                $values[] = !empty($model['withheld']) ? get_string('srwithheld', 'mod_seledascorm') : '';
                $rows[] = $values;
            }
        }
        return array_map(function($row) {
            return array_map(function($value) {
                $value = (string)$value;
                return preg_match('/^\s*[=+@\-]/u', $value) ? "'" . $value : $value;
            }, $row);
        }, $rows);
    }

    public static function download(array $model, string $kind, array $followup): void {
        $keys = $kind === 'followup' ? ['name', 'course', 'class', 'enrolled'] :
            ($kind === 'summary' ? ['course'] : ['course', 'activity']);
        if ($kind !== 'followup' && !empty($model['iomad'])) {
            array_unshift($keys, 'school');
        }
        if ($kind !== 'followup') {
            $keys = array_merge($keys, ['participants', 'active', 'completed', 'inprogress', 'notstarted', 'completion', 'score', 'coverage']);
        }
        $headers = array_map(function($key) { return get_string('sr' . $key, 'mod_seledascorm'); }, $keys);
        \core\dataformat::download_data('seleda-' . $kind, 'csv', $headers,
            new \ArrayIterator(self::rows($model, $kind, $followup)));
    }
}
