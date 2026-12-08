# Security scan: FA-31

**Recommendation:** PASS_WITH_NOTES (0 critical, 0 high, 0 medium, 0 low, 1 info)

- **A01/A07 (access, auth):** on the Freemius path the hold check runs only after HMAC verification, and signature failures still return 401. On the freelib path (added 8 Dec) it runs before FreelibGuard and returns the identical `{"success":true}` body, so a scripter can't tell a held address from any other outcome. That keeps CLAUDE.md's "never make rejections distinguishable" rule. Held freelib submissions aren't recorded in freelib_submissions, which is acceptable: they create nothing, so they need no rate budget.
- **A03 (injection):** no SQL is built from input. The hold list comes from an env var set by an operator and is parsed with preg_split, so nothing from callers can change it.
- **A04 (design):** the response for a held address has the same shape as the existing "no email" skip, so it doesn't reveal that an address is held. It fails safe: an empty or unset list holds nothing and changes nothing. The hold never re-adds, re-enables or blocklists anyone.
- **A09 / data protection:** hold log lines carry the domain only (tested). Info: older log lines still name addresses for every subscriber.
- **Secrets:** none added. The test uses a fixture HMAC secret and @example.test identities.
- **Dependencies:** none added.
