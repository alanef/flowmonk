# Security Scan: FA-32

**Date:** 2026-12-08. **Scanned by:** AI Assistant. **Recommendation:** PASS_WITH_NOTES.
**Commit range covered:** the single FA-32 commit on local branch `feature/FA-32-freelib-quota`.
No out-of-range commits.

**Files:** `campaign-list-builder/src/FreelibGuard.php`, `campaign-list-builder/src/WebhookHandler.php`,
`shared/src/SequenceDatabase.php`, `drip-controller/tests/freelib-guard-test.php`, docs.

| Severity | Count |
|---|---|
| Critical, High, Medium | 0 |
| Low | 0 |
| Info | 1 |

Known limits are recorded outside the repository.

## Findings

- **Info (A09):** drop log lines carry the reason, IP and receiving host, never the address or site URL.

## Checklist

- **A03 injection:** all SQL is prepared with bound parameters. The site URL is parsed with `parse_url`, and the host is validated against a hostname pattern or an IP before use. It is stored only as SHA-256.
- **Input validation:** `install.url` is type-checked (string only). A malformed value is `invalid`, with the same response.
- **Secrets:** none added. Env vars are numeric limits only.
- **Data protection:** no new PII is stored. Email, IP and site are hashed, as before.

## Instrument check

This class of defect (rate-limit counting) has never been fixed before, so the
sweep is UNVALIDATED against a prior fix. The mutation table in verification.md
(M1 reproduces the original defect) stands in as the control.
