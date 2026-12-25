# Brain Alt Text: guide for contributors and coding agents

WordPress plugin that generates image alt text with the core AI Client. It will be distributed on WordPress.org.

- **Plan:** Obsidian vault, `Projects/Brain Alt Text/Production Plugin Plan.md` (brainvault MCP server). **Status:** `docs/ledger.md`. **Release steps:** `docs/release.md`.
- **Read before changing a screen:** vault note `Projects/Brain Alt Text/02 UI and UX Guidelines`.
- **Read before touching the gateway:** `docs/ai-client-notes.md`.

## Rules

1. No contact with a provider, including model lists and support checks, before `Settings::can_process()` is true.
2. Only the approved provider is ever contacted. Bind a model before any support check.
3. Never overwrite meaningful alt text automatically. Only a suggestion with status `ok` may be saved without review, and `Output_Policy::check()` must run again right before saving.
4. All generation goes through `Generation_Service`, and every decision of a person about one image through `Review_Service`. Do not repeat their rules elsewhere.
5. Never store or log image data, prompts, credentials or raw provider messages.
6. Queue and limits: change `brain_alt_text_jobs` and `brain_alt_text_state` only with conditional updates, and check the number of changed rows. A worker needs its lock and the job's lease token for every step.
7. Site-wide actions need `manage_options`. Actions on one image go through `Plugin::can_decide()` or `Plugin::can_generate()`. No route accepts a prompt, provider, model, path or URL.
8. Opening an admin page never contacts a provider and never starts work. `POST /queue/work` runs the worker from a page, but only after a person started or continued the work there.
9. No live provider calls, pushes, submissions or releases without the owner's approval.

10. The control for one image exists once, in `assets/control.js`. Its state comes from `Image_State`. If something is not possible, it says why instead of disappearing.
11. `Coverage` holds the only definition of "missing alt text". The dashboard and the Media Library filter both use it.
12. Every request that leaves the site gets one row in `Request_Log`, written before it is sent. Requests that were not sent get none. A problem with the log never stops a request.

## Code

- Namespace `BrainAltText`, files `includes/class-*.php` and `includes/interface-*.php`, loaded by `includes/autoload.php`. Screens and REST routes are in `admin/`, the script and styles in `assets/` (plain JavaScript, no build step). No runtime Composer dependencies.
- Prefix for options, hooks and tables: `brain_alt_text_`. Meta keys: `_brain_alt_text_*`. Text domain: `brain-alt-text`.
- WordPress Coding Standards, PHP 8.2 syntax at most, WordPress 7.0 APIs at most.

## Commands

```bash
composer install
composer check    # lint and tests
wp brain-alt-text status   # what is waiting; `work` processes it and sends images
bin/build.sh      # dist/brain-alt-text/ and the ZIP
WP_CORE_DIR=/path/to/wordpress vendor/bin/phpunit   # tests on another WordPress version
```

Tests drop all tables in the database `brain_alt_text_tests` (override with `WP_TESTS_DB_*`). Uploads go to a temporary directory. Update `docs/ledger.md` with real results, and commit on `master` after each finished milestone.
