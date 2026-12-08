# Security scan: FA-31

**Recommendation:** PASS_WITH_NOTES (0 critical, 0 high, 0 medium, 0 low, 1 info)

- **A01/A07 (access, auth):** the hold check runs only after HMAC verification, so an unsigned request can't use it, and signature failures still return 401. The freelib path is unchanged.
- **A03 (injection):** no SQL is built from input. The hold list comes from an env var set by an operator and is parsed with preg_split, so nothing from callers can change it.
- **A04 (design):** the response for a held address has the same shape as the existing "no email" skip, so it doesn't reveal that an address is held. It fails safe: an empty or unset list holds nothing and changes nothing. The hold never re-adds, re-enables or blocklists anyone.
- **A09 / data protection:** hold log lines carry the domain only (tested). Info: older log lines still name addresses for every subscriber.
- **Secrets:** none added. The test uses a fixture HMAC secret and @example.test identities.
- **Dependencies:** none added.
