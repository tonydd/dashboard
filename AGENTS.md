# AGENTS.md — dashboard

Notes for coding agents working in this repository.

## Architecture conventions

- **Key-value storage**: application state that is not a business entity
  lives in the `KeyValue` entity/table (`symfony/src/Entity/KeyValue.php`).
  Add a case to the `App\Enum\KeyValueKey` enum and read/write through
  `KeyValueRepository` (`getValue`, `getUpdatedAt`, `setValue`). The
  `updated_at` column is maintained automatically by `setValue`. Do not
  create one-off tables for such state.

## Environment

- Production deploys run from the host via `scripts/deploy-prod.sh [branch]`
  (default `main`); secrets live in a GPG-encrypted tar archive, managed by
  `scripts/{read,add,copy,update}-prod-env.sh` (see
  `docs/PRODUCTION_DEPLOYMENT.md`).
- Local dev runs through Docker Compose (`compose.yml`): `php` on
  `localhost:8000`, camera signaling WebSocket on `localhost:8081`.

## Testing

- Full test suites (PHPUnit, Playwright E2E) are run by GitHub Actions
  (`.github/workflows/tests.yml`): do not run entire suites at the end of a
  task. When a quick check is useful, run only the test files covering the
  change.
