---
name: ecc-security-review
description: Review DEAFBOY Live PHP and browser code for authentication, authorization, input validation, voting, requests, imports, secrets and sensitive operations.
license: MIT
---
# Security review

Adapted from ECC .agents/skills/security-review/SKILL.md (MIT), blob 3a83447a7dacec888cabff7150ac682546669bae. See docs/ecc-pilot/LICENSE.

1. Identify entry points and trust boundaries; inspect existing protections before reporting issues.
2. Check request methods, server-side validation, size limits, authorization on every admin operation, session handling and CSRF controls.
3. Check context-appropriate output escaping, parameterized SQL where used, path traversal and upload/import validation where relevant.
4. Review rate limits and repeated votes/requests, error responses, logging and secret handling without printing secrets. Check that demo mode cannot send Telegram messages.
5. Check browser security headers and deployment assumptions; distinguish what is controlled by the app from external infrastructure.
6. Report severity, file/line, evidence, impact, minimal fix and a regression test for each verified issue. Label hypotheses and not-applicable checks.
7. Do not execute live attacks, send messages, access production or modify files during a review unless separately authorized. Use fictional data and isolated demo tests only.
