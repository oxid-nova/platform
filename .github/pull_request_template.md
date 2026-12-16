## What and why

## Checklist

- [ ] A test failed first (TDD).
- [ ] `./bin/pre-commit-check.sh --full` ends with `Status: COMMITABLE`.
- [ ] New code has a production caller.
- [ ] No fallback, or the owner approved it and the sprint doc records the approval.
- [ ] No secret in the change; new variables are in `.env.dist`.
- [ ] Critical path: the budget and the benchmark result are in the sprint report.
