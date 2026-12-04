<?php
// SPDX-License-Identifier: GPL-3.0-or-later
namespace mod_seledascorm\local;
defined('MOODLE_INTERNAL') || die();

/** Explicit administrator-owned, reversible grants for each report audience. */
final class report_audience_setting extends \admin_setting_configmultiselect {
    private $audience;

    public static function capabilities(string $audience): array {
        $map = [
            'designer' => ['mod/seledascorm:viewdesignanalytics'],
            'school' => ['mod/seledascorm:viewschoolreports', 'mod/seledascorm:viewfollowup'],
            'management' => ['mod/seledascorm:viewmanagementreports'],
        ];
        if (!isset($map[$audience])) {
            throw new \coding_exception('Unknown report audience');
        }
        return $map[$audience];
    }

    public function __construct(string $audience) {
        self::capabilities($audience);
        $this->audience = $audience;
        parent::__construct('mod_seledascorm/report' . $audience . 'roles',
            get_string('rptroles_' . $audience, 'mod_seledascorm'),
            get_string('rptroles_' . $audience . '_desc', 'mod_seledascorm'), [], report_navigation::choices());
        $this->set_updatedcallback('purge_all_caches');
    }

    public function write_setting($data) {
        global $DB;
        if (!is_array($data)) {
            return '';
        }
        $factory = \core\lock\lock_config::get_lock_factory('mod_seledascorm');
        $lock = $factory->get_lock('report-role-grants', 10);
        if (!$lock) {
            return get_string('rptgrantbusy', 'mod_seledascorm');
        }
        try {
            $this->choices = report_navigation::choices();
            $selected = [];
            foreach ($data as $id) {
                if (is_scalar($id) && array_key_exists($id, $this->choices)) {
                    $selected[(int)$id] = (int)$id;
                }
            }
            $key = 'report' . $this->audience . 'grants';
            $stored = get_config('mod_seledascorm', $key);
            $owned = $stored === false ? [] : json_decode($stored, true);
            $caps = self::capabilities($this->audience);
            if (!is_array($owned)) {
                return get_string('rptgrantstateerror', 'mod_seledascorm');
            }
            foreach ($owned as $id => $permissions) {
                if (!ctype_digit((string)$id) || (int)$id < 1 || !is_array($permissions)) {
                    return get_string('rptgrantstateerror', 'mod_seledascorm');
                }
                foreach ($permissions as $cap => $before) {
                    if (!in_array($cap, $caps, true) || ($before !== null &&
                            !in_array($before, [CAP_INHERIT, CAP_ALLOW, CAP_PREVENT, CAP_PROHIBIT], true))) {
                        return get_string('rptgrantstateerror', 'mod_seledascorm');
                    }
                }
            }
            $context = \context_system::instance();
            $changes = [];
            foreach (array_unique(array_merge(array_keys($owned), array_keys($selected))) as $id) {
                if ($id <= 0 || !$DB->record_exists('role', ['id' => $id])) {
                    unset($owned[$id]);
                    continue;
                }
                foreach ($caps as $cap) {
                    $record = $DB->get_record('role_capabilities',
                        ['roleid' => $id, 'contextid' => $context->id, 'capability' => $cap]);
                    $permission = $record ? (int)$record->permission : null;
                    if (isset($selected[$id])) {
                        if ($permission === CAP_PROHIBIT) {
                            return get_string('rptgrantprohibited', 'mod_seledascorm', $this->choices[$id]);
                        }
                        if ($permission !== CAP_ALLOW) {
                            // Do not replace the original snapshot when settings are saved again.
                            if (!array_key_exists($cap, $owned[$id] ?? [])) {
                                $owned[$id][$cap] = $permission;
                            }
                            $changes[$id][$cap] = CAP_ALLOW;
                        }
                    } else if (array_key_exists($cap, $owned[$id] ?? [])) {
                        if ($permission === CAP_ALLOW) {
                            $changes[$id][$cap] = $owned[$id][$cap];
                        }
                        unset($owned[$id][$cap]);
                    }
                }
                if (empty($owned[$id])) {
                    unset($owned[$id]);
                }
            }
            if ($changes) {
                require_capability('moodle/role:manage', $context);
            }
            $transaction = $DB->start_delegated_transaction();
            foreach ($changes as $id => $permissions) {
                foreach ($permissions as $cap => $permission) {
                    if ($permission === null) {
                        unassign_capability($cap, $id, $context);
                    } else {
                        assign_capability($cap, $permission, $id, $context, true);
                    }
                }
            }
            $error = parent::write_setting(array_values($selected));
            if ($error !== '' || !set_config($key, json_encode((object)$owned), 'mod_seledascorm')) {
                $transaction->rollback(new \moodle_exception('errorsetting', 'admin'));
            }
            $transaction->allow_commit();
            return '';
        } finally {
            $lock->release();
        }
    }
}
