<?php
// This file is part of Moodle - https://moodle.org/
// SPDX-License-Identifier: GPL-3.0-or-later

namespace mod_seledascorm\local;

defined('MOODLE_INTERNAL') || die();

/** Dashboard audiences are derived from permissions and verified tenant membership, never URL roles. */
final class summary_access {
    /** Optional IOMAD integration; an incomplete installation fails closed. */
    public static function iomad(): bool {
        return (bool)\core_component::get_plugin_directory('local', 'iomad');
    }

    /** Management requires system permission. Company managers remain company-scoped even with an inherited grant. */
    public static function scope(string $requested = '', int $company = 0): array {
        global $DB, $USER, $CFG;
        $system = \context_system::instance();
        $iomad = self::iomad();
        $managed = [];
        $tenantmanager = false;
        if ($iomad) {
            foreach (['company', 'company_users', 'company_course'] as $table) {
                if (!$DB->get_manager()->table_exists($table)) {
                    throw new \moodle_exception('nopermissiontoshow');
                }
            }
            require_once($CFG->dirroot . '/local/iomad/lib/iomad.php');
            foreach ($DB->get_records('company_users', ['userid' => $USER->id, 'suspended' => 0]) as $membership) {
                $tenantmanager = $tenantmanager || in_array((int)$membership->managertype, [1, 2], true);
                if ((int)$membership->managertype === 1) {
                    $managed[(int)$membership->companyid] = (int)$membership->companyid;
                }
            }
        }
        $management = has_capability('mod/seledascorm:viewsummary', $system) && (!$tenantmanager || is_siteadmin());
        $mode = $requested ?: ($management ? 'management' : 'school');
        if (!in_array($mode, ['school', 'management'], true) || ($mode === 'management' && !$management)) {
            throw new \moodle_exception('nopermissiontoshow');
        }
        if ($mode === 'school' && $iomad) {
            $selected = $company ?: \iomad::get_my_companyid($system, false);
            if (!$selected && count($managed) === 1) {
                $selected = (int)reset($managed);
            }
            if ($selected < 1 || (!is_siteadmin() && !in_array($selected, array_map('intval', $managed), true))) {
                throw new \moodle_exception('nopermissiontoshow');
            }
            $context = \core\context\company::instance($selected);
            require_capability('mod/seledascorm:viewsummary', $context);
            $tenant = $DB->get_record('company', ['id' => $selected, 'suspended' => 0], 'id,name', MUST_EXIST);
            // Explicitly disable shared, non-company and default menu entries. Verify ownership again below.
            $courses = array_keys((new \company($selected))->get_menu_courses(false, false, false, false));
            return ['mode' => $mode, 'iomad' => true, 'company' => $selected, 'companyname' => $tenant->name,
                'courseids' => array_map('intval', $courses), 'followup' =>
                    has_capability('mod/seledascorm:viewfollowup', $context), 'admin' => is_siteadmin()];
        }
        if ($mode === 'school' && $management && !is_siteadmin()) {
            // A management role does not acquire named follow-up by changing a URL parameter.
            throw new \moodle_exception('nopermissiontoshow');
        }
        return ['mode' => $mode, 'iomad' => $iomad, 'company' => 0, 'companyname' => '',
            'courseids' => null, 'followup' => false, 'admin' => is_siteadmin()];
    }

    /** Lightweight permission gate for primary navigation; no tracking data. */
    public static function can_open(): bool {
        if (!isloggedin() || isguestuser()) {
            return false;
        }
        try {
            $scope = self::scope();
            return $scope['mode'] === 'management' || (bool)self::catalogue($scope)['activities'];
        } catch (\moodle_exception $e) {
            return false;
        }
    }

    /** Fresh catalogue on every request, including cache hits. Unknown and shared tenant links never widen access. */
    public static function catalogue(array $scope): array {
        global $DB;
        $records = $DB->get_records_sql('SELECT s.*, cm.id AS cmid, c.fullname AS coursename
            FROM {seledascorm} s JOIN {course} c ON c.id = s.course
            JOIN {course_modules} cm ON cm.instance = s.id JOIN {modules} m ON m.id = cm.module
            WHERE m.name = :module AND cm.deletioninprogress = 0 ORDER BY c.fullname, s.name, s.id',
            ['module' => 'seledascorm']);
        $owners = [];
        $companies = [];
        if ($scope['iomad']) {
            $companies = $DB->get_records('company', ['suspended' => 0], 'name', 'id,name');
            foreach ($DB->get_records('company_course', null, '', 'id,courseid,companyid') as $link) {
                $owners[$link->courseid][(int)$link->companyid] = true;
            }
        }
        $activities = [];
        $shared = [];
        foreach ($records as $record) {
            $ownerids = array_keys($owners[$record->course] ?? []);
            if ($scope['iomad'] && count($ownerids) > 1) {
                $shared[$record->course] = $record->coursename;
                continue;
            }
            $owner = $ownerids ? (int)$ownerids[0] : 0;
            if ($owner && !isset($companies[$owner])) {
                continue;
            }
            if ($scope['company'] && ($owner !== $scope['company'] ||
                    !in_array((int)$record->course, $scope['courseids'], true))) {
                continue;
            }
            $course = get_course($record->course);
            $cm = get_fast_modinfo($course)->get_cm($record->cmid);
            $context = \context_course::instance($record->course);
            if ($scope['mode'] !== 'management' && !$scope['company'] &&
                    (!has_capability('mod/seledascorm:viewsummary', $context) || !can_access_course($course))) {
                continue;
            }
            if ((!$cm->visible || !$course->visible) && !has_capability('moodle/course:viewhiddenactivities', $context)) {
                continue;
            }
            // Company managers may report their own company's courses without learner enrolment.
            $record->company = $owner;
            $record->companyname = $companies[$owner]->name ?? '';
            $record->cm = $cm;
            $record->followup = $scope['mode'] === 'school' && ($scope['company'] ? $scope['followup'] :
                has_capability('mod/seledascorm:viewfollowup', $context));
            $activities[$record->id] = $record;
        }
        return ['activities' => $activities, 'shared' => $scope['admin'] ? array_values($shared) : []];
    }
}
