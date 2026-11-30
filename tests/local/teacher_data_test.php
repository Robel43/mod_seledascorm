<?php
// This file is part of Moodle - https://moodle.org/
// SPDX-License-Identifier: GPL-3.0-or-later

namespace mod_seledascorm\local;

defined('MOODLE_INTERNAL') || die();
require_once(__DIR__ . '/../../report/timhirt_reporting.php');

/** Native permission, group, latest-answer and query-count regression tests.
 * @covers \mod_seledascorm\local\teacher_data
 * @covers \mod_seledascorm\local\report_access
 */
final class teacher_data_test extends \advanced_testcase {
    /** Construct a real activity and course teacher. */
    private function fixture(): array {
        global $DB;
        $this->resetAfterTest(true);
        $this->setAdminUser();
        $g = $this->getDataGenerator();
        $course = $g->create_course();
        $activity = $g->create_module('seledascorm', ['course' => $course->id, 'grademethod' => 1]);
        $teacher = $g->create_user();
        $g->enrol_user($teacher->id, $course->id, 'editingteacher');
        $sco = $DB->get_record('seledascorm_scoes', ['seledascorm' => $activity->id, 'seledascormtype' => 'sco'], '*', IGNORE_MULTIPLE);
        return [$g, $course, $activity, $teacher, $sco];
    }

    /** Add readable native question results and progress to an attempt. */
    private function tracks($activity, $sco, $user, int $attempt, string $response, string $result, string $score): void {
        global $DB;
        $catalogue = ['q-r1' => ['prompt' => 'What is 2 + 2?', 'block' => 'Quiz', 'type' => 'choice',
            'options' => ['a' => '4', 'b' => '3'], 'tracking' => ['mode' => 'graded']]];
        $rows = [timhirt_reporting::SNAPSHOT => json_encode($catalogue), 'cmi.core.lesson_status' => 'incomplete',
            'cmi.core.score.raw' => $score, 'cmi.interactions_0.id' => 'q-r1', 'cmi.interactions_0.type' => 'choice',
            'cmi.interactions_0.student_response' => $response, 'cmi.interactions_0.result' => $result,
            'cmi.interactions_0.correct_responses_0.pattern' => 'a'];
        foreach ($rows as $element => $value) {
            $DB->insert_record('seledascorm_scoes_track', (object)['seledascormid' => $activity->id, 'scoid' => $sco->id,
                'userid' => $user->id, 'attempt' => $attempt, 'element' => $element, 'value' => $value, 'timemodified' => time()]);
        }
    }

    public function test_new_capabilities_have_no_role_defaults(): void {
        global $DB;
        [$g, $course, $activity, $teacher] = $this->fixture();
        $this->setUser($teacher);
        $context = \context_module::instance($activity->cmid);
        $this->assertTrue(has_capability('mod/seledascorm:viewreport', $context));
        foreach (['viewtechnical', 'viewdesignanalytics', 'viewsummary', 'viewfollowup'] as $cap) {
            $this->assertFalse(has_capability('mod/seledascorm:' . $cap, $context));
        }
        $this->assertFalse(report_access::technical($context));
        $role = $DB->get_record('role', ['shortname' => 'editingteacher']);
        assign_capability('mod/seledascorm:viewtechnical', CAP_ALLOW, $role->id, $context->id);
        accesslib_clear_all_caches_for_unit_testing();
        $this->assertTrue(report_access::technical($context));
    }

    public function test_latest_attempt_answers_and_true_zero_are_preserved(): void {
        global $DB;
        [$g, $course, $activity, $teacher, $sco] = $this->fixture();
        $student = $g->create_user();
        $g->enrol_user($student->id, $course->id, 'student');
        $this->tracks($activity, $sco, $student, 1, 'b', 'wrong', '0');
        $this->tracks($activity, $sco, $student, 2, 'a', 'correct', '80');
        $where = ['seledascormid' => $activity->id, 'userid' => $student->id, 'attempt' => 1];
        $catalogue = json_decode($DB->get_field('seledascorm_scoes_track', 'value',
            $where + ['element' => timhirt_reporting::SNAPSHOT]), true);
        $catalogue['q-old'] = $catalogue['q-r1'];
        $catalogue['q-old']['prompt'] = 'Original question wording';
        unset($catalogue['q-r1']);
        $DB->set_field('seledascorm_scoes_track', 'value', json_encode($catalogue),
            $where + ['element' => timhirt_reporting::SNAPSHOT]);
        $DB->set_field('seledascorm_scoes_track', 'value', 'q-old', $where + ['element' => 'cmi.interactions_0.id']);
        $this->setUser($teacher);
        [$record, $cm] = reporting_dashboard::activity($activity->cmid);
        $data = teacher_data::load($record, $cm, 0, $student->id);
        $this->assertSame(2, $data['attempt']);
        $q = reset($data['questions']);
        $this->assertSame('What is 2 + 2?', $q['question']);
        $this->assertSame(1, $q['correct']);
        $this->assertSame('4', reset($data['answers'])['response']);
        $old = teacher_data::load($record, $cm, 0, $student->id, 1);
        $this->assertSame('3', reset($old['answers'])['response']);
        $this->assertSame('Original question wording', reset($old['answers'])['question']);
        $this->assertSame(0.0, $old['person']['attempts'][1]['score']);
        $this->assertNull($data['learning']['learners'][$teacher->id]['percent']);
    }

    public function test_group_scope_and_guessed_learner_are_enforced(): void {
        global $DB;
        [$g, $course, $activity, $teacher, $sco] = $this->fixture();
        $DB->set_field('course_modules', 'groupmode', SEPARATEGROUPS, ['id' => $activity->cmid]);
        rebuild_course_cache($course->id, true);
        $role = $DB->get_record('role', ['shortname' => 'editingteacher']);
        assign_capability('moodle/site:accessallgroups', CAP_PREVENT, $role->id, \context_course::instance($course->id)->id);
        $group = $g->create_group(['courseid' => $course->id]);
        $g->create_group_member(['groupid' => $group->id, 'userid' => $teacher->id]);
        $outside = $g->create_user();
        $g->enrol_user($outside->id, $course->id, 'student');
        $this->tracks($activity, $sco, $outside, 1, 'a', 'correct', '80');
        $this->setUser($teacher);
        [$record, $cm] = reporting_dashboard::activity($activity->cmid);
        $data = teacher_data::load($record, $cm);
        $this->assertArrayNotHasKey($outside->id, $data['learning']['learners']);
        $this->expectException(\moodle_exception::class);
        teacher_data::load($record, $cm, 0, $outside->id);
    }

    public function test_student_and_designer_cannot_open_teacher_model(): void {
        [$g, $course, $activity, $teacher] = $this->fixture();
        $designer = $g->create_user();
        $g->enrol_user($designer->id, $course->id, 'student');
        $role = create_role('Design analyst', 'designanalyst', '');
        $context = \context_module::instance($activity->cmid);
        assign_capability('mod/seledascorm:viewdesignanalytics', CAP_ALLOW, $role, $context->id);
        role_assign($role, $designer->id, $context->id);
        $this->setUser($designer);
        $this->assertTrue(has_capability('mod/seledascorm:viewdesignanalytics', $context));
        $this->assertFalse(report_access::technical($context));
        $this->expectException(\required_capability_exception::class);
        teacher_data::load($activity, get_fast_modinfo($course)->get_cm($activity->cmid));
    }

    public function test_query_count_does_not_grow_with_class_size(): void {
        global $DB;
        [$g, $course, $activity, $teacher, $sco] = $this->fixture();
        $first = $g->create_user();
        $g->enrol_user($first->id, $course->id, 'student');
        $this->tracks($activity, $sco, $first, 1, 'a', 'correct', '80');
        $this->setUser($teacher);
        [$record, $cm] = reporting_dashboard::activity($activity->cmid);
        teacher_data::load($record, $cm);
        $before = $DB->perf_get_queries();
        teacher_data::load($record, $cm);
        $small = $DB->perf_get_queries() - $before;
        $this->setAdminUser();
        for ($i = 0; $i < 20; $i++) {
            $student = $g->create_user();
            $g->enrol_user($student->id, $course->id, 'student');
            $this->tracks($activity, $sco, $student, 1, 'b', 'wrong', '0');
        }
        $this->setUser($teacher);
        [$record, $cm] = reporting_dashboard::activity($activity->cmid);
        teacher_data::load($record, $cm);
        $before = $DB->perf_get_queries();
        $data = teacher_data::load($record, $cm);
        $large = $DB->perf_get_queries() - $before;
        $this->assertSame($small, $large);
        $this->assertCount(22, $data['learning']['learners']);
    }

    /**
     * Legacy external API compatibility classes require process isolation in Moodle 4.5.
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function test_teacher_cannot_use_raw_external_api_for_another_learner(): void {
        global $CFG;
        require_once($CFG->dirroot . '/mod/seledascorm/classes/external.php');
        [$g, $course, $activity, $teacher, $sco] = $this->fixture();
        $student = $g->create_user();
        $g->enrol_user($student->id, $course->id, 'student');
        $this->tracks($activity, $sco, $student, 1, 'a', 'correct', '80');
        $this->setUser($teacher);
        $this->expectException(\required_capability_exception::class);
        \mod_seledascorm_external::get_seledascorm_sco_tracks($sco->id, $student->id, 1);
    }

    public function test_all_teacher_templates_render_without_raw_data_or_technical_link(): void {
        global $PAGE;
        [$g, $course, $activity, $teacher, $sco] = $this->fixture();
        $student = $g->create_user();
        $g->enrol_user($student->id, $course->id, 'student');
        $this->tracks($activity, $sco, $student, 1, 'b', 'wrong', '0');
        $this->setUser($teacher);
        [$record, $cm] = reporting_dashboard::activity($activity->cmid);
        $PAGE->set_context($cm->context);
        $PAGE->set_url('/mod/seledascorm/teacher.php', ['id' => $cm->id]);
        $renderer = $PAGE->get_renderer('mod_seledascorm', 'teacher');
        $filters = ['id' => $cm->id, 'group' => 0, 'learner' => $student->id, 'attempt' => 1, 'state' => '',
            'search' => '', 'answer' => 'all', 'question' => '', 'page' => 0];
        $data = teacher_data::load($record, $cm, 0, $student->id, 1);
        foreach (['overview', 'learners', 'questions', 'learner'] as $screen) {
            $html = $renderer->report($data, $filters + ['screen' => $screen]);
            $this->assertStringContainsString('mod-seledascorm-report', $html);
            $this->assertStringNotContainsString('screen=technical', $html);
            $this->assertStringNotContainsString('cmi.interactions', $html);
            $this->assertStringNotContainsString('[[', $html);
        }
        $this->assertStringContainsString('What is 2 + 2?', $html);
        $this->assertStringContainsString('Incorrect', $html);
        $this->assertStringContainsString('0%', $html);
    }
}
