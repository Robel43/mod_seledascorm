<?php
// This file is part of Moodle - https://moodle.org/
// SPDX-License-Identifier: GPL-3.0-or-later

namespace mod_seledascorm\local;

defined('MOODLE_INTERNAL') || die();
require_once(__DIR__ . '/../../report/timhirt_reporting.php');

/** Designer projection, permission and privacy regressions.
 * @covers \mod_seledascorm\local\designer_data
 * @covers \mod_seledascorm\local\designer_export
 * @covers \mod_seledascorm\local\designer_rules
 */
final class designer_data_test extends \advanced_testcase {
    private function fixture(): array {
        global $DB;
        $this->resetAfterTest(true);
        $this->setAdminUser();
        $g = $this->getDataGenerator();
        $course = $g->create_course();
        $activity = $g->create_module('seledascorm', ['course' => $course->id]);
        $context = \context_module::instance($activity->cmid);
        $role = $g->create_role();
        assign_capability('mod/seledascorm:viewdesignanalytics', CAP_ALLOW, $role, $context->id);
        assign_capability('moodle/course:view', CAP_ALLOW, $role, \context_course::instance($course->id)->id);
        $designer = $g->create_user();
        $g->enrol_user($designer->id, $course->id, $role);
        $sco = $DB->get_record('seledascorm_scoes', ['seledascorm' => $activity->id, 'seledascormtype' => 'sco'], '*', IGNORE_MULTIPLE);
        $cm = get_fast_modinfo($course)->get_cm($activity->cmid);
        return [$g, $activity, $cm, $sco, $designer, $role, $course];
    }

    private function records(int $id = 72, int $attempt = 1): array {
        $catalogue = ['q-r1' => ['prompt' => 'What is 2 + 2?', 'type' => 'choice', 'block' => 'Quiz',
            'options' => ['a' => '4', 'b' => '3'], 'tracking' => ['mode' => 'graded']]];
        $values = [timhirt_reporting::SNAPSHOT => json_encode($catalogue), 'cmi.core.lesson_status' => 'completed',
            'cmi.core.score.raw' => '0', 'cmi.core.student_name' => 'PRIVATE-NAME',
            'cmi.learner_id' => 'PRIVATE-USERNAME', 'cmi.suspend_data' => 'PRIVATE-EMAIL',
            'cmi.interactions_0.id' => 'q-r1-a1', 'cmi.interactions_0.student_response' => 'b',
            'cmi.interactions_0.result' => 'wrong', 'cmi.interactions_0.correct_responses_0.pattern' => 'a',
            'cmi.interactions_1.id' => 'q-r1-a2', 'cmi.interactions_1.student_response' => 'a',
            'cmi.interactions_1.result' => 'correct', 'cmi.interactions_1.correct_responses_0.pattern' => 'a',
            'cmi.interactions_1.latency' => 'PT5S'];
        $out = [];
        foreach ($values as $element => $value) {
            $out[] = (object)['userid' => $id, 'attempt' => $attempt, 'scoid' => 1, 'element' => $element,
                'value' => $value, 'timemodified' => 1234567890, 'firstname' => 'PRIVATE-FIRST', 'email' => 'PRIVATE-EMAIL'];
        }
        return $out;
    }

    public function test_shared_entry_discovers_only_permitted_designer_activities(): void {
        [$g, $activity, $cm, $sco, $designer] = $this->fixture();
        $othercourse = $g->create_course();
        $g->create_module('seledascorm', ['course' => $othercourse->id]);
        $this->setUser($designer);
        $this->assertFalse(reporting_dashboard::can_open());
        $this->assertTrue(reporting_dashboard::can_open('mod/seledascorm:viewdesignanalytics'));
        $this->assertSame([], reporting_dashboard::catalogue()['items']);
        $items = reporting_dashboard::catalogue('', 0, 30, 0, 'mod/seledascorm:viewdesignanalytics')['items'];
        $this->assertSame([(int)$activity->cmid], array_map('intval', array_column($items, 'id')));
        $this->assertFalse(has_capability('mod/seledascorm:viewreport', $cm->context));
    }

    private function pages(): array {
        return [1 => (object)['title' => 'Page one', 'seledascormtype' => 'sco', 'launch' => 'index.html']];
    }

    public function test_codes_are_stable_activity_scoped_and_unique(): void {
        $codes = designer_data::codes(range(1, 1000), 12, 'private-site-key');
        $this->assertCount(1000, array_unique($codes));
        $this->assertSame($codes, designer_data::codes(array_reverse(range(1, 1000)), 12, 'private-site-key'));
        $this->assertNotSame($codes[1], designer_data::codes([1], 13, 'private-site-key')[1]);
        $this->assertNotSame($codes[1], designer_data::codes([1], 12, 'different-key')[1]);
        $this->assertMatchesRegularExpression('/^[A-F0-9]{5,6}$/', $codes[1]);
    }

    public function test_collision_extends_every_code(): void {
        $digest = function($message) { return 'ABCDE' . (str_ends_with($message, ':1') ? 'A' : 'B') . str_repeat('F', 58); };
        $codes = designer_data::codes([1, 2], 3, 'key', $digest);
        $this->assertSame([1 => 'ABCDEA', 2 => 'ABCDEB'], $codes);
    }

    public function test_projection_and_exports_contain_no_account_identity(): void {
        $model = designer_data::project($this->records(), $this->pages(), [], [72 => 'ABCDE'], true);
        $encoded = json_encode($model);
        $this->assertStringNotContainsString('PRIVATE-', $encoded);
        foreach (['userid', 'firstname', 'email', 'username', 'idnumber', 'session', 'suspend_data', 'learner_id'] as $field) {
            $this->assertStringNotContainsString('"' . $field . '"', $encoded);
        }
        $this->assertSame(['ABCDE'], $model['codes']);
        $this->assertNotEmpty($model['raw']);
        foreach (['summary', 'detail', 'events'] as $kind) {
            $rows = designer_export::rows($model, $kind);
            $this->assertNotEmpty($rows);
            $this->assertStringNotContainsString('PRIVATE-', json_encode($rows));
            $this->assertSame('ABCDE', $rows[0][0]);
        }
    }

    public function test_first_try_retry_missing_time_and_zero(): void {
        $model = designer_data::project($this->records(), $this->pages(), [], [72 => 'ABCDE'], false);
        $q = reset($model['questions']);
        $this->assertSame(100.0, $q['accuracy']);
        $this->assertSame(0.0, $q['first']);
        $this->assertSame(100.0, $q['retry']);
        $this->assertNull($q['rows'][0]['ms']);
        $this->assertSame(5000.0, $q['rows'][1]['ms']);
        $this->assertSame(5000.0, $q['ms']);
        $this->assertContains('lowfirst', $q['flags']);
        $this->assertSame([], $model['raw']);
        $this->assertSame([], $model['events']);
        $this->assertNull(designer_data::latency('invalid'));
        $this->assertSame(0.0, designer_data::latency('00:00:00'));
    }

    public function test_latest_attempt_and_completion_by_attempt(): void {
        $first = $this->records(72, 1);
        $second = $this->records(72, 2);
        foreach ($second as $record) {
            if ($record->element === 'cmi.interactions_1.result') {
                $record->value = 'wrong';
            }
        }
        $model = designer_data::project(array_merge($first, $second), $this->pages(), [], [72 => 'ABCDE'], false);
        $q = reset($model['questions']);
        $this->assertSame(0.0, $q['accuracy']);
        $this->assertCount(2, $q['rows']);
        $this->assertSame(2, $q['rows'][0]['attempt']);
        $this->assertSame(1, $model['attempts'][1]['completed']);
        $this->assertSame(1, $model['attempts'][2]['completed']);
        $this->assertSame(1, $model['flow'][0]['reached']);
    }

    public function test_saved_third_try_is_not_relabelled_as_a_first_try(): void {
        $records = array_values(array_filter($this->records(), function($r) {
            return strpos($r->element, 'cmi.interactions_0.') !== 0;
        }));
        foreach ($records as $record) {
            if ($record->element === 'cmi.interactions_1.id') {
                $record->value = 'q-r1-a3';
            }
        }
        $model = designer_data::project($records, $this->pages(), [], [72 => 'ABCDE'], false);
        $q = reset($model['questions']);
        $this->assertSame(3, $q['rows'][0]['try']);
        $this->assertNull($q['first']);
        $this->assertSame(100.0, $q['retry']);
    }

    public function test_neutral_writing_does_not_become_incorrect(): void {
        $record = (object)['userid' => 72, 'attempt' => 1, 'scoid' => 1, 'element' => seleda_usage::PREFIX . 'x',
            'value' => json_encode(['v' => 1, 'id' => 'writing', 'title' => 'Writing', 'type' => 'text',
                'ms' => 0, 'visits' => 1, 'events' => [['action' => 'answer', 'label' => 'Write a sentence',
                    'value' => '=FORMULA', 'result' => 'neutral', 'at' => 0, 'n' => 1]]])];
        $model = designer_data::project([$record], $this->pages(), [], [72 => 'ABCDE'], false);
        $q = reset($model['questions']);
        $this->assertNull($q['accuracy']);
        $this->assertNull($q['first']);
        $this->assertNull($q['ms']);
        $this->assertSame([], $q['flags']);
        $rows = designer_export::rows($model, 'detail');
        $this->assertSame("'=FORMULA", $rows[0][5]);
    }

    public function test_designer_does_not_gain_teacher_or_technical_permission(): void {
        [$g, $activity, $cm, $sco, $designer] = $this->fixture();
        $this->setUser($designer);
        $this->assertFalse(has_capability('mod/seledascorm:viewreport', $cm->context));
        $this->assertFalse(has_capability('mod/seledascorm:viewtechnical', $cm->context));
        $this->assertSame(0, designer_data::load($activity, $cm)['participants']);
        $this->expectException(\required_capability_exception::class);
        designer_data::load($activity, $cm, true);
    }

    public function test_teacher_cannot_load_designer_data(): void {
        [$g, $activity, $cm, $sco, $designer, $role, $course] = $this->fixture();
        $teacher = $g->create_user();
        $g->enrol_user($teacher->id, $course->id, 'editingteacher');
        $this->setUser($teacher);
        $this->expectException(\required_capability_exception::class);
        designer_data::load($activity, $cm);
    }

    public function test_technical_grant_does_not_grant_named_reports_or_other_activities(): void {
        [$g, $activity, $cm, $sco, $designer, $role, $course] = $this->fixture();
        assign_capability('mod/seledascorm:viewtechnical', CAP_ALLOW, $role, $cm->context->id);
        $other = $g->create_module('seledascorm', ['course' => $course->id]);
        $othercm = get_fast_modinfo($course)->get_cm($other->cmid);
        $this->setUser($designer);
        $this->assertFalse(has_capability('mod/seledascorm:viewreport', $cm->context));
        $this->assertSame(0, designer_data::load($activity, $cm, true)['participants']);
        $this->assertFalse(report_access::technical($cm->context));
        $this->expectException(\required_capability_exception::class);
        designer_data::load($other, $othercm);
    }

    public function test_unanswered_and_not_attempted_reach_remain_distinct(): void {
        $records = $this->records();
        $metadata = json_decode($records[0]->value, true);
        $metadata['unanswered-r1'] = $metadata['q-r1'];
        $metadata['unanswered-r1']['prompt'] = 'Never answered';
        $records[0]->value = json_encode($metadata);
        $pages = $this->pages();
        $pages[2] = (object)['title' => 'Page two'];
        $records[] = (object)['userid' => 72, 'attempt' => 1, 'scoid' => 2,
            'element' => 'cmi.core.lesson_status', 'value' => 'not attempted'];
        $model = designer_data::project($records, $pages, [], [72 => 'ABCDE'], false);
        $q = array_values(array_filter($model['questions'], function($q) { return $q['question'] === 'Never answered'; }))[0];
        $this->assertSame(0.0, $q['accuracy']);
        $this->assertNull($q['first']);
        $this->assertContains('oftenskipped', $q['flags']);
        $this->assertSame(0, $model['flow'][1]['reached']);
        $this->assertTrue($model['flow'][1]['warning']);
        $this->assertSame(0, $model['attempts'][1]['completed']);
    }

    public function test_query_count_is_independent_of_learner_count(): void {
        global $DB;
        [$g, $activity, $cm, $sco, $designer, $role, $course] = $this->fixture();
        $add = function() use ($DB, $g, $course, $activity, $sco) {
            $user = $g->create_user();
            $g->enrol_user($user->id, $course->id, 'student');
            foreach ($this->records($user->id) as $record) {
                unset($record->firstname, $record->email);
                $record->scoid = $sco->id;
                $record->seledascormid = $activity->id;
                $DB->insert_record('seledascorm_scoes_track', $record);
            }
        };
        $add();
        $this->setUser($designer);
        designer_data::load($activity, $cm);
        $before = $DB->perf_get_queries();
        designer_data::load($activity, $cm);
        $small = $DB->perf_get_queries() - $before;
        $this->setAdminUser();
        for ($i = 0; $i < 15; $i++) {
            $add();
        }
        $this->setUser($designer);
        designer_data::load($activity, $cm);
        $before = $DB->perf_get_queries();
        $model = designer_data::load($activity, $cm);
        $large = $DB->perf_get_queries() - $before;
        $this->assertSame($small, $large);
        $this->assertSame(16, $model['participants']);
    }

    public function test_question_navigation_and_answer_pagination_are_independent(): void {
        global $PAGE;
        [$g, $activity, $cm] = $this->fixture();
        $model = designer_data::project($this->records(), $this->pages(), [], [72 => 'ABCDE'], false);
        $base = reset($model['questions']);
        $answer = $base['rows'][0];
        $base['rows'] = [];
        for ($i = 1; $i <= 61; $i++) {
            $base['rows'][] = ['try' => $i] + $answer;
        }
        $model['questions'] = [];
        for ($i = 0; $i < 55; $i++) {
            $key = 'q' . $i;
            $model['questions'][$key] = ['key' => $key, 'question' => 'Question ' . $i] + $base;
        }
        $PAGE->set_context($cm->context);
        $PAGE->set_url('/mod/seledascorm/designer.php', ['id' => $cm->id]);
        $renderer = $PAGE->get_renderer('mod_seledascorm', 'designer');
        $html = $renderer->report($model, ['id' => $cm->id, 'screen' => 'detail', 'question' => 'q54',
            'page' => 1, 'questionpage' => -1], 'Activity', false, false, $activity);
        $dom = new \DOMDocument();
        @$dom->loadHTML('<?xml encoding="UTF-8">' . $html);
        $xpath = new \DOMXPath($dom);
        // The question menu's pager also marks its current page. Count question links only.
        $selected = $xpath->query('//aside/a[@aria-current="page"]');
        $this->assertSame(1, $selected->length);
        $this->assertStringContainsString('Question 54', $selected->item(0)->textContent);
        $this->assertSame(11, $xpath->query('//table[contains(@class,"tr-table")]/tbody/tr')->length);
        $this->assertStringContainsString('questionpage=', $html);
    }
}
