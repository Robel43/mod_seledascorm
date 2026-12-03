<?php
// This file is part of Moodle - https://moodle.org/
// SPDX-License-Identifier: GPL-3.0-or-later

require('../../config.php');
require_once($CFG->dirroot . '/mod/seledascorm/locallib.php');

$id = required_param('id', PARAM_INT);
$screen = optional_param('screen', 'questions', PARAM_ALPHA);
$question = optional_param('question', '', PARAM_ALPHANUM);
$page = max(0, optional_param('page', 0, PARAM_INT));
$questionpage = max(-1, optional_param('questionpage', -1, PARAM_INT));
$download = optional_param('download', '', PARAM_ALPHA);
if (!in_array($screen, ['questions', 'detail', 'flow', 'technical'], true) ||
        !in_array($download, ['', 'summary', 'detail', 'events'], true) ||
        ($download === 'events' && $screen !== 'technical')) {
    throw new invalid_parameter_exception();
}
$record = get_coursemodule_from_id('seledascorm', $id, 0, false, MUST_EXIST);
$course = get_course($record->course);
require_login($course, false, $record);
$context = context_module::instance($id);
$PAGE->set_url(new moodle_url('/mod/seledascorm/designer.php', ['id' => $id, 'screen' => $screen,
    'question' => $question, 'page' => $page, 'questionpage' => $questionpage]));
$PAGE->set_context($context);
$PAGE->set_pagelayout('report');
navigation_node::override_active_url(new moodle_url('/mod/seledascorm/dashboard.php'));
$PAGE->set_show_course_index(false);
$PAGE->set_title(get_string('drreport', 'mod_seledascorm'));
$PAGE->set_heading($course->fullname);
$PAGE->requires->css(new moodle_url('/mod/seledascorm/report/teacher.css'));
$PAGE->set_cacheable(false);
header('Cache-Control: private, no-store');
$renderer = $PAGE->get_renderer('mod_seledascorm', 'designer');
try {
    require_capability('mod/seledascorm:viewdesignanalytics', $context);
    $cm = get_fast_modinfo($course)->get_cm($id);
    if (!$cm->uservisible || !can_access_course($course)) {
        throw new moodle_exception('nopermissiontoshow');
    }
    $activity = $DB->get_record('seledascorm', ['id' => $cm->instance], '*', MUST_EXIST);
    $model = \mod_seledascorm\local\designer_data::load($activity, $cm, $screen === 'technical');
} catch (moodle_exception $error) {
    if (!in_array($error->errorcode, ['nopermissions', 'nopermissiontoshow'], true)) {
        throw $error;
    }
    http_response_code(403);
    echo $OUTPUT->header();
    echo $PAGE->get_renderer('mod_seledascorm', 'teacher')->state('noaccess');
    echo $OUTPUT->footer();
    exit;
}
if ($question !== '' && !isset($model['questions'][$question])) {
    throw new invalid_parameter_exception();
}
if ($download !== '') {
    \mod_seledascorm\local\designer_export::download($model, $download, $question);
    exit;
}
echo $OUTPUT->header();
echo $renderer->report($model, ['id' => $id, 'screen' => $screen, 'question' => $question, 'page' => $page,
    'questionpage' => $questionpage],
    format_string($activity->name), has_capability('mod/seledascorm:viewtechnical', $context),
    has_capability('mod/seledascorm:viewreport', $context), $activity);
echo $OUTPUT->footer();
