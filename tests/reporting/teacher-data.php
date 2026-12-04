<?php
// This file is part of Moodle - https://moodle.org/
// SPDX-License-Identifier: GPL-3.0-or-later
define('MOODLE_INTERNAL', true);
require_once(__DIR__ . '/../../classes/local/teacher_data.php');
require_once(__DIR__ . '/../../report/timhirt_reporting.php');
require_once(__DIR__ . '/../../report/seleda_usage.php');
use mod_seledascorm\local\teacher_data;
use mod_seledascorm\local\timhirt_reporting;

function check($value, string $message): void {
    if (!$value) {
        throw new Exception($message);
    }
}
function get_string($key, $component, $a = null) {
    return $key;
}
$catalogue = ['q-r1' => ['prompt' => 'What is 2 + 2?', 'type' => 'choice', 'block' => 'Quiz',
    'tracking' => ['mode' => 'graded'], 'options' => ['a' => '4', 'b' => '3']]];
$pages = [7 => (object)['title' => 'Quiz 1']];
$tracks = [];
foreach ([timhirt_reporting::SNAPSHOT => json_encode($catalogue), 'cmi.interactions_0.id' => 'q-r1',
        'cmi.interactions_0.student_response' => 'b', 'cmi.interactions_0.result' => 'wrong',
        'cmi.interactions_0.correct_responses_0.pattern' => 'a', 'cmi.interactions_1.id' => 'q-r1-a2',
        'cmi.interactions_1.student_response' => 'a', 'cmi.interactions_1.result' => 'correct',
        'cmi.interactions_1.correct_responses_0.pattern' => 'a'] as $element => $value) {
    $tracks[] = (object)['scoid' => 7, 'element' => $element, 'value' => $value];
}
$answers = teacher_data::decode($tracks, [], $pages);
check(count($answers) === 1 && reset($answers)['response'] === '4', 'Latest native retry must replace earlier answer');
$universe = teacher_data::universe([7 => $catalogue], $pages);
$completed = teacher_data::complete($universe, []);
$missing = reset($completed);
check($missing['state'] === 'unanswered' && $missing['credit'] === null, 'Unanswered is not a fabricated zero grade');
$questions = teacher_data::aggregate($universe, [1 => $answers], [1, 2]);
$q = reset($questions);
check($q['accuracy'] === 100 && $q['correct'] === 1 && $q['unanswered'] === 0 && $q['review'] === [], 'Not-started people must not depress assessed accuracy or enter the review list');
$reached = teacher_data::aggregate($universe, [1 => $answers], [1, 2],
    [2 => ['latest' => 1, 'attempts' => [1 => ['reached' => [7 => true]]]]]);
$rq = reset($reached);
check($rq['accuracy'] === 100 && $rq['answerrate'] === 50 && $rq['review'] === [2], 'Reached-but-unanswered differs from assessed accuracy');
$neutral = $answers;
$key = array_key_first($neutral);
$neutral[$key]['credit'] = null;
$neutral[$key]['response'] = 'My own sentence';
$completed = teacher_data::complete($universe, $neutral);
check(reset($completed)['state'] === 'recorded', 'Open writing must not be graded');
$people = [];
foreach ([null, 0, 39, 40, 54, 55, 69, 70, 84, 85, 100] as $v) {
    $people[] = ['percent' => $v, 'grading' => 'graded'];
}
$people[] = ['percent' => 50, 'grading' => 'completion'];
check(teacher_data::bins($people) === [2, 2, 2, 2, 2], 'Five score bands, true zero and completion-count grading');
$custom = [(object)['scoid' => 7, 'element' => 'seleda.usage.v1.a', 'value' => json_encode([
    'v' => 1, 'id' => 'writing', 'title' => 'Writing', 'type' => 'text', 'events' => [
        ['action' => 'answer', 'label' => 'Write', 'value' => '<script>alert(1)</script>',
            'result' => 'neutral', 'expected' => 'Sample', 'at' => 0, 'n' => 1],
    ],
])]];
$decoded = teacher_data::decode($custom, [], $pages);
check(reset($decoded)['response'] === '<script>alert(1)</script>' && reset($decoded)['credit'] === null,
    'Learner text preserved for escaping at the template boundary, without assigning a grade');
$neutralquestions = teacher_data::aggregate($decoded, [1 => $decoded], [1, 2]);
$neutralquestion = reset($neutralquestions);
check($neutralquestion['accuracy'] === null && $neutralquestion['unanswered'] === 0 && !$neutralquestion['review'],
    'Unassessed open writing must not become a failed question because other participants have not submitted');
echo "PASS: latest readable answers, unanswered coverage, neutral writing, review scope and five score bands\n";
