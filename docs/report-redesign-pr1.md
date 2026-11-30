# Teacher reporting redesign — PR 1

## Scope and plan

Base: `feature/seleda-alignment` at `620e32199bcfffafb5def6b836fedaa22821b889`.
Delivery branch: `feature/report-redesign` only. No existing branch is modified.

1. Audit existing report routes, grading semantics and IOMAD APIs.
2. Separate Technical permission from teacher access, including legacy URLs and the raw-track external API.
3. Add activity-scoped teacher Overview, Learners, Questions and learner screens using Mustache and Moodle charts.
4. Verify permissions, groups, fixed query count, missing data and mobile layouts. Capture native Moodle screenshots in CI.

Designer screens/anonymisation (PR 2), company dashboards/caching/exports (PR 3) are deliberately deferred.
The SCORM player, tracking writes, gradebook logic and subscriber own-results path are unchanged.

## Access boundaries

The existing `viewreport` archetypes are unchanged. `viewdesignanalytics`, `viewtechnical`, `viewsummary` and
`viewfollowup` have no default role grants. Technical has `RISK_PERSONAL`. The role-selection setting still grants
only the existing teacher capability, never the new capabilities. No production roles are created.

Teacher requests recheck activity visibility, course access, module permission and allowed activity groups.
Learner requests additionally use `groups_user_groups_visible`. Raw technical requests require both `viewreport`
and `viewtechnical` in PR 1; PR 2 will add the separate anonymised designer presentation. No designer identity
route is introduced here. Own-track API access remains unchanged for subscriber/player compatibility.

`report.php` defaults and the two legacy learner URLs redirect to the canonical teacher route. Legacy report
modes and raw-track downloads require Technical permission. AJAX Technical selection is checked independently.
Friendly denied teacher/technical pages keep HTTP 403. Login remains required.

## Data decisions and limitations

- The teacher report defaults to the latest recorded Moodle attempt, including its last submitted answer per
  revisioned question. This is not necessarily the gradebook's chosen attempt.
- `locallib.php::seledascorm_grade_user()` uses `whatgrade`: first, last completed, highest or average attempt.
  `seledascorm_grade_user_attempt()` uses `grademethod`: 0 learning-object completion count, 1 highest SCO score,
  2 average SCO score, 3 sum. PR 1 reuses the read-only aggregate semantics and never writes grades.
- Completion-count grading is excluded from assessment-score percentages. Missing values show an em dash;
  genuine zero assessment scores remain zero. Unknown progress is labelled separately, not invented as completion.
- The class includes the existing eligible active roster plus previously tracked participants, within permitted
  groups. Staff are not silently removed. A not-started participant can still open a useful learner report.
- Unanswered items need exported question metadata or an observed question with a stable identity. Arbitrary
  unreported HTML questions cannot be enumerated. Missing answer keys remain an em dash; no JavaScript is executed
  to infer an answer. Open writing with neutral feedback stays unassessed.
- Page comparisons use assessed question counts. Partial credit is labelled explicitly in the learner table
  and counted with incorrect answers in the stacked bars. Unassessed responses are excluded from accuracy.
- Active time is the existing sum of recorded block times. It is not an assessment of mastery. No tracking
  session or overlap behaviour is changed in this PR.
- Query count is independent of class size: one roster query, one ordered track recordset, page/catalogue reads
  dependent on package size. One attempt's raw events is held at a time; only compact answers are retained.
  No speculative indexes or schema migrations are added. Package version suffix is incremented for capability registration.

## IOMAD source verification

Verified against the supplied `IOMAD_405_STABLE` branch, pinned for this audit to
`251a02dabd8e32bb94d6b2817c5888946f1c4bc8`. The installed site's exact patch commit was not supplied.

- [`iomad::get_my_companyid($context, $required = true)`](https://github.com/iomad/iomad/blob/251a02dabd8e32bb94d6b2817c5888946f1c4bc8/local/iomad/lib/iomad.php#L83)
  considers the selected editing company, company membership and host configuration. It can redirect when required.
  It is not sufficient by itself to authorise a company-scoped report.
- [`company::by_userid($userid, $login = false)`](https://github.com/iomad/iomad/blob/251a02dabd8e32bb94d6b2817c5888946f1c4bc8/local/iomad/lib/company.php#L140)
  supplies the user's company object or false.
- [`company::get_menu_courses(...)`](https://github.com/iomad/iomad/blob/251a02dabd8e32bb94d6b2817c5888946f1c4bc8/local/iomad/lib/company.php#L3407)
  is an instance method with shared/licensing/visibility options. Company course membership is stored in
  `company_course`; multi-company ownership must be checked explicitly for PR 3.

IOMAD helper functions **used at runtime in PR 1: none**. Activity-scoped standard Moodle APIs are sufficient.
The existing Seleda reports primary navigation still opens the permitted course/activity catalogue; activity
report links lead to the teacher screen. Company/dashboard navigation remains a PR 3 decision.

## Verification

Standalone report regressions and new pure teacher-data tests run locally. Native PHPUnit tests cover
capability defaults, Technical API denial, separate groups, latest/selected attempts, template rendering and
query-count independence. Native browser smoke covers all four screens at 1366 and 390 px, chart data tables,
filter navigation and denied/empty states. CI stores screenshots per screen as `teacher-report-screenshots`.

The legacy branding test requires the protected `editor/` source, excluded from the isolated local working
copy. It remains enabled in CI against the complete repository; no test is deleted to hide that local limitation.

This report UI and its new capabilities are specific to `mod_seledascorm`; the upstream twin-plugin workflow
does not authorise changes to another repository. No sibling PR is part of the user-approved scope.
