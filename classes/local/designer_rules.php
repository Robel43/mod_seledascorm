<?php
// This file is part of Moodle - https://moodle.org/
// SPDX-License-Identifier: GPL-3.0-or-later

namespace mod_seledascorm\local;

defined('MOODLE_INTERNAL') || die();

/** Central thresholds for content-quality signals, not learner grades. */
final class designer_rules {
    const LOW_FIRST_TRY = 50;
    const OFTEN_SKIPPED = 25;
    const TOO_EASY = 90;
    const PAGE_DROP = 15;

    /** An empty denominator produces no signal. */
    public static function flags(array $q): array {
        $flags = [];
        if ($q['wrongmax'] > $q['correct']) {
            $flags[] = 'wrongleads';
        }
        if ($q['first'] !== null && $q['first'] < self::LOW_FIRST_TRY) {
            $flags[] = 'lowfirst';
        }
        if ($q['skipped'] !== null && $q['skipped'] >= self::OFTEN_SKIPPED) {
            $flags[] = 'oftenskipped';
        }
        if ($q['accuracy'] !== null && $q['accuracy'] > self::TOO_EASY) {
            $flags[] = 'tooeasy';
        }
        return $flags;
    }
}
