# DEAFBOY Live Experience — ECC pilot

Project-local, selective adaptation of [ECC](https://github.com/affaan-m/ECC), MIT (see docs/ecc-pilot/LICENSE). No global plugin, hooks, external MCPs or automatic installation are required.

- Read README.md, CONTRIBUTING.md and SECURITY.md before changes. Inspect the actual code and tests before proposing edits.
- Keep changes on the current experimental branch; no deployment, production access, real event data, Telegram delivery, credentials, commits or pushes without explicit authorization.
- For substantial changes, use the ecc-explorer agent for targeted investigation, then make a minimal implementation in the main agent and ask ecc-reviewer for independent review. Use at most two subagents; skip delegation on trivial tasks.
- For authentication, votes, requests, imports and administration, use the ecc-security-review skill. For final checks, use ecc-verification.
- Use isolated Docker demo and smoke tests documented in README.md; never reuse production volumes or credentials.
- Report actual checks and failures, untested items and remaining risks. Never claim a test or deployment passed without evidence.
- Do not install dependencies or run external commands solely because an upstream ECC example suggests them. Keep permissions unchanged.

First pilot: ask Codex to use ecc-explorer and ecc-reviewer to inspect the request/voting flow without changing files, then summarize findings and test gaps with file references. Review the pilot before merging.
