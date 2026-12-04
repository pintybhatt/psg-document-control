# Phase 15 — Management Requirements and SOP Alignment

## Status

Local development and focused corrective verification completed
on 4 December 2026.

Branch: phase-15-management-sop-alignment
Starting baseline: 298b084
Final implementation checkpoint: 1ab9e7a

No GitHub push, pull request, release tag, UAT deployment
or Production deployment has been performed.

## 15.1 — Management Requirements Assessment

- Reviewed management feedback and XPPL document control requirements.
- Assessed existing numbering, retention, review scheduling,
  template management and organizational authorization.
- Distinguished technical corrections from management policy decisions.

## 15.2 — Document Numbering

- Corrected official outgoing numbering configuration support.
- Preserved existing numbering identities, counters and history.
- Preserved versioned configuration and duplicate protection.
- Deferred LTR-to-LOT conversion pending management approval.
- Existing deployed numbering configurations require review.

## 15.3 — Document Retention

- Added configurable category-level retention policies.
- Supports registration-date and document-date retention bases.
- Preserves immutable retention snapshots for registered documents.
- Existing documents remain unconfigured where no policy was approved.
- No automatic document deletion or disposal.
- No unapproved retention periods assigned.

## 15.4 — Review Scheduling and Register Usability

- Added authorized review-date adjustments with mandatory reasons.
- Preserved append-only adjustment history.
- Integrated effective review dates with reporting and dashboards.
- Improved Incoming, Outgoing and Controlled Document registers.
- Defaulted registers to all authorized departments within the site.
- Consolidated optional filters and improved detail navigation.
- Standardized table sorting, alignment and date presentation.
- Preserved authorization before pagination and export.

## 15.5 — Templates and Electronic Filing

- Supports DOCX, DOC, XLSX, XLS and PDF templates.
- Supports direct file upload and linked controlled-document sources.
- Supports draft editing, publication, replacement and version history.
- Preserves historical versions and retirement controls.
- Added secure PDF preview and controlled file downloads.
- Improved template details and publication dialogs.
- Standardized document file-upload controls.
- Extended file verification, backup and restore to direct templates.
- Preserved original filenames and private storage identities.
- No SharePoint integration or automatic document generation.

## 15.6 — Standard Roles and Governance

- Updated recommended operational standard-role permissions.
- Document Controller: 20 to 26 permissions.
- Department User: 9 to 10 permissions.
- Viewer: 5 to 6 permissions.
- Added standalone Document Templates navigation.
- Enabled authorized company, site and department template reading.
- Preserved exact site membership for ordinary template managers.
- Global System Administrator has site template administration access.
- Linked confidential sources retain document-specific safeguards.
- Existing role grants require explicit reviewed application.
- DEV standard-role grants were reviewed and applied.
- UAT and Production grants have not been changed.

## 15.7 — Assessment and Corrective Verification

Independent Antigravity assessment returned READY with
zero P0/P1 findings and two P2 findings.

Both P2 findings were corrected:

- Operational department selection is preserved when visiting
  Document Templates within the same site.
- Denied template preview/download audits include template identity.

Full SQLite regression subsequently identified two failures:

- Outdated System Administrator template-access expectation.
- Repeated site-level authorization queries during department
  workspace construction.

Both failures were corrected and passed focused retesting.

Workspace context queries reduced from 206 to 17.
The existing maximum of 25 queries was preserved.

## Final Verification Evidence

- Full SQLite execution: 1,485 tests, 11,176 assertions,
  two failures and seven skips before final corrections.
- Focused SQLite corrective regression: 30 tests,
  486 assertions passed.
- Workspace and audit correction: 32 frontend tests and
  33 SQLite tests with 259 assertions passed.
- Final focused MySQL: 35 tests, 572 assertions passed.
- MySQL version: 8.4.13.
- SQLite workspace context queries: 17.
- MySQL workspace context queries: 17.
- Full frontend: 478 tests across 39 files passed.
- Production frontend build passed.
- Document integrity: seven files checked, zero failures.
- All DEV migrations applied.
- DEV database unchanged during final verification.
- Dedicated MySQL test container stopped.
- Working tree clean at implementation checkpoint.

## Phase 15 Database Migrations

- 2026_12_03_032109_add_document_retention
- 2026_12_03_035532_create_controlled_document_review_adjustments_table
- 2026_12_03_131500_expand_template_catalogue_supported_formats
- 2026_12_03_140500_support_direct_template_uploads_and_versions

All four migrations have been applied in DEV.

## Outstanding Management Decisions

- Final approval of LTR-to-LOT numbering transition.
- Approved retention periods and applicable retention bases.
- Approved review intervals and initial review-date policy.
- Formal governance responsibilities and delegation arrangements.
- Approved official template content and electronic filing conventions.
- Bulk-export denial audit policy for SQL-excluded documents.

No automatic policy changes should be made without approval.

## UAT and Production Release Prerequisites

- Complete release CI verification.
- Back up the database and private document storage.
- Verify migration account privileges, including trigger and ALTER access.
- Apply and verify the four Phase 15 migrations.
- Review existing official outgoing numbering configurations.
- Review and explicitly apply approved standard-role grant additions.
- Preserve existing custom roles, assignments and confidentiality controls.
- Verify private storage permissions and upload-size configuration.
- Verify ordinary attachments and direct template files.
- Perform functional acceptance in UAT before Production release.

## Verification Limitations

The complete SQLite suite was not repeated after the final
two corrections. Both failures passed focused retesting.

The complete MySQL suite was not repeated at the final checkpoint.
Earlier focused MySQL verification supports the individual features.

A separate integrated four-migration rollback exercise and mixed-file
backup/restore exercise were not repeated during final verification.

Frontend tests passed with non-blocking test-environment warnings.

Cross-site workspace preference behavior was not separately tested.

Detailed manual acceptance of every template lifecycle operation
and Lao-language screen remains incomplete.

Technical implementation is locally complete, but formal SOP
compliance and deployment acceptance remain subject to approval.

## Implementation Commit History

```text
f51a49c Fix historical MySQL membership rollback assertion
daf04a7 Fix XPPL official outgoing numbering configuration
c3e6a3f Add configurable document retention management
11fb5fe Add controlled document review scheduling and due date adjustments
b3cbbe3 Improve controlled document register and authorized department listing
040b748 Fix date-dependent calendar test
7dc2c82 Unify document registers and authorized department access
2940fe6 Align export audit tests with SQL visibility filtering
6c7511d Standardize application-wide table sorting and alignment
b3ddedd Complete document template management and standardize file uploads
127b017 Complete standard role governance and operational template access
f8e218d Preserve workspace preferences and improve template denial audit
1ab9e7a Restore workspace query efficiency and align administrator access test
```
