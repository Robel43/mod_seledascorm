<?php
// This file is part of Moodle - https://moodle.org/
// SPDX-License-Identifier: GPL-3.0-or-later
// The canonical teacher route performs login and module/group/learner checks.
require_once('../../../config.php');
$id = required_param('id', PARAM_INT);
$userid = required_param('user', PARAM_INT);
$attempt = optional_param('attempt', 1, PARAM_INT);
redirect(new moodle_url('/mod/seledascorm/teacher.php', [
    'id' => $id, 'screen' => 'learner', 'learner' => $userid, 'attempt' => $attempt,
]));
