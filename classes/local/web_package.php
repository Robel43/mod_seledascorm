<?php
// SPDX-License-Identifier: GPL-3.0-or-later
namespace mod_seledascorm\local;
defined('MOODLE_INTERNAL') || die();

/** Import a local web export as one launch item without modifying its original ZIP. */
final class web_package {
    public static function entry(array $files): ?string {
        $paths = [];
        foreach ($files as $file) {
            if (preg_match('~(?:^|/)imsmanifest\.xml$|\.cst$~i', $file->pathname)) {
                return null;
            }
            $paths[$file->pathname] = true;
        }
        foreach (['index.html', 'content/index.html'] as $name) {
            if (isset($paths[$name])) {
                return $name;
            }
        }
        return null;
    }

    public static function add_manifest(int $contextid, string $entry, string $name): void {
        $fs = get_file_storage();
        $dir = $entry === 'index.html' ? '/' : '/content/';
        if (!$fs->file_exists($contextid, 'mod_seledascorm', 'content', 0, $dir, 'index.html')) {
            throw new \moodle_exception('badarchive', 'mod_seledascorm');
        }
        $title = htmlspecialchars($name, ENT_XML1 | ENT_QUOTES, 'UTF-8');
        // An asset would automatically mark the course completed on launch. Use a SCO with no synthetic scores.
        $xml = <<<XML
<manifest identifier="web_export" xmlns="http://www.imsproject.org/xsd/imscp_rootv1p1p2"
 xmlns:adlcp="http://www.adlnet.org/xsd/adlcp_rootv1p2">
 <metadata><schema>ADL SCORM</schema><schemaversion>1.2</schemaversion></metadata>
 <organizations default="web"><organization identifier="web"><title>$title</title>
 <item identifier="web_item" identifierref="web_content"><title>$title</title></item></organization></organizations>
 <resources><resource identifier="web_content" type="webcontent" adlcp:scormtype="sco" href="$entry">
 <file href="$entry"/></resource></resources>
</manifest>
XML;
        $fs->create_file_from_string(['contextid' => $contextid, 'component' => 'mod_seledascorm',
            'filearea' => 'content', 'itemid' => 0, 'filepath' => '/', 'filename' => 'imsmanifest.xml'], $xml);
    }
}
