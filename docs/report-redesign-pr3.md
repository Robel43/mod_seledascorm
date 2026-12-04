# PR 3: school and management dashboards

Plan: verify the IOMAD405 ownership/context APIs; separate company managers from system management; cache progress-only
facts; project aggregates with suppression before parent totals; add school/management templates, charts and exports;
test Moodle and IOMAD permissions, cache invalidation and browser layouts; rebuild the complete plugin.

## Scope and permissions

`analytics.php` is outside courses and appears as “Seleda dashboards” in primary navigation when authorised.
It does not replace teacher/designer routes. No roles or capability grants are created in production.

- Management: `viewsummary` at system context. Aggregate output only. A URL cannot enable named follow-up.
- Standard Moodle school view: course/category-scoped `viewsummary`, plus course access. Named Not started additionally
  requires `viewfollowup` in each selected course. Separate-group boundaries still apply to named results.
- IOMAD school view: real unsuspended company-manager membership (managertype 1), `viewsummary` in its company context,
  and verified exclusive company-course ownership. Company/department managers cannot turn inherited system summary
  permission into all-company management. Department-only managers fail closed until a department policy is specified.
  Suspended manager memberships and existing company-context role assignments remain tenant-bound, so suspension
  cannot accidentally convert an inherited system grant into global access.
- Tenant selection is revalidated against membership. Session-selected or URL-selected companies alone are not authority.
- Multi-company courses are excluded from company aggregates; site admins alone receive the named ownership warning.
  Unassigned courses are a separate management group. Suspended companies are excluded.

## Verified IOMAD APIs

Source: `iomad/iomad`, `IOMAD_405_STABLE`, commit `251a02dabd8e32bb94d6b2817c5888946f1c4bc8`.
Used: `iomad::get_my_companyid($context, false)`, `core\\context\\company::instance($id)` and
`(new company($id))->get_menu_courses(false, false, false, false)`.
Company-context gates use `iomad::require_capability` and `iomad::has_capability` with the verified company id,
including IOMAD's company-role restrictions rather than only Moodle's generic permission result.
The menu excludes shared/non-company/default entries; `{company_course}` ownership is also independently verified.
`company::by_userid` was verified but is not trusted as an authorisation gate because it accepts session selection.
IOMAD is detected with `core_component::get_plugin_directory`; missing IOMAD tables fail closed, not open to Moodle scope.

## Data definitions and limits

- Current active enrolments with `savetrack` form the cohort; staff are not silently removed. IOMAD cohorts additionally
  require active membership in the course's owning company. No account profile fields are read for aggregate pages.
- Completion is SCORM course completion: all eligible, reportable SCORM activities completed; it is not Moodle course
  completion. A participant is Not started only when none of those activities has actual start/progress evidence.
- Scores use each learner's latest recorded attempt by cutoff, then mean assessed activity percentages per learner,
  and an equal-weight mean across learners. Learning-object completion-count grades are not assessment percentages.
- Existing tracking does not preserve every historical mutation. If an attempt was updated after a historical cutoff,
  that attempt's old status/score is unknown, rather than copied backwards or treated as zero. Trends are unavailable
  when the baseline is unknown or suppressed. The eligible cohort is current enrolments, bounded by enrolment start.
- Activity uses recorded visit starts, event offsets and tracking-save timestamps. Weekly/monthly series are sparse
  observations, not a claim of complete audit history. Missing history stays null; no observations are fabricated.
  Weekly/monthly boundaries use the viewer's Moodle timezone; cached facts retain absolute timestamps.
- Monthly completions use saved completed/passed status timestamps, deduplicated by learner/month. Re-saved statuses
  may move the observable completion timestamp; immutable historical completion events are not available in old data.
- School defaults to eight weeks; management to 30 days. Filters remain visible. Unknown/missing values display —.
- Management suppression defaults to 5 distinct learners, configurable. Small activity cohorts are removed before
  course/company/global aggregation, preventing subtraction from parent totals. Suppressed rows retain labels but
  no numeric values. Sparse time buckets are suppressed as well. All exports share this projection.

## Caching and performance

Application cache `summary`, TTL 600 seconds, contains only internal enrolment/progress facts, never names, emails,
question answers or suspend data. Activity/company/package revision separate entries. Live catalogue and capabilities
are rechecked before any cache read. Scheduled `summary_cache` purges entries every ten minutes; tracking and grading
write paths are untouched. Named follow-up bypasses the cache and rechecks active cohort and groups before reading names.
Progress facts use a fixed number of database queries independent of learner count. Cache hits avoid those reads.
No new table or index is added without query-plan evidence. Packaging version suffix is bumped to register caches/tasks.

## Exports

The aggregate-only audience rules take precedence over the generic “one row per learner/answer” export wording:
dashboard summary is one row per course, detail one row per activity. Neither file contains individual answers or
learner identities. The separately permitted school Not started export contains names, course, class and enrolment
date only. Moodle dataformat generates CSV; spreadsheet formulas are escaped. Follow-up never appears for management.

## Validation

Existing tests retained. New standalone and native tests cover historical unknowns, true zero, unique participants,
company/course boundaries, shared ownership, session tampering, small-group parent/export suppression, cache hits and
scheduled invalidation, query-count independence, live group-scoped follow-up and names visibility. CI runs actual
Moodle405 and IOMAD405 installations. Standard Boost browser smoke captures school/management screens at 1366/390px,
checks charts and keyboard data tables, denies cross-role/filter/CSV tampering, and checks no horizontal overflow.

PRs 1–3 remain separate commit sets in the same existing PR because only `feature/report-redesign` was authorised.
Neither protected branch is merged or modified. No player, tracking, gradebook, subscriber-result, protected-folder
or non-English-language changes are included. This is Seleda-specific reporting, not a shared editor/twin-plugin fix.

## Shared reports entry point

The existing `/mod/seledascorm/dashboard.php` remains the single primary-navigation link, named Seleda reports.
School/management audiences enter their permission-scoped summary from there; teachers keep the existing course/activity
selection, and designer-only audiences receive a permission-filtered activity catalogue. Underlying report URLs and
exports remain available and retain their independent access checks. Report pages mark Seleda reports active instead
of Home. No front-page, Moodle Dashboard, login landing setting or core navigation is changed.
The upstream mod_exeweb issue search has no Seleda reporting match and its source has neither this dashboard.php nor
the Seleda hook_callbacks.php; this correction is specific to Seleda's added report navigation.

## Report-role settings and company directory

Site administration > Plugins > Activity modules > Seleda now has four role multiselects, including custom Moodle
roles. Teacher report roles retain the existing reversible View reports grants. Designer roles receive anonymised
design analytics. School admin roles receive viewschoolreports and named follow-up. Management roles receive only
viewmanagementreports. New selectors start empty and never assign roles to users. Role-definition grants apply where
the role is assigned; management requires a system assignment, IOMAD school users still require verified active
Company Manager membership, and ordinary course/group/hidden-content restrictions remain in force.

The new school capability is distinct from global management, preventing an inherited school grant from selecting
management. Legacy viewsummary setups continue to work. Multiple report audiences open a report chooser; every target
keeps its independent authorisation. No selector grants raw technical access or removes pre-existing permissions.
New grants have separate audited snapshots, require moodle/role:manage, reject Prohibit atomically, and restore only
plugin-owned permissions on deselection while preserving subsequent administrator overrides.

The global IOMAD Schools filter reads the active company directory independently of SCORM/activity ownership and
learner tracking. Empty companies are selectable, appear on Schools with missing measurements shown as —, and do not
contribute fabricated zero grades. Suspended companies are excluded. School-scoped catalogues expose only their own
company metadata. Company/course ownership checks, shared-course exclusion and cache-time authorisation remain intact.
Native IOMAD tests cover the full directory, empty-company selection/rendering, suspended-company denial and scoped
company metadata. Moodle/IOMAD tests cover role bundles, reversibility, prohibition, grants without role-management
permission, school/global separation and named access. Browser fixtures exercise the actual new setting grants.
