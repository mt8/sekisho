# Sekisho

A WordPress plugin that monitors, records and operates a Content Security Policy (CSP): it sends `Content-Security-Policy` / `Content-Security-Policy-Report-Only` headers, receives the browsers' violation reports on the site itself, stores them aggregated, lets you review each source (allow / ignore / fix), keeps every policy change as a revision, moves from Observe to Enforce in safe steps, and exports the header for Apache, nginx or any server.

The design is described in [docs/DESIGN.md](docs/DESIGN.md). The user-facing description is in [readme.txt](readme.txt).

> v1 keeps `'unsafe-inline'` in `script-src` and `style-src`, so it does not stop injected inline scripts. It limits where the site loads from and sends to, and keeps a record of it.

## Features

- **Workflow**: Off → Observe (Report-Only) → Enforce, reports from logged-in administrators only by default (reports from visitors are an option that switches itself off after 24 hours, 3 days or 7 days), with a trial slot next to the enforced policy for tightening changes, administrator preview, promote / discard / roll back, and the last 20 revisions with notes and a diff.
- **Report endpoint**: `POST /?sekisho-report=1&rev=…&slot=…&ctx=…`, handled on `plugins_loaded` (priority 0) before the theme loads, always `204`. Both report formats (`report-uri` and the Reporting API), aggregated into one row per revision, slot, directive, source and source file with a single upsert. Row limit, retention and pruning. By default the report address carries a key that only administrators' pages show; with reports from visitors, new rows per minute are limited and reporting pauses for an hour when reports flood in.
- **Page scan**: the self-check reads the HTML a visitor receives and lists what it loads that the policy does not allow (analytics left out for administrators, forms that post elsewhere), before you enforce.
- **Review**: sources per directive, labeled by a bundled catalog of known services (offered as whole bundles), noise rules (extensions, in-app browsers, translation proxies) and attribution to a plugin, theme or core file. Hints for mixed content, `eval`, logged-in-only and in-app-only sources. Nothing is ever allowed automatically.
- **Validation**: header-breaking characters, unknown directives and sources, and headers over 4,096 bytes are rejected; risky sources (`'unsafe-eval'`, `*`, whole schemes, `data:` in `script-src`, shared script hosts such as `cdn.jsdelivr.net`, `http://` on HTTPS) need a note.
- **Export**: Apache, nginx, plain header and JSON, with or without the reporting directives; JSON import as a candidate revision.
- **Self-check**: loopback requests (twice per page, to see what a page cache serves) to the front page and to the paths listed in the settings, for a missing, stale or duplicated header, a CSP meta tag, and the other `www` host; also a Site Health test.
- **Interfaces**: Tools > Sekisho (Overview, Reports, Policy, Export, Settings), REST (`sekisho/v1`), WP-CLI (`wp sekisho …`), read-only Abilities (`sekisho/get-status`, `sekisho/get-sources`, `sekisho/get-policy`), a daily email digest.
- **No external requests**, no AI, no tracking.

## Requirements

- WordPress 7.0 or later
- PHP 7.4 or later

## Development

```sh
composer install
npm install

composer run lint      # PHPCS (WordPress Coding Standards + PHPCompatibilityWP, PHP 7.4+)
composer run phpcbf    # Fix what PHPCBF can fix
composer run test      # Unit tests (no WordPress needed)
```

### wp-env

`.wp-env.json` runs WordPress 7.1.5 on PHP 8.3 with this plugin active and the log mapped to `./debug.log` (create it first with `touch debug.log`). The test site (port 8889) also has the e2e fixture plugin (`tests/e2e/fixtures/sekisho-e2e-fixture`), which the e2e tests activate.

```sh
npx wp-env start                     # http://localhost:8888 (admin / password)
npx wp-env run cli wp sekisho status
npx wp-env run cli wp sekisho observe
```

Inside wp-env the site address (`localhost:8888`) is a port of the host, which a container cannot reach. `tests/wp-env/loopback.php` is mapped in as a must-use plugin and connects loopback requests to the web server's container instead, so the self-check and Site Health's loopback tests work there. It is not part of the release.

### Integration tests

```sh
npm run test:integration
# Multisite:
npx wp-env run tests-cli --env-cwd=wp-content/plugins/sekisho env WP_MULTISITE=1 vendor/bin/phpunit --testsuite integration --bootstrap=tests/phpunit/bootstrap.php
```

### E2E tests (Playwright)

```sh
npx playwright install chromium
npx wp-env start
npm run test:e2e
```

The fixture plugin loads a script, a font and a frame from the other host name of the test server (`localhost` ↔ `127.0.0.1`) and calls `eval()`. The test observes, waits for the reports, allows the script, fixes the font, ignores the frame, enforces, checks what is blocked, and rolls back.

### Git hooks

`npm install` installs a husky pre-commit hook that runs PHPCS on staged PHP files (lint-staged).

## Layout

```
sekisho.php                 header and bootstrap
uninstall.php               drops the table and every option (all sites)
includes/
  class-plugin.php          hooks, activation (multisite), schema, Site Health, privacy text
  class-settings.php        settings
  class-workflow.php        slots, revisions, loosening / tightening, compiled headers
  class-header-sender.php   wp_headers
  class-exporter.php        Apache / nginx / header / JSON, import
  class-self-check.php      loopback check, Site Health test
  class-notifier.php        daily cron: pruning and the digest
  class-rest-controller.php class-cli.php class-abilities.php
  policy/                   Policy, parser, serializer, validator
  reports/                  endpoint, normalizer, store, pruner
  review/                   reviewer, catalog, noise rules, attributor
  data/catalog.php          bundled catalog of known services
  admin/class-admin-page.php
assets/                     admin JS and CSS (no build step)
tests/                      phpunit (Unit, Integration), e2e (Playwright), fixtures
```

## Translations

The plugin does not bundle or load translation files: WordPress installs them from translate.wordpress.org. The Japanese translation is kept in `languages/` as the source to import there. The directory is not part of the plugin zip (`.distignore`).

| File | Project on translate.wordpress.org |
|---|---|
| `languages/sekisho-ja.po` | The plugin's strings: "Stable (latest release)" and "Development (trunk)" |
| `languages/sekisho-readme-ja.po` | `readme.txt`: "Stable Readme (latest release)" and "Development Readme (trunk)" |

To upload: open the project's Japanese page, choose **Import Translations** at the bottom and select the file. To bring the files up to date with what is on translate.wordpress.org, use **Export** there (all current, as `.po`) and replace them.

After strings change in the code, add the new ones to the plugin's file before translating them:

```sh
wp i18n make-pot . /tmp/sekisho.pot --exclude=vendor,node_modules,tests,build,playground
msgmerge --update --no-fuzzy-matching --backup=none languages/sekisho-ja.po /tmp/sekisho.pot
```

The readme's strings are cut by translate.wordpress.org from `readme.txt` (paragraphs as HTML), so they cannot be generated here. `languages/sekisho-readme-ja.po` was written by hand in that form before the first release: after the plugin is on WordPress.org, compare it with the strings there, and add or correct entries in the same form before importing.

## License

GPL-2.0-or-later
