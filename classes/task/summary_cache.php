<?php
// This file is part of Moodle - https://moodle.org/
// SPDX-License-Identifier: GPL-3.0-or-later

namespace mod_seledascorm\task;

defined('MOODLE_INTERNAL') || die();

/** Scheduled invalidation avoids touching tracking or grading write paths. */
final class summary_cache extends \core\task\scheduled_task {
    public function get_name() {
        return get_string('srpurgecache', 'mod_seledascorm');
    }

    public function execute() {
        \cache::make('mod_seledascorm', 'summary')->purge();
    }
}
