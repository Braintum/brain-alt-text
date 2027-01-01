# Progress ledger

Plan: Obsidian vault, `Projects/Brain Alt Text/Production Plugin Plan.md`. Record only results that were actually run.

## Milestones (plan section 13)

| Milestone | Status | Notes |
| --- | --- | --- |
| 1. Repo, tooling, AI Client verification | done | See `ai-client-notes.md`. Live: OpenAI only, one image. Further live calls need the owner's approval. |
| 2. Image preparation, prompt, vocabulary, output policy, gateway, tests | done | `Generation_Service::suggest()` runs the whole pipeline and saves nothing. |
| 3. Alt text protection on save, upload hook, job table, rate limits, cron worker | done | Uploads are queued and processed once a site has consent, `enabled` and `auto_uploads`. |
| 4. Library scan, queue controls, settings and review screens, REST | done, redesigned in milestone 7 | Media > Brain Alt Text with the tabs Dashboard, Review and Settings. |
| 5. Security, concurrency, multisite and performance tests | done | See "Checks of milestone 5". |
| 6. Plugin Check, readme, privacy text, clean install, release ZIP | done, except the points for the owner | Version 1.0.0, submitted on 2026-12-27, not tagged. See "Checks of milestone 6" and `release.md`. |
| 7. Redesign of all screens after feedback from the owner | done | See "Milestone 7". |
| 8. Request log, and reasons for waiting images | done | See "Milestone 8". |
| 9. WP-CLI command for a server cron job | done | See "Milestone 9". |
| 10. Logo in the page header, Support tab | done | See "Milestone 10". |

## Test runs

2026-12-25, milestone 9: 202 tests. Multisite `OK (202 tests, 1247 assertions)`; single sites 1207 assertions, with the 5 multisite tests skipped. No failures on:

| WordPress | PHP |
| --- | --- |
| 7.0 | 8.2.0 |
| 7.0 | 8.5.11 |
| 7.1.2 | 8.5.11 |
| 7.2 | 8.5.11 |
| 7.1.2, multisite | 8.5.11 |

2026-12-27, minimum PHP version raised from 8.2 to 8.3 at the owner's request, without changes to the plugin's logic: 202 tests, no failures on WordPress 7.0 with PHP 8.3.35, WordPress 7.1.2 multisite with PHP 8.3.35 and WordPress 7.2 with PHP 8.5.11 (same assertion counts as above). Lint is clean with PHPCompatibility 8.3+. PHP 8.2 is no longer tested or supported; results for it in this file are from before the change.

All providers in the tests are fakes registered in the real core registry. `ConcurrencyTest` uses six real processes. Lint is clean and Plugin Check reports no errors on the built package. Uninstall was checked with a manual script: data is kept by default, and alt text is kept always. The screens were clicked through in headless Chrome on a disposable WordPress 7.2 site with fake providers: approval, model list, library run, pause, cancel, one test image, review, marks and the attachment screen, without JavaScript or PHP errors. This walkthrough is not an automated test in the repository. The multisite run adds `MultisiteTest`. The CI workflow passed on its first run on GitHub on 2026-12-25: lint, tests on WordPress 7.0 with PHP 8.2 and on the latest WordPress with PHP 8.5 (single and multisite), and Plugin Check.

## Milestone 10: logo and support

2026-12-27, at the owner's request. The logo (`assets/logo.svg`, a copy of `.wordpress-org/icon.svg`) is in the header of all tabs. The Support tab has the support page, the email address and technical details to copy. It also works when the database tables are missing. The details hold no site address, key, image or text, and the plugin sends nothing.

203 tests, no failures: WordPress 7.0 with PHP 8.3.35 and WordPress 7.2 with PHP 8.5.11 (1221 assertions, 5 multisite tests skipped), WordPress 7.1.2 multisite with PHP 8.3.35 (1261 assertions). Checked in headless Chrome on a disposable WordPress 7.2 site: logo, tab, copy button with and without the clipboard API, phone width, no JavaScript errors.

Afterwards the version of each script and stylesheet was tied to its file time (`Plugin::asset_version()`), because a browser could keep the old stylesheet and show the logo above the title. 204 tests on the same three setups, no failures (1222 assertions, multisite 1262).

2026-12-27, preparation of the submission: six new screenshots on a disposable WordPress 7.2 site, with drawn images, simulated answers and example log entries.

## Milestone 7: redesign

The owner found the first screens hard to use and saw no way to generate alt text on the image edit page. The cause of the second point was a bug: 670 of 693 images on that site are stored as `image/jpg`, not `image/jpeg`. The plugin treated them as unsupported and showed nothing.

- `image/jpg`, `image/pjpeg` and `image/x-png` are now supported. The real type of the file is still checked before sending.
- One control for one image in the Media Library list, the media popup and the edit screen.
- Media Library: column, filter and bulk action.
- Dashboard with setup steps, coverage, one main action, progress with a time estimate, and a guide.
- Settings in cards by topic. Provider, model and language are dropdowns. Choosing and approving a provider is one step.
- Approving a provider now loads its model list and proposes a small model. This sends no image.
- People can write alt text in the list, also without a provider.

Checked on disposable WordPress 7.2 sites in headless Chrome, with fake providers and with the official OpenAI plugin and intercepted answers: setup, approval, model list, settings, column, filter, bulk action, edit screen, popup, review, whole library run with pause and resume, and phone width. No JavaScript errors. With 100,000 images, counting the coverage takes about 0.85 s and a filtered list 0.4 to 0.9 s. Slow counts are reused for 30 seconds.

**Sites without WP-Cron** (`DISABLE_WP_CRON`, as on the owner's local site): queued work never started there. A library run or bulk action now continues from the open page through `POST /queue/work`, and late work can be continued with a button on the dashboard. Lock, limits, pause and approval apply as always. Checked in Chrome on a WordPress 7.2 site with WP-Cron disabled and fake providers: opening the dashboard or a foreign link starts nothing; a late upload, a bulk action and a library run with pause and resume finish; no JavaScript errors. New uploads still need a server job or that button.

## Milestone 8: request log

Asked for by the owner: a log of all requests with status and use, a date filter, pages, and cleaning up by hand and automatically.

- Table `brain_alt_text_log` (table version 3), one row for each request that was sent. The row is written first and completed after the answer, so an interrupted request stays visible. Requests before this version are not in it.
- Log tab: date range, quick ranges, status, what started it, rows per page, sums for the filter, pages, Empty log.
- Entries are deleted after 90 days (0 to 3650, 0 keeps them): by the daily cleanup, when the setting is saved, and when the tab is opened.
- Providers report tokens, not money or credits. The cost is an estimate from prices the administrator enters. They are removed when the model changes.
- An image that waits for the background work now says why, and has a Generate now button, in the Media Library, on the edit screen and in the Waiting list.

Checked in headless Chrome on a WordPress 7.2 site with fake providers and 130 example entries: pages, filter, sums, cleanup after a shorter time, empty log, prices, Generate now, phone width. No JavaScript errors. The token numbers of the live services were not checked with the log. During the work `test_parallel_clicks_send_one_request` failed once on a busy machine, because the fake request took only 0.1 s and a late process came after it. It now takes 1 s; 12 of 12 repeats passed.

The screenshots in `.wordpress-org/` do not show the Log tab yet.

## Milestone 9: server job

- `wp brain-alt-text work` does all due background work: library run, waiting images, daily cleanup. It uses the same worker, so approval, limits, Pause and the lock apply. `wp brain-alt-text status` only reads.
- The plugin notes each run. While the job ran in the last 10 minutes, a site with `DISABLE_WP_CRON` no longer asks people to keep a page open.
- Settings show whether the job runs, and the crontab line for the site.
- Problems such as a pause are warnings with exit code 0, so cron does not send a mail every minute with `--quiet`. A wrong option or missing tables are errors with exit code 1.

Checked on a WordPress 7.2 site without WP-Cron, with fake providers and the empty environment of cron: two commands at the same time sent 8 requests for 8 images. On the development Mac, `wp` alone does not work in cron, because cron does not find `php`; full paths do. WP-CLI 2.10 prints deprecation notices with PHP 8.5, also with `--quiet`.

## WordPress.org review

Submitted on 2026-12-27. First feedback on 2027-01-01, an automated pre-review (AUTOPREREVIEW, T1). It named no file or line. It raised two points:

- **Guideline 11, admin notices.** The notice about the PHP and WordPress version was shown on every admin screen and could not be dismissed. It now appears only on the Plugins screen (also in the network admin) and can be dismissed. All other notices are on the plugin's own page or answer a bulk action in the Media Library.
- **Originality in a crowded category.** The readme now starts with what the plugin focuses on: enforced word rules, review, decisions of people, privacy and cost. No feature was added for this.

Found while checking the rest: the settings form is now sanitized where it is read, each form handler checks its nonce itself, and the nonce on the attachment screen is sanitized. Two PHPCS exceptions for input and nonces are gone. Uninstall also deletes the coverage transient.

2027-01-01, WordPress 7.2, PHP 8.5.11: 205 tests, single site (1228 assertions, 5 multisite tests skipped) and multisite (1268 assertions). PHPCS and Plugin Check 2.1.0 on the build: no findings. Not run again on PHP 8.3 and WordPress 7.0; CI does that after a push.

Parallel test runs need their own database and their own `TMPDIR`, because they share the uploads folder there.

## Checks of milestone 5

Scripts for these checks ran on disposable WordPress 7.2 sites with fake providers. They are not part of the repository.

- **HTTP probe**, 26 checks: anonymous, missing nonce, editor, author and subscriber are refused; forms need a nonce; odd input causes no error; direct calls of PHP files print nothing; nothing loads on the front end. With a provider that answers after 3 seconds, 6 parallel clicks sent 1 request, and 4 parallel wp-cron calls sent 5 requests for 5 images.
- **Performance** with 100,000 posts, 100,000 images and 60,000 finished jobs on a development Mac (MySQL 5.7): overview 12 to 28 ms, image list up to 50 ms, counting all images 5.3 s in 501 steps, queueing 26,667 of them 8.4 s, slowest step 0.27 s, canceling everything 1.1 s, 55 MB peak memory.
- **Lifecycle**: upgrade from table version 1 keeps all jobs. Uninstalling on a network removes data only on the site that chose it.

Found and fixed:

- Saving the settings at the same moment as withdrawing approval could bring the approval back.
- On a network, the main site could send an image file from another site's upload folder.
- A file replaced while it was being prepared was not noticed.
- An absurd page number in the image list caused a PHP warning.

## Checks of milestone 6

- **Clean install** of the 1.0.0 ZIP without an AI provider, on WordPress 7.0 with PHP 8.2.0 and WordPress 7.2 with PHP 8.5.11: the three tabs, the privacy text, deactivation and uninstall work, with nothing from the plugin in the PHP log. On PHP 7.4 and 8.1, and on WordPress 6.9, the main file shows a notice and loads nothing (checked with stand-ins for WordPress).
- **Plugin Check** on the 1.0.0 build: no findings.
- **Official provider plugins** (`ai-provider-for-openai` 1.3.1, `-anthropic` 1.0.6, `-google` 1.3.1) with fake keys and intercepted traffic. The answers were written by hand, so this does not show that the live services accept the requests. Each plugin contacted only its own host, and no location data, title or file name was in the request. Errors 401, 429 and 500 and cut-off answers gave safe messages.
- **Live request to OpenAI**, 2026-12-25, approved by the owner: one demo image on WordPress 7.1.2 with `gpt-5.4-mini`. HTTP 200 after one request, 2.8 s in total, 1149 input and 36 output tokens, status `ok`, a fitting description. It went to review and was not saved. Anthropic and Google are compatible by design, not verified.
- **Chrome walkthrough** as in milestone 5, repeated on the 1.0.0 build: passed.

Found and fixed:

- The answer limit was 1024 tokens. Models that think first count this toward the limit, so it is now 4096.
- With an empty model field, the first model in the provider's list is used, which can be an expensive one. The settings page now says so.
- `LICENSE` named the wrong plugin.
- `ConcurrencyTest::test_nothing_stays_queued_after_a_cancellation` failed once on a busy machine, because it canceled after a fixed 40 ms, before any image was queued. It now waits for the first queued image. 18 repetitions under load passed.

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
- On the attachment screen a suggestion goes into the alt text field of WordPress and is saved with Update. Undo brings the old text back.
- There is no `GET /jobs` route. The image list is printed by the server.
- Pause stops all background work of the site, including uploads. Uploads are still queued.

## Known gaps

- When the plugin is deactivated for a whole network, only the current site is cleaned up at once. A worker that is running on another site can still finish its run (up to 5 images). Leftover scheduled events do nothing.
- When processes save alt text for the same image in the same instant, all of them may step back. The image then goes to review.

- Alt text cleared by hand *before* the plugin had a job for the image cannot be recognized as intentional.
- Core has no unique key on post meta. A plugin that writes alt text directly to the database in the instant after the save check can still create a second row.

- Developer hooks (section 7) are not in 1.0.0. WP-CLI has only `work` and `status` (see "Milestone 9").
- The filter and the bulk action exist only in the list view of the Media Library, not in the grid view.
- The Image block in the editor has no button of its own. The media popup that opens from it has one.
- No screen reader was used to check the screens.
- Imagick is not installed on the development machine. Metadata removal is tested with a simulated editor that keeps all metadata.
- Without the `intl` extension, non-ASCII text cannot be checked reliably against the deny list, so it goes to review.
