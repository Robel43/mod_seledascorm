# Seleda for Moodle 4.3.2

This build is based on feature/report-redesign at 8dc47d7. The activity Reports tab uses Basic, Graphs, Interactions and Objectives. Standard attempt, grade and completion records are preserved. Custom dashboards, usage collection, custom permissions and reports are removed. Review roles with mod/seledascorm:viewreport because it now controls the standard attempt details.

Install the seledascorm directory under mod and run Moodle's upgrade. For an upgrade, back up the database and plugin first. Replace the old plugin directory completely to remove obsolete endpoints. Never downgrade a higher installed plugin version. This package is separate from Moodle's File and core SCORM activities.

Upload a published SCORM ZIP in the activity settings. The embedded Studio editor has been removed. The optional external eXeLearning service remains available when configured.

Upgrades and restores map historical embedded activities to local packages without deleting files or learner attempts. Unpublished ELPX projects require a separately exported SCORM ZIP before playback.

Build with python scripts/package.py 4.3.2-2 mod_seledascorm.
