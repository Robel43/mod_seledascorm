<?php
// SPDX-License-Identifier: GPL-3.0-or-later
define('MOODLE_INTERNAL', true);
require_once __DIR__ . '/../classes/local/web_package.php';
foreach ([
    [['content/index.html', 'content/assets/block/index.html'], 'content/index.html'],
    [['index.html', 'content/index.html'], 'index.html'],
    [['index.html', 'imsmanifest.xml'], null],
    [['index.html', 'course.cst'], null],
    [['folder/imsmanifest.xml', 'index.html'], null],
    [['assets/block/index.html'], null],
] as [$paths, $expected]) {
    $files = array_map(static function($path) {
        return (object)['pathname' => $path];
    }, $paths);
    if (\mod_seledascorm\local\web_package::entry($files) !== $expected) {
        throw new RuntimeException('Unexpected web launch selection');
    }
}
