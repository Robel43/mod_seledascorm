<?php
// This file is part of Moodle - https://moodle.org/
// SPDX-License-Identifier: GPL-3.0-or-later

namespace mod_seledascorm\output;

defined('MOODLE_INTERNAL') || die();

/** Shared school/management templates, core charts and responsive aggregate tables. */
class summary_renderer extends \plugin_renderer_base {
    private static function text(string $key, $a = null): string {
        return get_string('sr' . $key, 'mod_seledascorm', $a);
    }

    private static function url(array $filters, array $changes = []): string {
        unset($filters['start'], $filters['end']);
        return (new \moodle_url('/mod/seledascorm/analytics.php', array_replace($filters, $changes)))->out(false);
    }

    private function chart(string $title, array $labels, array $values, bool $line = false, bool $percent = false): array {
        $chart = $line ? new \core\chart_line() : new \core\chart_bar();
        if (!$line) {
            $chart->set_horizontal(true);
        }
        $chart->set_title($title);
        $chart->set_labels($labels);
        $series = new \core\chart_series($title, $values);
        // Core's HTML fallback reads series labels; preserve missing data as an em dash.
        $series->set_labels(array_map(function($v) use ($line, $percent) {
            return $v === null ? '—' : format_float($v, $line && !$percent ? 0 : 1) . ($line && !$percent ? '' : '%');
        }, $values));
        $series->set_colors(['#1F5FBF']);
        $chart->add_series($series);
        return ['title' => $title, 'html' => $this->output->render($chart)];
    }

    private function table(string $title, array $keys, array $rows, array $filters, int $limit = 50): array {
        $headers = array_map(function($key) { return ['label' => self::text($key)]; }, $keys);
        $out = [];
        foreach (array_slice($rows, $filters['page'] * $limit, $limit) as $row) {
            $cells = [];
            foreach ($keys as $i => $key) {
                $value = $row[$i];
                $cells[] = ['label' => self::text($key), 'value' => is_array($value) ? $value['text'] : $value,
                    'url' => is_array($value) ? $value['url'] ?? '' : ''];
            }
            $out[] = ['cells' => $cells];
        }
        return ['title' => $title, 'headers' => $headers, 'rows' => $out, 'empty' => !$rows,
            'pagination' => $this->output->paging_bar(count($rows), $filters['page'], $limit,
                new \moodle_url(self::url($filters)), 'page')];
    }

    public function report(array $model, array $scope, array $filters, array $followup): string {
        $management = $scope['mode'] === 'management';
        $data = ['title' => self::text($management ? 'management' : 'schooldashboard'),
            'tenant' => $scope['companyname'], 'tabs' => [], 'cards' => [], 'charts' => [], 'tables' => [],
            'summaryurl' => self::url($filters, ['download' => 'summary']),
            'detailurl' => self::url($filters, ['download' => 'detail']), 'filters' => $filters,
            'iomad' => $scope['iomad'], 'schoolfilter' => $management && $scope['iomad'], 'shared' => $model['shared'], 'withheld' => !empty($model['withheld'])];
        foreach (['overview', 'schools', 'courses', 'followup'] as $tab) {
            if (($tab === 'schools' && (!$management || !$scope['iomad'])) || ($tab === 'followup' && !$model['followup'])) {
                continue;
            }
            $data['tabs'][] = ['text' => self::text($tab), 'url' => self::url($filters, ['tab' => $tab, 'page' => 0]),
                'current' => $tab === $filters['tab']];
        }
        $courses = [];
        $companies = [];
        foreach ($model['companychoices'] ?? [] as $company) {
            $companies[(int)$company->id] = ['id' => (int)$company->id, 'name' => $company->name,
                'selected' => (int)$company->id === $filters['company']];
        }
        foreach ($model['choices'] as $choice) {
            if (!$filters['company'] || $choice['company'] === $filters['company']) {
                $courses[$choice['course']] = ['id' => $choice['course'], 'name' => $choice['coursename'],
                    'selected' => $choice['course'] === $filters['course']];
            }
        }
        $data['courses'] = array_values($courses);
        $data['companies'] = array_values($companies);
        $data['periods'] = [];
        foreach ([30, 56, 90, 180, 365, 0] as $period) {
            $data['periods'][] = ['value' => $period, 'label' => self::text('period' . $period),
                'selected' => $period === $filters['period']];
        }
        if ($filters['tab'] === 'overview') {
            $metrics = $management ? ['completion', 'average', 'active', 'coursesinuse'] :
                ['active', 'completion', 'average', 'notstarted'];
            foreach ($metrics as $key) {
                $value = $model['summary'][$key];
                $percent = in_array($key, ['completion', 'average'], true);
                $previous = $model['previous'][$key] ?? null;
                $trend = $value !== null && $previous !== null ? $value - $previous : null;
                $data['cards'][] = ['label' => self::text($key), 'value' => $model['summary']['small'] ?
                    self::text('under', $model['minimum']) : ($percent ? teacher_renderer::percent($value) :
                    ($value === null ? '—' : $value)), 'trend' => $management ? self::text('trend',
                    $trend === null ? '—' : ($trend > 0 ? '+' : '') . format_float($trend, 1) . ($percent ? self::text('points') : '')) : ''];
            }
            $history = $management ? $model['months'] : $model['weeks'];
            if (array_filter($history, function($v) { return $v !== null; })) {
                $data['charts'][] = $this->chart(self::text($management ? 'monthly' : 'weekly'),
                    array_keys($history), array_values($history), true, $management);
            }
            $rank = $management && $scope['iomad'] ? $model['companies'] : $model['courses'];
            $rank = array_values(array_filter($rank, function($r) { return !$r['small'] && $r['completion'] !== null; }));
            usort($rank, function($a, $b) { return $b['completion'] <=> $a['completion']; });
            $rank = array_slice($rank, 0, 10);
            if ($rank) {
                $data['charts'][] = $this->chart(self::text($scope['iomad'] && $management ? 'schoolranking' : 'courseranking'),
                    array_map(function($r) { return $r['name'] ?: self::text('unassigned'); }, $rank),
                    array_column($rank, 'completion'));
            }
        }
        if ($filters['tab'] === 'schools') {
            $rows = [];
            foreach ($model['companies'] as $company) {
                $rows[] = [['text' => $company['name'] ?: self::text('unassigned'), 'url' => $company['id'] ?
                    self::url($filters, ['tab' => 'courses', 'company' => $company['id'], 'course' => 0, 'page' => 0]) : ''],
                    $company['small'] ? self::text('under', $model['minimum']) :
                    $company['participants'] ?? '—', teacher_renderer::percent($company['completion']), teacher_renderer::percent($company['average'])];
            }
            $data['tables'][] = $this->table(self::text('schools'), ['school', 'participants', 'completion', 'score'], $rows, $filters);
        }
        if (in_array($filters['tab'], ['overview', 'courses'], true)) {
            $rows = $model['courses'];
            if ($management) {
                usort($rows, function($a, $b) { return [$a['completion'] === null, $a['completion']] <=>
                    [$b['completion'] === null, $b['completion']]; });
            }
            $display = $filters['tab'] === 'overview' ? array_slice($rows, 0, 5) : array_slice($rows, $filters['page'] * 50, 50);
            $data['progress'] = [];
            foreach ($display as $row) {
                $stack = [];
                if (!$row['small'] && $row['participants']) {
                    foreach (['completed', 'inprogress', 'notstarted', 'unknown'] as $state) {
                        $stack[] = ['state' => $state, 'label' => self::text($state), 'count' => $row[$state],
                            'width' => 100 * $row[$state] / $row['participants']];
                    }
                }
                $data['progress'][] = ['name' => $row['name'], 'small' => $row['small'], 'stack' => $stack,
                    'companyname' => $row['companyname'],
                    'suppressed' => self::text('under', $model['minimum']), 'score' => teacher_renderer::percent($row['average']),
                    'completion' => teacher_renderer::percent($row['completion']), 'url' => self::url($filters,
                        ['tab' => 'courses', 'company' => $row['company'], 'course' => $row['id'], 'page' => 0])];
            }
            $data['progresstitle'] = self::text($management && $filters['tab'] === 'overview' ? 'lowest' : 'courseprogress');
            $data['progresspaging'] = $filters['tab'] === 'courses' ? $this->output->paging_bar(count($rows), $filters['page'], 50,
                new \moodle_url(self::url($filters)), 'page') : '';
            if ($filters['tab'] === 'courses' && $filters['course']) {
                $rows = [];
                foreach ($model['activities'] as $activity) {
                    $rows[] = [$activity['name'], $activity['small'] ? self::text('under', $model['minimum']) : $activity['participants'],
                        teacher_renderer::percent($activity['completion']), teacher_renderer::percent($activity['average'])];
                }
                $data['tables'][] = $this->table(self::text('activities'), ['activity', 'participants', 'completion', 'score'], $rows, $filters);
            }
        }
        if ($model['followup'] && in_array($filters['tab'], ['overview', 'followup'], true)) {
            $rows = [];
            foreach ($followup as $row) {
                $rows[] = [$row['name'], $row['course'], $row['class'] ?: '—', $row['enrolled'] ? userdate($row['enrolled']) : '—'];
            }
            $data['tables'][] = $this->table(self::text('followup'), ['name', 'course', 'class', 'enrolled'], $rows,
                $filters['tab'] === 'overview' ? array_replace($filters, ['page' => 0]) : $filters,
                $filters['tab'] === 'overview' ? 5 : 50);
            $data['followupexport'] = self::url($filters, ['download' => 'followup']);
        }
        $data['empty'] = !$model['courses'];
        return $this->render_from_template('mod_seledascorm/summary_report', $data);
    }
}
