<?php
// This file is part of Moodle - https://moodle.org/
// SPDX-License-Identifier: GPL-3.0-or-later

namespace mod_seledascorm\local;

defined('MOODLE_INTERNAL') || die();

/** Native dashboard scope, caching and privacy tests on Moodle and IOMAD.
 * @covers \mod_seledascorm\local\summary_access
 * @covers \mod_seledascorm\local\summary_data
 * @covers \mod_seledascorm\local\summary_export
 */
final class summary_data_test extends \advanced_testcase {
    private function fixture(): array {
        global $DB, $CFG;
        require_once($CFG->libdir . '/adminlib.php');
        $this->resetAfterTest(true);
        $this->setAdminUser();
        $g = $this->getDataGenerator();
        $course = $g->create_course();
        $activity = $g->create_module('seledascorm', ['course' => $course->id, 'grademethod' => 1]);
        $sco = $DB->get_record('seledascorm_scoes', ['seledascorm' => $activity->id, 'seledascormtype' => 'sco'], '*', IGNORE_MULTIPLE);
        return [$g, $course, $activity, $sco];
    }

    private function filters(array $changes = []): array {
        return $changes + ['mode' => 'management', 'company' => 0, 'course' => 0, 'period' => 30,
            'start' => time() - 30 * DAYSECS, 'end' => time(), 'page' => 0, 'tab' => 'overview'];
    }

    private function track($activity, $sco, $user, string $status, string $score = '0'): void {
        global $DB;
        foreach (['cmi.core.lesson_status' => $status, 'cmi.core.score.raw' => $score,
                'x.start.time' => (string)(time() - 60)] as $element => $value) {
            $DB->insert_record('seledascorm_scoes_track', (object)['seledascormid' => $activity->id, 'scoid' => $sco->id,
                'userid' => $user->id, 'attempt' => 1, 'element' => $element, 'value' => $value, 'timemodified' => time()]);
        }
    }

    private function analyst($g, $course = null, bool $followup = false): object {
        $user = $g->create_user();
        $role = $g->create_role();
        $context = $course ? \context_course::instance($course->id) : \context_system::instance();
        assign_capability('mod/seledascorm:viewsummary', CAP_ALLOW, $role, $context->id);
        if ($followup) {
            assign_capability('mod/seledascorm:viewfollowup', CAP_ALLOW, $role, $context->id);
        }
        if ($course) {
            assign_capability('moodle/course:view', CAP_ALLOW, $role, $context->id);
            $g->enrol_user($user->id, $course->id, $role);
        } else {
            role_assign($role, $user->id, $context->id);
        }
        return $user;
    }

    public function test_management_has_no_named_or_teacher_permission(): void {
        [$g, $course] = $this->fixture();
        $user = $this->analyst($g);
        $this->setUser($user);
        $scope = summary_access::scope();
        $this->assertSame('management', $scope['mode']);
        $this->assertFalse($scope['followup']);
        $this->assertFalse(has_capability('mod/seledascorm:viewreport', \context_course::instance($course->id)));
        $this->expectException(\moodle_exception::class);
        summary_data::followup($scope, $this->filters());
    }

    public function test_unpermitted_user_cannot_load_course_data(): void {
        [$g] = $this->fixture();
        $this->setUser($g->create_user());
        $this->assertFalse(summary_access::can_open());
        $this->expectException(\moodle_exception::class);
        summary_data::load(summary_access::scope(), $this->filters());
    }

    public function test_standard_course_scope_and_followup_are_independent(): void {
        if (summary_access::iomad()) {
            $this->markTestSkipped('Course-only role policy is tested on standard Moodle; IOMAD uses company contexts.');
        }
        [$g, $course, $activity, $sco] = $this->fixture();
        $other = $g->create_course();
        $g->create_module('seledascorm', ['course' => $other->id]);
        $student = $g->create_user(['firstname' => 'Private', 'lastname' => 'Student']);
        $g->enrol_user($student->id, $course->id, 'student');
        $viewer = $this->analyst($g, $course);
        $this->setUser($viewer);
        $scope = summary_access::scope();
        $model = summary_data::load($scope, $this->filters());
        $this->assertSame('school', $scope['mode']);
        $this->assertCount(1, $model['courses']);
        $this->assertFalse($model['followup']);
        $this->assertStringNotContainsString('Private', json_encode($model));
        $this->expectException(\moodle_exception::class);
        summary_data::load($scope, $this->filters(['course' => (int)$other->id]));
    }

    public function test_cache_hit_invalidation_and_query_count(): void {
        global $DB;
        [$g, $course, $activity, $sco] = $this->fixture();
        $student = $g->create_user();
        $g->enrol_user($student->id, $course->id, 'student');
        $this->track($activity, $sco, $student, 'incomplete');
        $a = summary_access::catalogue(summary_access::scope())['activities'][$activity->id];
        summary_data::facts($a, true);
        $before = $DB->perf_get_queries();
        summary_data::facts($a);
        $warm = $DB->perf_get_queries() - $before;
        $this->assertGreaterThan(0, $warm, 'Warm facts must recheck live eligibility');
        $before = $DB->perf_get_queries();
        summary_data::facts($a, true);
        $small = $DB->perf_get_queries() - $before;
        $this->assertLessThan($small, $warm, 'Warm facts avoid the expensive tracking and grade reads');
        for ($i = 0; $i < 12; $i++) {
            $u = $g->create_user();
            $g->enrol_user($u->id, $course->id, 'student');
        }
        summary_data::facts($a, true);
        $before = $DB->perf_get_queries();
        $facts = summary_data::facts($a, true);
        $this->assertSame($small, $DB->perf_get_queries() - $before);
        $this->assertCount(13, $facts['people']);
        $before = $DB->perf_get_queries();
        summary_data::facts($a);
        $this->assertSame($warm, $DB->perf_get_queries() - $before, 'Eligibility reads do not grow with the cohort');
        $DB->set_field('seledascorm_scoes_track', 'value', 'completed', ['userid' => $student->id,
            'seledascormid' => $activity->id, 'element' => 'cmi.core.lesson_status']);
        $this->assertSame('inprogress', summary_data::state(summary_data::facts($a)['people'][$student->id], time())['status']);
        (new \mod_seledascorm\task\summary_cache())->execute();
        $this->assertSame('completed', summary_data::state(summary_data::facts($a)['people'][$student->id], time())['status']);
    }

    public function test_suppression_applies_to_parents_and_csv(): void {
        [$g, $course] = $this->fixture();
        $people = [];
        for ($i = 0; $i < 4; $i++) {
            $people[$i + 300] = ['states' => ['completed'], 'scores' => [95], 'active' => true,
                'dates' => [time() => true], 'completions' => [time() => true], 'enrolled' => 1];
        }
        $course = ['id' => 4, 'name' => '=Private course', 'company' => 5, 'companyname' => 'School',
            'people' => $people, 'activities' => [1 => ['id' => 1, 'name' => 'Activity', 'course' => 'Course',
                'companyname' => 'School', 'people' => $people]]];
        $model = summary_data::project([$course], 5, 0, time()) + ['minimum' => 5, 'iomad' => true];
        $this->assertNull($model['summary']['participants']);
        $this->assertNull($model['companies'][0]['completion']);
        $this->assertNull($model['activities'][0]['average']);
        $this->assertSame([], array_filter($model['weeks'], function($v) { return $v !== null; }));
        $csv = summary_export::rows($model, 'summary');
        $this->assertSame("'=Private course", $csv[0][1]);
        $this->assertSame('Under 5 learners', $csv[0][2]);
        $this->assertStringNotContainsString('95', json_encode($csv));
        $this->assertStringNotContainsString('300', json_encode($model));
    }

    public function test_historical_mutations_are_unknown_not_zero(): void {
        $p = ['attempts' => [1 => ['first' => 10, 'last' => 100, 'status' => 'completed', 'percent' => 0]]];
        $this->assertSame(['status' => 'unknown', 'score' => null], summary_data::state($p, 50));
        $this->assertSame(['status' => 'notstarted', 'score' => null], summary_data::state($p, 5));
        $this->assertSame(['status' => 'completed', 'score' => 0], summary_data::state($p, 100));
    }

    public function test_hidden_course_and_activity_permissions_are_independent(): void {
        global $DB;
        [$g, $course, $activity] = $this->fixture();
        $viewer = $g->create_user();
        $role = $g->create_role();
        $system = \context_system::instance();
        assign_capability('mod/seledascorm:viewsummary', CAP_ALLOW, $role, $system->id);
        role_assign($role, $viewer->id, $system->id);
        $DB->set_field('course_modules', 'visible', 0, ['id' => $activity->cmid]);
        rebuild_course_cache($course->id, true);
        $this->setUser($viewer);
        $scope = summary_access::scope();
        $this->assertSame([], summary_access::catalogue($scope)['activities']);
        assign_capability('moodle/course:viewhiddenactivities', CAP_ALLOW, $role, $system->id);
        accesslib_clear_all_caches_for_unit_testing();
        $this->assertArrayHasKey($activity->id, summary_access::catalogue($scope)['activities']);
        $DB->set_field('course', 'visible', 0, ['id' => $course->id]);
        rebuild_course_cache($course->id, true);
        $this->assertSame([], summary_access::catalogue($scope)['activities']);
    }

    public function test_live_followup_honours_completion_and_groups(): void {
        if (summary_access::iomad()) {
            $this->markTestSkipped('Company follow-up uses the separate IOMAD fixture.');
        }
        [$g, $course, $activity, $sco] = $this->fixture();
        $first = $g->create_user(['firstname' => 'Visible', 'lastname' => 'Learner']);
        $second = $g->create_user(['firstname' => 'Hidden', 'lastname' => 'Learner']);
        foreach ([$first, $second] as $u) {
            $g->enrol_user($u->id, $course->id, 'student');
        }
        $group = $g->create_group(['courseid' => $course->id]);
        $g->create_group_member(['groupid' => $group->id, 'userid' => $first->id]);
        $viewer = $this->analyst($g, $course, true);
        $g->create_group_member(['groupid' => $group->id, 'userid' => $viewer->id]);
        $DB = $GLOBALS['DB'];
        $DB->set_field('course_modules', 'groupmode', SEPARATEGROUPS, ['id' => $activity->cmid]);
        rebuild_course_cache($course->id, true);
        $this->setUser($viewer);
        $scope = summary_access::scope();
        $rows = summary_data::followup($scope, $this->filters());
        $this->assertCount(1, $rows);
        $this->assertSame('Visible Learner', $rows[0]['name']);
        $this->assertSame($group->name, $rows[0]['class']);
        $this->setAdminUser();
        $this->track($activity, $sco, $first, 'completed');
        $this->setUser($viewer);
        $this->assertSame([], summary_data::followup($scope, $this->filters()));
    }

    /** Real IOMAD tables and company context; standard Moodle explicitly skips this case. */
    public function test_iomad_company_scope_shared_courses_and_session_tampering(): void {
        global $DB, $SESSION;
        if (!summary_access::iomad()) {
            $this->markTestSkipped('IOMAD integration runs in the IOMAD matrix job.');
        }
        [$g, $course, $activity] = $this->fixture();
        $other = $g->create_course();
        $otheractivity = $g->create_module('seledascorm', ['course' => $other->id]);
        $companies = [];
        foreach (['One', 'Two'] as $name) {
            $companies[] = $DB->insert_record('company', (object)['name' => $name, 'shortname' => $name,
                'city' => '', 'country' => 'KE', 'theme' => '', 'category' => 0]);
        }
        $DB->insert_record('company_course', (object)['companyid' => $companies[0], 'courseid' => $course->id, 'departmentid' => 0]);
        $DB->insert_record('company_course', (object)['companyid' => $companies[1], 'courseid' => $other->id, 'departmentid' => 0]);
        $manager = $g->create_user();
        $role = $g->create_role();
        $companycontext = \core\context\company::instance($companies[0]);
        (new report_audience_setting('school'))->write_setting([$role]);
        role_assign($role, $manager->id, $companycontext->id);
        $DB->insert_record('company_users', (object)['companyid' => $companies[0], 'userid' => $manager->id,
            'departmentid' => 0, 'managertype' => 1, 'suspended' => 0]);
        $this->setUser($manager);
        $SESSION->currenteditingcompany = $companies[0];
        $scope = summary_access::scope();
        $this->assertSame('school', $scope['mode']);
        $items = summary_access::catalogue($scope)['activities'];
        $this->assertArrayHasKey($activity->id, $items);
        $this->assertArrayNotHasKey($otheractivity->id, $items);
        $this->assertSame([$companies[0]], array_keys(summary_access::catalogue($scope)['companies']));
        $this->setAdminUser();
        $SESSION->currenteditingcompany = 0;
        $inside = $g->create_user(['firstname' => 'Inside', 'lastname' => 'Company']);
        $outside = $g->create_user(['firstname' => 'Outside', 'lastname' => 'Company']);
        foreach ([$inside, $outside] as $u) {
            $g->enrol_user($u->id, $course->id, 'student');
        }
        foreach ([$inside->id => $companies[0], $outside->id => $companies[1]] as $userid => $companyid) {
            $DB->insert_record('company_users', (object)['companyid' => $companyid, 'userid' => $userid,
                'departmentid' => 0, 'managertype' => 0, 'suspended' => 0]);
        }
        $this->setUser($manager);
        $SESSION->currenteditingcompany = $companies[0];
        $facts = summary_data::facts($items[$activity->id], true);
        $this->assertArrayHasKey($inside->id, $facts['people']);
        $this->assertArrayNotHasKey($outside->id, $facts['people']);
        $rows = summary_data::followup($scope, $this->filters());
        $this->assertCount(1, $rows);
        $this->assertSame('Inside Company', $rows[0]['name']);
        // Even a global grant inherited by a company manager cannot switch audiences.
        role_assign($role, $manager->id, \context_system::instance()->id);
        assign_capability('mod/seledascorm:viewsummary', CAP_ALLOW, $role, \context_system::instance()->id);
        $this->setAdminUser();
        (new report_audience_setting('management'))->write_setting([$role]);
        $this->setUser($manager);
        accesslib_clear_all_caches_for_unit_testing();
        try {
            summary_access::scope('management');
            $this->fail('Company manager escalated to management');
        } catch (\moodle_exception $expected) {
            $this->assertSame('nopermissiontoshow', $expected->errorcode);
        }
        $DB->set_field('company_users', 'suspended', 1, ['userid' => $manager->id]);
        try {
            summary_access::scope();
            $this->fail('Suspended manager escalated after losing active membership');
        } catch (\moodle_exception $expected) {
            $this->assertSame('nopermissiontoshow', $expected->errorcode);
        }
        $DB->set_field('company_users', 'suspended', 0, ['userid' => $manager->id]);
        $DB->set_field('company', 'suspended', 1, ['id' => $companies[0]]);
        try {
            summary_access::scope();
            $this->fail('Suspended company remained accessible');
        } catch (\moodle_exception $expected) {
            $this->assertSame('nopermissiontoshow', $expected->errorcode);
        }
        $DB->set_field('company', 'suspended', 0, ['id' => $companies[0]]);
        $DB->insert_record('company_course', (object)['companyid' => $companies[1], 'courseid' => $course->id, 'departmentid' => 0]);
        $this->assertSame([], summary_access::catalogue($scope)['activities']);
        $SESSION->currenteditingcompany = $companies[1];
        $this->expectException(\moodle_exception::class);
        summary_access::scope();
    }

    public function test_iomad_company_directory_includes_empty_companies_and_excludes_suspended(): void {
        global $DB;
        if (!summary_access::iomad()) {
            $this->markTestSkipped('IOMAD company directory.');
        }
        [$g, $course, $activity] = $this->fixture();
        $ids = [];
        foreach (['Empty school', 'Another empty school', 'Suspended school'] as $index => $name) {
            $ids[] = $DB->insert_record('company', (object)['name' => $name, 'shortname' => 'dir' . $index,
                'city' => '', 'country' => 'KE', 'theme' => '', 'category' => 0, 'suspended' => $index === 2 ? 1 : 0]);
        }
        $scope = summary_access::scope();
        $catalogue = summary_access::catalogue($scope);
        $this->assertArrayHasKey($ids[0], $catalogue['companies']);
        $this->assertArrayHasKey($ids[1], $catalogue['companies']);
        $this->assertArrayNotHasKey($ids[2], $catalogue['companies']);
        $model = summary_data::load($scope, $this->filters(['company' => $ids[0]]));
        $this->assertCount(1, $model['companies']);
        $this->assertSame('Empty school', $model['companies'][0]['name']);
        $this->assertNull($model['companies'][0]['completion']);
        $this->assertNull($model['companies'][0]['participants']);
        $GLOBALS['PAGE']->set_context(\context_system::instance());
        $renderer = $GLOBALS['PAGE']->get_renderer('mod_seledascorm', 'summary');
        $html = $renderer->report($model, $scope, $this->filters(['company' => $ids[0], 'tab' => 'schools']), []);
        $this->assertStringContainsString('Empty school', $html);
        $this->assertStringContainsString('Another empty school', $html);
        $this->assertStringNotContainsString('Suspended school', $html);
        $this->expectException(\moodle_exception::class);
        summary_data::load($scope, $this->filters(['company' => $ids[2]]));
    }
}
