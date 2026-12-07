<?php
// This file is part of Moodle - https://moodle.org/
// SPDX-License-Identifier: GPL-3.0-or-later
// CI-only visual fixture. Never reachable over HTTP or run outside explicit CI.
define('CLI_SCRIPT', true);
if (getenv('SELEDA_REPORT_SCREENSHOTS') !== '1' || PHP_SAPI !== 'cli') {
    exit(1);
}
// Select the explicit disposable Moodle installation used by this CI job.
require(getenv('RUNNER_TEMP') . '/moodle/config.php');
require_once($CFG->libdir . '/testing/generator/lib.php');
require_once($CFG->libdir . '/adminlib.php');
require_once($CFG->dirroot . '/mod/seledascorm/report/timhirt_reporting.php');
\core\session\manager::set_user(get_admin());
// Disposable CI only: first-login tours must not obscure report navigation checks.
$DB->set_field('tool_usertours_tours', 'enabled', 0);
$g = new testing_data_generator();
$course = $g->create_course(['fullname' => 'Teacher report visual checks', 'shortname' => 'seleda-visual']);
$activity = $g->create_module('seledascorm', ['course' => $course->id, 'name' => 'Cells and organelles', 'grademethod' => 1]);
$sco = $DB->get_record('seledascorm_scoes', ['seledascorm' => $activity->id, 'seledascormtype' => 'sco'], '*', IGNORE_MULTIPLE);
$catalogue = [];
for ($i = 0; $i < 6; $i++) {
    $catalogue['q' . $i . '-r1'] = ['prompt' => ['Which organelle makes ATP?', 'What protects a cell?',
        'Name the energy molecule', 'Where does respiration happen?', 'Describe osmosis', 'Label the nucleus'][$i],
        'type' => 'choice', 'block' => 'Quiz', 'options' => ['a' => 'Mitochondrion', 'b' => 'Nucleus'],
        'tracking' => ['mode' => 'graded']];
}
$learner = 0;
foreach ([92, 58, 41, null] as $index => $score) {
    $user = $g->create_user(['firstname' => ['Hana', 'Dawit', 'Selam', 'No attempt'][$index], 'lastname' => 'Example']);
    $g->enrol_user($user->id, $course->id, 'student');
    if ($index === 2) {
        $learner = $user->id;
    }
    if ($score === null) {
        continue;
    }
    $data = ['cmi.core.lesson_status' => $index === 0 ? 'completed' : 'incomplete', 'cmi.core.score.raw' => $score,
        \mod_seledascorm\local\timhirt_reporting::SNAPSHOT => json_encode($catalogue),
        'seleda.usage.v1.a.' . str_repeat('a', 24) => json_encode(['v' => 1, 'id' => 'quiz', 'title' => 'Quiz',
            'type' => 'quiz', 'ms' => 1140000, 'visits' => 1])];
    for ($i = 0; $i < 6; $i++) {
        $correct = $index === 0 || $i < 2;
        foreach (['id' => 'q' . $i . '-r1', 'type' => 'choice', 'student_response' => $correct ? 'a' : 'b',
                'result' => $correct ? 'correct' : 'wrong', 'correct_responses_0.pattern' => 'a'] as $key => $value) {
            $data['cmi.interactions_' . $i . '.' . $key] = $value;
        }
    }
    foreach ($data as $element => $value) {
        $DB->insert_record('seledascorm_scoes_track', (object)['userid' => $user->id, 'seledascormid' => $activity->id,
            'scoid' => $sco->id, 'attempt' => 1, 'element' => $element, 'value' => (string)$value, 'timemodified' => time()]);
    }
}
$empty = $g->create_module('seledascorm', ['course' => $course->id, 'name' => 'No attempts']);
$teacher = $g->create_user(['username' => 'reportteacher', 'password' => 'Teacher-Secret-123!']);
// Normal site login may use password peppers that the PHPUnit generator does not apply.
update_internal_user_password($teacher, 'Teacher-Secret-123!');
if (!validate_internal_user_password($teacher, 'Teacher-Secret-123!')) {
    throw new RuntimeException('The CI teacher login fixture could not be verified.');
}
$autherror = 0;
if (!authenticate_user_login('reportteacher', 'Teacher-Secret-123!', false, $autherror)) {
    throw new RuntimeException('Moodle rejected the CI teacher authentication: ' . $autherror);
}
$g->enrol_user($teacher->id, $course->id, 'editingteacher');
// Designer fixture has no teacher capability and a separate Technical-only opt-in role.
$designrole = $g->create_role(['shortname' => 'visualdesigner']);
$technicalrole = $g->create_role(['shortname' => 'visualtechnical']);
foreach ([$designrole, $technicalrole] as $role) {
    assign_capability('moodle/course:view', CAP_ALLOW, $role, context_course::instance($course->id)->id);
}
(new \mod_seledascorm\local\report_audience_setting('designer'))->write_setting([$designrole, $technicalrole]);
assign_capability('mod/seledascorm:viewtechnical', CAP_ALLOW, $technicalrole, context_course::instance($course->id)->id);
foreach (['reportdesigner' => $designrole, 'reporttechnical' => $technicalrole] as $username => $role) {
    $user = $g->create_user(['username' => $username]);
    update_internal_user_password($user, 'Designer-Secret-123!');
    $g->enrol_user($user->id, $course->id, $role);
}
$mixed = $g->create_user(['username' => 'reportmixed']);
update_internal_user_password($mixed, 'Designer-Secret-123!');
$g->enrol_user($mixed->id, $course->id, $designrole);
$editingrole = $DB->get_field('role', 'id', ['shortname' => 'editingteacher'], MUST_EXIST);
role_assign($editingrole, $mixed->id, context_course::instance($course->id)->id);
file_put_contents(getenv('SELEDA_REPORT_FIXTURE'), json_encode(['id' => $activity->cmid, 'learner' => $learner,
    'sco' => $sco->id, 'empty' => $empty->cmid]));
