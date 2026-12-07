<?php
// SPDX-License-Identifier: GPL-3.0-or-later
namespace mod_seledascorm\local;
defined('MOODLE_INTERNAL') || die();

/** Real eligibility, gradebook and report definition regressions. */
final class report_accuracy_test extends \advanced_testcase {
    public function test_all_audiences_share_current_eligibility_and_cached_roster_is_live(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->setAdminUser();
        $g = $this->getDataGenerator();
        $course = $g->create_course();
        $a = $g->create_module('seledascorm', ['course' => $course->id, 'grademethod' => 1]);
        $sco = $DB->get_record('seledascorm_scoes', ['seledascorm' => $a->id, 'seledascormtype' => 'sco'], '*', IGNORE_MULTIPLE);
        $users = [];
        foreach (['active', 'notstarted', 'suspended', 'expired', 'future', 'unenrolled'] as $kind) {
            $u = $g->create_user(['suspended' => $kind === 'suspended' ? 1 : 0]);
            $users[$kind] = $u;
            if ($kind !== 'unenrolled') $g->enrol_user($u->id, $course->id, 'student');
            if (in_array($kind, ['expired', 'future'])) {
                $DB->set_field('user_enrolments', $kind === 'expired' ? 'timeend' : 'timestart',
                    time() + ($kind === 'expired' ? -60 : 3600), ['userid' => $u->id]);
            }
            if ($kind !== 'notstarted') $DB->insert_record('seledascorm_scoes_track', (object)[
                'userid' => $u->id, 'seledascormid' => $a->id, 'scoid' => $sco->id, 'attempt' => 1,
                'element' => 'cmi.core.lesson_status', 'value' => 'completed', 'timemodified' => time()]);
        }
        $cm = get_fast_modinfo($course)->get_cm($a->cmid);
        $teacher = teacher_data::load($a, $cm);
        $designer = designer_data::load($a, $cm);
        $activity = (object)(array)$a;
        $activity->cm = $cm; $activity->company = 0;
        $facts = summary_data::facts($activity, true);
        $ids = array_keys($teacher['learning']['learners']); sort($ids);
        $expected = [$users['active']->id, $users['notstarted']->id]; sort($expected);
        $this->assertEquals($expected, $ids);
        $this->assertSame(2, $designer['participants']);
        $this->assertEquals($expected, array_keys($facts['people']));
        $DB->set_field('user_enrolments', 'status', ENROL_USER_SUSPENDED, ['userid' => $users['active']->id]);
        $cached = summary_data::facts($activity);
        $this->assertArrayNotHasKey($users['active']->id, $cached['people']);
        $this->assertArrayHasKey($users['notstarted']->id, $cached['people']);
        $this->assertEquals(5, $DB->count_records('seledascorm_scoes_track', ['seledascormid' => $a->id]), 'History stays stored');
    }

    public function test_saved_gradebook_override_wins_without_changing_attempt_progress(): void {
        global $DB;
        $this->resetAfterTest(true); $this->setAdminUser();
        $g = $this->getDataGenerator(); $course = $g->create_course();
        $a = $g->create_module('seledascorm', ['course' => $course->id, 'grademethod' => 1]);
        $u = $g->create_user(); $g->enrol_user($u->id, $course->id, 'student');
        $item = $DB->get_record('grade_items', ['itemmodule' => 'seledascorm', 'iteminstance' => $a->id], '*', MUST_EXIST);
        $DB->insert_record('grade_grades', (object)['itemid' => $item->id, 'userid' => $u->id,
            'rawgrademax' => 100, 'rawgrademin' => 0, 'finalgrade' => 73, 'overridden' => time(), 'timemodified' => time()]);
        $learning = ['learners' => [$u->id => ['percent' => 95, 'latestpercent' => 20, 'latest' => 2]], 'average' => 95];
        $reported = report_grading::apply($learning, $a);
        $this->assertEquals(73, $reported['average']);
        $this->assertEquals(20, $reported['learners'][$u->id]['latestpercent']);
        $this->assertTrue($reported['learners'][$u->id]['gradebook']);
        $DB->set_field('grade_grades', 'finalgrade', null, ['itemid' => $item->id, 'userid' => $u->id]);
        $this->assertNull(report_grading::apply($learning, $a)['average']);
        $DB->set_field('grade_grades', 'finalgrade', 0, ['itemid' => $item->id, 'userid' => $u->id]);
        $DB->set_field('grade_grades', 'overridden', 0, ['itemid' => $item->id, 'userid' => $u->id]);
        $learning['learners'][$u->id]['latest'] = 0;
        $this->assertNull(report_grading::apply($learning, $a)['average'], 'An unstarted auto-zero is not an assessed grade');
    }

    public function test_attempt_rules_preserve_missing_and_zero(): void {
        $attempts = [1 => ['percent' => 80.0, 'status' => 'completed'],
            2 => ['percent' => 0.0, 'status' => 'completed'], 3 => ['percent' => 95.0, 'status' => 'inprogress']];
        foreach (['0' => 95.0, '1' => 58.0, '2' => 80.0, '3' => 0.0] as $rule => $expected) {
            $this->assertSame($expected, report_grading::select($attempts, (object)['grademethod' => 1, 'whatgrade' => $rule]));
        }
        $this->assertNull(report_grading::select([1 => ['percent' => null, 'status' => 'inprogress']],
            (object)['grademethod' => 1]));
        $this->assertEquals(22, report_grading::select(
            [1 => ['percent' => 20.0], 2 => ['percent' => 22.0]],
            (object)['grademethod' => 1, 'whatgrade' => 1, 'maxgrade' => 50]),
            'Round the average in Moodle raw-grade units before converting to percent');
    }

    public function test_not_started_and_unreached_questions_do_not_depress_accuracy(): void {
        $def = ['key' => 'q', 'scoid' => 7, 'question' => 'Question', 'page' => 'Page',
            'response' => '', 'expected' => 'Yes', 'credit' => null, 'submitted' => false, 'assessable' => true];
        $answers = []; $learners = [];
        for ($id = 1; $id <= 18; $id++) {
            $answers[$id]['q'] = array_replace($def, ['response' => 'Yes', 'credit' => 1, 'submitted' => true]);
        }
        $q = teacher_data::aggregate(['q' => $def], $answers, range(1, 32))['q'];
        $this->assertEquals(100, $q['accuracy']);
        $this->assertSame(18, $q['assessed']);
        $this->assertSame([], $q['review']);
        $learners[19] = ['latest' => 1, 'attempts' => [1 => ['reached' => [7 => true]]]];
        $q = teacher_data::aggregate(['q' => $def], $answers, range(1, 32), $learners)['q'];
        $this->assertEquals(100, $q['accuracy']);
        $this->assertEqualsWithDelta(100 * 18 / 19, $q['answerrate'], 0.001);
        $this->assertSame([19], $q['review']);
        $pages = [1 => (object)['title' => 'First', 'launch' => 'first.html'],
            2 => (object)['title' => 'Last', 'launch' => 'last.html']];
        $catalogue = [2 => ['late' => ['prompt' => 'Late question', 'tracking' => ['mode' => 'graded']]]];
        $record = (object)['userid' => 1, 'attempt' => 1, 'scoid' => 1, 'element' => 'x.start.time', 'value' => '100'];
        $designer = designer_data::project([$record], $pages, $catalogue, [1 => 'AAAAA', 2 => 'BBBBB'], false);
        $late = reset($designer['questions']);
        $this->assertNull($late['accuracy']);
        $this->assertNull($late['skipped']);
        $this->assertNotContains('oftenskipped', $late['flags']);
    }
}
