<?php
// This file is part of Moodle - https://moodle.org/
// SPDX-License-Identifier: GPL-3.0-or-later

namespace mod_seledascorm\output;

use mod_seledascorm\local\designer_export;

defined('MOODLE_INTERNAL') || die();

/** Designer presentation consumes anonymised data only. */
class designer_renderer extends \plugin_renderer_base {
    private static function text(string $key): string {
        return get_string('dr' . $key, 'mod_seledascorm');
    }

    private static function url(array $filters, array $changes = []): string {
        return (new \moodle_url('/mod/seledascorm/designer.php', array_replace($filters, $changes)))->out(false);
    }

    /** Shared core-chart renderer retains interactive accessible data tables. */
    private function chart(string $title, array $labels, array $values, bool $horizontal = false, array $colors = []): array {
        $chart = new \core\chart_bar();
        $chart->set_title($title);
        $chart->set_labels($labels);
        $chart->set_horizontal($horizontal);
        $series = new \core\chart_series($title, $values);
        $series->set_colors($colors ?: ['#1F5FBF']);
        $chart->add_series($series);
        return ['title' => $title, 'html' => $this->output->render($chart)];
    }

    /** Generic, localised responsive table partial. */
    private function table(string $title, array $keys, array $rows, array $filters): array {
        $headers = array_map(function($key) { return ['label' => self::text($key)]; }, $keys);
        $offset = $filters['page'] * 50;
        $data = [];
        foreach (array_slice($rows, $offset, 50) as $row) {
            $cells = [];
            foreach ($keys as $i => $key) {
                $cell = $row[$i];
                $cells[] = ['label' => self::text($key), 'value' => is_array($cell) ? $cell['value'] : $cell,
                    'url' => is_array($cell) ? ($cell['url'] ?? '') : '',
                    'hasbar' => is_array($cell) && isset($cell['bar']),
                    'bar' => is_array($cell) ? ($cell['bar'] ?? null) : null,
                    'chips' => is_array($cell) ? ($cell['chips'] ?? []) : []];
            }
            $data[] = ['cells' => $cells];
        }
        $pagination = $this->output->paging_bar(count($rows), $filters['page'], 50,
            new \moodle_url(self::url($filters)), 'page');
        return ['title' => $title, 'headers' => $headers, 'rows' => $data, 'pagination' => $pagination,
            'empty' => !$rows];
    }

    public function report(array $model, array $filters, string $name, bool $technical, bool $teacher, $activity): string {
        $data = ['name' => $name, 'tabs' => [], 'cards' => [], 'charts' => [], 'tables' => [],
            'summaryurl' => self::url($filters, ['download' => 'summary']),
            'detailurl' => self::url($filters, ['download' => 'detail']), 'technical' => $filters['screen'] === 'technical'];
        foreach (['questions', 'flow', 'technical'] as $screen) {
            if ($screen === 'technical' && !$technical) {
                continue;
            }
            $data['tabs'][] = ['url' => self::url($filters, ['screen' => $screen, 'page' => 0, 'question' => '']),
                'label' => self::text($screen), 'current' => $filters['screen'] === $screen ||
                    ($screen === 'questions' && $filters['screen'] === 'detail')];
        }
        if ($teacher) {
            $data['teacherurl'] = (new \moodle_url('/mod/seledascorm/teacher.php', ['id' => $filters['id']]))->out(false);
        }
        if (!$model['participants']) {
            $data['empty'] = true;
            $data['message'] = get_string('trnoattempts', 'mod_seledascorm');
            $data['icon'] = '○';
        }
        $questions = $model['questions'];
        $detail = $filters['screen'] === 'detail';
        if ($filters['screen'] === 'questions' || $detail) {
            $accuracies = array_filter(array_column($questions, 'accuracy'), function($v) { return $v !== null; });
            $first = array_filter(array_column($questions, 'first'), function($v) { return $v !== null; });
            $data['cards'] = [
                ['label' => self::text('questions'), 'value' => count($questions)],
                ['label' => self::text('avgcorrect'), 'value' => teacher_renderer::percent($accuracies ? array_sum($accuracies) / count($accuracies) : null)],
                ['label' => self::text('avgfirst'), 'value' => teacher_renderer::percent($first ? array_sum($first) / count($first) : null)],
                ['label' => self::text('flagged'), 'value' => count(array_filter($questions, function($q) { return (bool)$q['flags']; }))],
            ];
            $rows = [];
            foreach ($questions as $key => $q) {
                $flags = array_map(function($flag) { return self::text($flag); }, $q['flags']);
                $rows[] = [['value' => $q['question'], 'url' => self::url($filters,
                    ['screen' => 'detail', 'question' => $key, 'page' => 0, 'questionpage' => -1])], $q['page'], self::type($q['type']),
                    ['value' => teacher_renderer::percent($q['accuracy']), 'bar' => $q['accuracy']],
                    teacher_renderer::percent($q['first']), teacher_renderer::duration($q['ms']),
                    ['value' => $flags ? '' : '—', 'chips' => array_map(function($flag) { return ['text' => $flag]; }, $flags)]];
            }
            if (!$detail) {
                $data['tables'][] = $this->table(self::text('questions'),
                    ['question', 'page', 'type', 'accuracy', 'first', 'avgtime', 'flag'], $rows, $filters);
            } else if ($questions) {
                $key = $filters['question'] ?: array_key_first($questions);
                $q = $questions[$key];
                $data['detail'] = true;
                $data['question'] = $q['question'];
                $data['questionmenu'] = [];
                $menupage = ($filters['questionpage'] ?? -1) < 0 ?
                    intdiv(array_search($key, array_keys($questions), true), 50) : $filters['questionpage'];
                foreach (array_slice($rows, $menupage * 50, 50) as $row) {
                    $data['questionmenu'][] = ['title' => $row[0]['value'], 'url' => $row[0]['url'], 'accuracy' => $row[3]['value'],
                        'current' => $row[0]['url'] === self::url($filters,
                            ['screen' => 'detail', 'question' => $key, 'page' => 0, 'questionpage' => -1])];
                }
                $data['menupaging'] = $this->output->paging_bar(count($rows), $menupage, 50,
                    new \moodle_url(self::url($filters, ['page' => 0])), 'questionpage');
                $data['cards'] = [['label' => self::text('accuracy'), 'value' => teacher_renderer::percent($q['accuracy'])],
                    ['label' => self::text('answerrate'), 'value' => teacher_renderer::percent($q['answerrate'])],
                    ['label' => self::text('answers'), 'value' => count($q['rows'])],
                    ['label' => self::text('avgtime'), 'value' => teacher_renderer::duration($q['ms'])]];
                $split = [];
                foreach ($q['options'] as $option) {
                    $split[$option] = ['count' => 0, 'correct' => false];
                }
                $split = array_replace($split, $q['split']);
                $expected = array_filter(array_unique(array_column($q['rows'], 'expected')), function($value) { return $value !== ''; });
                foreach ($split as $answer => &$count) {
                    $count['correct'] = $count['correct'] || in_array((string)$answer, $expected, true);
                }
                unset($count);
                $labels = [];
                foreach ($split as $answer => $count) {
                    $labels[] = ($answer !== '' ? $answer : '—') . ($count['correct'] ? ' ✓ ' . self::text('correct') : '');
                }
                if ($split) {
                    $data['charts'][] = $this->chart(self::text('split'), $labels, array_column($split, 'count'), true);
                }
                $tries = [];
                foreach (['first', 'retry'] as $try) {
                    if ($q[$try] !== null) {
                        $tries[self::text($try)] = $q[$try];
                    }
                }
                if ($tries) {
                    $data['charts'][] = $this->chart(self::text('trycomparison'), array_keys($tries), array_values($tries));
                }
                $answers = [];
                foreach ($q['rows'] as $row) {
                    $answers[] = [get_string('drlearnercode', 'mod_seledascorm', $row['learner']), $row['try'],
                        $row['response'] !== '' ? $row['response'] : '—',
                        ($row['credit'] === null ? '○ ' : ($row['credit'] == 1 ? '✓ ' : '✗ ')) .
                            designer_export::result($row['credit']), teacher_renderer::duration($row['ms'])];
                }
                $data['tables'][] = $this->table(self::text('individual'), ['learner', 'try', 'response', 'result', 'time'], $answers, $filters);
            }
        } else if ($filters['screen'] === 'flow') {
            if ($model['participants'] && $model['flow']) {
                $data['charts'][] = $this->chart(self::text('reach'), array_column($model['flow'], 'page'),
                    array_column($model['flow'], 'reached'), true, array_map(function($row) {
                        return $row['warning'] ? '#D9731A' : '#1F5FBF';
                    }, $model['flow']));
            }
            $timed = array_values(array_filter($model['blocks'], function($row) { return $row['ms'] !== null; }));
            if ($timed) {
                $data['charts'][] = $this->chart(self::text('blocktimeminutes'), array_map(function($row) {
                    return $row['page'] . ' · ' . $row['block'];
                }, $timed), array_map(function($row) { return round($row['ms'] / 60000, 2); }, $timed), true);
            }
            if ($model['attempts']) {
                $data['charts'][] = $this->chart(self::text('completionattempt'), array_map(function($number) {
                    return self::text('attempt') . ' ' . $number;
                }, array_keys($model['attempts'])), array_values(array_map(function($row) {
                    return 100.0 * $row['completed'] / $row['total'];
                }, $model['attempts'])));
            }
            $rows = [];
            foreach ($model['flow'] as $row) {
                $rows[] = [$row['page'], $model['participants'] ? $row['reached'] : '—',
                    teacher_renderer::percent($row['drop']), $row['warning'] ? self::text('dropwarning') : '—'];
            }
            $data['tables'][] = $this->table(self::text('reach'), ['page', 'reached', 'drop', 'flag'], $rows, $filters);
            $rows = [];
            foreach ($model['blocks'] as $row) {
                $rows[] = [$row['page'], $row['block'], teacher_renderer::duration($row['ms'])];
            }
            $data['tables'][] = $this->table(self::text('blocktime'), ['page', 'block', 'time'], $rows, $filters);
            $rows = [];
            foreach ($model['attempts'] as $number => $row) {
                $rows[] = [$number, $row['completed'], $row['total'],
                    teacher_renderer::percent($row['total'] ? 100 * $row['completed'] / $row['total'] : null)];
            }
            $data['tables'][] = $this->table(self::text('completionattempt'), ['attempt', 'completed', 'participants', 'completion'], $rows, $filters);
        } else {
            $data['eventsurl'] = self::url($filters, ['download' => 'events']);
            $rows = [];
            foreach ($model['events'] as $row) {
                $rows[] = [$row['time'] ? userdate($row['time']) : '—', get_string('drlearnercode', 'mod_seledascorm', $row['learner']),
                    $row['page'], $row['block'], self::text('a' . $row['action']), $row['value'] !== '' ? $row['value'] : '—'];
            }
            $data['tables'][] = $this->table(self::text('events'), ['time', 'learner', 'page', 'block', 'event', 'value'], $rows, $filters);
            $rows = [];
            foreach ($model['raw'] as $row) {
                $rows[] = [get_string('drlearnercode', 'mod_seledascorm', $row['learner']), $row['attempt'],
                    $row['page'], $row['element'], $row['value']];
            }
            $data['rawtable'] = $this->table(self::text('raw'), ['learner', 'attempt', 'page', 'element', 'value'], $rows, $filters);
            $data['package'] = [['label' => self::text('standard'), 'value' => $activity->version ?: '—'],
                ['label' => self::text('pages'), 'value' => count($model['flow'])]];
        }
        return $this->render_from_template('mod_seledascorm/designer_report', $data);
    }

    private static function type(string $type): string {
        return in_array($type, ['choice', 'matching', 'sequencing', 'true-false', 'fill-in', 'long-fill-in',
            'performance', 'likert', 'numeric', 'custom'], true) ? self::text('type' . str_replace('-', '', $type)) : '—';
    }
}
