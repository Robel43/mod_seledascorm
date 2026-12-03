<?php
// This file is part of Moodle - https://moodle.org/
// SPDX-License-Identifier: GPL-3.0-or-later

require('../../config.php');
require_once($CFG->dirroot . '/mod/seledascorm/locallib.php');
require_once($CFG->dirroot . '/mod/seledascorm/report/timhirt_reporting.php');
require_once($CFG->dirroot . '/mod/seledascorm/report/seleda_usage.php');

use mod_seledascorm\local\reporting_dashboard;
use mod_seledascorm\local\teacher_data;

$id = required_param('id', PARAM_INT);
$filters = [
    'id' => $id,
    'screen' => optional_param('screen', 'overview', PARAM_ALPHA),
    'group' => max(0, optional_param('group', 0, PARAM_INT)),
    'learner' => max(0, optional_param('learner', 0, PARAM_INT)),
    'attempt' => max(0, optional_param('attempt', 0, PARAM_INT)),
    'state' => optional_param('state', '', PARAM_ALPHA),
    'search' => optional_param('search', '', PARAM_TEXT),
    'answer' => optional_param('answer', 'all', PARAM_ALPHA),
    'question' => optional_param('question', '', PARAM_ALPHANUM),
    'page' => max(0, optional_param('page', 0, PARAM_INT)),
];
if (!in_array($filters['screen'], ['overview', 'learners', 'questions', 'learner', 'technical'], true) ||
        !in_array($filters['state'], ['', 'completed', 'inprogress', 'notstarted', 'needshelp', 'unknown'], true) ||
        !in_array($filters['answer'], ['all', 'incorrect', 'unanswered'], true) ||
        ($filters['screen'] === 'learner' && !$filters['learner'])) {
    throw new invalid_parameter_exception();
}
$cmrecord = get_coursemodule_from_id('seledascorm', $id, 0, false, MUST_EXIST);
$course = get_course($cmrecord->course);
require_login($course, false, $cmrecord);
$context = context_module::instance($id);
$PAGE->set_url(new moodle_url('/mod/seledascorm/teacher.php', $filters));
$PAGE->set_context($context);
$PAGE->set_pagelayout('report');
navigation_node::override_active_url(new moodle_url('/mod/seledascorm/dashboard.php'));
$PAGE->set_show_course_index(false);
$PAGE->set_title(get_string('trteacherreport', 'mod_seledascorm'));
$PAGE->set_heading($course->fullname);
$PAGE->requires->css(new moodle_url('/mod/seledascorm/report/teacher.css'));
$PAGE->set_cacheable(false);
header('Cache-Control: private, no-store');
$renderer = $PAGE->get_renderer('mod_seledascorm', 'teacher');
try {
    [$activity, $cm] = reporting_dashboard::activity($id);
    if ($filters['screen'] === 'technical') {
        require_capability('mod/seledascorm:viewtechnical', $context);
        redirect(new moodle_url('/mod/seledascorm/dashboard.php', [
            'id' => $id, 'learner' => $filters['learner'], 'attempt' => $filters['attempt'],
            'group' => $filters['group'], 'tab' => 'technical', 'diagnostics' => 1,
        ]));
    }
    $model = teacher_data::load($activity, $cm, $filters['group'], $filters['learner'], $filters['attempt']);
} catch (moodle_exception $error) {
    if (!in_array($error->errorcode, ['nopermissions', 'nopermissiontoshow'], true)) {
        throw $error;
    }
    http_response_code(403);
    echo $OUTPUT->header();
    echo $renderer->state('noaccess');
    echo $OUTPUT->footer();
    exit;
}
$event = \mod_seledascorm\event\report_viewed::create([
    'context' => $context, 'other' => ['seledascormid' => $activity->id, 'mode' => $filters['screen']],
]);
$event->trigger();
echo $OUTPUT->header();
echo $renderer->report($model, $filters);
echo $OUTPUT->footer();
