<?php
// SPDX-License-Identifier: GPL-3.0-or-later
define('MOODLE_INTERNAL', true);
function get_string($key, $component = '', $a = null) { return $key . ($a === null ? '' : ':' . $a); }
function format_float($n, $places) { return number_format($n, $places); }
spl_autoload_register(function($class) {
    if (strpos($class, 'mod_seledascorm\\') === 0) {
        require_once(__DIR__ . '/../../classes/' . str_replace('\\', '/', substr($class, 16)) . '.php');
    }
});
use mod_seledascorm\local\summary_data as data;
use mod_seledascorm\local\summary_export as export;
function check($condition, $message) { if (!$condition) { throw new RuntimeException($message); } }
$people = [];
for ($i = 10; $i < 16; $i++) {
    $people[$i] = ['states' => [$i === 10 ? 'completed' : 'notstarted'], 'scores' => [0], 'active' => true,
        'dates' => [time() => true], 'completions' => [], 'enrolled' => 1];
}
$metric = data::aggregate($people, 5);
check($metric['participants'] === 6 && $metric['average'] == 0 && !$metric['small'], 'True zero and cohort');
check(data::aggregate(array_slice($people, 0, 3, true), 5)['participants'] === null, 'Suppression');
$person = ['enrolled' => 1, 'attempts' => [1 => ['first' => 50, 'last' => 150, 'status' => 'completed', 'percent' => 90]]];
check(data::state($person, 100)['status'] === 'unknown' && data::state($person, 100)['score'] === null, 'No invented history');
check(data::state($person, 20)['status'] === 'notstarted', 'No access before first evidence');
$activity = ['id' => 1, 'name' => 'Content', 'course' => 'Course', 'companyname' => '', 'people' => $people];
$course = ['id' => 1, 'name' => 'Course', 'company' => 0, 'companyname' => '', 'people' => $people, 'activities' => [1 => $activity]];
$model = data::project([1 => $course, 2 => $course], 5, time() - 30 * 86400, time());
check($model['summary']['participants'] === 6, 'Deduplicate participants across courses');
check(!str_contains(json_encode($model), '"people"') && !str_contains(json_encode($model), '"dates"'), 'No individual records in public projection');
check(count(array_filter($model['weeks'], function($v) { return $v !== null; })) === 1, 'Unavailable weeks stay missing');
$course['activities'][1]['people'] = array_slice($people, 0, 3, true);
$small = data::project([$course], 5, 0, time());
check($small['summary']['participants'] === null && $small['courses'][0]['completion'] === null, 'No parent leakage');
$rows = export::rows($small + ['minimum' => 5, 'iomad' => true], 'detail');
check($rows[0][3] === 'srunder:5' && $rows[0][4] === '—', 'CSV applies same suppression');
echo "PASS: dashboard cohorts, true zero, historical unknowns, deduplication, sparse history and export suppression\n";
