---
name: ecc-verification
description: Verify DEAFBOY Live changes using the repository's isolated Docker smoke tests, security checks and diff review before declaring work complete.
license: MIT
---
# Verification loop

Adapted from ECC .agents/skills/verification-loop/SKILL.md (MIT), blob 1a0dca129ea345708f94d237890e40e7caf18d13. See docs/ecc-pilot/LICENSE.

1. Inspect README.md and tests/smoke.sh. Confirm test dependencies, isolation and available port before executing.
2. Review git status and diff; check for unrelated changes, secrets and unintended configuration changes. Do not print secret values.
3. For changed PHP files, run PHP syntax checks using the available local PHP or an authorized isolated container. Do not install tooling automatically.
4. If Docker, curl and ripgrep are available and local execution is authorized, run the documented bash tests/smoke.sh from the repository root. Inspect its exit status and relevant output. Do not use production volumes or credentials.
5. Review expected behavior and regression cases; apply ecc-security-review to sensitive changes. Do not invent coverage metrics.
6. Report build/lint, smoke tests, security review and diff as PASS, FAIL, NOT RUN or NOT APPLICABLE, with evidence and blockers. Report deployment/target verification separately; it is not part of this pilot.
7. Do not deploy, push or modify production. If a check fails, explain the failure and next permitted action.
