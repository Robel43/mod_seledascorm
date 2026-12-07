<?php
// SPDX-License-Identifier: GPL-3.0-or-later
define('CLI_SCRIPT', true);
if (getenv('SELEDA_REPORT_SCREENSHOTS') !== '1' || PHP_SAPI !== 'cli') {
    exit(1);
}
require(getenv('RUNNER_TEMP') . '/moodle/config.php');
require_once($CFG->libdir . '/testing/generator/lib.php');
require_once($CFG->libdir . '/adminlib.php');
\core\session\manager::set_user(get_admin());
// Disposable CI only: first-login home-page tours obscure navigation click checks.
$DB->set_field('tool_usertours_tours', 'enabled', 0);
$g = new testing_data_generator();
$courses = [];
foreach (['English programme', 'Science programme', 'Small cohort'] as $name) {
    $courses[] = $g->create_course(['fullname' => $name]);
}
$people = [];
for ($i = 0; $i < 10; $i++) {
    $people[] = $g->create_user(['firstname' => 'CONFIDENTIAL', 'lastname' => 'Learner' . $i]);
}
foreach ($courses as $ci => $course) {
    $activity = $g->create_module('seledascorm', ['course' => $course->id, 'name' => 'Learning resource', 'grademethod' => 1]);
    $sco = $DB->get_record('seledascorm_scoes', ['seledascorm' => $activity->id, 'seledascormtype' => 'sco'], '*', IGNORE_MULTIPLE);
    $users = $ci === 2 ? array_slice($people, 8) : array_slice($people, 0, $ci === 0 ? 8 : 6);
    foreach ($users as $i => $user) {
        $g->enrol_user($user->id, $course->id, 'student');
        if ($ci === 0 && $i >= 5) {
            continue;
        }
        $values = ['cmi.core.lesson_status' => $ci === 0 && $i >= 3 ? 'incomplete' : 'completed',
            'cmi.core.score.raw' => (string)(45 + $i * 8), 'x.start.time' => (string)(time() - 300)];
        foreach ($values as $element => $value) {
            $DB->insert_record('seledascorm_scoes_track', (object)['userid' => $user->id, 'seledascormid' => $activity->id,
                'scoid' => $sco->id, 'attempt' => 1, 'element' => $element, 'value' => $value, 'timemodified' => time()]);
        }
    }
}
foreach (['summaryschool', 'summaryoverview', 'summarymanagement'] as $username) {
    $user = $g->create_user(['username' => $username]);
    update_internal_user_password($user, 'Summary-Secret-123!');
    $role = $g->create_role();
    $context = $username === 'summarymanagement' ? context_system::instance() : context_course::instance($courses[0]->id);
    if ($username !== 'summaryoverview') {
        (new \mod_seledascorm\local\report_audience_setting(
            $username === 'summarymanagement' ? 'management' : 'school'))->write_setting([$role]);
    } else {
        assign_capability('mod/seledascorm:viewschoolreports', CAP_ALLOW, $role, $context->id);
    }
    if ($username === 'summaryschool') {
        assign_capability('mod/seledascorm:viewfollowup', CAP_ALLOW, $role, $context->id);
    }
    if ($username === 'summarymanagement') {
        role_assign($role, $user->id, $context->id);
    } else {
        assign_capability('moodle/course:view', CAP_ALLOW, $role, $context->id);
        $g->enrol_user($user->id, $courses[0]->id, $role);
    }
}
$fixture = json_decode(file_get_contents(getenv('SELEDA_REPORT_FIXTURE')), true);
$fixture['summarycourse'] = $courses[0]->id;
$fixture['othercourse'] = $courses[1]->id;
file_put_contents(getenv('SELEDA_REPORT_FIXTURE'), json_encode($fixture));
