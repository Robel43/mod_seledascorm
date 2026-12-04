<?php
// SPDX-License-Identifier: GPL-3.0-or-later
namespace mod_seledascorm\local;
defined('MOODLE_INTERNAL') || die();

/** One current-participant definition for every reporting audience. */
final class report_cohort {
    public static function sql($cm, int $group = 0, bool $groups = true, ?int $company = null): array {
        global $DB;
        [$enrolled, $params] = get_enrolled_sql($cm->context, 'mod/seledascorm:savetrack', 0, true);
        $params += ['rcourse' => $cm->course, 'rstart' => time(), 'rend' => time()];
        $where = '';
        if ($groups) {
            [, $groupwhere, $groupparams] = reporting_dashboard::group_scope($cm, $group);
            $where .= str_replace('t.userid', 'u.id', $groupwhere);
            $params += $groupparams;
        }
        if ($company === null && \core_component::get_plugin_directory('local', 'iomad')) {
            if (!$DB->get_manager()->table_exists('company_course')) {
                return ['SELECT u.id, 0 AS enrolled FROM {user} u WHERE 1=0', []];
            }
            $owners = $DB->get_fieldset_sql('SELECT DISTINCT companyid FROM {company_course} WHERE courseid = ?', [$cm->course]);
            if (count($owners) > 1) {
                return ['SELECT u.id, 0 AS enrolled FROM {user} u WHERE 1=0', []];
            }
            $company = $owners ? (int)reset($owners) : 0;
        }
        if ($company) {
            $where .= ' AND EXISTS (SELECT 1 FROM {company_users} cu JOIN {company} co ON co.id=cu.companyid
                WHERE cu.userid=u.id AND cu.companyid=:rcompany AND cu.suspended=0 AND co.suspended=0)';
            $params['rcompany'] = $company;
        }
        return ['SELECT u.id, MIN(CASE WHEN ue.timestart > 0 THEN ue.timestart ELSE ue.timecreated END) AS enrolled
            FROM {user} u JOIN (' . $enrolled . ') eligible ON eligible.id=u.id
            JOIN {user_enrolments} ue ON ue.userid=u.id JOIN {enrol} e ON e.id=ue.enrolid
            WHERE e.courseid=:rcourse AND e.status=0 AND ue.status=0 AND ue.timestart<=:rstart
                AND (ue.timeend=0 OR ue.timeend>:rend) AND u.deleted=0 AND u.suspended=0' . $where . ' GROUP BY u.id', $params];
    }
}
