<?php
// This file is part of Moodle - https://moodle.org/
// SPDX-License-Identifier: GPL-3.0-or-later

defined('MOODLE_INTERNAL') || die();

$definitions = [
    'summary' => [
        'mode' => cache_store::MODE_APPLICATION,
        'ttl' => 600,
        'simplekeys' => true,
    ],
];
