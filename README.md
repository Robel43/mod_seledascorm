# Seleda for Moodle 4.3.2

This build is based on feature/report-redesign at 8dc47d7. The activity Reports tab uses Basic, Graphs, Interactions and Objectives. Standard attempt, grade and completion records are preserved. Custom dashboards, usage collection, custom permissions and reports are removed. Review roles with mod/seledascorm:viewreport because it now controls the standard attempt details.

Install the seledascorm directory under mod and run Moodle's upgrade. For an upgrade, back up the database and plugin first. Replace the old plugin directory completely to remove obsolete endpoints. Never downgrade a higher installed plugin version. This package is separate from Moodle's File and core SCORM activities.

Upload a SCORM ZIP or a trusted web export containing index.html or content/index.html. The original ZIP stays intact. Web exports launch through a generated manifest and do not send SCORM scores or lesson completion. Use Moodle activity completion on viewing for web exports.

The dedicated player fits the browser viewport and lets the course handle scrolling. It preserves in-course navigation and offers a compact selector for packages with multiple launch items. The embedded Studio editor has been removed. The optional external eXeLearning service remains available when configured.

Upgrades and restores map historical embedded activities to local packages without deleting files or learner attempts. Unpublished ELPX projects require a separately exported SCORM ZIP before playback.

Build with python scripts/package.py 4.3.2-3 mod_seledascorm.
