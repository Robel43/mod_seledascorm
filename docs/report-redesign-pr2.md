# PR 2: designer reports

Plan: preserve teacher and tracking behaviour; build a separate identity-free read model; add question list/detail,
content flow and Technical templates; verify permissions, pseudonyms and calculations; capture desktop/mobile
screenshots and rebuild the complete plugin.

## Scope and access

`designer.php` requires `viewdesignanalytics` at module context plus course/activity access. Technical additionally
requires `viewtechnical`. A designer does not need or receive `viewreport`. No role creation or role grants happen
in production. Teacher named pages, existing report endpoints and own-results behaviour retain their gates.
The activity navigation exposes designer reports only to the corresponding capability. Existing report links
redirect designer-only viewers to the new route. Users holding both capabilities can switch to teacher reports.

PR 1 is still open on the same requested branch. PR 2 is a separate commit set in that PR, because GitHub does not
allow two open PRs with the same head and base. Neither protected branch is updated or merged.

## Calculations and limitations

- All metrics use the latest recorded Moodle attempt per tracked learner. First try and retry history are within
  that Moodle attempt; native `-aN` interaction ids and custom checked-answer events retain separate submissions.
  Saved native try numbers are retained even when earlier submissions are absent; a stored third try is not treated
  as a first try. Public answer tables and summary exports are ordered by code, not by account id.
  A runtime that overwrites an interaction cannot supply historical tries that were never saved.
- Question list averages weight each question equally. Correct percentage includes known unanswered questions;
  neutral unassessed writing is excluded. Partial credit is not counted as fully correct. No gradebook writes.
- First-try/retry percentages measure fully correct assessed submissions. Flags are in `designer_rules`:
  first try below 50%, skipped at least 25%, over 90% fully correct, one wrong response more frequent than fully
  correct responses. They are design signals, not learner grades.
- Native per-question latency is used when stored. Save timestamps, event offsets and cumulative block active time
  are not treated as question duration. Missing values display —. True zero is retained.
- Page reach is based on existing starts, progress, submitted interactions or visited usage blocks. Merely stored
  `not attempted` or `unknown` is not a visit. Drops over 15% are flagged, following package page order. Reach uses
  the latest attempt; completion-by-attempt uses each recorded attempt, completed/passed on every launchable page.
- Block-time median uses existing active time per learner in the latest attempt. No overlap or session logic changes.
- Answer splits count the latest response per learner, with known unused options shown as zero. Multi-select and
  matching responses are combinations, not independent option-click counts. Correct options use saved answer keys.

## Privacy and Technical

The database queries do not select account names, emails, usernames or ID numbers. Internal user ids are converted
to uppercase HMAC codes keyed by `get_site_identifier()` and scoped to activity. Five characters by default; any
collision extends every code to six (and further only if needed for uniqueness). Allocation uses all undeleted
tracked users in the activity before rendering or pagination. No internal ids or sessions leave the model.

Technical events and raw tables use the same pseudonyms. Raw tracking is an explicit allowlist of progress,
numeric scores and time values. Identity elements, suspend data, arbitrary JSON and unsafe values are excluded,
including in Technical. Package info contains only SCORM standard and page count, not launch URLs or manifests.
Native answer events have unknown time unless the runtime stores it; no save time is substituted.
The Technical event log includes all recorded Moodle attempts; question metrics and summaries use the latest.

**Stored free-text responses and authored content may themselves contain personal information.** They are shown as
stored (escaped for HTML); pseudonymisation of account fields does not redact learner-entered prose. CSV formula
prefixes are escaped. Summary and answer detail exports remain separate. Event export is Technical-only.

## Performance and integration

Three data queries (pages, tracked user-id set, ordered tracks) plus package metadata reads dependent only on SCO
count. One raw attempt is decoded at a time. Retained answer/event projections grow with recorded submissions;
all rendered tables and the question navigation are paginated at 50. No schema/index/cache changes in PR 2.

No IOMAD company helper is called: these are module-authorised activity reports on both Moodle 4.5 and IOMAD405.
The previously verified `iomad::get_my_companyid`, `company::by_userid`, `company::get_menu_courses` are unchanged;
company-scoped dashboards remain PR 3. Subscriber results and all protected folders remain untouched.

## Validation

Standalone projection tests plus native Moodle PHPUnit cover capability separation, pseudonym stability/collisions,
identity exclusion in models/exports, neutral writing, true zero and missing latency, first tries/retries, latest
attempt semantics, page reach, attempt completion and fixed query counts. Browser smoke uses designer-only and
designer-with-Technical roles, verifies hidden teacher links and denied direct teacher/Technical URLs, CSV output,
keyboard chart-data fallback, rendered chart geometry and horizontal overflow at 1366px/390px. Screenshots cover
all four screens and the empty state. Existing tests are retained and rerun.
