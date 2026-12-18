# WP Performance Diagnostics

Three complementary, **read-only** tools for diagnosing WordPress performance issues.
Zero configuration. Zero destructive operations. Safe to run on live production sites.

---

## Tools

| Script | Where it runs | What it checks |
|---|---|---|
| `wp-perf-diag.php` | **Server-side** (WP-CLI or web) | DB, object cache, plugins, hooks, queries, cron, assets, wp-config constants |
| `wp-frontend-diag.sh` | **Your Mac** (Bash) | DNS, SSL, TTFB, cache headers, Core Web Vitals, asset audit, security headers |
| `wp-profile-diag.sh` | **Server** (WP-CLI, SSH/SFTP) | WordPress load stage timing, hook-level profiling, spotlight on slow hooks |

Use **all three together** for a complete picture — server internals, external frontend behaviour, and granular hook-level timing.

---

## `wp-perf-diag.php` — Server-Side PHP

### Usage

**Recommended: WP-CLI** (no credentials needed, most data)

Run from the WordPress root (the directory containing `wp-config.php`, usually `htdocs`). The script itself is downloaded into a private `/tmp` directory, not the web root.

Download and run in one step:
```bash
DIAG_DIR=$(mktemp -d /tmp/wp-perf-diag-script.XXXXXX) && wget -nv -O "$DIAG_DIR/wp-perf-diag.php" "https://raw.githubusercontent.com/ItsRobyn/WP-Performance-Scripts/main/wp-perf-diag.php?$(date +%s)" && wp eval-file "$DIAG_DIR/wp-perf-diag.php"
```

To run it again in the same SSH session (add options such as `quick` or `json` at the end):
```bash
wp eval-file "$DIAG_DIR/wp-perf-diag.php"
```

`mktemp` replaces `XXXXXX` with random characters, so don't change it yourself. `DIAG_DIR` only lasts for the current shell session; in a new session, download a fresh copy.

#### Where the report is saved

Under WP-CLI the report is saved to a **new private directory for each run**: `/tmp/wp-perf-diag-output.<random>/` (directory mode 700, report mode 600, readable by you only). It is never written to the current directory. The full path is printed on the last line:

```text
Report saved (readable by you only): /tmp/wp-perf-diag-output.3f9a1c7e2b40/wp-perf-diag-2026-12-18-101500-example.com.txt
```

If the private directory can't be created, the report is **not** saved anywhere else; copy it from the terminal output instead.

> Reports contain the database name, plugin versions and other site details. Treat them as customer data and delete them when you're done. `/tmp` is not an archive: files there can be removed by the platform at any time.

**Cleanup:** list first, then remove each directory by name (don't use wildcards with `rm`):
```bash
ls -ld /tmp/wp-perf-diag-script.* /tmp/wp-perf-diag-output.* 2>/dev/null
rm -rf -- "${DIAG_DIR:?}"
rm -rf -- /tmp/wp-perf-diag-output.3f9a1c7e2b40
```

**Older versions (1.1.5 and earlier)** saved reports, and were usually downloaded, into the web root, where they could be downloaded publicly. From the WordPress root, check for leftovers and delete each by name:
```bash
ls -l wp-perf-diag.php wp-perf-diag-*.txt wp-perf-diag-*.json 2>/dev/null
```

**Via temporary web access**
Web mode is **off by default** — there is no built-in secret. Before uploading:

1. Generate a secret (16+ characters):
   ```bash
   openssl rand -hex 16
   ```
2. Paste it into `define('WP_PERF_DIAG_SECRET', '');` near the top of the script (or set the `WP_DIAG_SECRET` environment variable, which takes priority).
3. Upload to the WordPress root and visit:
   ```
   https://example.com/wp-perf-diag.php?secret=YOUR_SECRET
   ```
4. Delete the file immediately afterwards.

The file **expires one hour after upload** (`WP_PERF_DIAG_WEB_TTL`) and refuses to run after that, so a forgotten copy can't be used later. Expiry is based on the file's modification time: if your SFTP client preserves the original local timestamp, run `touch wp-perf-diag.php` on the server after uploading.

In web mode the report is **not** saved to disk (the web root is public) — copy it from the browser.

### Multisite

On a multisite network most checks cover **one site** — the main site by default. To check a subsite:
```bash
wp --url=sub.example.com eval-file "$DIAG_DIR/wp-perf-diag.php"
```
The database section also lists the autoloaded options size of every site in the network, so heavy subsites can be spotted from a single run.

### Options

Add plain words after the filename under WP-CLI (WP-CLI rejects unknown `--flags` for `eval-file`), or `&quick=1` etc. in web mode:

| Option | Effect |
|---|---|
| `quick` | Skips slow checks: large table scans, wordpress.org plugin lookups, extra page-type URLs, disk scans |
| `full` | Runs full-table scans even on tables over ~1,000,000 rows (skipped by default on very large sites) |
| `json` | Outputs machine-readable JSON instead of the text report (saved as `.json` in the private report directory) — useful for before/after comparisons |

```bash
wp eval-file "$DIAG_DIR/wp-perf-diag.php" quick
wp eval-file "$DIAG_DIR/wp-perf-diag.php" json
```

### What it checks

| Section | Details |
|---|---|
| **Environment** | PHP/WP versions, memory limits, debug flags, active theme. Multisite flag: number of sites, network type and which site is being checked. Web mode only: PHP OPcache memory, wasted memory, hit rate, restarts, interned strings, key `opcache.*` settings |
| **Database** | Table sizes, autoloaded options (WP 6.6+ aware) with breakdown by plugin, transients (incl. site transients), revisions, spam, fragmentation, indexes, orphaned meta, largest postmeta keys by plugin, MyISAM tables, mixed character sets, tables from inactive/removed plugins, large log tables. Multisite: autoload size for every site in the network (skipped in `quick` mode, max 500 sites), and network-wide site transients in `wp_sitemeta` |
| **Object Cache** | Cache backend, Batcache config, round-trip test, `alloptions` size vs the Memcached 1 MB item limit, hit rate, Memcached server stats (hit rate, memory, evictions) |
| **Plugins** | Counts, updates, disallowed/notable plugins, all active plugins, must-use plugins, drop-ins, plugins closed on wordpress.org or not updated in 2+ years |
| **WP Queries & Hooks** | Database queries while WordPress loads (excludes the script's own queries), with a plain-English verdict. With SAVEQUERIES: boot DB time, queries by plugin, slowest queries with the plugin that ran them, repeated (N+1) queries. Hook callbacks: core vs added by plugins/theme, share by source, hooks that run on every page view (incl. "many times per page" hooks like `gettext`) with top contributors, and situational hooks (admin/REST/save) |
| **PHP Code Footprint** | PHP files loaded at boot (per plugin), peak boot memory vs limit, boot time, PHP files on disk vs `opcache.max_accelerated_files` |
| **WP-Cron** | Overdue events and how late, `cron` option size, duplicated recurring events, orphaned hooks with no callback, per-hook breakdown |
| **Action Scheduler** | Actions by status, past-due backlog, table size, retention clean-up, top pending/failed hooks |
| **HTTP Self-Check** | Homepage TTFB and cache headers, homepage HTML analysis (scripts, render-blocking, inline JS/CSS, images, third-party domains), median uncached/warm response times for post, page, archive, shop/product and REST API |
| **Cookies** | Cookies set for anonymous visitors (these stop pages being cached) |
| **wp-config constants** | Audits key performance/debug constants with expected values |
| **Filesystem** | Sizes, writability, media library, large images, image sizes, WebP/AVIF support, image library, big-image threshold, error logs |
| **WooCommerce** | Version, HPOS, products, orders, sessions, gateways, WC cron |
| **Outbound HTTP** | Tests connectivity to api.wordpress.org, loopback health |
| **User OPcache Assessment** | Flags when User OPcache is worth considering (Premium sites only) based on code footprint, plugin count, builder/WooCommerce, uncached TTFB and hook count. Does **not** check whether it's already enabled — verify before recommending |
| **Summary** | All findings from every section ranked by impact (HIGH/MEDIUM/LOW) with the recommended action and the section they came from (e.g. §2), plus positives |

Each section ends with its own **Findings & recommendations** block — what was found, its impact, and a `→` line with the suggested action — so the report can be read section by section when putting a response together.

### Enabling detailed query logging

Add to `wp-config.php` temporarily (remove after diagnosis):
```php
define('SAVEQUERIES', true);
```

---

## `wp-frontend-diag.sh` — External Bash (Mac)

Runs entirely from your local machine — no server access needed. Checks everything visible from the outside.

### Requirements

- `curl` (always present on Mac)
- `dig` — `brew install bind`
- `openssl` (present on Mac)
- `python3` (present on Mac) — used for stats and PageSpeed parsing

### PageSpeed API key (optional)

The script uses the Google PageSpeed Insights API. Without a key the free tier applies (limited daily requests). To use your own key, create a file called `pagespeed-api-key.txt` in the same directory as the script containing just the key:

```
AIza...yourkey...
```

The file is excluded from Git via `.gitignore`.

### Usage

```bash
# Make executable first
chmod +x wp-frontend-diag.sh

# Basic run
./wp-frontend-diag.sh https://example.com

# More TTFB samples (default: 3)
./wp-frontend-diag.sh https://example.com --repeat 5

# Show individual sample values
./wp-frontend-diag.sh https://example.com --verbose
```

The URL scheme is normalised automatically — `http://` is upgraded to `https://`, and bare domains like `example.com` have `https://` prepended.

A plain-text report is saved automatically to the script's directory as `wp-frontend-diag-YYYY-MM-DD-HHMMSS-domain.txt`.

### What it checks

| Section | Details |
|---|---|
| **DNS** | A/AAAA records, TTL, Cloudflare IP detection, MX, NS |
| **SSL/TLS** | Certificate issuer, expiry (with days remaining), TLS version, HSTS, HTTP→HTTPS redirect |
| **TTFB** | Multiple cold (cache-bypass) and warm samples, min/max/avg, cache speedup %, rating |
| **Request Waterfall** | curl timing breakdown: DNS → TCP → SSL → TTFB → total, download size/speed |
| **Response Headers** | Side-by-side cold vs warm for all cache-relevant headers: `x-nananana` (Batcache), `x-ac` (edge cache), `cf-cache-status`, `x-cache`, `age`, `cache-control`, `x-varnish`, `x-litespeed-cache`, `x-kinsta-cache`, and more |
| **Security Headers** | X-Frame-Options, X-Content-Type-Options, CSP, HSTS, Referrer-Policy, Permissions-Policy |
| **Core Web Vitals** | PageSpeed Insights API — Performance score, FCP, LCP, TBT, CLS, TTI, top opportunities |
| **Asset Analysis** | Script/stylesheet/image counts, render-blocking scripts in `<head>`, lazy loading, Google Fonts detection, third-party domain inventory |
| **Summary** | Positives and issues/recommendations including asset warnings, TTFB ratings, cache assessment |

---

## `wp-profile-diag.sh` — WP-CLI Hook Profiler (Server)

Installs the `wp-cli/profile-command` package if needed, then runs a full timing breakdown of the WordPress load. Run via SSH or SFTP from inside the site's root directory.

### Requirements

- `php` and `wp` (WP-CLI) available on the server
- Internet access from the server (to download Composer/profile-command on first run)
- A working loopback HTTP connection (required by `wp profile`)

### Usage

Run from inside the site's `htdocs` / `public_html` directory. The script itself is downloaded into a private `/tmp` directory, not the web root.

Download and run in one step:
```bash
PROFILE_DIR=$(mktemp -d /tmp/wp-profile-diag-script.XXXXXX) && wget -nv -O "$PROFILE_DIR/wp-profile-diag.sh" "https://raw.githubusercontent.com/ItsRobyn/WP-Performance-Scripts/main/wp-profile-diag.sh?$(date +%s)" && bash "$PROFILE_DIR/wp-profile-diag.sh"
```

To run it again in the same SSH session:
```bash
bash "$PROFILE_DIR/wp-profile-diag.sh"
```

`mktemp` replaces `XXXXXX` with random characters, so don't change it yourself. `PROFILE_DIR` only lasts for the current shell session; in a new session, download a fresh copy.

Composer and the profile command are installed to `~/.config` — no system-wide changes.

#### Where the report is saved

The report is saved to a **new private directory for each run**: `/tmp/wp-profile-diag-output.<random>/` (directory mode 700, report mode 600, readable by you only). It is never written to the current directory, and the script's temporary files live in the same private directory. The full path is printed on the last line:

```text
Report saved (readable by you only): /tmp/wp-profile-diag-output.Ab12Cd/wp-profile-diag-2026-12-18-101500-example.com.txt
```

- If the private directory can't be created, the script stops before profiling (exit status `1`) and writes nothing.
- If the final report can't be written, the unformatted output is kept as `.raw-output` (mode 600) in the same directory, its path is printed, and the script exits with `1`. View it with `less -R`.

> Reports contain site details such as plugin names and hook timings. Delete them when you're done. `/tmp` is not an archive: files there can be removed by the platform at any time.

**Cleanup:** list first, then remove each directory by name (don't use wildcards with `rm`):
```bash
ls -ld /tmp/wp-profile-diag-script.* /tmp/wp-profile-diag-output.* 2>/dev/null
rm -rf -- "${PROFILE_DIR:?}"
rm -rf -- /tmp/wp-profile-diag-output.Ab12Cd
```

**Older versions (1.0.2 and earlier)** saved reports, and were usually downloaded, into the web root, where they could be downloaded publicly. From the site root, check for leftovers and delete each by name:
```bash
ls -l wp-profile-diag.sh wp-profile-diag-*.txt 2>/dev/null
```

### What it checks

| Section | Details |
|---|---|
| **Preflight** | Confirms `php` and `wp` (WP-CLI) are available |
| **Environment Setup** | Configures `COMPOSER_HOME` and `WP_CLI_PACKAGES_DIR`, persists to `~/.profile` |
| **Composer** | Installs Composer to `~/.config/composer.phar` if not already present |
| **Profile Command** | Installs `wp-cli/profile-command` via WP-CLI package manager if not already installed |
| **Stage Breakdown** | Bootstrap → main_query → template timing — flags stages over 200ms / 500ms; reports total callback invocations |
| **Stage Drill-downs** | Separate per-stage hook tables for bootstrap, main_query, and template — all hooks ordered by time |
| **Spotlight: Bootstrap** | Hooks within the bootstrap stage that took ≥1ms |
| **Spotlight: All Stages** | Slow hooks (≥1ms) across all WordPress load stages — the most actionable view |
| **Hook Spotlights** | Per-hook slow-callback breakdown for `init`, `plugins_loaded`, `rest_api_init`, `wp_enqueue_scripts`, `wp_head`, `wp_footer`, and `pre_get_posts` |
| **Summary** | Positives and issues with timing thresholds and next-step recommendations |

---

## Reading the output

**Status badges in `wp-perf-diag.php`:**
- `[OK]` — within normal/expected range
- `[WARN]` — worth investigating
- `[BAD]` — likely a real problem
- `[INFO]` — informational, no action needed

Every figure comes with an explanation: groups and lists start with a `↳` line saying what they show and why it matters, rated figures show their thresholds inline (e.g. `(WARN >500)`), and anything not OK has a `→` line with the recommended next step.

**Colours in `wp-frontend-diag.sh` and `wp-profile-diag.sh`:**
- Green `✓` — good
- Yellow `⚠` — worth checking
- Red `✗` — problem detected
- Grey `↳` — informational note

---

## Common findings and fixes

| Finding | Fix |
|---|---|
| Autoloaded options >200KB | Use Query Monitor to identify culprits; many plugins cache data here unnecessarily |
| Expired transients not clearing | `wp transient delete --expired` via WP-CLI |
| SAVEQUERIES on in production | Remove from wp-config.php — it adds overhead to every request |
| High revision count | Set `define('WP_POST_REVISIONS', 5)` in wp-config.php |
| WP-Cron on HTTP requests | `define('DISABLE_WP_CRON', true)` + server cron: `*/5 * * * * curl -s https://example.com/wp-cron.php` |
| Render-blocking scripts | Add `async`/`defer` attributes, or use a caching plugin's asset optimisation |
| No page cache (cold=warm TTFB) | Verify Batcache or a page caching plugin is active and WP_CACHE is true |
| CF-Cache-Status: BYPASS | Check Cloudflare Page Rules / Cache Rules; cookies often cause bypass |
| Slow bootstrap stage | Use spotlight output to identify the hook — check for heavy plugin init code |
| Slow template stage | Often a slow DB query or a page builder rendering on every load |

---

## Safety

- **No writes**: All three tools are entirely read-only (except `wp-profile-diag.sh` which installs Composer and profile-command to `~/.config` on first run)
- **No plugin/theme changes**: Nothing is deactivated or modified
- **No setting changes**: wp-config.php is only read, never written
- **Live-site safe**: Uses `wp_remote_get()` for self-checks (goes through normal WP HTTP layer)
- **Temp file reminder**: If using web mode for the PHP script, delete it after use
