# Sekisho: Design Overview (draft)

- Author: mt8
- Name: **Sekisho** ("sekisho", 関所, is Japanese for the checkpoints on the Edo-period highways where travelers and goods were inspected before they could pass; a familiar scene in ukiyo-e travel prints). The second plugin in the ukiyo-e naming series, after Monomi
- slug: `sekisho` / prefix: `sekisho_` / namespace: `MT8\Sekisho` / text domain: `sekisho`
- Status: draft for review. Decisions already made are in §19; points still open are in §20
- Contents: goals and scope (§1–§2), concepts and architecture (§3–§4), the policy, header delivery and report collection (§5–§7), review and the workflow (§8–§9), export (§10), interfaces and storage (§11–§12), and security and privacy (§13)

## 1. Goals

Let a site owner introduce a Content Security Policy (CSP) on a WordPress site without breaking it, and keep it correct afterwards. Sekisho covers the whole operation that is otherwise done by hand with `.htaccess`, a receiving script and `grep`:

1. **Monitor**: send the policy in Report-Only mode and receive the violation reports on the site itself
2. **Record**: store the reports aggregated by source, and keep a history of every policy change with who, when and why
3. **Operate**: review each source (allow / ignore / fix), move from Report-Only to enforcement in safe steps, trial later changes before they apply, notice new sources, and roll back

The value Sekisho claims in v1 is **knowing and limiting where the site loads from and sends to**, not full XSS protection (§5.3). The UI and readme say so plainly.

### Scope

| | v1 | Later (§17) |
|---|---|---|
| Headers | `Content-Security-Policy`, `Content-Security-Policy-Report-Only`, `Reporting-Endpoints` | — (other security headers are out of scope) |
| Policy style | Allowlist of sources per directive, with `'unsafe-inline'` | Nonces, hashes, `'strict-dynamic'` |
| Where it applies | Front-end pages | Login screen, admin |
| Delivery | PHP, or server configuration written by the user from an export (§10) | Writing `.htaccess` automatically |
| Classification | Rules and a bundled catalog of known sources | AI explanations through the WordPress AI client |
| Sites | Single site; per-site on multisite | Network-wide management, fleet integration |

### Non-goals

- A general security-header plugin (HSTS, `X-Content-Type-Options`, `Referrer-Policy`, `Permissions-Policy`)
- A firewall or malware scanner. Sekisho reports what browsers tell it; it does not inspect files or requests
- Allowing anything automatically. A person approves every source (§8.4)

## 2. Assumptions and requirements

- WordPress 7.0 or later, PHP 7.4 or later (the same as Monomi). Tested on every WordPress major version from 7.0 to the latest
- No AI, no account, no API key
- **No external requests.** Reports go from the visitor's browser to the site itself. The catalog of known sources ships inside the plugin. The only HTTP request the plugin makes is a loopback request to the site's own URL for the self-check (§6.4), and only when the user starts it
- Reporting works on HTTP and HTTPS sites; `Reporting-Endpoints` is sent only on HTTPS (browsers ignore it otherwise), so HTTP sites rely on `report-uri`
- Multisite: each site has its own policy, reports and table. The screens need `manage_options` on that site

## 3. Concepts

| Term | Meaning |
|---|---|
| **Policy** | A structured set of directives and sources (§5). Serialized to a header value when sent |
| **Revision** | An immutable saved policy with an id, time, user and note. Every change creates a new revision |
| **Slot** | Where a revision is in use. `enforced`: sent as `Content-Security-Policy`. `candidate`: sent as `Content-Security-Policy-Report-Only`. Either may be empty; both may be filled at once |
| **Stage** | Derived from the slots: **Off** (both empty), **Observe** (candidate only), **Enforce** (enforced only), **Enforce + trial** (both) |
| **Reports from** | Whose browsers report: **administrators only** (logged-in users who can `manage_options`; the default, and the start of every new policy) or **all visitors** (an option). The enforced policy always goes to everyone (§6.1, §9) |
| **Report** | One violation sent by a browser. Stored aggregated, not one row per report (§7.4) |
| **Source** | What was blocked, normalized: an origin (`https://fonts.gstatic.com`) or a keyword (`inline`, `eval`, `data`, `blob`) |
| **Decision** | What the user decided about a source for a directive: **allow**, **ignore** or **fix**, with a note (§8.3) |

Browsers apply every policy they receive, so the enforced and candidate slots work side by side: the enforced policy blocks, and the candidate only reports. This is how a change to a live policy is tried before it applies.

## 4. Architecture

```
Front-end response
   │  [HeaderSender]  reads precompiled header lines (one autoloaded option)
   │     Content-Security-Policy: <enforced>;  report-uri …slot=e  ; report-to sekisho-e
   │     Content-Security-Policy-Report-Only: <candidate>; report-uri …slot=r ; report-to sekisho-r
   ▼
Visitor's browser ── violation ──▶ POST /?sekisho-report=1&rev=<id>&slot=<e|r>&ctx=<a|u>
                                        │
                                        ▼
                             [ReportEndpoint]  runs on plugins_loaded, before the theme and init
                                  │  size / type / shape checks, same-site check
                                  ▼
                             [ReportNormalizer]  both report formats → one shape; strips queries; origin only
                                  ▼
                             [ReportStore]  one upsert into {prefix}sekisho_reports (aggregated)

Admin (Tools > Sekisho) / REST / WP-CLI / Abilities
   ├─ [Reviewer]      groups reports into sources; labels them with [Catalog], [NoiseRules], [Attributor]
   ├─ [PolicyEditor]  [PolicyParser] ⇄ [Policy] ⇄ [PolicySerializer]; [PolicyValidator] warnings
   ├─ [Workflow]      slots, revisions, promote / trial / roll back; recompiles the header option
   ├─ [Exporter]      Apache / nginx / plain header / JSON
   ├─ [SelfCheck]     loopback request: is the header really on the response?
   └─ [Notifier]      daily digest of new sources (WP-Cron), with [Pruner]
```

Design principles:

- **The hot paths do almost nothing.** Sending headers reads one autoloaded option and calls `header()`. Receiving a report does one query and exits before the theme loads
- **Reports are untrusted.** Anyone can POST to the endpoint. Reports are validated, clamped, escaped on display, and never change the policy by themselves
- **Every change is a revision.** Nothing is edited in place, so there is always something to roll back to and a record of why a source was allowed
- **The admin is never locked out.** The policy is not sent on admin screens, so the user can always reach the screen that turns it off (plus a constant and a WP-CLI command, §6.5)

## 5. Policy

### 5.1 Model

A policy is an ordered map of directive → list of source expressions, stored as an array and serialized only when headers are compiled.

Directives offered in v1:

| Kind | Directives |
|---|---|
| Fetch | `default-src`, `script-src`, `style-src`, `img-src`, `font-src`, `connect-src`, `frame-src`, `media-src`, `worker-src`, `manifest-src`, `object-src` |
| Document / navigation | `base-uri`, `form-action`, `frame-ancestors` |
| Other | `upgrade-insecure-requests` (takes effect only in the enforced slot; browsers ignore it in Report-Only) |

Not offered in v1: `script-src-elem` / `script-src-attr` / `style-src-elem` / `style-src-attr` as separate directives (reports that name them are folded into `script-src` / `style-src`), nonce and hash sources, `'strict-dynamic'`, `sandbox`, Trusted Types. The raw editor rejects them with an explanation, so that the policy Sekisho stores is always one it can reason about.

`report-uri` and `report-to` are not part of the stored policy. They are appended when headers are compiled (§6.2), and left out of exports on request (§10).

### 5.2 Starter policy

Observation starts from a policy that allows only the site itself, so that every external source shows up in the reports:

```
default-src 'self'; script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline';
img-src 'self' data:; font-src 'self' data:; connect-src 'self'; frame-src 'self';
worker-src 'self' blob:; object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'self'
```

`worker-src blob:` is there because WordPress core's emoji detection uses a blob worker on every page.

### 5.3 Inline scripts and what the policy protects

v1 keeps `'unsafe-inline'` in `script-src` and `style-src`: WordPress core, themes and plugins print inline scripts and styles everywhere, and nonces do not survive page caches. This means the policy **does not stop injected inline scripts**. What it does:

- Blocks and reports scripts, frames, connections, fonts and images from origins nobody approved (the typical shape of a skimmer or injected third-party tag)
- Restricts `base-uri`, `form-action`, `frame-ancestors` and `object-src`
- Gives a continuous record of what the site loads, which shows tampering and forgotten third-party tags

The Policy screen shows this limitation next to `'unsafe-inline'`, and the readme has it in the description and the FAQ. Removing `'unsafe-inline'` is the main item in the roadmap (§17).

### 5.4 Validation

Hard errors (the revision is not saved):

- Characters that could break out of the header or of an exported configuration line: `;` `,` `"` `\`, whitespace inside a source, control characters, non-ASCII
- Unknown directives, or sources that are not a keyword, a scheme, or a host expression
- A serialized header longer than 4,096 bytes

Warnings (saved, shown on the Policy screen and in the revision):

- `'unsafe-eval'`, `*`, `https:` or `http:` as a whole-scheme source, `data:` in `script-src`
- In `script-src`, a whole host that serves scripts other people publish: `cdn.jsdelivr.net`, `unpkg.com`, `cdnjs.cloudflare.com`, `ajax.googleapis.com`
- An `http://` source on an HTTPS site
- A directive that falls back to `default-src` although reports exist for it

Each source in a policy carries a note (why it is there), the user and the time. For sources with a warning the note is required: the reason `'unsafe-eval'` was allowed should be answerable a year later.

## 6. Header delivery

### 6.1 Where headers are sent

- On front-end responses, through the `wp_headers` filter (main front-end requests, including feeds). Not on admin screens, the login screen, REST responses or `admin-ajax.php`, and not in the Customizer preview (it builds its controls with `new Function`, which an enforced policy without `'unsafe-eval'` would break)
- **Reports from administrators only** (default): logged-in users who can `manage_options` receive both slots with the reporting directives and the key (§7.1). Everyone else, other logged-in users included, receives the enforced policy without reporting directives and no Report-Only policy (it would do nothing for them). In Observe that means visitors receive no header at all
- **Reports from all visitors** (option): everyone receives both slots with the reporting directives. The report URL marks responses to logged-in users (`ctx=a`), so sources that only appear with the admin bar can be told apart
- Filters: `sekisho_send_headers` (bool, per request) and `sekisho_policy` (the policy for this request and slot), for sites that need an exception on one template

### 6.2 Compiled headers

When a slot changes, the header lines are compiled once and saved in one autoloaded option (`sekisho_headers`): the header name and value for each slot, with the reporting directives already appended. The front end only reads that option.

```
Reporting-Endpoints: sekisho-e="https://example.com/?sekisho-report=1&rev=12&slot=e&ctx=u", sekisho-r="…&rev=13&slot=r&ctx=u"
Content-Security-Policy: <policy 12>; report-uri https://example.com/?sekisho-report=1&rev=12&slot=e&ctx=u; report-to sekisho-e
Content-Security-Policy-Report-Only: <policy 13>; report-uri https://example.com/?sekisho-report=1&rev=13&slot=r&ctx=u; report-to sekisho-r
```

The report URL carries what the report itself cannot be trusted to say:

- `rev`: which revision the page was served with. Pages kept by a cache or by the browser keep reporting against old revisions; those reports are counted separately and do not disturb the review of the current policy
- `slot`: enforced or report-only. Some browsers do not send `disposition`, so it cannot be read from the report
- `ctx`: `a` when the response was sent to a logged-in user, `u` otherwise

Both `report-uri` and `report-to` are sent, because browsers differ in which one they use.

### 6.3 Delivery mode

| Mode | Who sends the header | Report collection |
|---|---|---|
| **Plugin** (default) | Sekisho, in PHP | Yes |
| **Server** | The web server, from a configuration the user copied from the Export screen (§10) | Yes, if the exported policy includes the reporting directives |

In Server mode Sekisho sends nothing, but everything else (reports, review, revisions) keeps working. Each change needs a new export; the self-check compares the header on the live site with the current revision and reports drift.

Server mode exists because PHP cannot put a header on everything: page caches that serve static HTML without running PHP, and files that do not go through WordPress, never receive it.

### 6.4 Self-check

Started by the user (button, WP-CLI) and available as a Site Health test. A loopback `GET` to the site's own front page, twice (the second response is the one a page cache serves):

- **Pages to check**: the front page is always checked. The setting "Pages for the self-check" adds up to 10 more, as paths (with a query string if needed), one per line; a URL on the site's own host is reduced to its path, anything else is dropped, so the check never requests another site. `wp sekisho check <path>...` checks the given paths instead, for that run only. This is for pages that are served differently from the front page: excluded from the page cache, a form, a landing page, a file outside WordPress. Each result names its page. A listed page that redirects is reported and not checked; if the front page cannot be reached at all, the other pages are not requested

- Is the expected header present, with the current revision? The check is not logged in, so it expects what a visitor receives: with reports from administrators only, the enforced policy without a report address and no Report-Only policy
- Is there a second CSP header from the server or another plugin, or a `<meta http-equiv="Content-Security-Policy">` in the HTML? (Browsers apply all of them, so the stricter one wins and reports become confusing)
- Does the `www` / non-`www` variant of the host answer without redirecting? (`'self'` does not cover the other host)

- **Page scan**: the HTML of each checked page is read (`WP_HTML_Tag_Processor`) for what it loads: `script`, `link` (stylesheet, preload, modulepreload, icon, manifest), `img` (also `srcset` and the `data-src` of lazy loading), `source`, `video`, `audio`, `iframe`, `form action`, `object`, `embed`, `base`. Each origin is matched against the working policy (the candidate, else the enforced one), with the fallback to `default-src`, `'self'`, schemes and wildcards. What the policy does not allow is listed per page. This is the answer to what reports from administrators only cannot show: tags that are left out for logged-in administrators (analytics, advertising), and forms that post elsewhere. It does not find what scripts load after the page is there, and the result says so

Results say what to do: purge the cache, switch to Server mode, remove the other header, allow or remove what the scan found.

### 6.5 Turning it off

- Policy screen: "Stop sending" (empties both slots; revisions stay)
- `define( 'SEKISHO_DISABLE', true );` in `wp-config.php`: no headers, no report handling
- `wp sekisho off`
- In Server mode the plugin cannot remove the header; the screen says so and shows the lines to delete

## 7. Report collection

### 7.1 Endpoint

`POST {home}/?sekisho-report=1&rev=…&slot=…&ctx=…`, same origin as the site. A query-string URL works with every permalink setting and needs no rewrite rules.

With reports from administrators only, the URL also carries `&key=…`, a random value kept in the state. Only administrators' pages show it, and the endpoint drops every report without it, so visitors cause no report requests and nobody else can send reports. Server mode cannot be combined with it: a web server sends one header to everyone, so the key would be public. "Make a new key" (Overview, `wp sekisho new-key`) replaces the key after response headers were shown to someone; stopping (Off) also makes a new one.

The request is handled on `plugins_loaded` (priority 0) and exits there: the theme, `init` and the main query never run. It always answers `204` with an empty body, whether or not the report was accepted, so the endpoint tells a sender nothing.

### 7.2 Accepted input

- Method `POST` only
- `Content-Type`: `application/csp-report` (the `report-uri` format, one report under `csp-report`), `application/reports+json` (the Reporting API format, an array of reports; only `type: "csp-violation"` is read), or `application/json`
- Body up to 64 KB, up to 20 reports per request; the rest is dropped
- `rev` must be a known revision id, `slot` `e` or `r`. Unknown values are dropped
- The reported document URL must be on this site's host (home URL host, plus hosts added in the settings). Others are dropped

### 7.3 Normalization

Both formats become one record:

| Field | Normalization |
|---|---|
| Directive | `effectiveDirective` / `effective-directive`, falling back to the first word of `violated-directive`. `*-elem` and `*-attr` are kept in the record and folded into the parent directive for suggestions |
| Source | Blocked URL reduced to its origin (scheme, host, port). Keywords as they are (`inline`, `eval`, `data`, `blob`, `wasm-eval`) |
| Source file | Same origin: path without query. Other origins: origin only |
| Page | Path of the document URL. **Query string and fragment removed** |
| Sample | First 40 characters, only when sample collection is on (§13.2) |
| Browser | Family (Chrome, Firefox, Safari, Edge, other) and an in-app flag, from the `User-Agent`. The header itself is not stored |

Every string is clamped to a fixed length.

### 7.4 Storage: aggregated

One row per `(rev, slot, directive, source, source file)`, not per report. A site with one disallowed font on every page produces one row with a large count, not thousands of rows.

A report is written with a single `INSERT … ON DUPLICATE KEY UPDATE` that adds to the count, updates the last-seen time and page, and merges the browser flags.

Limits:

- At most 5,000 rows (setting up to 20,000, filterable). When full, existing rows are still counted; a new row only replaces the oldest row that was reported once and not for a day, and is dropped when there is none. The screen says so. Fullness is checked at most every 20 seconds, not per report. The upper bound is low because the admin screens read every row
- **New rows per minute**: with reports from all visitors, at most 30 new rows a minute (`sekisho_new_rows_per_minute`). Reports for rows that exist are always counted. This slows down filling the table with forged names; a real source is reported again by the next visitor. Not applied while only administrators can send reports
- **Flood**: while reports arrive, the total count is read every 20 seconds and compared with the last reading. Above a pace of 300 reports a minute (5 a second; `sekisho_report_flood_limit`, 0 = off) the reporting directives are left out of the headers for one hour and the endpoint drops everything without touching the database; the policy itself is still sent. A notice names the reason and "Resume collection" ends it early. How the numbers were chosen: the site behind this design sent about 30 reports a minute with several sources still open; 300 a minute is what a site of roughly 100,000 page views a day sends with three sources open, and by the time visitors report, the administrator has reviewed most sources. A larger site raises the limit with the filter. A burst is noticed after one or two readings, so what it can write before collection stops is what the server answers in 20 to 40 seconds (a few hundred single-row updates on ordinary hosting), once an hour at most. Pages already in a page cache keep sending reports until the cache expires, so this reduces the load and does not remove it
- Rows of old revisions are deleted 30 days after they were last seen; rows of revisions in a slot are kept. A daily WP-Cron job prunes
- "Pause collection" removes the reporting directives from the headers and makes the endpoint drop everything

## 8. Review

### 8.1 Sources to review

The Reports screen groups rows into **sources per directive** and shows, for the revisions currently in a slot: the source, the directive, the count, first and last seen, the pages (first and latest), the source file, the browsers, whether it was blocked for real (enforced slot) or only reported, and whether it appeared only for logged-in users.

Every allow creates a new revision, and reports are counted per revision. So that the other sources do not vanish from the list after the first allow, a source from an earlier revision that has no decision and that the working policy still does not allow stays in the main list, marked "Earlier revision", until it is reported again or decided. Sources with the decision **fix** are listed once, in their own "To fix" list.

Other reports against revisions no longer in a slot are under "Older policies", collapsed.

"Blocked for visitors" means blocked now: only reports of the revision in the enforced slot.

### 8.2 Labels

Each source gets labels from three places. All are bundled; nothing is looked up online.

- **Catalog** (`includes/data/catalog.php`, filter `sekisho_catalog`): known services and the full set of sources each one needs, by directive. Examples: Google Fonts, Google Analytics 4 / Tag Manager, Google Maps (API and embed), YouTube and Vimeo embeds, Gravatar, reCAPTCHA, Cloudflare Turnstile, common CDNs. When one source of a service is seen, Sekisho offers to allow **the whole bundle**, because the other endpoints of the same service appear rarely and late
- **Noise rules**: sources that come from the visitor's browser, not from the site. Browser extension schemes (`chrome-extension:`, `moz-extension:`, `safari-web-extension:`), scripts injected by in-app browsers, translation and reader proxies. Labeled, hidden by default, still counted
- **Attribution**: a same-origin source file under `wp-content/plugins/<dir>/`, `wp-content/themes/<dir>/` or `wp-includes/` is shown as the plugin, theme or WordPress core it belongs to. This answers "who calls `eval`?"

Rule-based hints on top:

| Pattern | Hint |
|---|---|
| `http://` source on this site's own host, HTTPS page | Mixed content. **Fix** the URLs; do not allow |
| `eval` | Names the attributed component. Allowing needs `'unsafe-eval'`, with the warning in §5.4 |
| Source seen only with `ctx=a` | Appears only for logged-in users (admin bar) |
| Source seen only from in-app browsers | Probably injected by the app |
| Source not in the catalog, not attributed | **Unknown**. Shown first |

### 8.3 Decisions

| Decision | Effect |
|---|---|
| **Allow** | Adds the source (or the catalog bundle) to the directive in a new revision. Note required when the source carries a warning |
| **Ignore** | Hides the source from the review and from notifications. Still counted. For noise and for things the owner accepts as blocked |
| **Fix** | Marks it as something to change on the site (mixed content, an old tag to remove). Stays visible in a "To fix" list until the reports stop |

Decisions are per directive and source, and survive revisions.

### 8.4 No automatic allowing

Reports are unauthenticated: anyone can send a report that names any domain. So Sekisho never adds a source to a policy by itself, has no "allow everything seen" button, and shows unknown sources as unknown. Catalog bundles are offered, not applied.

## 9. Workflow

```
Off ──start observing──▶ Observe ──enforce──▶ Enforce ◀──────────────┐
                           ▲  │ review, new revisions                 │ promote / discard
                           └──┘                         change ──▶ Enforce + trial
```

1. **Start observing**: the starter policy (§5.2), or an imported one, goes into the candidate slot. Nothing is blocked. Only logged-in administrators receive it and report (§6.1)
2. **Use the site and review as administrator**: the administrator uses the site while logged in as a visitor would, including sending forms and going through the checkout (`form-action` and payment scripts are only reported when used); their browser reports. Before enforcing, the self-check's page scan (§6.4) lists what visitors' pages load that the policy does not allow. Allow, ignore or fix each source. Each allow creates a new candidate revision, so later reports are counted against the updated policy
3. **Reports from visitors** (optional, off by default; one action on the Overview, in any stage, Plugin mode only; **for 24 hours, 3 days or 7 days, then off by themselves**): visitors' browsers report too. There is no setting without an end: it would be the one everybody picks, and the exposure to forged reports would have no end either. The end is decided by the clock on the next front-end response, report or admin screen, so it does not depend on WP-Cron; the time can be started again, and the daily digest says once that it ended. Pages in a page cache keep sending reports for a while; the endpoint drops them. In Server mode there is no limit, because Sekisho cannot take the report address out of the web server's header. This shows pages the administrator did not open, sources that only load for logged-out visitors, what scripts load after the page is there (which the page scan cannot find; the confirmation before enforcing says so) and, once enforced, what is blocked for visitors. The price is stated next to the switch: these reports are unauthenticated, so anyone can send forged ones; they cannot change the policy, and the table stays bounded (§7.4), but they can fill the review list, crowd out real new sources and trigger the flood pause; and every report is a request to WordPress. Stopping (Off) turns the option off again
4. **Readiness**: the Overview shows days observed, total reports, days since a new source last appeared, sources still undecided, and the self-check result. The suggestion is at least 7 days of observation and 3 quiet days. It is advice, not a gate
5. **Preview as administrator** (optional): the candidate is enforced only for logged-in users who can `manage_options`, so the owner can click through the site with real blocking before visitors get it
6. **Enforce**: the candidate moves to the enforced slot. Reports from the enforced slot are real blocks and are shown as "Blocked for visitors"
7. **Changes while enforcing**:
   - *Loosening* (adding a source) applies at once as a new enforced revision
   - *Tightening* (removing a source, adding a directive) goes into the candidate slot first and is promoted or discarded after a trial
8. **Roll back**: any earlier revision can be put back into a slot. Going back to Observe or Off is one action

The last 20 revisions are kept, with a diff between any two.

### 9.1 Notifications

A daily digest by email to the site administrator, sent only when there is something new: sources seen for the first time, and anything blocked in the enforced slot that has no decision. Ignored and noise sources are left out. Each of the two lists names at most 20 sources and then says how many more there are, because the names come from reports anyone can send. The menu item shows a count of undecided sources. Notification is configurable (off / on, recipient).

## 10. Export and import

| Format | Contents |
|---|---|
| Apache | `<IfModule mod_headers.c>` block with `Header always set …`, between `# BEGIN Sekisho` / `# END Sekisho` markers. Option to leave out `/wp-admin/` |
| nginx | `add_header … always;` lines |
| Header | The plain header name and value |
| JSON | Policy, notes and decisions. For moving a reviewed policy from staging to production; imported as a new candidate revision, never straight into the enforced slot |

Options: which slot, and **with or without the reporting directives**.

- With reporting: for Server mode (§6.3). The site is covered by the server, and Sekisho keeps receiving reports
- Without reporting: the "graduation" export. The header stays in the server configuration and the plugin can be deactivated and removed, leaving no dependency behind. This is a supported way to use Sekisho, not a workaround

Sekisho does not write server configuration files itself in v1.

### 10.1 Export screen

The Export tab is a copy-and-paste screen:

- Controls at the top: format (Apache / nginx / Header / JSON), slot, reporting directives on or off, and for Apache "leave out `/wp-admin/`"
- Below, the generated text in a read-only code block that updates as the controls change, with a **Copy** button and a **Download** button (`sekisho-apache.txt`, `sekisho-nginx.conf`, `sekisho-policy.json`)
- Under the block, short instructions for the chosen format: where to paste it (Apache: at the top of `.htaccess`, outside the `# BEGIN WordPress` block; nginx: inside the `server` block, then reload), to take a backup of the file first, and how to confirm (run the self-check, §6.4)
- A note for nginx: `add_header` in a `location` block replaces the ones inherited from `server`, so a site with per-location headers has to repeat the lines there
- When the delivery mode is Plugin and the user copies a configuration, the screen offers to switch to Server mode, so the header is not sent twice (§6.3)
- The revision id and the time are written as a comment in the generated text, so a pasted block can be matched to a revision later

## 11. UI / interfaces

| Surface | Contents |
|---|---|
| Tools > Sekisho, **Overview** | Stage, the workflow steps with the next action, readiness (§9), self-check, pause / stop |
| **Reports** | Sources to review (§8), filters (directive, decision, blocked / reported, unknown only), "To fix", "Older policies" |
| **Policy** | Directive editor with a source list per directive, notes and warnings; raw text view (parsed and validated on save); revisions with diff, promote, roll back |
| **Export** | Copy-and-paste screen for Apache / nginx / header / JSON (§10.1) |
| **Settings** | Delivery mode, additional site hosts, sample collection, row limit and retention, notifications, administrator preview |
| Site Health | A test for "CSP header is delivered as configured" (§6.4), and the stage in the Info tab |
| REST | `sekisho/v1/status`, `/sources`, `/decisions`, `/policy`, `/revisions`, `/slots`, `/export`, `/check`. All need `manage_options` and a nonce. The report endpoint is **not** a REST route (§7.1) |
| WP-CLI | `wp sekisho status`, `reports [--format=json]`, `policy get|set|diff`, `allow <directive> <source> --note=…`, `ignore`, `observe`, `enforce`, `rollback <rev>`, `off`, `export --format=apache|nginx|header|json [--no-reporting]`, `import <file>`, `check`, `prune` |
| Abilities API | Read-only: `sekisho/get-status`, `sekisho/get-sources`, `sekisho/get-policy` |

Plain JavaScript and CSS with no build step, WordPress admin components and notice colors, state always written as text as well as color. Every input has a nonce and capability check.

## 12. Data storage

| Where | What |
|---|---|
| Table `{prefix}sekisho_reports` | Aggregated reports (§7.4): `id`, `fingerprint` (unique), `rev`, `slot`, `directive`, `source`, `source_file`, `sample`, `first_page`, `last_page`, `browsers`, `ctx`, `hits`, `first_seen`, `last_seen` |
| `sekisho_headers` (autoload on) | Compiled header lines and the known revision ids. The only thing the hot paths read |
| `sekisho_state` | Slots, delivery mode, paused flag, observation start |
| `sekisho_revisions` (autoload off) | Last 20 revisions: policy, notes, user, time |
| `sekisho_decisions` (autoload off) | Decisions per directive and source |
| `sekisho_settings` | Settings |
| `sekisho_db_version` | Table schema version |

A custom table is used, unlike Monomi, because reports arrive concurrently from visitors and must be counted with one atomic statement; an option cannot do that safely.

Deactivation unschedules the cron jobs and stops sending headers. Uninstall drops the table and deletes every option (`uninstall.php`). The uninstall notice reminds the user that a header exported to the server configuration is not removed.

## 13. Security and privacy

### 13.1 The endpoint is public

- Input limits and shape checks as in §7.2; everything stored through `$wpdb->prepare()`, everything escaped on output
- Reports never change the policy (§8.4)
- Reports come from administrators only unless the user turns on reports from visitors: without that, the endpoint accepts nothing without the key (§7.1), and the points below about forged reports do not apply. A report from an administrator's browser still only says who sent it: a comment or a post by someone else can make a page load anything, and the screen says so
- With reports from visitors, flooding is bounded by aggregation, the row limit, the limit on new rows per minute and the flood pause (§7.4); counts can be inflated by a hostile sender, so counts are a guide, and decisions rest on the source and its label
- Every report request starts WordPress up to `plugins_loaded`, and a page cache cannot answer a POST. On a busy site one source that is not allowed yet means one such request per page view; the flood pause and the notice ("decide on the sources with the most reports first") are the answer; so is turning reports from visitors off again. The flood pause can itself be triggered on purpose by a hostile sender, which stops collection for an hour at a time and nothing else
- Hosts that serve scripts other people publish (`cdn.jsdelivr.net`, `unpkg.com`, `cdnjs.cloudflare.com`, `ajax.googleapis.com`) carry a warning in `script-src` and need a note, also when they come from a catalog bundle (§5.4)
- Values that end up in a header or in an exported configuration pass the validation in §5.4

### 13.2 What is stored about visitors

Stored: the path of the page, the blocked origin, the path of the script that caused it, the browser family, and optionally the first 40 characters of a blocked inline script (setting "Collect code samples", adds `'report-sample'`).

Not stored: IP address, cookies, the `User-Agent` string, the referrer, query strings, fragments, user ids. The `ctx` flag only says that the response was sent to *a* logged-in user.

The plugin adds a suggested paragraph to the privacy policy guide (`wp_add_privacy_policy_content()`). There is no personal data to export or erase.

## 14. Directory layout

```
sekisho/
├── sekisho.php                  # header, bootstrap (Requires at least: 7.0)
├── uninstall.php
├── readme.txt
├── includes/
│   ├── class-plugin.php         # hook registration, activation, schema
│   ├── policy/
│   │   ├── class-policy.php
│   │   ├── class-policy-parser.php
│   │   ├── class-policy-serializer.php
│   │   └── class-policy-validator.php
│   ├── class-workflow.php       # slots, revisions, promote / roll back, header compilation
│   ├── class-header-sender.php
│   ├── reports/
│   │   ├── class-report-endpoint.php
│   │   ├── class-report-normalizer.php
│   │   ├── class-report-store.php
│   │   └── class-pruner.php
│   ├── review/
│   │   ├── class-reviewer.php
│   │   ├── class-catalog.php
│   │   ├── class-noise-rules.php
│   │   └── class-attributor.php
│   ├── class-exporter.php
│   ├── class-self-check.php
│   ├── class-notifier.php
│   ├── class-rest-controller.php
│   ├── class-cli.php
│   ├── class-abilities.php
│   ├── data/catalog.php
│   └── admin/class-admin-page.php
├── assets/                      # admin JS/CSS, no build step
└── tests/                       # PHPUnit (unit, integration in wp-env), e2e (Playwright)
```

## 15. Points for the WordPress.org listing

- **External services: none.** The readme states that reports are sent by visitors' browsers to the site itself and stored in its database, and that the plugin contacts no other server
- A plain statement of what v1 protects against and what it does not (§5.3)
- The public endpoint is described in the readme and the submission notes: what it accepts, what it stores, how it is limited (§7, §13)
- The custom table and its removal on uninstall
- License GPL-2.0-or-later, no tracking, no external assets, no upsell
- Pass Plugin Check (PCP) in CI; escaping, sanitizing, nonces, prefixes
- Strings in English. Translations come from translate.wordpress.org: the plugin does not call `load_plugin_textdomain()` and ships no translation files. The Japanese translation is kept in `languages/` in the repository (`sekisho-ja.po` for the plugin's strings, `sekisho-readme-ja.po` for `readme.txt`) as the source to import there; the directory is left out of the plugin zip (`.distignore`)
- Disclaimer: "Enforcing a policy can break parts of your site. Observe first, and keep the plugin's off switch in mind."
- Before submitting: check that the slug `sekisho` is free, and check trademarks

## 16. Testing

- Unit: parser and serializer (round trip), validator (each hard error and warning, header-breaking characters), normalizer with real report bodies from Chrome, Firefox and Safari in both formats (including reports without `disposition`), catalog and noise matching, attribution, tightening / loosening detection, exporter output for each format
- Integration (wp-env): headers on front-end responses and not on admin; each stage; administrator preview; the endpoint (`204` in every case, size and type limits, unknown revision, foreign host, batch of reports); upsert counting under repeated reports; row limit; pruning; activation on multisite; uninstall leaves nothing
- e2e (Playwright): a fixture plugin that loads a script, a font and a frame from another origin and calls `eval` → reports arrive → allow one, fix one, ignore one → enforce → the allowed one loads, the others are blocked and shown as blocked; roll back
- Real sites: run Observe on sites with a page cache, a CDN, a page builder, and a form plugin with a CAPTCHA, and check that the catalog bundles are complete

## 17. Roadmap

1. WordPress.org submission (§15)
2. Removing `'unsafe-inline'`: nonces for scripts printed through the WordPress script APIs, hashes for stable inline scripts, and a report of what still blocks it
3. AI explanations of unknown sources through the WordPress AI client (optional; works without it)
4. Login screen and admin coverage
5. Cache integration: purging known page caches when a slot changes
6. Writing `.htaccess` (opt-in), network-wide management on multisite, MainWP integration
7. A first scan of the site's own pages to prefill the starter policy

## 18. Known limitations

- With `'unsafe-inline'`, injected inline scripts are not blocked (§5.3)
- In Plugin mode, responses that do not run WordPress (static page caches, other PHP files, static files) have no header. The self-check detects the common case; Server mode is the answer
- After a policy change, cached pages keep the old header until the cache is purged
- Each report is a request to WordPress. A high-volume source should be decided early; on busy sites collection can be paused once the policy is stable
- Browsers differ: which reporting mechanism they use, which fields they send, and how they name directives. Sekisho normalizes what it can; counts are not comparable between browsers
- Reports only come from pages that visitors actually open, with the features they actually use. A rarely used page can still break on enforcement
- Reports can be forged; counts can be inflated (§13.1)

## 19. Decisions

| | Topic | Decision | Reason / where it applies |
|---|---|---|---|
| D1 | Name and slug | Sekisho / `sekisho` | Slug and trademark checks before submitting (§15) |
| D2 | Header delivery | **PHP by default, plus export** for Apache / nginx. No automatic writing of server configuration | Simple review, works on nginx, allows graduation (§6.3, §10) |
| D3 | Inline scripts | **Allowlist with `'unsafe-inline'`** in v1; the limitation is stated in the UI and readme | WordPress prints inline scripts everywhere; nonces break with page caches (§5.3) |
| D4 | AI | **None in v1** | No external requests (§2, §17) |
| D5 | Header scope | **CSP only** | Matches the name; no overlap with general security-header plugins (§1) |
| D6 | Minimum WordPress | **7.0** | Same as Monomi; the AI client is already there when AI explanations are added (§2, §17) |
| D7 | Report storage | **Custom table, aggregated only**, 5,000 rows, rows of old revisions kept 30 days. Raw reports are not kept | §7.4, §12 |
| D9 | Whose browsers report | **Administrators only by default**, with a key in the report address; reports from all visitors are an option with a time limit (at most 7 days). Enforcing does not need them (2026-12-08) | Visitors' reports cannot be authenticated, so forged reports and report load can only be limited, not prevented; a small site should not have to accept that to use a policy (§6.1, §7.1, §9) |
| D8 | Report endpoint | **Query-string URL handled on `plugins_loaded`**, not a REST route | A REST route would load all of WordPress for every report (§7.1) |

## 20. Open points

Proposed in this draft. Accepted for now (2026-12-08); to be looked at again before implementation of each part:

| | Topic | Proposed | Alternative |
|---|---|---|---|
| O4 | Email digest | On by default once a policy is enforced, daily, only when there is something new | Off by default |
| O5 | Administrator preview | In v1 | Later |
| O6 | Code samples (`'report-sample'`) | On by default, 40 characters, stored once per source | Off by default |
| O7 | Logged-in users on the front end | With reports from all visitors: receive the policy, marked with `ctx=a` | Administrators exempt |
| O8 | Menu location | Tools > Sekisho (as Monomi) | Settings, or a top-level menu |
| O9 | Display name on WordPress.org | "Sekisho – CSP Monitor and Manager" | "Sekisho" only |

## References

- Content Security Policy Level 3: https://www.w3.org/TR/CSP3/
- Reporting API: https://www.w3.org/TR/reporting-1/
- MDN, Content-Security-Policy: https://developer.mozilla.org/en-US/docs/Web/HTTP/Reference/Headers/Content-Security-Policy
- WordPress.org Detailed Plugin Guidelines: https://developer.wordpress.org/plugins/wordpress-org/detailed-plugin-guidelines/
