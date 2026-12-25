# Progress ledger

Plan: Obsidian vault, `Projects/Brain Alt Text/Production Plugin Plan.md`. Record only results that were actually run.

## Milestones (plan section 13)

| Milestone | Status | Notes |
| --- | --- | --- |
| 1. Repo, tooling, AI Client verification | done, except a live provider call | See `ai-client-notes.md`. A live call needs the owner's approval. |
| 2. Image preparation, prompt, vocabulary, output policy, gateway, tests | done | `Generation_Service::suggest()` runs the whole pipeline and saves nothing. |
| 3. Alt text protection on save, upload hook, job table, rate limits, cron worker | next | The rate limiter must exist before anything user-facing calls the service. |
| 4. Library scan, queue controls, settings and review screens, REST | open | |
| 5. Security, concurrency, multisite and performance tests | open | |
| 6. Plugin Check, readme, privacy text, clean install, release ZIP | open | |

## Test runs

2026-12-25, `OK (78 tests, 309 assertions)` on each of:

| WordPress | PHP |
| --- | --- |
| 7.0 | 8.2.0 |
| 7.0 | 8.5.11 |
| 7.1.2 | 8.5.11 |
| 7.2 | 8.5.11 |

All providers in the tests are fakes registered in the real core registry. No multisite run yet. The CI workflow has not run on GitHub.

## Decisions that differ from the plan

- The model is bound with `using_model()` instead of the provider restriction plus support check shown in section 4.2.
- Widening the data sent (attachment titles) revokes consent, like changing the provider.
- Prohibited terms also match when written joined or split ("RivalBrew" for "Rival Brew").
- PNG and WebP sources are sent as PNG, so transparent images do not get a black background.

## Known gaps

- Developer hooks (section 7) are not added yet.
- Imagick is not installed on the development machine. Metadata removal is tested with a simulated editor that keeps all metadata.
- Without the `intl` extension, non-ASCII text cannot be checked reliably against the deny list, so it goes to review.
