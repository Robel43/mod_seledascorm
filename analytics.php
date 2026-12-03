<?php
// This file is part of Moodle - https://moodle.org/
// SPDX-License-Identifier: GPL-3.0-or-later

require('../../config.php');
require_once($CFG->dirroot . '/mod/seledascorm/locallib.php');
require_login();
$mode = optional_param('mode', '', PARAM_ALPHA);
$tab = optional_param('tab', 'overview', PARAM_ALPHA);
$company = max(0, optional_param('company', 0, PARAM_INT));
$course = max(0, optional_param('course', 0, PARAM_INT));
$period = optional_param('period', -1, PARAM_INT);
$page = max(0, optional_param('page', 0, PARAM_INT));
$download = optional_param('download', '', PARAM_ALPHA);
if (!in_array($tab, ['overview', 'courses', 'schools', 'followup'], true) ||
        !in_array($period, [-1, 0, 30, 56, 90, 365], true) ||
        !in_array($download, ['', 'summary', 'detail', 'followup'], true)) {
    throw new invalid_parameter_exception();
}
$PAGE->set_context(context_system::instance());
$PAGE->set_url(new moodle_url('/mod/seledascorm/analytics.php', compact('mode', 'tab', 'company', 'course', 'period', 'page')));
$PAGE->set_pagelayout('report');
$PAGE->set_title(get_string('dashboardtitle', 'mod_seledascorm'));
$PAGE->set_heading(get_string('dashboardtitle', 'mod_seledascorm'));
navigation_node::override_active_url(new moodle_url('/mod/seledascorm/dashboard.php'));
$PAGE->requires->css(new moodle_url('/mod/seledascorm/report/teacher.css'));
$PAGE->set_cacheable(false);
header('Cache-Control: private, no-store');
try {
    if (isguestuser()) {
        throw new moodle_exception('nopermissiontoshow');
    }
    $scope = \mod_seledascorm\local\summary_access::scope($mode, $company);
    $mode = $scope['mode'];
    $period = $period < 0 ? ($mode === 'school' ? 56 : 30) : $period;
    $end = time();
    $start = $period ? $end - $period * DAYSECS + 1 : 0;
    $filters = compact('mode', 'tab', 'company', 'course', 'period', 'page', 'start', 'end');
    if (($tab === 'followup' || $download === 'followup') && $mode !== 'school') {
        throw new moodle_exception('nopermissiontoshow');
    }
    if ($tab === 'schools' && ($mode !== 'management' || !$scope['iomad'])) {
        throw new moodle_exception('nopermissiontoshow');
    }
    $model = \mod_seledascorm\local\summary_data::load($scope, $filters);
    $followup = [];
    if ($tab === 'followup' || $download === 'followup') {
        if (!$model['followup']) {
            throw new moodle_exception('nopermissiontoshow');
        }
        $followup = \mod_seledascorm\local\summary_data::followup($scope, $filters);
    } else if ($mode === 'school' && $tab === 'overview' && $model['followup']) {
        $followup = \mod_seledascorm\local\summary_data::followup($scope, $filters);
    }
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
if ($download) {
    \mod_seledascorm\local\summary_export::download($model, $download, $followup);
    exit;
}
echo $OUTPUT->header();
echo $PAGE->get_renderer('mod_seledascorm', 'summary')->report($model, $scope, $filters, $followup);
echo $OUTPUT->footer();
