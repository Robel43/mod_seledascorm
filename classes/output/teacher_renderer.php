<?php
// This file is part of Moodle - https://moodle.org/
// SPDX-License-Identifier: GPL-3.0-or-later

namespace mod_seledascorm\output;

use mod_seledascorm\local\teacher_data;

defined('MOODLE_INTERNAL') || die();

/** Teacher templates and Moodle core charts; no database queries. */
class teacher_renderer extends \plugin_renderer_base {
    /** Localised UI text. */
    private static function text(string $key, $a = null): string {
        return get_string('tr' . $key, 'mod_seledascorm', $a);
    }

    /** Missing assessment values remain missing, including genuine zero scores. */
    public static function percent($value): string {
        return $value === null ? '—' : format_float($value, 0) . '%';
    }

    /** Short durations in minutes, or hours and minutes. */
    public static function duration($ms): string {
        if ($ms === null) {
            return '—';
        }
        if ($ms > 0 && $ms < 60000) {
            return self::text('underoneminute');
        }
        $minutes = (int)round($ms / 60000);
        return $minutes < 60 ? self::text('minutes', $minutes) : sprintf('%d:%02d', intdiv($minutes, 60), $minutes % 60);
    }

    /** Friendly reusable shared state, also used on rejected direct URLs. */
    public function state(string $state): string {
        return $this->render_from_template('mod_seledascorm/teacher_state', [
            'message' => self::text($state), 'icon' => $state === 'noaccess' ? '🔒' : '○',
        ]);
    }

    /** URL builder retains the selected class, query and attempt context. */
    private static function url(array $filters, array $changes = []): string {
        return (new \moodle_url('/mod/seledascorm/teacher.php', array_replace($filters, $changes)))->out(false);
    }

    /** An accessible core chart includes Moodle's interactive data table fallback. */
    private function chart(string $title, array $labels, array $values, string $type = 'bar', bool $horizontal = false): array {
        if ($type === 'pie') {
            $chart = new \core\chart_pie();
            $chart->set_doughnut(true);
        } else {
            $chart = new \core\chart_bar();
            $chart->set_horizontal($horizontal);
            $axis = $horizontal ? $chart->get_xaxis(0, true) : $chart->get_yaxis(0, true);
            $axis->set_min(0);
            if ($horizontal) {
                $axis->set_max(100);
            } else {
                $axis->set_stepsize(1);
            }
        }
        $series = new \core\chart_series($title, $values);
        $series->set_colors($type === 'pie' ? ['#1F5FBF', '#8DB4F0', '#C9CFD8', '#D9731A'] : ['#1F5FBF']);
        $chart->add_series($series);
        $chart->set_labels($labels);
        $chart->set_title($title);
        return ['title' => $title, 'html' => $this->output->render($chart)];
    }

    /** Render the four teacher screens from one permission-scoped model. */
    public function report(array $model, array $filters): string {
        $learning = $model['learning'];
        $people = $learning['learners'];
        $threshold = get_config('seledascorm', 'reporthelpthreshold');
        $threshold = $threshold === false ? 50 : max(0, min(100, (int)$threshold));
        $data = ['name' => format_string($model['activity']->name), 'tabs' => [], 'filters' => $filters,
            'cmid' => $model['cm']->id, 'technical' => $model['technical'],
            'technicalurl' => self::url($filters, ['screen' => 'technical'])];
        if (has_capability('mod/seledascorm:viewdesignanalytics', $model['cm']->context)) {
            $data['tabs'][] = ['label' => get_string('drreport', 'mod_seledascorm'),
                'url' => (new \moodle_url('/mod/seledascorm/designer.php', ['id' => $model['cm']->id]))->out(false)];
        }
        foreach (['overview', 'learners', 'questions'] as $screen) {
            $data['tabs'][] = ['label' => self::text($screen), 'url' => self::url($filters,
                ['screen' => $screen, 'learner' => 0, 'attempt' => 0, 'page' => 0, 'question' => '']),
                'current' => $filters['screen'] === $screen];
        }
        $data['groups'] = [];
        foreach ($model['groups'] as $group) {
            $data['groups'][] = ['id' => $group->id, 'name' => format_string($group->name),
                'selected' => $filters['group'] === (int)$group->id];
        }
        $data['hasgroups'] = !empty($data['groups']);
        $data['peoplefilters'] = in_array($filters['screen'], ['overview', 'learners'], true);
        $data['filterbar'] = $data['peoplefilters'] || $data['hasgroups'];
        $data['states'] = [];
        foreach (['', 'completed', 'inprogress', 'notstarted', 'needshelp', 'unknown'] as $state) {
            $data['states'][] = ['value' => $state, 'label' => self::text($state ?: 'allstatuses'),
                'selected' => $state === $filters['state']];
        }
        $counts = ['completed' => 0, 'inprogress' => 0, 'notstarted' => 0, 'unknown' => 0];
        $rows = [];
        foreach ($people as $person) {
            $needshelp = $person['percent'] !== null && $person['grading'] !== 'completion' && $person['percent'] < $threshold;
            $status = in_array($person['status'], ['completed', 'notstarted', 'unknown']) ? $person['status'] : 'inprogress';
            $counts[$status]++;
            if ($filters['state'] && ($filters['state'] === 'needshelp' ? !$needshelp : $status !== $filters['state'])) {
                continue;
            }
            if ($filters['search'] !== '' && mb_stripos($person['name'], $filters['search']) === false) {
                continue;
            }
            if ($filters['question'] && !in_array($person['id'], $model['questions'][$filters['question']]['review'] ?? [], true)) {
                continue;
            }
            $rows[] = ['name' => $person['name'], 'status' => self::text($status), 'statuscode' => $status,
                'needshelp' => $needshelp, 'score' => self::percent($person['percent']), 'scorewidth' => $person['percent'] ?? 0,
                'hasscore' => $person['percent'] !== null, 'time' => self::duration($person['ms']),
                'last' => $person['last'] ? userdate($person['last']) : '—',
                'url' => self::url($filters, ['screen' => 'learner', 'learner' => $person['id'], 'attempt' => 0, 'page' => 0])];
        }
        $data['rows'] = array_slice($rows, $filters['page'] * 50, 50);
        $data['paging'] = $this->output->paging_bar(count($rows), $filters['page'], 50,
            new \moodle_url('/mod/seledascorm/teacher.php', $filters));
        $data['empty'] = !$learning['started'] ? $this->state('noattempts') : '';
        $data['overview'] = $filters['screen'] === 'overview';
        $data['learners'] = $filters['screen'] === 'learners';
        $data['questionsscreen'] = $filters['screen'] === 'questions';
        $data['learner'] = $filters['screen'] === 'learner';
        $data['cards'] = [];
        foreach (['completed', 'inprogress', 'notstarted'] as $state) {
            $data['cards'][] = ['label' => self::text($state), 'value' => $counts[$state]];
        }
        $data['cards'][] = ['label' => self::text('averagescore'), 'value' => self::percent($learning['average'])];
        if ($data['overview']) {
            $data['charts'][] = $this->chart(self::text('status'), array_map([self::class, 'text'], array_keys($counts)),
                array_values($counts), 'pie');
            $data['charts'][] = $this->chart(self::text('distribution'), array_map(function($n) {
                return self::text('band' . $n);
            }, range(0, 4)), teacher_data::bins($people));
            $hardest = array_slice(array_filter($model['questions'], function($q) { return $q['accuracy'] !== null && $q['assessed'] >= 5; }), 0, 5);
            if ($hardest) {
                $data['charts'][] = $this->chart(self::text('hardest'), array_values(array_column($hardest, 'question')),
                    array_values(array_column($hardest, 'accuracy')), 'bar', true);
            }
        }
        $total = ['correct' => 0, 'incorrect' => 0, 'unanswered' => 0];
        $data['questions'] = [];
        foreach ($model['questions'] as $q) {
            foreach ($total as $key => $unused) {
                $total[$key] += $q[$key];
            }
            $data['questions'][] = ['question' => $q['question'], 'page' => $q['page'],
                'answerrate' => self::percent($q['answerrate']), 'assessed' => $q['assessed'], 'percent' => self::percent($q['accuracy']), 'width' => $q['accuracy'] ?? 0,
                'common' => $q['common'] ?? '—', 'share' => self::percent($q['share']), 'review' => count($q['review']),
                'url' => self::url($filters, ['screen' => 'learners', 'question' => $q['key'], 'page' => 0, 'search' => '', 'state' => ''])];
        }
        $data['questionpaging'] = $this->output->paging_bar(count($data['questions']), $filters['page'], 50,
            new \moodle_url('/mod/seledascorm/teacher.php', $filters));
        $data['questions'] = array_slice($data['questions'], $filters['page'] * 50, 50);
        $data['hasquestiondata'] = !empty($model['questions']);
        $data['answerstack'] = self::stack($total);
        $data['notracking'] = !$model['questions'] ? $this->state('notracking') : '';
        if ($data['learner']) {
            $data += $this->learner($model, $filters, $threshold);
        }
        return $this->render_from_template('mod_seledascorm/teacher_report', $data);
    }

    /** Labelled segments remain intelligible without colour. */
    private static function stack(array $counts): array {
        $total = array_sum($counts);
        $parts = [];
        foreach ($counts as $state => $count) {
            $parts[] = ['state' => $state, 'label' => self::text($state), 'count' => $count,
                'width' => $total ? 100 * $count / $total : 0];
        }
        return $parts;
    }

    /** Learner questions and page comparisons, scoped before entering this renderer. */
    private function learner(array $model, array $filters, int $threshold): array {
        $person = $model['person'];
        $attempt = $person['attempts'][$model['attempt']] ?? null;
        $data = ['personname' => $person['name'], 'personscore' => self::percent($attempt['percent'] ?? null),
            'reportedgrade' => self::percent($person['percent']),
            'gradelabel' => self::text(!empty($person['gradebook']) ? 'gradebook' : 'configuredgrade'),
            'ring' => $attempt['percent'] ?? 0, 'personstatus' => self::text($attempt['status'] ?? 'notstarted'),
            'personhelp' => $attempt && $attempt['percent'] !== null && $attempt['percent'] < $threshold,
            'classaverage' => self::percent($model['learning']['average']), 'attemptcount' => $person['attemptcount'],
            'persontime' => self::duration($attempt && $attempt['timeknown'] ? $attempt['ms'] : null),
            'personlast' => !empty($attempt['last']) ? userdate($attempt['last']) : '—', 'attempts' => [],
            'backurl' => self::url($filters, ['screen' => 'learners', 'learner' => 0, 'attempt' => 0, 'page' => 0]),
            'questionfilters' => [], 'pagegroups' => []];
        foreach ($person['attempts'] as $number => $unused) {
            $data['attempts'][] = ['number' => $number, 'selected' => $number === $model['attempt']];
        }
        $data['hasattempts'] = !empty($data['attempts']);
        foreach (['all', 'incorrect', 'unanswered'] as $state) {
            $data['questionfilters'][] = ['label' => self::text($state), 'current' => $filters['answer'] === $state,
                'url' => self::url($filters, ['answer' => $state, 'page' => 0])];
        }
        foreach ($model['pages'] as $scoid => $page) {
            if (empty($page->launch) || $page->seledascormtype !== 'sco') {
                continue;
            }
            $counts = ['correct' => 0, 'incorrect' => 0, 'unanswered' => 0];
            $rows = [];
            $averages = [];
            foreach ($model['answers'] as $key => $q) {
                if ($q['scoid'] !== (int)$scoid) {
                    continue;
                }
                $state = $q['state'];
                $mapped = $state === 'partial' ? 'incorrect' : $state;
                if (isset($counts[$mapped])) {
                    $counts[$mapped]++;
                }
                if (($model['questions'][$key]['accuracy'] ?? null) !== null) {
                    $averages[] = $model['questions'][$key]['accuracy'];
                }
                if ($filters['answer'] !== 'all' && $filters['answer'] !== $mapped) {
                    continue;
                }
                $rows[] = ['question' => $q['question'] === '' ? '—' : $q['question'], 'response' => $q['response'] === '' ? '—' : $q['response'],
                    'expected' => in_array($state, ['incorrect', 'partial', 'unanswered'], true) ? ($q['expected'] === '' ? '—' : $q['expected']) : '—',
                    'result' => self::text($state), 'state' => $state, 'icon' => $state === 'correct' ? '✓' :
                        ($state === 'incorrect' ? '✕' : '○')];
            }
            $average = $averages ? array_sum($averages) / count($averages) : null;
            $total = array_sum($counts);
            $data['pagegroups'][] = ['name' => $page->title, 'stack' => self::stack($counts), 'rows' => array_slice($rows, $filters['page'] * 50, 50),
                'hascounts' => $total > 0,
                'average' => self::percent($average), 'hasaverage' => $average !== null, 'marker' => $average ?? 0,
                'paging' => $this->output->paging_bar(count($rows), $filters['page'], 50,
                    new \moodle_url('/mod/seledascorm/teacher.php', $filters)),
                'time' => self::duration($attempt['pagetimems'][$scoid] ?? null),
                'status' => self::text($attempt['pagestate'][$scoid] ?? ($attempt ? 'unknown' : 'notstarted')),
                'weakness' => $total ? $counts['correct'] / $total : 1];
        }
        $weakest = null;
        foreach ($data['pagegroups'] as $i => $page) {
            if ($weakest === null || $page['weakness'] < $data['pagegroups'][$weakest]['weakness']) {
                $weakest = $i;
            }
        }
        if ($weakest !== null) {
            $data['pagegroups'][$weakest]['open'] = true;
        }
        return $data;
    }
}
