# Progress ledger

Plan: Obsidian vault, `Projects/Brain Alt Text/Production Plugin Plan.md`. Record only results that were actually run.

## Milestones (plan section 13)

| Milestone | Status | Notes |
| --- | --- | --- |
| 1. Repo, tooling, AI Client verification | done, except a live provider call | See `ai-client-notes.md`. A live call needs the owner's approval. |
| 2. Image preparation, prompt, vocabulary, output policy, gateway, tests | done | `Generation_Service::suggest()` runs the whole pipeline and saves nothing. |
| 3. Alt text protection on save, upload hook, job table, rate limits, cron worker | done | Uploads are queued and processed once a site has consent, `enabled` and `auto_uploads`. |
| 4. Library scan, queue controls, settings and review screens, REST | done | Media > Brain Alt Text with the tabs Overview, Images and Settings, and a box on the attachment screen. |
| 5. Security, concurrency, multisite and performance tests | next | |
| 6. Plugin Check, readme, privacy text, clean install, release ZIP | open | |

## Test runs

2026-12-25, milestone 4, `OK (158 tests, 884 assertions)` on each of:

| WordPress | PHP |
| --- | --- |
| 7.0 | 8.2.0 |
| 7.0 | 8.5.11 |
| 7.1.2 | 8.5.11 |
| 7.2 | 8.5.11 |
| 7.1.2, multisite | 8.5.11 |

All providers in the tests are fakes registered in the real core registry. `ConcurrencyTest` uses six real processes. Lint is clean and Plugin Check reports no errors on the built package. Uninstall was checked with a manual script: data is kept by default, and alt text is kept always. The screens were clicked through in headless Chrome on a disposable WordPress 7.2 site with fake providers: approval, model list, library run, pause, cancel, one test image, review, marks and the attachment screen, without JavaScript or PHP errors. This walkthrough is not an automated test in the repository. The multisite run repeats the same tests; isolation between sites has no test of its own yet. The CI workflow has not run on GitHub.

## Decisions that differ from the plan

- The model is bound with `using_model()` instead of the provider restriction plus support check shown in section 4.2.
- Widening the data sent (attachment titles) revokes consent, like changing the provider.
- Prohibited terms also match when written joined or split ("RivalBrew" for "Rival Brew").
- PNG and WebP sources are sent as PNG, so transparent images do not get a black background.

- Two tables instead of one: `brain_alt_text_jobs`, and the one-row `brain_alt_text_state` with request counters and the worker lock.
- The worker is a single event scheduled only while work waits, not a permanent one-minute heartbeat. A daily event restores it if it gets lost.
- Problems that affect every image (credentials, missing provider or model, blocked AI) stop the worker until settings are saved, instead of failing the queue.
- Removing alt text by hand marks the image as `manually_cleared`. That record is never purged, so automation does not fill it again.
- If any setting that shapes the text changes during a request, the result goes to review.
- Days are UTC days. The minute limit counts clock minutes, so two full minutes can follow each other directly.
- The settings form does not use `register_setting()`. Its callback runs on every change of the option, so submitted values and recorded consent could not be told apart. Consent has its own form.
- The library run walks through the images twice: first it only counts, then it queues after the administrator confirmed.
- A suggestion for one image is a normal queue row in review, so it survives a reload. If it fails, the earlier row is restored.
- Rejected suggestions are kept forever, like manually cleared images. Canceled images can be queued again by a new library run.
- Approved text must pass the same rules as generated text. Other text can still be entered in the normal alt text field.
- On the attachment screen a suggestion is copied into the alt text field of WordPress and saved with Update.
- There is no `GET /jobs` route. The image list is printed by the server.
- Pause stops all background work of the site, including uploads. Uploads are still queued.

## Known gaps

- Alt text cleared by hand *before* the plugin had a job for the image cannot be recognized as intentional.
- Core has no unique key on post meta. A plugin that writes alt text directly to the database in the instant after the save check can still create a second row.

- Developer hooks (section 7) and WP-CLI commands (P1) are not added yet.
- No screen reader was used to check the screens.
- Imagick is not installed on the development machine. Metadata removal is tested with a simulated editor that keeps all metadata.
- Without the `intl` extension, non-ASCII text cannot be checked reliably against the deny list, so it goes to review.
