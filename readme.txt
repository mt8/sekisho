=== Sekisho – CSP Monitor and Manager ===
Contributors: mt8biz
Tags: csp, content security policy, security headers, report-only, security
Requires at least: 7.0
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Introduce a Content Security Policy without breaking your site: observe, review the reports on your own site, enforce in safe steps, and export the header.

== Description ==

Sekisho ("checkpoint" in Japanese, after the inspection posts on the old highways) helps you introduce a Content Security Policy (CSP) on a WordPress site and keep it correct afterwards. It covers the work that is otherwise done by hand with `.htaccess`, a receiving script and `grep`:

* **Monitor**: send the policy in Report-Only mode and receive the browsers' violation reports on the site itself.
* **Record**: store the reports aggregated by source, and keep every policy change as a revision with who, when and why.
* **Operate**: review each source (allow / ignore / fix), move from Report-Only to enforcement in safe steps, try later changes before they apply, notice new sources, and roll back.

**Enforcing a policy can break parts of your site. Observe first, and keep the plugin's off switch in mind.**

= What the policy protects, and what it does not =

The policy keeps `'unsafe-inline'` in `script-src` and `style-src`, because WordPress core, themes and plugins print inline scripts and styles everywhere, and nonces do not survive page caches. So **it does not stop injected inline scripts**. What it does:

* Blocks and reports scripts, frames, connections, fonts and images from origins nobody approved (the typical shape of a card skimmer or an injected third-party tag).
* Restricts `base-uri`, `form-action`, `frame-ancestors` and `object-src`.
* Keeps a continuous record of what the site loads, which shows tampering and forgotten third-party tags.

Removing `'unsafe-inline'` (nonces and hashes) is the main item on the roadmap.

= How it works =

1. **Start observing**: a starter policy that allows only the site itself is sent as `Content-Security-Policy-Report-Only`. Nothing is blocked; every outside source shows up in the reports. Only logged-in administrators receive it and report: use your site while logged in as a visitor would, including sending forms and going through the checkout. The self-check also reads your pages as a visitor and lists what they load that the policy does not allow, such as analytics that is left out for administrators.
2. **Review** each reported source on Tools > Sekisho > Reports. Sources are labeled from a bundled catalog of known services (Google Fonts, Google Analytics / Tag Manager, Google Maps, YouTube, Vimeo, Gravatar, reCAPTCHA, Cloudflare Turnstile, common CDNs and more), as noise (browser extensions, in-app browsers, translation proxies), or by the plugin, theme or core file that caused them. Unknown sources are shown first. Allowing a known service offers its whole bundle of sources.
3. **Reports from visitors** are an option, off by default, for 24 hours, 3 days or 7 days; then they switch off by themselves. Turn them on to also see pages you did not open and what an enforced policy blocks for visitors; the price is that anyone can then send forged reports (see "The report endpoint").
4. **Enforce** when nothing new has appeared for a while. The Overview shows days observed, days without a new source, sources still undecided and the self-check result.
5. **Change while enforcing**: adding a source applies at once; removing one is tried in Report-Only mode next to the enforced policy first, then promoted or discarded.
6. **Roll back** to any of the last 20 revisions, or go back to Observe or Off in one click.

Optionally, an **administrator preview** enforces the candidate policy only for you, so you can click through the site with real blocking before visitors get it.

= Delivery: plugin or server =

By default Sekisho sends the header from PHP on front-end pages. Pages that a cache serves without running WordPress never get a header from PHP, so the **Export** screen generates the configuration for Apache (`.htaccess`), nginx or a plain header, for you to paste into the server configuration (Server mode). Sekisho never writes server configuration files itself.

Exporting **without** the reporting directives is the "graduation" export: the header stays in the server configuration and Sekisho can be deactivated and deleted, leaving no dependency behind.

A JSON export carries the policy, the notes and your decisions from staging to production; it is imported as a new candidate (Report-Only) revision, never enforced directly.

= The report endpoint =

Browsers send reports to `https://your-site/?sekisho-report=1&rev=…&slot=…&ctx=…` (a query-string URL, so it works with every permalink setting). It is handled very early, before the theme loads, and always answers `204 No Content`.

* Accepted: `POST` only, `application/csp-report`, `application/reports+json` or `application/json`, at most 64 KB and 20 reports per request, only for a revision Sekisho knows and only for pages on this site's host (and hosts you add in the settings). Everything else is dropped.
* Stored, aggregated (one row per revision, slot, directive, source and source file, with a count): the path of the page (without query string or fragment), the blocked origin (or a keyword such as `inline` or `eval`), the path of the script that caused it, the browser family, whether it came from a logged-in user's page, and optionally the first 40 characters of blocked inline code.
* Not stored: IP addresses, cookies, the User-Agent string, the referrer, query strings, fragments, user ids.
* Limited: 5,000 rows by default; when full, existing rows keep counting and a new row only replaces one that was reported once and not for a day. Rows of old revisions are deleted 30 days after they were last seen. With reports from visitors, at most 30 new rows are added per minute, and when more than 300 reports arrive in a minute, report collection switches itself off for an hour.
* By default only logged-in administrators' browsers report: the report address carries a key that only their pages show, reports without it are dropped, and visitors receive the enforced policy without a report address.

With reports from visitors turned on, reports are unauthenticated: anyone can send one that names any domain, counts can be inflated, the review list can be filled with names that do not exist, and collection can be made to pause. Reports never change the policy. **Sekisho never allows anything by itself**; a person approves every source.

= External services =

None. Reports are sent by your visitors' browsers to your own site and stored in your own database. The catalog of known services ships inside the plugin. The only HTTP requests Sekisho makes are loopback requests to your own site for the self-check (the front page, and the pages you list in the settings), and only when you start it (button, WP-CLI or the Site Health screen). Sekisho contacts no other server, has no tracking and loads no external assets.

= Where it shows up =

* Tools > Sekisho: Overview (stage, next step, readiness, self-check, pause / stop), Reports, Policy (directive editor, raw text, revisions with diff and roll back), Export (copy and download), Settings.
* Site Health: a test that the header is delivered as configured, and the stage in the Info tab.
* REST API (`sekisho/v1`): `status`, `sources`, `decisions`, `policy`, `revisions`, `slots`, `export`, `check`. All require the `manage_options` capability.
* WP-CLI: `wp sekisho status`, `reports`, `policy get|set|diff`, `allow`, `ignore`, `fix`, `observe`, `open`, `restrict`, `new-key`, `enforce`, `rollback`, `off`, `export`, `import`, `check`, `prune`.
* Abilities API (read-only): `sekisho/get-status`, `sekisho/get-sources`, `sekisho/get-policy`.
* A daily email digest of new sources and of blocks without a decision (on by default once a policy is enforced).

== Frequently Asked Questions ==

= Does Sekisho make my site immune to XSS? =

No. With `'unsafe-inline'` in the policy, injected inline scripts are not blocked. Sekisho limits where the site loads from and sends to, and keeps a record of it.

= My site broke after enforcing. How do I turn it off? =

The policy is never sent on admin screens, so Tools > Sekisho > Overview > "Stop sending" is always reachable. You can also run `wp sekisho off`, or add `define( 'SEKISHO_DISABLE', true );` to `wp-config.php` (no headers, no report handling). In Server mode, remove the lines you pasted from the server configuration.

= Why do I see reports for a policy I already changed? =

Pages kept by a page cache or by the browser still carry the old header. Each report names the revision it was sent against, so those reports are listed separately under "Older policies" and do not disturb the review. Purge the page cache after a change.

= The reports show a source I do not recognize. =

It is shown as "Unknown". Find out what loads it (the page and the source file help) before allowing it. Reports can be forged, so never allow a source only because it was reported.

= Does it work behind a page cache or a CDN? =

Reports work. The header is only on responses that WordPress generates; the self-check tells you when cached pages lack it (list the pages to check besides the front page in the settings). Use Server mode and the Export screen for those sites.

= Does it work on multisite? =

Yes, per site: each site has its own policy, reports and table. The screens need `manage_options` on that site.

= What happens on uninstall? =

The report table and all of Sekisho's options are deleted. A header you exported to the server configuration is not removed: delete those lines yourself.

= Can I change the policy for one template? =

Use the `sekisho_policy` filter (the policy for this request and slot) or `sekisho_send_headers` (whether to send headers on this request). Other filters: `sekisho_catalog` (known services) and `sekisho_row_limit`.

== Privacy ==

Sekisho adds a suggested paragraph to the privacy policy guide. It stores no personal data, so there is nothing to export or erase.

== Changelog ==

= 0.1.0 =
* First version.
