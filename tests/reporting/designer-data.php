<?php
// SPDX-License-Identifier: GPL-3.0-or-later
// Fast projection tests, in addition to actual Moodle permission/database/browser tests.
define('MOODLE_INTERNAL', true);
class plugin_renderer_base {}
function get_string($key, $component = '', $a = null) { return $key; }
function format_float($value, $places) { return number_format($value, $places); }
spl_autoload_register(function($class) {
    $prefix = 'mod_seledascorm\\';
    if (strpos($class, $prefix) === 0) {
        require_once(__DIR__ . '/../../classes/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php');
    }
});
use mod_seledascorm\local\designer_data;
use mod_seledascorm\local\designer_export;
use mod_seledascorm\local\timhirt_reporting;
require_once(__DIR__ . '/../../report/timhirt_reporting.php');
function verify($condition, $message) {
    if (!$condition) { throw new RuntimeException($message); }
}
$pages = [1 => (object)['title' => 'Page one']];
$catalogue = ['q-r1' => ['prompt' => 'What is 2 + 2?', 'type' => 'choice',
    'options' => ['a' => '4', 'b' => '3'], 'tracking' => ['mode' => 'graded']]];
$values = [timhirt_reporting::SNAPSHOT => json_encode($catalogue), 'cmi.core.student_name' => 'PRIVATE-NAME',
    'cmi.suspend_data' => 'PRIVATE-PAYLOAD', 'cmi.core.lesson_status' => 'completed', 'cmi.core.score.raw' => '0',
    'cmi.interactions_0.id' => 'q-r1-a1', 'cmi.interactions_0.student_response' => 'b',
    'cmi.interactions_0.result' => 'wrong', 'cmi.interactions_0.correct_responses_0.pattern' => 'a',
    'cmi.interactions_1.id' => 'q-r1-a2', 'cmi.interactions_1.student_response' => 'a',
    'cmi.interactions_1.result' => 'correct', 'cmi.interactions_1.correct_responses_0.pattern' => 'a',
    'cmi.interactions_1.latency' => 'PT5S'];
$tracks = [];
foreach ($values as $element => $value) {
    $tracks[] = (object)['userid' => 72, 'attempt' => 1, 'scoid' => 1, 'element' => $element, 'value' => $value];
}
$model = designer_data::project($tracks, $pages, [], [72 => 'ABCDE'], true);
$q = reset($model['questions']);
verify($q['accuracy'] === 100.0 && $q['first'] === 0.0 && $q['retry'] === 100.0, 'Latest/first/retry calculation');
verify($q['ms'] === 5000.0 && $q['rows'][0]['ms'] === null, 'Missing time is not zero');
verify(!str_contains(json_encode($model), 'PRIVATE-') && !str_contains(json_encode($model), 'userid'), 'Identity exclusion');
verify($model['raw'][1]['value'] === '0', 'Real zero preserved');
verify($model['flow'][0]['reached'] === 1 && $model['attempts'][1]['completed'] === 1, 'Flow and attempts');
verify(count(designer_export::rows($model, 'summary')) === 1, 'One summary row per pseudonym');
verify(count(designer_export::rows($model, 'detail')) === 2, 'Separate answer history');
$codes = designer_data::codes([1, 2], 42, 'site-key', function($message) {
    return 'ABCDE' . (str_ends_with($message, ':1') ? 'A' : 'B') . str_repeat('F', 58);
});
verify($codes === [1 => 'ABCDEA', 2 => 'ABCDEB'], 'Whole-activity collision extension');
verify(designer_data::codes([9], 42, 'key') === designer_data::codes([9], 42, 'key'), 'Stable codes');
verify(designer_data::codes([9], 42, 'key') !== designer_data::codes([9], 43, 'key'), 'Activity scoped codes');
verify(designer_data::latency('PT0S') === 0.0 && designer_data::latency('') === null, 'Duration availability');
echo "PASS: designer pseudonyms, privacy, first try/retries, durations, flow and exports\n";
