<?php
// This file is part of Moodle - https://moodle.org/
// SPDX-License-Identifier: GPL-3.0-or-later

namespace mod_seledascorm\local;

defined('MOODLE_INTERNAL') || die();

/** A second, explicit boundary for legacy raw reports and their downloads. */
final class report_access {
    /** No report-role selector or teacher permission implicitly grants this capability. */
    public static function technical(\context $context): bool {
        return has_capability('mod/seledascorm:viewreport', $context) &&
            has_capability('mod/seledascorm:viewtechnical', $context);
    }

    /** Friendly denial retains HTTP 403 and runs before any report data is queried. */
    public static function require_technical(\context $context): void {
        global $PAGE, $OUTPUT;
        if (self::technical($context)) {
            return;
        }
        $PAGE->set_context($context);
        $PAGE->set_title(get_string('trtechnical', 'mod_seledascorm'));
        $PAGE->requires->css(new \moodle_url('/mod/seledascorm/report/teacher.css'));
        http_response_code(403);
        echo $OUTPUT->header();
        echo $PAGE->get_renderer('mod_seledascorm', 'teacher')->state('noaccess');
        echo $OUTPUT->footer();
        exit;
    }
}
