# Release

## Build

```bash
composer check
wp i18n make-pot . languages/brain-alt-text.pot --exclude=vendor,dist,tests,bin,docs
bin/build.sh      # prints the SHA-256 of the ZIP
wp plugin check dist/brain-alt-text/
```

The same commit gives the same ZIP on the same machine. Commit first, then build. The files in `.wordpress-org/` go to the `assets` folder of the WordPress.org SVN repository, not into the ZIP. The screenshots show drawn images and simulated answers. Take them again after every visible change.

For a new version, change it in four places: the header and constant in `brain-alt-text.php`, and `Stable tag` and the changelog in `readme.txt`.

## Open before 1.0.0 is submitted

Each point needs the owner.

- [x] One live request to OpenAI (see the ledger).
- [ ] One live request each to Anthropic and Google. Until then both are compatible by design, not verified. Update the sentence about this in `readme.txt` afterwards.
- [x] Support contact: https://www.braintum.com/support/ and support@braintum.com.
- [ ] Confirm the author and the WordPress.org user name under `Contributors`.
- [x] Screenshots taken again on 2026-12-27, with the logo and the Log tab.
- [ ] Check the names "Brain Alt Text" and "Brain" for trademarks.
- [x] Public repository: https://github.com/Braintum/brain-alt-text. CI runs lint, tests and Plugin Check on each push to `master`.
- [ ] Try the screens once with a screen reader.
- [x] Submitted on 2026-12-27. First feedback on 2027-01-01, see "WordPress.org review" in the ledger.
- [ ] After the approval, tag the commit `v1.0.0`.

## After the approval by WordPress.org

1. Copy the content of `dist/brain-alt-text/` to `trunk` and `tags/1.0.0`, and `.wordpress-org/` to `assets`.
2. Install the version from the directory on a clean site and repeat one request.
