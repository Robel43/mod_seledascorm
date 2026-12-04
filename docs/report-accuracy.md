# Reporting accuracy

All reporting audiences use the same current eligible participant SQL: active account, active savetrack enrolment
within its dates, applicable company ownership and active company membership, plus the permitted group scope.
Historical tracking stays stored but does not silently add former/suspended learners. Summary cache hits recheck
eligibility (one roster query); tracking and grade facts remain cached for ten minutes.

Question accuracy is fully correct assessed submissions / assessed submissions. Partial credit is not fully correct.
Answer rate is submitted / reached. Reached-but-unanswered learners enter teacher review; unreached learners do not.
Hardest-question rankings require five assessed submissions. Designer skipped flags use reached-but-unanswered,
with no skipped signal for unreached pages. First try explicitly refers to the latest Moodle attempt.

Progress and answers retain latest-attempt semantics. Reported grades respect highest/average/first/last-completed
attempt selection. One scoped bulk gradebook read takes saved final grades, including overrides and explicit missing
grades, ahead of the configured SCORM fallback. Reports never write grades. Learner detail labels its gradebook or
configured grade separately from the selected-attempt score. Completion-count grading is not an assessment percentage.
Missing grades stay missing, true zero stays zero, and all score distributions use the same five bands.

Management defaults to six months. Buckets outside the selected window are omitted. Monthly completion is a
percentage among current eligible participants enrolled by each month-end. Overwritten historical states stay
unknown. This is not an immutable historical enrolment-cohort rate: former enrolments and previous company
memberships cannot be reconstructed. School weekly charts remain active-learner counts. Privacy suppression still
precedes aggregation, with a coverage notice on dashboards and aggregate CSVs.

Role settings, access boundaries, company-directory fixes, full-page reports and protected branches are preserved.
Native tests cover eligibility, cached removal, gradebook overrides/missing grades, attempt rules, question
denominators and unreached questions on Moodle and IOMAD. Existing tests are updated for the corrected definitions.
This logic is Seleda-specific; the sibling mod_exeweb has no corresponding reporting helpers.
