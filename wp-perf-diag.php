<?php
/**
 * WP Performance Diagnostics
 * ============================================================
 * Drop-in, read-only WordPress performance diagnostic script.
 * Run via WP-CLI: wp eval-file wp-perf-diag.php
 * Or as a temporary web-accessible file (remove after use).
 *
 * SAFE: Makes zero changes to the site. No plugin/theme
 * deactivations, no option writes, no DB mutations.
 * ============================================================
 */

// ── Bootstrap ────────────────────────────────────────────────
define('WP_PERF_DIAG_START', microtime(true));
define('WP_PERF_DIAG_VERSION', '1.1.2');

// WP_CLI may not be defined yet when using `wp eval-file`; check SAPI first
$is_cli = (php_sapi_name() === 'cli');
// Also check WP_CLI in case it gets defined after bootstrap
if (!$is_cli && defined('WP_CLI') && WP_CLI) {
    $is_cli = true;
}

if (!$is_cli) {
    // Basic security: only allow if accessed with a secret param
    // Set ?secret=YOUR_SECRET in the URL, or remove this block if
    // you trust your network.
    // hash_equals() compares in constant time so the secret can't be guessed
    // character-by-character from response timings. The 403 message deliberately
    // does NOT reveal the expected secret.
    $expected_secret = getenv('WP_DIAG_SECRET') ?: 'pressable-diag';
    $given_secret    = (isset($_GET['secret']) && is_string($_GET['secret'])) ? $_GET['secret'] : '';
    if (!hash_equals($expected_secret, $given_secret)) {
        http_response_code(403);
        die('Forbidden.');
    }
}

// ── Run options ──────────────────────────────────────────────
// Options are passed as plain words after the filename under WP-CLI, e.g.
//   wp eval-file wp-perf-diag.php quick json
// (WP-CLI rejects unknown --flags for eval-file, so plain words are used.)
// In web mode, pass them as query-string flags, e.g. ?secret=...&quick=1
//   quick — skip slow checks (large table scans, wordpress.org lookups, extra URLs)
//   full  — run large-table scans even on very big tables (can take a while)
//   json  — output machine-readable JSON instead of the text report
// The words are only ever compared against this fixed list — never executed or
// used in queries — so no further sanitising is needed.
$known_words = ['quick', 'full', 'json'];
$diag_words  = [];
if ($is_cli && isset($args) && is_array($args)) {
    // `wp eval-file` exposes any extra positional words as $args
    $diag_words = array_map(fn($a) => strtolower((string) $a), $args);
} elseif (!$is_cli) {
    foreach ($known_words as $flag) {
        if (!empty($_GET[$flag])) $diag_words[] = $flag;
    }
}
$unknown_words = array_values(array_diff($diag_words, $known_words));
$opt_quick = in_array('quick', $diag_words, true);
$opt_full  = in_array('full',  $diag_words, true);
$opt_json  = in_array('json',  $diag_words, true);

// Load WordPress if running standalone (not via WP-CLI)
if (!defined('ABSPATH')) {
    $wp_load = __DIR__ . '/wp-load.php';
    if (!file_exists($wp_load)) {
        // Try walking up directories to find wp-load.php
        $dir = __DIR__;
        for ($i = 0; $i < 5; $i++) {
            $dir = dirname($dir);
            if (file_exists($dir . '/wp-load.php')) {
                $wp_load = $dir . '/wp-load.php';
                break;
            }
        }
    }
    if (!file_exists($wp_load)) {
        die("Could not find wp-load.php. Place this script in your WordPress root.\n");
    }
    require_once $wp_load;
}

// ── Bootstrap snapshot ───────────────────────────────────────
// Captured immediately after WordPress has loaded, BEFORE this script does any
// work of its own, so these figures reflect WordPress + plugins + theme only.
//   - included files: every PHP file loaded to boot the site (used for the
//     per-plugin code footprint and the User OPcache assessment)
//   - peak memory: memory used to boot WordPress
//   - boot time: seconds since the request started (under WP-CLI this also
//     includes WP-CLI's own start-up time)
//   - query count: database queries run while WordPress loaded. Taken here so
//     the queries this script runs later (sections 1–4 etc.) aren't counted.
$diag_boot_included = get_included_files();
$diag_boot_peak     = memory_get_peak_usage(true);
$diag_boot_time     = function_exists('timer_float') ? timer_float() : null;
$diag_boot_queries  = isset($GLOBALS['wpdb']) ? (int) $GLOBALS['wpdb']->num_queries : 0;

// ── Output helpers ────────────────────────────────────────────
// Use $GLOBALS directly — WP-CLI eval-file wraps execution in a function
// scope, so `global $out` inside helpers won't bind to the file-level var.
$GLOBALS['out']    = [];
$GLOBALS['is_cli'] = $is_cli;

// Structured copy of everything printed, grouped by section. Used to build the
// JSON output (`json` option). Each entry is ['type' => ..., plus fields].
$GLOBALS['data']        = ['sections' => []];
$GLOBALS['cur_section'] = 'Header';

function record(array $entry): void {
    $GLOBALS['data']['sections'][$GLOBALS['cur_section']][] = $entry;
}

function section(string $title): void {
    $is_cli = $GLOBALS['is_cli'];
    $GLOBALS['cur_section'] = $title;
    $GLOBALS['data']['sections'][$title] = [];
    $bar = str_repeat('─', 60);
    // Pink (#b61d6f) for dividers, white for title
    $GLOBALS['out'][] = '';
    $GLOBALS['out'][] = $is_cli ? "\033[1;38;2;182;29;111m$bar\033[0m" : $bar;
    $GLOBALS['out'][] = $is_cli ? "\033[1;38;2;255;255;255m  $title\033[0m" : "  $title";
    $GLOBALS['out'][] = $is_cli ? "\033[1;38;2;182;29;111m$bar\033[0m" : $bar;
    $GLOBALS['out'][] = '';
}

// A pre-formatted list line (e.g. one plugin in a list). Printed as-is and
// recorded (trimmed) for JSON output.
function item(string $text): void {
    $GLOBALS['out'][] = $text;
    record(['type' => 'item', 'text' => trim($text)]);
}

function row(string $label, $value, string $status = ''): void {
    record(['type' => 'row', 'label' => trim($label), 'value' => is_scalar($value) ? (string) $value : '', 'status' => $status]);
    $is_cli = $GLOBALS['is_cli'];
    $statusColors = ['OK' => '32', 'WARN' => '33', 'BAD' => '31', 'INFO' => '36', '' => '0'];
    $color = $statusColors[$status] ?? '0';
    $badge = $status ? "[$status]" : '';
    if ($is_cli) {
        $badge = $status ? "\033[1;{$color}m$badge\033[0m" : '';
        $line = sprintf("  %-35s %s %s", $label, $value, $badge);
    } else {
        $line = sprintf("  %-35s %s %s", $label, $value, $badge);
    }
    $GLOBALS['out'][] = $line;
}

function heading(string $msg): void {
    $is_cli = $GLOBALS['is_cli'];
    record(['type' => 'heading', 'text' => $msg]);
    // Sub-heading: bold pink, lighter weight than a full section()
    $GLOBALS['out'][] = '';
    $GLOBALS['out'][] = $is_cli ? "\033[1;38;2;182;29;111m  $msg\033[0m" : "  $msg";
}

function note(string $msg): void {
    $is_cli = $GLOBALS['is_cli'];
    record(['type' => 'note', 'text' => $msg]);
    // Soft grey + italic for supplementary context
    $GLOBALS['out'][] = $is_cli ? "  \033[3;38;2;136;146;160m↳ $msg\033[0m" : "    ↳ $msg";
}

function warn(string $msg): void {
    $is_cli = $GLOBALS['is_cli'];
    record(['type' => 'warn', 'text' => trim($msg)]);
    $GLOBALS['out'][] = $is_cli ? "  \033[33m⚠ $msg\033[0m" : "  ⚠ $msg";
}

function good(string $msg): void {
    $is_cli = $GLOBALS['is_cli'];
    record(['type' => 'good', 'text' => trim($msg)]);
    $GLOBALS['out'][] = $is_cli ? "  \033[32m✓ $msg\033[0m" : "  ✓ $msg";
}

function bad(string $msg): void {
    $is_cli = $GLOBALS['is_cli'];
    record(['type' => 'bad', 'text' => trim($msg)]);
    $GLOBALS['out'][] = $is_cli ? "  \033[31m✗ $msg\033[0m" : "  ✗ $msg";
}

function bytes(int $b): string {
    if ($b >= 1073741824) return round($b / 1073741824, 2) . ' GB';
    if ($b >= 1048576)    return round($b / 1048576, 2)    . ' MB';
    if ($b >= 1024)       return round($b / 1024, 2)       . ' KB';
    return $b . ' B';
}

function ms(float $seconds): string {
    return round($seconds * 1000, 2) . 'ms';
}

function median(array $values): ?float {
    if (!$values) return null;
    sort($values);
    $mid = intdiv(count($values), 2);
    return count($values) % 2 ? (float) $values[$mid] : ($values[$mid - 1] + $values[$mid]) / 2;
}

// ── Source attribution helpers ───────────────────────────────
// Work out which plugin/theme/core component a PHP file belongs to, from its
// path. Used for hook callbacks and for the "PHP files loaded" footprint.
// Both the configured path and its realpath() are checked, because on some
// platforms core/plugins are symlinked and PHP reports the resolved path.
function source_of_file(string $file): string {
    static $roots = null;
    if ($roots === null) {
        $roots = [];
        $add = function (string $path, string $type) use (&$roots) {
            foreach (array_unique([$path, realpath($path) ?: $path]) as $p) {
                $roots[] = [rtrim(wp_normalize_path($p), '/') . '/', $type];
            }
        };
        $add(WP_PLUGIN_DIR,    'plugin');
        $add(WPMU_PLUGIN_DIR,  'mu-plugin');
        $add(get_theme_root(), 'theme');
        $add(ABSPATH . 'wp-includes', 'wp-core');
        $add(ABSPATH . 'wp-admin',    'wp-admin');
        $add(WP_CONTENT_DIR,   'wp-content');
        $add(ABSPATH,          'wp-core');
    }
    if (str_starts_with($file, 'phar://')) return 'wp-cli';
    $file = wp_normalize_path($file);
    foreach ($roots as [$root, $type]) {
        if (!str_starts_with($file, $root)) continue;
        $first = explode('/', substr($file, strlen($root)))[0];
        switch ($type) {
            case 'plugin': return 'plugin: ' . preg_replace('/\.php$/', '', $first);
            case 'theme':  return 'theme: ' . $first;
            case 'wp-content': return 'wp-content drop-ins/other';
            default:       return $type;
        }
    }
    // Fallbacks for unusual layouts (e.g. core stored outside ABSPATH)
    if (str_contains($file, '/wp-includes/')) return 'wp-core';
    if (str_contains($file, '/wp-admin/'))    return 'wp-admin';
    return 'other (platform/WP-CLI)';
}

// Is this attribution (from source_of_file) code added on top of WordPress —
// i.e. a plugin, theme, mu-plugin or drop-in — rather than core/platform?
function is_added_source(string $src): bool {
    return str_starts_with($src, 'plugin: ') || str_starts_with($src, 'theme: ')
        || $src === 'mu-plugin' || $src === 'wp-content drop-ins/other';
}

// Work out which plugin/theme triggered a database query (SAVEQUERIES only).
// WordPress stores each query's call chain as a comma-separated string, outermost
// first, e.g. "require('wp-blog-header.php'), ..., do_action('init'),
// WP_Hook->do_action, Some_Plugin->init, get_option". We walk it from the
// innermost call outwards and return the first frame that belongs to a plugin,
// theme, mu-plugin or drop-in. Returns [source, frame shown to the reader].
function query_source(string $caller): array {
    $frames = array_reverse(array_map('trim', explode(',', $caller)));
    foreach ($frames as $frame) {
        $file = null;
        try {
            if (preg_match("/^(?:require|include)(?:_once)?\\('(.+)'\\)$/", $frame, $m)) {
                // Included file. WordPress strips the wp-content / ABSPATH prefix
                // from the path, so try both to rebuild the full path.
                foreach ([WP_CONTENT_DIR, ABSPATH] as $base) {
                    $try = rtrim(wp_normalize_path($base), '/') . '/' . ltrim($m[1], '/');
                    if (file_exists($try)) { $file = $try; break; }
                }
            } elseif (preg_match('/^([A-Za-z0-9_\\\\]+)(?:->|::)([A-Za-z0-9_]+)$/', $frame, $m)) {
                // Class method. class_exists(..., false) avoids triggering an
                // autoloader — we only inspect classes that are already loaded.
                if (class_exists($m[1], false) && method_exists($m[1], $m[2])) {
                    $file = (new ReflectionMethod($m[1], $m[2]))->getFileName();
                }
            } elseif (preg_match('/^([A-Za-z0-9_\\\\]+)(?:\\(.*\\))?$/', $frame, $m) && function_exists($m[1])) {
                // Plain function, possibly with its hook name, e.g. do_action('init')
                $file = (new ReflectionFunction($m[1]))->getFileName();
            }
        } catch (Throwable $e) {
            $file = null; // Unresolvable frame (e.g. internal function) — try the next one
        }
        if (!$file) continue;
        $src = source_of_file($file);
        if (is_added_source($src)) return [$src, $frame];
    }
    // Nothing outside core in the chain — WordPress itself ran it
    return ['wp-core', $frames[0] ?? ''];
}

// Reduce a SQL query to its "shape" by replacing values with ?, so the same
// query run for different IDs groups together. Many near-identical queries in
// one request is the classic "N+1" pattern (one query per item in a loop).
function query_pattern(string $sql): string {
    $p = preg_replace("/'(?:[^'\\\\]|\\\\.)*'/", "'?'", $sql);   // 'quoted strings'
    $p = preg_replace('/"(?:[^"\\\\]|\\\\.)*"/', '"?"', $p);      // "quoted strings"
    $p = preg_replace('/\b\d+\b/', '?', $p);                      // numbers
    $p = preg_replace('/\s+/', ' ', trim($p));                    // whitespace
    // Collapse value lists, e.g. IN (?, ?, ?) → IN (…)
    $p = preg_replace("/\\(\\s*(?:'\\?'|\\?)(?:\\s*,\\s*(?:'\\?'|\\?))*\\s*\\)/", '(…)', $p);
    return $p;
}

// When does a hook run? Used to separate hooks that cost time on every page
// view from ones that only run in the admin, on save, over REST, etc.
// Best-effort, based on WordPress core's hook names.
function hook_context(string $hook): string {
    // Run many times per page — once per string, link, block, etc.
    static $repeat = [
        'gettext', 'gettext_with_context', 'ngettext', 'ngettext_with_context',
        'the_content', 'the_title', 'the_excerpt', 'esc_html', 'attribute_escape',
        'clean_url', 'post_link', 'page_link', 'post_type_link', 'term_link', 'the_permalink',
        'home_url', 'site_url', 'includes_url', 'content_url', 'plugins_url',
        'script_loader_tag', 'style_loader_tag', 'script_loader_src', 'style_loader_src',
        'get_post_metadata', 'get_user_metadata', 'get_term_metadata',
        'render_block', 'pre_render_block', 'render_block_data',
        'wp_get_attachment_image_attributes', 'body_class', 'post_class',
        'nav_menu_css_class', 'sanitize_title', 'map_meta_cap', 'user_has_cap',
    ];
    // Run once on (almost) every request
    static $every = [
        'muplugins_loaded', 'plugins_loaded', 'setup_theme', 'after_setup_theme',
        'set_current_user', 'init', 'widgets_init', 'wp_loaded', 'parse_request',
        'send_headers', 'wp', 'template_redirect', 'wp_enqueue_scripts', 'wp_head',
        'wp_body_open', 'wp_footer', 'wp_print_scripts', 'wp_print_styles',
        'wp_print_footer_scripts', 'shutdown',
    ];
    if (in_array($hook, $repeat, true) || preg_match('/^(n?gettext|render_block)_/', $hook)) return 'many times per page';
    if (in_array($hook, $every, true))                       return 'once per page';
    if (preg_match('/^(admin_|load-|manage_|add_meta_boxes|current_screen|in_admin_|network_admin_|user_admin_)/', $hook)) return 'admin only';
    if (str_starts_with($hook, 'rest_'))                     return 'REST API';
    if (str_starts_with($hook, 'wp_ajax_'))                  return 'AJAX';
    if (preg_match('/^(save_post|wp_insert_post|transition_post_status|edit_|delete_|deleted_|update_|updated_|added_|wp_update_|clean_)/', $hook)) return 'when content changes';
    return 'situational';
}

// Known option/table/meta-key prefixes → [label, plugin folder(s) or null].
// A null folder list means "shared or not a plugin", so it's never reported as
// left over. Best-effort only: prefixes are conventions, not guarantees.
function known_prefixes(): array {
    $yoast = ['Yoast SEO', ['wordpress-seo', 'wordpress-seo-premium']];
    $woo   = ['WooCommerce', ['woocommerce']];
    $wf    = ['Wordfence', ['wordfence']];
    $elem  = ['Elementor', ['elementor', 'elementor-pro']];
    $gf    = ['Gravity Forms', ['gravityforms']];
    $core  = ['WordPress core', null];
    return [
        'wpseo' => $yoast, 'yoast' => $yoast,
        'rank_math' => ['Rank Math SEO', ['seo-by-rank-math', 'seo-by-rank-math-pro']],
        'aioseo' => ['All in One SEO', ['all-in-one-seo-pack', 'all-in-one-seo-pack-pro']],
        'elementor' => $elem, 'e' => $elem, '_elementor' => $elem,
        'woocommerce' => $woo, 'wc' => $woo, 'shop' => $woo, 'product' => $woo,
        'actionscheduler' => ['Action Scheduler (shared library)', null],
        'action_scheduler' => ['Action Scheduler (shared library)', null],
        'wf' => $wf, 'wordfence' => $wf, 'wfls' => $wf,
        'jetpack' => ['Jetpack', ['jetpack']],
        'itsec' => ['Solid Security', ['better-wp-security', 'ithemes-security-pro']],
        'wpforms' => ['WPForms', ['wpforms-lite', 'wpforms']],
        'gf' => $gf, 'gform' => $gf, 'rg' => $gf,
        'wpcf7' => ['Contact Form 7', ['contact-form-7']],
        'nf3' => ['Ninja Forms', ['ninja-forms']], 'ninja_forms' => ['Ninja Forms', ['ninja-forms']],
        'frm' => ['Formidable Forms', ['formidable']],
        'redirection' => ['Redirection', ['redirection']],
        'litespeed' => ['LiteSpeed Cache', ['litespeed-cache']],
        'w3tc' => ['W3 Total Cache', ['w3-total-cache']],
        'wp_rocket' => ['WP Rocket', ['wp-rocket']], 'rocket' => ['WP Rocket', ['wp-rocket']],
        'icl' => ['WPML', ['sitepress-multilingual-cms']], 'wpml' => ['WPML', ['sitepress-multilingual-cms']],
        'tec' => ['The Events Calendar', ['the-events-calendar']], 'tribe' => ['The Events Calendar', ['the-events-calendar']],
        'bp' => ['BuddyPress', ['buddypress']], 'bbp' => ['bbPress', ['bbpress']],
        'wp_mail_smtp' => ['WP Mail SMTP', ['wp-mail-smtp', 'wp-mail-smtp-pro']],
        'wpmailsmtp' => ['WP Mail SMTP', ['wp-mail-smtp', 'wp-mail-smtp-pro']],
        'mailpoet' => ['MailPoet', ['mailpoet']],
        'ewwwio' => ['EWWW Image Optimizer', ['ewww-image-optimizer']],
        'wp_smush' => ['Smush', ['wp-smushit', 'wp-smush-pro']], 'smush' => ['Smush', ['wp-smushit', 'wp-smush-pro']],
        'pmxi' => ['WP All Import', ['wp-all-import', 'wp-all-import-pro']],
        'pmxe' => ['WP All Export', ['wp-all-export', 'wp-all-export-pro']],
        'wsal' => ['WP Activity Log', ['wp-security-audit-log']],
        'simple_history' => ['Simple History', ['simple-history']],
        'aiowps' => ['All-In-One Security', ['all-in-one-wp-security-and-firewall']],
        'cmplz' => ['Complianz', ['complianz-gdpr', 'complianz-gdpr-premium']],
        'mainwp' => ['MainWP Child', ['mainwp-child']],
        'updraft' => ['UpdraftPlus', ['updraftplus']], 'updraftplus' => ['UpdraftPlus', ['updraftplus']],
        'revslider' => ['Slider Revolution', ['revslider']],
        'monsterinsights' => ['MonsterInsights', ['google-analytics-for-wordpress']],
        'googlesitekit' => ['Site Kit by Google', ['google-site-kit']],
        'wpo' => ['WP-Optimize', ['wp-optimize']], 'wp_optimize' => ['WP-Optimize', ['wp-optimize']],
        'imagify' => ['Imagify', ['imagify']],
        'sbi' => ['Smash Balloon Instagram Feed', ['instagram-feed']],
        'cff' => ['Smash Balloon Facebook Feed', ['custom-facebook-feed']],
        'learndash' => ['LearnDash', ['sfwd-lms']], 'sfwd' => ['LearnDash', ['sfwd-lms']],
        'edd' => ['Easy Digital Downloads', ['easy-digital-downloads']],
        'et' => ['Divi / Elegant Themes', null], 'fusion' => ['Avada / Fusion', null], 'avada' => ['Avada / Fusion', null],
        // Core
        'cron' => ['WordPress core (cron)', null], 'rewrite_rules' => $core,
        'widget' => ['WordPress core (widgets)', null], 'sidebars_widgets' => $core,
        'theme_mods' => ['Theme settings (theme_mods)', null],
        'edit' => $core, 'update' => $core, 'wp' => ['WordPress core / other wp_*', null],
    ];
}

// Attribute an option name, table name (prefix already removed) or meta key
// to a plugin. Returns [label, plugin folders or null].
function attribute_name(string $name): array {
    $n = strtolower($name);
    // Strip transient wrappers so '_transient_foo_bar' is attributed to 'foo'
    $n = preg_replace('/^_?(site_)?transient_(timeout_)?/', '', $n);
    $map = known_prefixes();
    // Underscore-prefixed meta keys like '_elementor_data' are matched as-is first
    $tokens = preg_split('/[_\-]+/', ltrim($n, '_'), -1, PREG_SPLIT_NO_EMPTY);
    if (!$tokens) return ['unattributed', null];
    // Try the longest prefix first (e.g. 'wp_mail_smtp' before 'wp')
    for ($len = min(3, count($tokens)); $len >= 1; $len--) {
        $key = implode('_', array_slice($tokens, 0, $len));
        if (isset($map[$key])) return $map[$key];
    }
    // Fallback: match the first token against installed plugin folder names
    foreach ($GLOBALS['plugin_dir_names'] ?? [] as $dir => $pname) {
        $dir_token = preg_split('/[_\-]+/', strtolower($dir))[0];
        if (strlen($dir_token) >= 4 && $dir_token === $tokens[0]) return [$pname, [$dir]];
    }
    return ['unattributed (' . $tokens[0] . ')', null];
}

// ── HTTP helpers ─────────────────────────────────────────────
// Make a GET request and time it. Returns [seconds, response|WP_Error].
// Note: the time covers the full response (headers + body), so it's a slight
// over-estimate of true TTFB — consistent between runs, which is what matters.
function timed_get(string $url, bool $bust_cache): array {
    if ($bust_cache) {
        $url .= (strpos($url, '?') !== false ? '&' : '?') . 'nocache=' . time() . '&_=' . mt_rand(100000, 999999);
    }
    $args = [
        'timeout'    => 15,
        'user-agent' => 'WPPerfDiag/' . WP_PERF_DIAG_VERSION,
        'sslverify'  => false,
    ];
    if ($bust_cache) {
        $args['headers'] = ['Cache-Control' => 'no-cache, no-store', 'Pragma' => 'no-cache'];
    }
    $t = microtime(true);
    $r = wp_remote_get($url, $args);
    return [microtime(true) - $t, $r];
}

// Names (never values) of cookies a response tried to set.
function cookie_names($response): array {
    if (is_wp_error($response)) return [];
    $names = [];
    foreach (wp_remote_retrieve_cookies($response) as $c) {
        if (!empty($c->name)) $names[] = $c->name;
    }
    return array_values(array_unique($names));
}

// Light-weight analysis of a page's HTML using regular expressions (no DOM
// library needed). Counts what the browser will actually have to download and
// run, which is more accurate than WordPress's enqueue queue — that queue is
// always empty under WP-CLI because front-end hooks never fire.
function analyse_html(string $html, string $site_host): array {
    $site_host = preg_replace('/^www\./', '', strtolower($site_host));
    $res = [
        'html_bytes' => strlen($html), 'scripts' => 0, 'inline_script_bytes' => 0,
        'blocking_head_scripts' => 0, 'stylesheets' => 0, 'inline_style_bytes' => 0,
        'images' => 0, 'images_lazy' => 0, 'images_no_dims' => 0, 'third_party_hosts' => [],
    ];
    $head_end = stripos($html, '</head>');
    $note_host = function (string $url) use (&$res, $site_host) {
        $host = wp_parse_url($url, PHP_URL_HOST);
        if (!$host) return; // relative URL = same site
        $host = preg_replace('/^www\./', '', strtolower($host));
        if ($host !== $site_host) $res['third_party_hosts'][$host] = true;
    };

    // <script> tags: external (src=) vs inline
    if (preg_match_all('#<script\b([^>]*)>(.*?)</script>#is', $html, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
        foreach ($m as $s) {
            $attrs = $s[1][0];
            if (preg_match('/\bsrc\s*=\s*["\']?([^"\'\s>]+)/i', $attrs, $src)) {
                $res['scripts']++;
                $note_host($src[1]);
                // A script in <head> without async/defer/module blocks rendering
                $in_head = $head_end !== false && $s[0][1] < $head_end;
                if ($in_head && !preg_match('/\b(async|defer)\b|type\s*=\s*["\']?module/i', $attrs)) {
                    $res['blocking_head_scripts']++;
                }
            } elseif (!preg_match('#type\s*=\s*["\']?application/(ld\+)?json#i', $attrs)) {
                // JSON data blocks (structured data) aren't executed, so skip them
                $res['inline_script_bytes'] += strlen($s[2][0]);
            }
        }
    }
    // Stylesheets
    if (preg_match_all('#<link\b[^>]*>#i', $html, $m)) {
        foreach ($m[0] as $tag) {
            if (!preg_match('/rel\s*=\s*["\']?stylesheet/i', $tag)) continue;
            $res['stylesheets']++;
            if (preg_match('/\bhref\s*=\s*["\']?([^"\'\s>]+)/i', $tag, $href)) $note_host($href[1]);
        }
    }
    if (preg_match_all('#<style\b[^>]*>(.*?)</style>#is', $html, $m)) {
        foreach ($m[1] as $css) $res['inline_style_bytes'] += strlen($css);
    }
    // Images
    if (preg_match_all('#<img\b[^>]*>#i', $html, $m)) {
        foreach ($m[0] as $tag) {
            $res['images']++;
            if (preg_match('/loading\s*=\s*["\']?lazy/i', $tag)) $res['images_lazy']++;
            if (!preg_match('/\bwidth\s*=/i', $tag) || !preg_match('/\bheight\s*=/i', $tag)) $res['images_no_dims']++;
        }
    }
    $res['third_party_hosts'] = array_keys($res['third_party_hosts']);
    sort($res['third_party_hosts']);
    return $res;
}

// ── Issue / win collectors (used by the summary) ─────────────
// impact: 'high' | 'medium' | 'low' — the summary is sorted by this.
// $customer: plain-English wording that can be pasted to a customer. Leave
// empty for internal-only items.
$GLOBALS['issues'] = [];
$GLOBALS['wins']   = [];
function add_issue(string $impact, string $text, string $customer = ''): void {
    $GLOBALS['issues'][] = ['impact' => $impact, 'text' => $text, 'customer' => $customer];
}
function add_win(string $text): void {
    $GLOBALS['wins'][] = $text;
}

// ── Header box ───────────────────────────────────────────────
$pri = $is_cli ? "\033[1;38;2;182;29;111m" : '';
$rst = $is_cli ? "\033[0m" : '';
$wht = $is_cli ? "\033[1;38;2;255;255;255m" : '';
$GLOBALS['out'][] = '';
// Inner width = 58 visible chars; centre each line programmatically
$_hdr_center = function(string $s, int $w = 58): string {
    $pad = $w - mb_strlen($s);
    return str_repeat(' ', (int)floor($pad / 2)) . $s . str_repeat(' ', (int)ceil($pad / 2));
};
$GLOBALS['out'][] = $pri . '  ┌──────────────────────────────────────────────────────────┐' . $rst;
$GLOBALS['out'][] = $pri . '  │' . $wht . $_hdr_center('WP Performance Diagnostics') . $pri . '│' . $rst;
$GLOBALS['out'][] = $pri . '  │' . $wht . $_hdr_center('wp-perf-diag.php')           . $pri . '│' . $rst;
$GLOBALS['out'][] = $pri . '  │' . $wht . $_hdr_center('By Robyn')                   . $pri . '│' . $rst;
$GLOBALS['out'][] = $pri . '  └──────────────────────────────────────────────────────────┘' . $rst;
$GLOBALS['out'][] = '';
$bld = $is_cli ? "\033[1m" : '';
$GLOBALS['out'][] = sprintf("  %s%-20s%s %s", $bld, 'Version',   $rst, WP_PERF_DIAG_VERSION);
$GLOBALS['out'][] = sprintf("  %s%-20s%s %s", $bld, 'Generated', $rst, gmdate('Y-m-d H:i:s') . ' UTC');
$GLOBALS['out'][] = sprintf("  %s%-20s%s %s", $bld, 'Site',      $rst, get_home_url());
$GLOBALS['out'][] = sprintf("  %s%-20s%s %s", $bld, 'Mode',      $rst,
    ($is_cli ? 'WP-CLI' : 'web') . ($diag_words ? ' (options: ' . implode(', ', array_intersect($diag_words, $known_words)) . ')' : ''));
$GLOBALS['data']['meta'] = [
    'version'   => WP_PERF_DIAG_VERSION,
    'generated' => gmdate('c'),
    'site'      => get_home_url(),
    'mode'      => $is_cli ? 'cli' : 'web',
    'options'   => array_values(array_intersect($diag_words, $known_words)),
];
if ($unknown_words) {
    warn('Unrecognised option(s) ignored: ' . implode(', ', $unknown_words) . ' — valid options are: ' . implode(', ', $known_words));
}
if ($opt_quick) {
    note('Quick mode: slow checks (large table scans, wordpress.org lookups, extra URL tests) are skipped.');
}

// ── Plugin inventory (loaded early) ──────────────────────────
// Needed by the database section to attribute options/tables to plugins, as
// well as by the plugins section further down.
$active_plugins = get_option('active_plugins', []);
if (is_multisite()) {
    $network_plugins = array_keys(get_site_option('active_sitewide_plugins', []));
    $active_plugins  = array_merge($active_plugins, $network_plugins);
}
if (!function_exists('get_plugins')) {
    require_once ABSPATH . 'wp-admin/includes/plugin.php';
}
$all_plugins = get_plugins();

// Plugin folder name → display name, e.g. 'wordpress-seo' => 'Yoast SEO'.
// Single-file plugins (e.g. hello.php) use the file name without '.php'.
$plugin_folder = fn(string $file): string => dirname($file) === '.' ? basename($file, '.php') : dirname($file);
$GLOBALS['plugin_dir_names'] = [];
foreach ($all_plugins as $file => $pdata) {
    $GLOBALS['plugin_dir_names'][$plugin_folder($file)] = $pdata['Name'] ?? $plugin_folder($file);
}
$active_dirs = array_map($plugin_folder, $active_plugins);

// Describe whether any of a plugin's folders is active / installed / missing.
// Used to spot data left behind by plugins that are inactive or removed.
$plugin_state = function (?array $dirs) use ($active_dirs): string {
    if ($dirs === null) return 'n/a';
    foreach ($dirs as $d) if (in_array($d, $active_dirs, true)) return 'active';
    foreach ($dirs as $d) if (isset($GLOBALS['plugin_dir_names'][$d])) return 'inactive';
    return 'not installed';
};

// ─────────────────────────────────────────────────────────────
// 1. ENVIRONMENT
// ─────────────────────────────────────────────────────────────
section('1. ENVIRONMENT');

// Fetch version data from api.wordpress.org once — used for both WP and PHP version checks.
// Response includes: offers[0].version (latest WP), recommended_php, minimum_php.
$wp_current_ver = get_bloginfo('version');
$wp_ver_response = wp_remote_get('https://api.wordpress.org/core/version-check/1.7/', [
    'timeout'   => 5,
    'sslverify' => false,
    'headers'   => ['Accept' => 'application/json'],
]);
$wp_latest_ver    = null;
$php_recommended  = null;
$php_minimum      = null;
if (!is_wp_error($wp_ver_response)) {
    $wp_ver_body   = json_decode(wp_remote_retrieve_body($wp_ver_response), true);
    $wp_latest_ver = $wp_ver_body['offers'][0]['version'] ?? null;
    $php_recommended = $wp_ver_body['recommended_php'] ?? null;
    $php_minimum     = $wp_ver_body['minimum_php']     ?? null;
}

// PHP Version — check against actively supported major.minor branches from php.net.
// We fetch the latest releases and derive the two highest major.minor branches
// (e.g. 8.5 and 8.4). Only those are considered current/OK; anything older is WARN.
// This is more meaningful than WordPress's recommended_php (which returns 7.2).
$php_net_response = wp_remote_get('https://www.php.net/releases/index.php?json&max=20&version=8', [
    'timeout'   => 5,
    'sslverify' => false,
]);
$php_current_major_minors = [];
if (!is_wp_error($php_net_response)) {
    $php_releases = json_decode(wp_remote_retrieve_body($php_net_response), true);
    if (is_array($php_releases)) {
        foreach (array_keys($php_releases) as $ver) {
            $parts = explode('.', $ver);
            if (count($parts) >= 2) {
                $mm = $parts[0] . '.' . $parts[1]; // e.g. "8.5"
                if (!in_array($mm, $php_current_major_minors)) {
                    $php_current_major_minors[] = $mm;
                }
            }
        }
        // Releases are returned newest-first; keep only the two highest branches
        $php_current_major_minors = array_slice($php_current_major_minors, 0, 2);
    }
}

$running_mm = PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION; // e.g. "8.2"
if ($php_current_major_minors) {
    $php_latest_branch  = $php_current_major_minors[0]; // e.g. "8.5"
    $php_prev_branch    = $php_current_major_minors[1] ?? null; // e.g. "8.4"
    $branch_label       = $php_prev_branch ? "$php_latest_branch / $php_prev_branch" : $php_latest_branch;

    if ($php_minimum && version_compare(PHP_VERSION, $php_minimum, '<')) {
        $php_status = 'BAD';
        $php_note   = " (below WP minimum: $php_minimum)";
    } elseif (!in_array($running_mm, $php_current_major_minors)) {
        $php_status = 'WARN';
        $php_note   = " (current recommended versions: $branch_label)";
    } else {
        $php_status = 'OK';
        $php_note   = " (current: $running_mm)";
    }
} else {
    // Fallback if php.net API unavailable
    $php_status = version_compare(PHP_VERSION, '8.2', '>=') ? 'OK' : 'WARN';
    $php_note   = $php_status === 'WARN' ? ' (consider upgrading to PHP 8.4+)' : '';
}
row('PHP Version', PHP_VERSION . $php_note, $php_status);

// WordPress version
if ($wp_latest_ver) {
    $wp_outdated = version_compare($wp_current_ver, $wp_latest_ver, '<');
    row('WordPress Version',
        $wp_outdated
            ? "$wp_current_ver (latest: $wp_latest_ver)"
            : "$wp_current_ver (up to date)",
        $wp_outdated ? 'WARN' : 'OK');
} else {
    row('WordPress Version', $wp_current_ver . ' (could not check latest)', 'INFO');
}
// ── Multisite flag ───────────────────────────────────────────
// On a multisite network most of this report (database, cron, cookies, page
// checks, etc.) covers ONE site only — whichever site the script ran against.
// Make that obvious up front so nobody assumes it covers the whole network.
if (is_multisite()) {
    $ms_site_total = (int) get_sites(['count' => true]);
    $ms_type       = is_subdomain_install() ? 'subdomain' : 'subdirectory';
    row('WP Multisite', "YES — $ms_site_total sites ($ms_type network)", 'WARN');
    row('  Site being checked', sprintf('blog ID %d, %s (%s)',
        get_current_blog_id(), home_url(), is_main_site() ? 'main site' : 'subsite'), 'INFO');
    warn('MULTISITE: most checks below cover this one site only. Network-wide autoload sizes are in section 2.');
    note($is_cli
        ? 'To check a specific subsite: wp --url=sub.example.com eval-file wp-perf-diag.php'
        : 'To check a specific subsite, upload and run the script via that subsite\'s URL.');
} else {
    row('WP Multisite', 'No');
}
row('WP Debug',           defined('WP_DEBUG') && WP_DEBUG ? 'ON' : 'off', defined('WP_DEBUG') && WP_DEBUG ? 'WARN' : 'OK');
row('WP Debug Log',       defined('WP_DEBUG_LOG') && WP_DEBUG_LOG ? 'ON' : 'off');
row('Script Debug',       defined('SCRIPT_DEBUG') && SCRIPT_DEBUG ? 'ON' : 'off');
row('WP Memory Limit',    WP_MEMORY_LIMIT);
row('WP Max Memory Limit', defined('WP_MAX_MEMORY_LIMIT') ? WP_MAX_MEMORY_LIMIT : 'not set');
row('PHP memory_limit',   ini_get('memory_limit'));
// PHP OPcache statistics are only reliable in a web/FPM context — opcache_get_status()
// always returns false in WP-CLI (opcache.enable_cli is off by default).
// NOTE: these are generic PHP OPcache figures for the web process. They are NOT used
// to decide whether Pressable's User OPcache feature is enabled — the script doesn't
// check that (see the User OPcache assessment section near the end).
$opcache_stats = null; // populated in web mode only; read by the OPcache detail checks
if ($is_cli) {
    row('PHP OPcache stats', 'Only available when run via browser', 'INFO');
} elseif (!function_exists('opcache_get_status')) {
    row('PHP OPcache stats', 'OPcache extension not loaded', 'INFO');
} else {
    // opcache_get_status() emits a warning when restricted by opcache.restrict_api;
    // check the return value rather than suppressing silently.
    $op = opcache_get_status(false);
    if ($op === false) {
        row('PHP OPcache stats', 'not available (OPcache disabled or API restricted)', 'INFO');
    } else {
        $opcache_stats = $op;
        $used   = $op['memory_usage']['used_memory'] ?? 0;
        $free   = $op['memory_usage']['free_memory'] ?? 0;
        $wasted = $op['memory_usage']['wasted_memory'] ?? 0;
        $total  = $used + $free + $wasted;
        $pct    = $total ? round(($used + $wasted) / $total * 100) : 0;
        row('OPcache memory usage', bytes($used) . ' / ' . bytes($total) . " ($pct% incl. wasted)", $pct > 90 ? 'WARN' : 'OK');
        $wasted_pct = round($op['memory_usage']['current_wasted_percentage'] ?? 0, 1);
        row('OPcache wasted memory', bytes($wasted) . " ($wasted_pct%)", $wasted_pct > 10 ? 'WARN' : 'OK');
        row('OPcache cached scripts', $op['opcache_statistics']['num_cached_scripts'] ?? 'n/a');
        row('OPcache hit rate',
            isset($op['opcache_statistics']['opcache_hit_rate'])
                ? round($op['opcache_statistics']['opcache_hit_rate'], 2) . '%'
                : 'n/a',
            ($op['opcache_statistics']['opcache_hit_rate'] ?? 100) < 80 ? 'WARN' : 'OK');
        // Restarts: OOM = ran out of memory; hash = ran out of key slots. Either
        // means OPcache threw away everything it had compiled and started again.
        $oom_restarts  = (int) ($op['opcache_statistics']['oom_restarts'] ?? 0);
        $hash_restarts = (int) ($op['opcache_statistics']['hash_restarts'] ?? 0);
        row('OPcache restarts (OOM / hash)', "$oom_restarts / $hash_restarts", ($oom_restarts + $hash_restarts) > 0 ? 'WARN' : 'OK');
        if (isset($op['interned_strings_usage'])) {
            $isu = $op['interned_strings_usage'];
            $is_pct = !empty($isu['buffer_size']) ? round($isu['used_memory'] / $isu['buffer_size'] * 100) : 0;
            row('OPcache interned strings', bytes((int) $isu['used_memory']) . ' / ' . bytes((int) $isu['buffer_size']) . " ($is_pct%)",
                $is_pct > 90 ? 'WARN' : 'OK');
        }
        if (function_exists('opcache_get_configuration')) {
            $opc = opcache_get_configuration();
            if (is_array($opc)) {
                $d = $opc['directives'] ?? [];
                row('opcache.max_accelerated_files', $d['opcache.max_accelerated_files'] ?? 'n/a');
                $vt = !empty($d['opcache.validate_timestamps']);
                row('opcache.validate_timestamps', $vt ? 'on (revalidate every ' . ($d['opcache.revalidate_freq'] ?? '?') . 's)' : 'off');
                $jit = $d['opcache.jit'] ?? null;
                if ($jit !== null) row('opcache.jit', $jit === '' || $jit === false ? 'off' : (string) $jit);
            }
        }
    }
}
row('PHP max_execution_time', ini_get('max_execution_time') . 's');
row('PHP realpath_cache_size', ini_get('realpath_cache_size'));

// Server Software only shown for non-CLI (not meaningful when running via WP-CLI)
if (!$is_cli && isset($_SERVER['SERVER_SOFTWARE'])) {
    row('Server Software', $_SERVER['SERVER_SOFTWARE']);
}
row('Site URL',        get_site_url());
row('Home URL',        get_home_url());
row('Active Theme',    wp_get_theme()->get('Name') . ' v' . wp_get_theme()->get('Version'));

// ─────────────────────────────────────────────────────────────
// 2. DATABASE
// ─────────────────────────────────────────────────────────────
section('2. DATABASE');

global $wpdb;
row('DB Host',     DB_HOST);
row('DB Name',     DB_NAME);
row('DB Charset',  DB_CHARSET);
row('DB Collate',  DB_COLLATE ?: 'default');

// MySQL version
$db_ver = $wpdb->get_var('SELECT VERSION()');
row('MySQL/MariaDB Version', $db_ver ?? 'unknown');

// Table prefix
row('Table Prefix', $wpdb->prefix);

// DB table sizes — use SHOW TABLE STATUS (works on managed hosts; information_schema often restricted)
$tables = $wpdb->get_results("SHOW TABLE STATUS");
if ($tables) {
    usort($tables, fn($a, $b) => (($b->Data_length + $b->Index_length) <=> ($a->Data_length + $a->Index_length)));
    heading('Top tables by size:');
    foreach (array_slice($tables, 0, 15) as $t) {
        $size = (int)$t->Data_length + (int)$t->Index_length;
        $rows = number_format((int)$t->Rows);
        row('  ' . $t->Name, bytes($size) . " (~{$rows} rows)");
    }
} else {
    heading('Top tables by size: (unavailable — insufficient permissions)');
}
$GLOBALS['out'][] = '';

// Approximate row counts per table (from SHOW TABLE STATUS) — used to decide
// whether a full-table scan is safe to run on this site.
$table_rows  = [];
$table_sizes = [];
foreach ($tables ?: [] as $t) {
    $table_rows[$t->Name]  = (int) $t->Rows;
    $table_sizes[$t->Name] = (int) $t->Data_length + (int) $t->Index_length;
}

// Large-table guard. Some checks (orphan scans, meta-key grouping) read every row
// of a table, which can take minutes and add load on very large sites.
//   - quick mode: always skip
//   - full mode:  always run
//   - otherwise:  run only if the table has ≤ 1,000,000 rows (approximate)
define('WP_PERF_DIAG_SCAN_LIMIT', 1000000);
$heavy_ok = function (string $table) use (&$table_rows, $opt_quick, $opt_full): bool {
    if ($opt_quick) return false;
    if ($opt_full)  return true;
    return ($table_rows[$table] ?? 0) <= WP_PERF_DIAG_SCAN_LIMIT;
};
$heavy_skip_reason = function (string $table) use (&$table_rows, $opt_quick): string {
    return $opt_quick
        ? 'skipped (quick mode)'
        : 'skipped — ~' . number_format($table_rows[$table] ?? 0) . ' rows; re-run with the `full` option to include';
};

// Check autoload options size.
// WordPress 6.6 changed the autoload column values: as well as 'yes' it now uses
// 'on', 'auto-on' and 'auto'. Ask WordPress for the current list where available
// so newer sites aren't under-reported; older versions only use 'yes'.
$autoload_values = function_exists('wp_autoload_values_to_autoload') ? wp_autoload_values_to_autoload() : ['yes'];
$autoload_in     = "'" . implode("','", array_map('esc_sql', $autoload_values)) . "'";
$autoload_rows   = $wpdb->get_results("
    SELECT option_name, LENGTH(option_value) AS size
    FROM {$wpdb->options}
    WHERE autoload IN ($autoload_in)
    ORDER BY size DESC
") ?: [];
$autoload_size  = array_sum(array_map(fn($r) => (int) $r->size, $autoload_rows));
$autoload_count = count($autoload_rows);
$autoload_kb    = round($autoload_size / 1024, 1);
row('Autoloaded options', "$autoload_count rows / {$autoload_kb} KB",
    $autoload_kb > 800 ? 'BAD' : ($autoload_kb > 200 ? 'WARN' : 'OK'));

// Any single autoloaded option over 100 KB is worth naming on its own
$huge_autoloads = array_filter($autoload_rows, fn($r) => (int) $r->size > 102400);

if ($autoload_kb > 200) {
    // Show biggest autoloaded options (rows are already sorted largest first)
    heading('Largest autoloaded options:');
    foreach (array_slice($autoload_rows, 0, 10) as $opt) {
        [$owner] = attribute_name($opt->option_name);
        row('    ' . substr($opt->option_name, 0, 40), bytes((int)$opt->size) . "  [$owner]",
            (int) $opt->size > 102400 ? 'WARN' : '');
    }
}

// Group autoloaded data by the plugin it (probably) belongs to, so the advice can
// name a plugin rather than just "autoload is large".
$autoload_by_owner = []; // label => ['bytes' => int, 'count' => int]
foreach ($autoload_rows as $r) {
    [$owner] = attribute_name($r->option_name);
    $autoload_by_owner[$owner]['bytes'] = ($autoload_by_owner[$owner]['bytes'] ?? 0) + (int) $r->size;
    $autoload_by_owner[$owner]['count'] = ($autoload_by_owner[$owner]['count'] ?? 0) + 1;
}
uasort($autoload_by_owner, fn($a, $b) => $b['bytes'] <=> $a['bytes']);
if ($autoload_kb > 100) {
    heading('Autoloaded data by source (best-effort, by option name prefix):');
    foreach (array_slice($autoload_by_owner, 0, 8, true) as $owner => $info) {
        row('    ' . substr($owner, 0, 40), bytes($info['bytes']) . ' in ' . $info['count'] . ' option(s)');
    }
}
$top_autoload_owner = array_key_first($autoload_by_owner);

// ── Multisite: autoload size for every site in the network ────
// Each site in a network has its own options table (wp_options for the main
// site, wp_2_options, wp_3_options, … for subsites) and its own 'alloptions'
// cache item — so each has its own Memcached 1 MB limit. The checks above only
// cover the site being checked; this lists every site so a heavy subsite isn't
// missed. Same thresholds as above: over 200 KB WARN, over 800 KB BAD.
$ms_autoload      = []; // label => bytes, for every site checked
$ms_autoload_bad  = []; // labels of sites over 800 KB
$ms_autoload_warn = []; // labels of sites over 200 KB (and not over 800 KB)
if (is_multisite()) {
    heading('Autoloaded options across the network:');
    if ($opt_quick) {
        note('Skipped in quick mode.');
    } else {
        $ms_cap = 500; // one small query per site — cap it on very large networks

        // Find which options tables actually exist, so a site whose tables were
        // removed (e.g. a deleted site) is skipped rather than causing an error.
        $existing_options_tables = array_flip($wpdb->get_col($wpdb->prepare(
            'SHOW TABLES LIKE %s', $wpdb->esc_like($wpdb->base_prefix) . '%options'
        )) ?: []);

        $ms_missing = 0;
        foreach (get_sites(['number' => $ms_cap, 'orderby' => 'id']) as $ms_site) {
            $table = $wpdb->get_blog_prefix($ms_site->blog_id) . 'options';
            if (!isset($existing_options_tables[$table])) { $ms_missing++; continue; }

            // $table comes from WordPress's own prefix + a numeric ID, and
            // $autoload_in is built from escaped values above, so this is safe.
            $bytes = (int) $wpdb->get_var(
                "SELECT COALESCE(SUM(LENGTH(option_value)), 0) FROM `$table` WHERE autoload IN ($autoload_in)"
            );

            // Label: domain + path, plus status markers that explain odd results
            $label = $ms_site->domain . $ms_site->path;
            $flags = [];
            if ((int) $ms_site->blog_id === get_current_blog_id()) $flags[] = 'this site';
            if ($ms_site->archived)                                   $flags[] = 'archived';
            if ($ms_site->deleted)                                    $flags[] = 'deleted';
            if ($ms_site->spam)                                       $flags[] = 'spam';
            if ($flags) $label .= ' (' . implode(', ', $flags) . ')';

            $ms_autoload[$label] = $bytes;
            // The site being checked is already covered by the checks above (and
            // the summary), so only count OTHER sites here to avoid reporting it twice.
            if ((int) $ms_site->blog_id === get_current_blog_id()) continue;
            if ($bytes > 800 * 1024)      $ms_autoload_bad[]  = $label;
            elseif ($bytes > 200 * 1024)  $ms_autoload_warn[] = $label;
        }
        arsort($ms_autoload);

        row('Sites checked', count($ms_autoload) . ' of ' . ($ms_site_total ?? count($ms_autoload))
            . ($ms_missing ? " ($ms_missing skipped — options table missing)" : ''));
        row('Other sites over 800 KB', count($ms_autoload_bad),  $ms_autoload_bad  ? 'BAD'  : 'OK');
        row('Other sites over 200 KB', count($ms_autoload_warn), $ms_autoload_warn ? 'WARN' : 'OK');
        if (($ms_site_total ?? 0) > $ms_cap) {
            note("Only the first $ms_cap sites (by ID) were checked.");
        }

        heading('Autoloaded size by site (largest 15):');
        foreach (array_slice($ms_autoload, 0, 15, true) as $label => $bytes) {
            $status = $bytes > 800 * 1024 ? ' [BAD]' : ($bytes > 200 * 1024 ? ' [WARN]' : '');
            item(sprintf('    %10s  %s%s', bytes($bytes), $label, $status));
        }
        note('Each site has its own Memcached 1 MB limit for autoloaded options. Sizes are raw data — the cached copy is slightly larger.');
        if ($ms_autoload_bad || $ms_autoload_warn) {
            note($is_cli
                ? 'For a full breakdown of a heavy subsite: wp --url=<subsite> eval-file wp-perf-diag.php'
                : 'For a full breakdown of a heavy subsite, run the script via that subsite\'s URL.');
        }
    }
}

// Transients count. esc_like() is used because '_' is a single-character
// wildcard in SQL LIKE patterns.
$like_t   = $wpdb->esc_like('_transient_') . '%';
$like_tt  = $wpdb->esc_like('_transient_timeout_') . '%';
$like_st  = $wpdb->esc_like('_site_transient_') . '%';
$like_stt = $wpdb->esc_like('_site_transient_timeout_') . '%';
$transient_count = $wpdb->get_var($wpdb->prepare("
    SELECT COUNT(*) FROM {$wpdb->options}
    WHERE (option_name LIKE %s AND option_name NOT LIKE %s)
       OR (option_name LIKE %s AND option_name NOT LIKE %s)
", $like_t, $like_tt, $like_st, $like_stt));
// Expired = the matching *_timeout_ row holds a timestamp in the past.
// '_transient_' is 11 chars (so the key starts at char 12); '_site_transient_' is 16.
$expired_regular = (int) $wpdb->get_var($wpdb->prepare("
    SELECT COUNT(*) FROM {$wpdb->options} o
    INNER JOIN {$wpdb->options} ot ON ot.option_name = CONCAT('_transient_timeout_', SUBSTRING(o.option_name, 12))
    WHERE o.option_name LIKE %s
    AND o.option_name NOT LIKE %s
    AND ot.option_value < UNIX_TIMESTAMP()
", $like_t, $like_tt));
if (is_multisite()) {
    // On multisite, site transients ("_site_transient_*") are stored network-wide
    // in wp_sitemeta (meta_key / meta_value), not in each site's options table.
    // Only this network's rows are counted (site_id = current network ID).
    $network_id = get_current_network_id();
    $site_transient_count = (int) $wpdb->get_var($wpdb->prepare("
        SELECT COUNT(*) FROM {$wpdb->sitemeta}
        WHERE site_id = %d AND meta_key LIKE %s AND meta_key NOT LIKE %s
    ", $network_id, $like_st, $like_stt));
    $expired_site = (int) $wpdb->get_var($wpdb->prepare("
        SELECT COUNT(*) FROM {$wpdb->sitemeta} o
        INNER JOIN {$wpdb->sitemeta} ot
            ON ot.site_id = o.site_id
           AND ot.meta_key = CONCAT('_site_transient_timeout_', SUBSTRING(o.meta_key, 17))
        WHERE o.site_id = %d
        AND o.meta_key LIKE %s
        AND o.meta_key NOT LIKE %s
        AND ot.meta_value < UNIX_TIMESTAMP()
    ", $network_id, $like_st, $like_stt));
    $transient_count = (int) $transient_count + $site_transient_count;
} else {
    // Single site: site transients live in the options table alongside the rest
    $expired_site = (int) $wpdb->get_var($wpdb->prepare("
        SELECT COUNT(*) FROM {$wpdb->options} o
        INNER JOIN {$wpdb->options} ot ON ot.option_name = CONCAT('_site_transient_timeout_', SUBSTRING(o.option_name, 17))
        WHERE o.option_name LIKE %s
        AND o.option_name NOT LIKE %s
        AND ot.option_value < UNIX_TIMESTAMP()
    ", $like_st, $like_stt));
}
$expired_transients = $expired_regular + $expired_site;
row('Transients (DB)',      $transient_count,    (int)$transient_count > 1000 ? 'WARN' : 'OK');
row('Expired transients',  $expired_transients, (int)$expired_transients > 100 ? 'WARN' : 'OK');
if (is_multisite()) {
    note("Includes network-wide site transients (wp_sitemeta): $site_transient_count total, $expired_site expired.");
}

// Post revisions
$revision_count = $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'revision'");
row('Post revisions',      $revision_count,     (int)$revision_count > 500 ? 'WARN' : 'OK');
row('WP_POST_REVISIONS',   defined('WP_POST_REVISIONS') ? WP_POST_REVISIONS : 'default (unlimited)');

// Trash
$trash_posts = $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_status = 'trash'");
row('Trashed posts',       $trash_posts);

// Spam comments
$spam_comments = $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->comments} WHERE comment_approved = 'spam'");
row('Spam comments',       $spam_comments, (int)$spam_comments > 500 ? 'WARN' : 'OK');

// ── DB: Table fragmentation ──────────────────────────────────
// Data_free is already in the SHOW TABLE STATUS results we fetched above.
if ($tables) {
    $fragmented = [];
    foreach ($tables as $t) {
        $free = (int)$t->Data_free;
        $used = (int)$t->Data_length + (int)$t->Index_length;
        if ($free > 1048576 && $used > 0) { // >1 MB free space
            $pct = round($free / ($used + $free) * 100);
            if ($pct >= 10) { // only flag if ≥10% fragmented
                $fragmented[$t->Name] = ['free' => $free, 'pct' => $pct];
            }
        }
    }
    if ($fragmented) {
        arsort($fragmented);
        heading('Fragmented tables (>1 MB wasted, ≥10% overhead):');
        foreach (array_slice($fragmented, 0, 10, true) as $tname => $info) {
            row('  ' . $tname, bytes($info['free']) . ' free (' . $info['pct'] . '% overhead)', 'WARN');
        }
        note('Run OPTIMIZE TABLE or use WP-CLI: wp db optimize');
    } else {
        good('No significant table fragmentation detected');
    }
}

// ── DB: Storage engines & character sets ─────────────────────
// MyISAM locks the whole table on every write and isn't crash-safe; InnoDB locks
// single rows. Mixed character sets (utf8 vs utf8mb4) stop MySQL using indexes
// when tables are joined, and utf8/utf8mb3 can't store emoji.
$myisam_tables = [];
$charset_counts = []; // charset => number of tables
foreach ($tables ?: [] as $t) {
    if (strcasecmp((string) $t->Engine, 'MyISAM') === 0) $myisam_tables[] = $t->Name;
    if (!empty($t->Collation)) {
        $cs = explode('_', $t->Collation)[0]; // e.g. 'utf8mb4_unicode_ci' → 'utf8mb4'
        $charset_counts[$cs] = ($charset_counts[$cs] ?? 0) + 1;
    }
}
if ($myisam_tables) {
    row('MyISAM tables', count($myisam_tables), 'WARN');
    note('Convert to InnoDB: ' . implode(', ', array_slice($myisam_tables, 0, 8)) . (count($myisam_tables) > 8 ? ', …' : ''));
} elseif ($tables) {
    row('MyISAM tables', 0, 'OK');
}
if ($charset_counts) {
    arsort($charset_counts);
    $cs_display = implode(', ', array_map(fn($cs, $n) => "$cs ($n)", array_keys($charset_counts), $charset_counts));
    $legacy_cs  = array_diff(array_keys($charset_counts), ['utf8mb4']);
    row('Table character sets', $cs_display, count($charset_counts) > 1 ? 'WARN' : ($legacy_cs ? 'INFO' : 'OK'));
    if (count($charset_counts) > 1) {
        note('Mixed character sets slow down joins between tables — standardise on utf8mb4');
    }
}

// ── DB: Plugin tables, leftovers and log tables ──────────────
// Every table that isn't part of WordPress core is attributed to a plugin by its
// name. Tables belonging to plugins that are inactive or no longer installed are
// dead weight in backups and can usually be removed (after a backup!).
$core_table_names = array_merge(
    $wpdb->tables, $wpdb->global_tables, $wpdb->ms_global_tables,
    $wpdb->old_tables ?? [], $wpdb->old_ms_global_tables ?? []
);
$plugin_tables    = []; // label => ['bytes' => int, 'tables' => [], 'state' => string]
$foreign_tables   = []; // tables that don't use this site's prefix
$big_log_tables   = []; // name => bytes
foreach ($tables ?: [] as $t) {
    if (!str_starts_with($t->Name, $wpdb->base_prefix)) {
        $foreign_tables[] = $t->Name;
        continue;
    }
    $short = substr($t->Name, strlen($wpdb->base_prefix));
    $short = preg_replace('/^\d+_/', '', $short); // multisite sub-site tables, e.g. '2_posts'
    if (in_array($short, $core_table_names, true)) continue;
    $size = (int) $t->Data_length + (int) $t->Index_length;
    [$owner, $dirs] = attribute_name($short);
    $plugin_tables[$owner]['bytes']    = ($plugin_tables[$owner]['bytes'] ?? 0) + $size;
    $plugin_tables[$owner]['tables'][] = $t->Name;
    $plugin_tables[$owner]['state']    = $plugin_state($dirs);
    // Log/history-style tables over 50 MB are a common, easily-fixed source of bloat
    if ($size > 52428800 && preg_match('/(log|audit|history|404|hits|stat|event|entries|occurrence|visit|track)/i', $short)) {
        $big_log_tables[$t->Name] = $size;
    }
}
$leftover_tables = array_filter($plugin_tables, fn($p) => in_array($p['state'], ['inactive', 'not installed'], true));
if ($plugin_tables) {
    uasort($plugin_tables, fn($a, $b) => $b['bytes'] <=> $a['bytes']);
    heading('Non-core tables by source (best-effort, by table name):');
    foreach (array_slice($plugin_tables, 0, 12, true) as $owner => $info) {
        $status = match ($info['state']) { 'not installed' => 'WARN', 'inactive' => 'INFO', default => '' };
        $suffix = in_array($info['state'], ['inactive', 'not installed'], true) ? " — plugin {$info['state']}" : '';
        row('    ' . substr($owner, 0, 40), bytes($info['bytes']) . ' in ' . count($info['tables']) . ' table(s)' . $suffix, $status);
    }
    if ($leftover_tables) {
        note('Tables from inactive/removed plugins can usually be dropped — take a backup and confirm the plugin is no longer needed first');
    }
}
if ($big_log_tables) {
    arsort($big_log_tables);
    heading('Large log/history tables (>50 MB):');
    foreach ($big_log_tables as $name => $size) {
        row('    ' . $name, bytes($size), 'WARN');
    }
    note('Log tables can usually be trimmed or have their retention reduced in the owning plugin\'s settings');
}
if ($foreign_tables) {
    row('Tables with a different prefix', count($foreign_tables), 'INFO');
    note('Not used by this site (prefix "' . $wpdb->base_prefix . '") — possibly left over from an old install: '
        . implode(', ', array_slice($foreign_tables, 0, 5)) . (count($foreign_tables) > 5 ? ', …' : ''));
}

// ── DB: Missing indexes on core tables ──────────────────────
heading('Core table index checks:');
$index_checks = [
    $wpdb->posts    => ['post_author', 'post_status', 'post_type', 'post_parent', 'post_date'],
    $wpdb->postmeta => ['post_id', 'meta_key'],
    $wpdb->options  => ['autoload'],
    $wpdb->comments => ['comment_post_ID', 'comment_approved_date_gmt', 'comment_author_email'],
    $wpdb->usermeta => ['user_id', 'meta_key'],
];
$index_issues = 0;
foreach ($index_checks as $table => $required_cols) {
    $indexes = $wpdb->get_results("SHOW INDEX FROM `$table`");
    if ($indexes === null) continue; // table may not exist
    // Check both Key_name (index name) and Column_name (indexed column):
    // some entries are standalone index names (e.g. comment_approved_date_gmt),
    // others are column names covered by a composite index (e.g. post_status in type_status_date).
    $index_keys = array_unique(array_column($indexes, 'Key_name'));
    $index_cols = array_unique(array_column($indexes, 'Column_name'));
    foreach ($required_cols as $col) {
        if (!in_array($col, $index_keys) && !in_array($col, $index_cols)) {
            warn("Missing index `$col` on `$table`");
            $index_issues++;
        }
    }
}
if ($index_issues === 0) {
    good('All checked core table indexes present');
}
$GLOBALS['out'][] = '';

// ── DB: Orphaned postmeta ────────────────────────────────────
// These scans read the whole table, so they're guarded by $heavy_ok(). When
// skipped the variable stays null and the summary ignores it.
$orphaned_postmeta = null;
if ($heavy_ok($wpdb->postmeta)) {
    $orphaned_postmeta = $wpdb->get_var("
        SELECT COUNT(*) FROM {$wpdb->postmeta} pm
        LEFT JOIN {$wpdb->posts} p ON p.ID = pm.post_id
        WHERE p.ID IS NULL
    ");
    row('Orphaned postmeta rows', $orphaned_postmeta,
        (int)$orphaned_postmeta > 1000 ? 'WARN' : ((int)$orphaned_postmeta > 0 ? 'INFO' : 'OK'));
    if ((int)$orphaned_postmeta > 1000) {
        note('Clean up with: DELETE pm FROM ' . $wpdb->postmeta . ' pm LEFT JOIN ' . $wpdb->posts . ' p ON p.ID = pm.post_id WHERE p.ID IS NULL');
    }
} else {
    row('Orphaned postmeta rows', $heavy_skip_reason($wpdb->postmeta), 'INFO');
}

// ── DB: Orphaned usermeta ─────────────────────────────────────
$orphaned_usermeta = null;
if ($heavy_ok($wpdb->usermeta)) {
    $orphaned_usermeta = $wpdb->get_var("
        SELECT COUNT(*) FROM {$wpdb->usermeta} um
        LEFT JOIN {$wpdb->users} u ON u.ID = um.user_id
        WHERE u.ID IS NULL
    ");
    row('Orphaned usermeta rows', $orphaned_usermeta,
        (int)$orphaned_usermeta > 500 ? 'WARN' : ((int)$orphaned_usermeta > 0 ? 'INFO' : 'OK'));
} else {
    row('Orphaned usermeta rows', $heavy_skip_reason($wpdb->usermeta), 'INFO');
}

// ── DB: postmeta by meta key ─────────────────────────────────
// Which meta keys take up the most space, and which plugin they belong to.
// Page builders (e.g. _elementor_data) and SEO plugins are the usual suspects.
$postmeta_by_owner = []; // label => bytes
$top_postmeta_owner = null;
if ($heavy_ok($wpdb->postmeta)) {
    $meta_keys = $wpdb->get_results("
        SELECT meta_key, COUNT(*) AS cnt, SUM(LENGTH(meta_value)) AS size
        FROM {$wpdb->postmeta}
        GROUP BY meta_key
        ORDER BY size DESC
        LIMIT 200
    ") ?: [];
    if ($meta_keys) {
        heading('Largest postmeta keys:');
        foreach (array_slice($meta_keys, 0, 12) as $mk) {
            [$owner] = attribute_name((string) $mk->meta_key);
            row('    ' . substr((string) $mk->meta_key, 0, 40),
                bytes((int) $mk->size) . ' in ' . number_format((int) $mk->cnt) . " rows  [$owner]");
        }
        foreach ($meta_keys as $mk) {
            [$owner] = attribute_name((string) $mk->meta_key);
            $postmeta_by_owner[$owner] = ($postmeta_by_owner[$owner] ?? 0) + (int) $mk->size;
        }
        arsort($postmeta_by_owner);
        heading('postmeta by source (top 200 keys, best-effort):');
        foreach (array_slice($postmeta_by_owner, 0, 6, true) as $owner => $size) {
            row('    ' . substr($owner, 0, 40), bytes($size));
        }
        $top_postmeta_owner = array_key_first($postmeta_by_owner);
    }
} else {
    row('postmeta by meta key', $heavy_skip_reason($wpdb->postmeta), 'INFO');
}

// ─────────────────────────────────────────────────────────────
// 3. OBJECT CACHE
// ─────────────────────────────────────────────────────────────
section('3. OBJECT CACHE');

$using_external_cache = wp_using_ext_object_cache();
row('External object cache', $using_external_cache ? 'YES' : 'No (using DB)',
    $using_external_cache ? 'OK' : 'WARN');

// Detect cache type
$cache_type = 'None';
if (file_exists(WP_CONTENT_DIR . '/object-cache.php')) {
    $cache_drop_in = file_get_contents(WP_CONTENT_DIR . '/object-cache.php');
    if (stripos($cache_drop_in, 'redis') !== false) $cache_type = 'Redis';
    elseif (stripos($cache_drop_in, 'memcach') !== false) $cache_type = 'Memcached';
    elseif (stripos($cache_drop_in, 'batcache') !== false) $cache_type = 'Batcache (object-cache.php)';
    else $cache_type = 'Custom drop-in';
}
row('Detected cache backend', $cache_type);

// Batcache check
$batcache_active = file_exists(WP_CONTENT_DIR . '/advanced-cache.php');
$batcache_content = $batcache_active ? file_get_contents(WP_CONTENT_DIR . '/advanced-cache.php') : '';
$is_batcache = $batcache_active && stripos($batcache_content, 'batcache') !== false;
row('Batcache (advanced-cache.php)', $is_batcache ? 'Present' : ($batcache_active ? 'Other drop-in present' : 'Not found'),
    $is_batcache ? 'OK' : 'INFO');

// Check for Batcache customisations (max_age, seconds, times)
// The $batcache global is consumed by advanced-cache.php during early bootstrap,
// so by the time wp eval-file runs the global is no longer reliable.
// Instead, parse wp-config.php directly for the customisation snippet.
$bc_customised = false; // initialised here so it's available in the summary
if ($is_batcache) {
    $bc_max_age = $bc_seconds = $bc_times = null;
    // Mirror WordPress's own wp-config.php discovery: check ABSPATH first,
    // then one level up (common when WP core is in a subdirectory, e.g. Pressable).
    $wp_config_path = '';
    if (file_exists(ABSPATH . 'wp-config.php')) {
        $wp_config_path = ABSPATH . 'wp-config.php';
    } elseif (file_exists(dirname(ABSPATH) . '/wp-config.php')) {
        $wp_config_path = dirname(ABSPATH) . '/wp-config.php';
    }
    $wp_config_src = $wp_config_path ? file_get_contents($wp_config_path) : '';
    if ($wp_config_src) {
        if (preg_match('/max_age\s*[=\[\']+\s*["\']?(\d+)/', $wp_config_src, $m)) $bc_max_age = (int)$m[1];
        if (preg_match('/\bseconds\s*[=\[\']+\s*["\']?(\d+)/',  $wp_config_src, $m)) $bc_seconds = (int)$m[1];
        if (preg_match('/\btimes\s*[=\[\']+\s*["\']?(\d+)/',    $wp_config_src, $m)) $bc_times   = (int)$m[1];
    }
    $bc_customised = ($bc_max_age !== null || $bc_seconds !== null || $bc_times !== null);
    if ($bc_customised) {
        $bc_parts = [];
        if ($bc_max_age !== null) $bc_parts[] = 'max_age=' . $bc_max_age . 's';
        if ($bc_seconds !== null) $bc_parts[] = 'seconds=' . $bc_seconds;
        if ($bc_times   !== null) $bc_parts[] = 'times='   . $bc_times;
        row('Batcache customisations', implode(', ', $bc_parts), 'OK');
    } else {
        row('Batcache customisations', 'none detected — using defaults', 'INFO');
        note('Extend cache lifetime in wp-config.php: max_age=86400, seconds=0, times=1');
    }
}

row('WP_CACHE constant', defined('WP_CACHE') && WP_CACHE ? 'true' : 'false',
    defined('WP_CACHE') && WP_CACHE ? 'OK' : 'WARN');

// Test a cache round-trip
$test_key = 'wp_perf_diag_test_' . time();
$test_val = 'diag_ok';
wp_cache_set($test_key, $test_val, 'perf_diag_test', 30);
$retrieved = wp_cache_get($test_key, 'perf_diag_test');
$cache_works = ($retrieved === $test_val);
wp_cache_delete($test_key, 'perf_diag_test');
row('Cache set/get round-trip', $cache_works ? 'Working' : 'FAILED', $cache_works ? 'OK' : 'BAD');

// ── alloptions size vs Memcached item limit ──────────────────
// WordPress stores ALL autoloaded options as one cache item ('alloptions').
// Memcached's default maximum item size is 1 MB. If alloptions is bigger, the
// cache can't store it, so EVERY request falls back to loading it from the
// database — silently undoing much of the object cache's benefit.
// (Size measured uncompressed; some backends compress, but treat >1 MB as a risk.)
$alloptions_bytes = strlen(serialize(wp_load_alloptions()));
$alloptions_risk  = null; // 'BAD' | 'WARN' | null — read by the summary
$memcached_like   = $using_external_cache && $cache_type !== 'Redis';
if ($memcached_like) {
    if ($alloptions_bytes >= 1000000)    $alloptions_risk = 'BAD';
    elseif ($alloptions_bytes >= 800000) $alloptions_risk = 'WARN';
}
row('alloptions cache item size', bytes($alloptions_bytes) . ($memcached_like ? ' (Memcached limit ~1 MB)' : ''),
    $alloptions_risk ?? 'OK');
if ($alloptions_risk === 'BAD') {
    note('Too big to store in Memcached — every request reloads autoloaded options from the database');
} elseif ($alloptions_risk === 'WARN') {
    note('Approaching the Memcached 1 MB item limit — reduce autoloaded options before it tips over');
}

// ── Object cache hit rate (this run) ─────────────────────────
// $wp_object_cache must be read from $GLOBALS: WP-CLI eval-file runs this file
// inside a function, so the bare variable isn't in scope.
$oc = $GLOBALS['wp_object_cache'] ?? null;
$oc_hit_rate = null;
if (is_object($oc) && isset($oc->cache_hits, $oc->cache_misses)
    && is_numeric($oc->cache_hits) && is_numeric($oc->cache_misses)) {
    $oc_total = (int) $oc->cache_hits + (int) $oc->cache_misses;
    if ($oc_total > 0) {
        $oc_hit_rate = round((int) $oc->cache_hits / $oc_total * 100, 1);
        row('Object cache hit rate (this run)', "$oc_hit_rate% (" . number_format((int) $oc->cache_hits) . ' hits / '
            . number_format((int) $oc->cache_misses) . ' misses)', $oc_hit_rate < 70 ? 'WARN' : 'OK');
        note('Measured while booting WordPress for this script — a rough indicator only');
    }
}

// ── Memcached server stats ───────────────────────────────────
// Memcached drop-ins usually keep their connections in $wp_object_cache->mc.
// These are server-level counters since Memcached last restarted (the server may
// be shared), so they describe the cache server rather than this one request.
if (is_object($oc) && isset($oc->mc) && is_array($oc->mc) && $oc->mc) {
    $conn = reset($oc->mc);
    $raw  = null;
    try {
        if (class_exists('Memcached') && $conn instanceof Memcached) {
            $raw = $conn->getStats();
        } elseif (is_object($conn) && method_exists($conn, 'getExtendedStats')) {
            $raw = $conn->getExtendedStats();
        }
    } catch (Throwable $e) {
        note('Could not read Memcached server stats: ' . $e->getMessage());
    }
    $srv = is_array($raw) ? reset($raw) : null; // one entry per server; show the first
    if (is_array($srv) && isset($srv['get_hits'], $srv['get_misses'])) {
        heading('Memcached server stats (since last restart):');
        $mc_total = (int) $srv['get_hits'] + (int) $srv['get_misses'];
        $mc_rate  = $mc_total ? round($srv['get_hits'] / $mc_total * 100, 1) : null;
        if ($mc_rate !== null) row('  Hit rate', "$mc_rate%", $mc_rate < 80 ? 'WARN' : 'OK');
        if (isset($srv['bytes'], $srv['limit_maxbytes']) && (int) $srv['limit_maxbytes'] > 0) {
            $mc_mem_pct = round($srv['bytes'] / $srv['limit_maxbytes'] * 100);
            row('  Memory used', bytes((int) $srv['bytes']) . ' / ' . bytes((int) $srv['limit_maxbytes']) . " ($mc_mem_pct%)");
        }
        if (isset($srv['evictions'])) {
            row('  Evictions', number_format((int) $srv['evictions']), (int) $srv['evictions'] > 10000 ? 'WARN' : 'OK');
            if ((int) $srv['evictions'] > 10000) note('Items are being pushed out of memory early — the cache is under memory pressure');
        }
        if (isset($srv['curr_items'])) row('  Items stored', number_format((int) $srv['curr_items']));
    }
}

// ─────────────────────────────────────────────────────────────
// 4. PLUGINS
// ─────────────────────────────────────────────────────────────
section('4. PLUGINS');

// $active_plugins and $all_plugins were loaded near the top of the script.

// Plugin update counts
$update_transient = get_site_transient('update_plugins');
$plugins_needing_update = isset($update_transient->response) ? count($update_transient->response) : 0;

row('Total plugins (installed)', count($all_plugins));
row('Active plugins',            count($active_plugins), count($active_plugins) > 30 ? 'WARN' : 'OK');
row('Inactive plugins',          count($all_plugins) - count($active_plugins));
row('Plugins needing updates',   $plugins_needing_update, $plugins_needing_update > 0 ? 'WARN' : 'OK');

// List plugins with available updates
if ($plugins_needing_update > 0 && isset($update_transient->response)) {
    heading('Plugins with available updates:');
    foreach ($update_transient->response as $slug => $data) {
        $current = $all_plugins[$slug]['Version'] ?? '?';
        $new_ver = $data->new_version ?? '?';
        $name    = $all_plugins[$slug]['Name'] ?? $slug;
        item(sprintf("    %-45s %s → %s", substr($name, 0, 45), $current, $new_ver));
    }
    $GLOBALS['out'][] = '';
}

// ── Disallowed plugins (read dynamically from platform mu-plugin) ────────────
// atomic-platform.php lives in the mu-plugins directory on Pressable servers and
// maintains the canonical list of plugins that cannot be activated on the platform.
// We parse it at runtime so the list is always up to date without hardcoding here.
$disallowed_plugins = [];
$atomic_platform_file = WPMU_PLUGIN_DIR . '/atomic-platform.php';
if (file_exists($atomic_platform_file)) {
    $atomic_src = file_get_contents($atomic_platform_file);
    // Extract the $disallowed_plugins array block via regex — captures slug => 'reason' pairs
    if (preg_match('/\$disallowed_plugins\s*=\s*\[(.+?)\];/s', $atomic_src, $m)) {
        preg_match_all("/'([^']+\/[^']+\.php)'\s*=>\s*'([^']+)'/", $m[1], $pairs, PREG_SET_ORDER);
        foreach ($pairs as $pair) {
            $disallowed_plugins[$pair[1]] = $pair[2];
        }
    }
}

// Flag known performance-impactful plugins.
// Types:
//   cache-incompatible  — pure caching plugins; conflict with platform's native Batcache layer
//   cache-optimiser     — broader optimisation suites that may include caching; worth checking for interference
//   object-cache        — object cache backends (Redis/Memcached); fine on this platform
//   debug               — diagnostic plugins that should be inactive in production
//   monitoring          — APM/monitoring agents
//   ssl-unnecessary     — SSL plugins; SSL is handled by the platform
//   builder             — page builders (drives OPcache + revision recommendations)
//   ecommerce           — WooCommerce (triggers dedicated section)
//   forms               — form plugins with notable DB overhead
//   security            — security/firewall plugins (can be resource-heavy)
//   seo                 — SEO plugins
//   analytics           — analytics/tracking plugins
//   heavy               — other plugins with notable resource overhead
$perf_plugins = [
    // Caching — incompatible with platform-level Batcache
    'w3-total-cache/w3-total-cache.php'           => ['W3 Total Cache',    'cache-incompatible'],
    'wp-super-cache/wp-cache.php'                 => ['WP Super Cache',    'cache-incompatible'],
    'wp-fastest-cache/wpFastestCache.php'         => ['WP Fastest Cache',  'cache-incompatible'],
    'litespeed-cache/litespeed-cache.php'         => ['LiteSpeed Cache',   'cache-incompatible'],
    // Optimisation suites — include caching but offer broader features; check for interference
    'wp-rocket/wp-rocket.php'                     => ['WP Rocket',         'cache-optimiser'],
    // Object cache backends — fine on this platform
    'redis-cache/redis-cache.php'                 => ['Redis Object Cache', 'object-cache'],
    'memcached-redux/memcached.php'               => ['Memcached Redux',   'object-cache'],
    // SSL — handled by platform
    'really-simple-ssl/rlrsssl-really-simple-ssl.php' => ['Really Simple SSL', 'ssl-unnecessary'],
    // Debug — should not be active in production
    'query-monitor/query-monitor.php'             => ['Query Monitor',     'debug'],
    'debug-bar/debug-bar.php'                     => ['Debug Bar',         'debug'],
    // Monitoring
    'new-relic-browser/new-relic-browser.php'     => ['New Relic',         'monitoring'],
    // Page builders / addons
    'elementor/elementor.php'                     => ['Elementor',         'builder'],
    'js_composer/js_composer.php'                 => ['WPBakery',          'builder'],
    'ultimate-elementor/ultimate-elementor.php'   => ['Ultimate Addons for Elementor', 'builder'],
    'essential-addons-for-elementor-lite/essential_adons_for_elementor.php' => ['Essential Addons for Elementor', 'builder'],
    'beaver-builder-lite-version/fl-builder.php'  => ['Beaver Builder',    'builder'],
    'divi-builder/divi-builder.php'               => ['Divi Builder',      'builder'],
    // Ecommerce
    'woocommerce/woocommerce.php'                 => ['WooCommerce',       'ecommerce'],
    // Forms
    'gravityforms/gravityforms.php'               => ['Gravity Forms',     'forms'],
    'contact-form-7/wp-contact-form-7.php'        => ['Contact Form 7',    'forms'],
    'ninja-forms/ninja-forms.php'                 => ['Ninja Forms',       'forms'],
    // Security
    'wordfence/wordfence.php'                     => ['Wordfence',         'security'],
    'all-in-one-wp-security-and-firewall/wp-security.php' => ['AIO Security', 'security'],
    // SEO
    'wordpress-seo/wp-seo.php'                   => ['Yoast SEO',         'seo'],
    'seo-by-rank-math/rank-math.php'             => ['Rank Math SEO',     'seo'],
    // Analytics
    'google-site-kit/google-site-kit.php'         => ['Site Kit by Google', 'analytics'],
    // Heavy hitters
    'the-events-calendar/the-events-calendar.php' => ['The Events Calendar', 'heavy'],
    'bbpress/bbpress.php'                         => ['bbPress',           'heavy'],
    'buddypress/bp-loader.php'                    => ['BuddyPress',        'heavy'],
];

// Helper: match a slug against the active plugin list (exact or by directory prefix)
$plugin_is_active = function(string $slug) use ($active_plugins): bool {
    if (in_array($slug, $active_plugins)) return true;
    $dir = dirname($slug);
    foreach ($active_plugins as $ap) {
        if (dirname($ap) === $dir) return true;
    }
    return false;
};

// Also check all_plugins (installed but not necessarily active) for disallowed check
$plugin_is_installed = function(string $slug) use ($all_plugins): bool {
    if (isset($all_plugins[$slug])) return true;
    $dir = dirname($slug);
    foreach (array_keys($all_plugins) as $p) {
        if (dirname($p) === $dir) return true;
    }
    return false;
};

$found_perf_plugins = [];
foreach ($perf_plugins as $slug => $info) {
    if ($plugin_is_active($slug)) {
        $found_perf_plugins[$slug] = $info;
    }
}

// ── Disallowed plugin check ──────────────────────────────────
$found_disallowed = [];
foreach ($disallowed_plugins as $slug => $reason) {
    if ($plugin_is_installed($slug)) {
        $name = $all_plugins[$slug]['Name'] ?? dirname($slug);
        $found_disallowed[$slug] = ['name' => $name, 'reason' => $reason];
    }
}

// ── Display: disallowed plugins ──────────────────────────────
if ($found_disallowed) {
    heading('Disallowed plugins found (cannot be activated on this platform):');
    foreach ($found_disallowed as $slug => $info) {
        row('  ' . $info['name'], 'DISALLOWED', 'BAD');
        note($info['reason']);
    }
}

// ── Display: notable active plugins ─────────────────────────
if ($found_perf_plugins) {
    heading('Notable active plugins:');
    foreach ($found_perf_plugins as $slug => $p) {
        [$name, $type] = $p;
        switch ($type) {
            case 'cache-incompatible':
                row('  ' . $name, 'caching plugin — incompatible with platform caching, should be removed', 'BAD');
                break;
            case 'cache-optimiser':
                row('  ' . $name, 'optimisation suite — verify caching features aren\'t conflicting with Batcache', 'WARN');
                break;
            case 'ssl-unnecessary':
                row('  ' . $name, 'SSL is handled by the platform — this plugin is unnecessary', 'WARN');
                break;
            case 'debug':
                row('  ' . $name, 'diagnostic plugin — should be deactivated in production', 'WARN');
                break;
            case 'object-cache':
                row('  ' . $name, '[object-cache]');
                break;
            default:
                row('  ' . $name, '[' . $type . ']');
                break;
        }
    }
}

// List all active plugins with version
heading('All active plugins:');
foreach ($active_plugins as $plugin_file) {
    $plugin_data = $all_plugins[$plugin_file] ?? null;
    $name    = $plugin_data ? $plugin_data['Name'] : $plugin_file;
    $version = $plugin_data ? 'v' . $plugin_data['Version'] : '';
    item(sprintf("    %-50s %s", substr($name, 0, 50), $version));
}

// ── Must-use plugins & drop-ins ──────────────────────────────
// mu-plugins load on every request and can't be deactivated from the dashboard;
// drop-ins (e.g. object-cache.php) replace parts of WordPress core. Some are
// platform-provided, so list them for context rather than flagging them.
$mu_plugins = function_exists('get_mu_plugins') ? get_mu_plugins() : [];
heading('Must-use plugins (' . count($mu_plugins) . '):');
if ($mu_plugins) {
    foreach ($mu_plugins as $file => $data) {
        item(sprintf("    %-50s %s", substr($data['Name'] ?: $file, 0, 50), $data['Version'] ? 'v' . $data['Version'] : ''));
    }
} else {
    item('    (none)');
}
$dropins = function_exists('get_dropins') ? get_dropins() : [];
heading('Drop-ins (' . count($dropins) . '):');
if ($dropins) {
    foreach ($dropins as $file => $data) {
        item(sprintf("    %-25s %s", $file, substr($data['Name'] ?? '', 0, 50)));
    }
} else {
    item('    (none)');
}

// ── WordPress.org status of active plugins ───────────────────
// Asks the wordpress.org plugin directory about each active plugin:
//   - closed: removed from the directory (often for unpatched security issues)
//   - stale:  no update in over 2 years (likely abandoned)
// Plugins not on wordpress.org (premium/custom) are counted but not flagged.
// One request per plugin, so it's skipped in quick mode and capped at 25 seconds.
$wporg_closed = []; // name => reason
$wporg_stale  = []; // name => last-updated date
if ($opt_quick) {
    row('WordPress.org plugin status', 'skipped (quick mode)', 'INFO');
} else {
    $wporg_start   = microtime(true);
    $wporg_checked = $wporg_not_listed = $wporg_failed = 0;
    $wporg_stopped = false;
    $two_years_ago = strtotime('-2 years');
    foreach ($active_plugins as $pf) {
        if (microtime(true) - $wporg_start > 25) { $wporg_stopped = true; break; }
        $slug = $plugin_folder($pf);
        $pname = $all_plugins[$pf]['Name'] ?? $slug;
        $api_url = 'https://api.wordpress.org/plugins/info/1.2/?' . http_build_query([
            'action'  => 'plugin_information',
            'request' => [
                'slug'   => $slug,
                // Ask only for what we need, to keep responses small
                'fields' => ['sections' => 0, 'description' => 0, 'reviews' => 0, 'banners' => 0,
                             'icons' => 0, 'screenshots' => 0, 'versions' => 0, 'contributors' => 0,
                             'ratings' => 0, 'tags' => 0, 'compatibility' => 0, 'donate_link' => 0],
            ],
        ]);
        $r = wp_remote_get($api_url, ['timeout' => 5]);
        if (is_wp_error($r)) { $wporg_failed++; continue; }
        $wporg_checked++;
        $info = json_decode(wp_remote_retrieve_body($r), true);
        if (!is_array($info)) { $wporg_failed++; continue; }
        if (($info['error'] ?? '') === 'closed' || !empty($info['closed'])) {
            $wporg_closed[$pname] = $info['reason_text'] ?? ($info['reason'] ?? 'reason not given');
        } elseif (isset($info['error'])) {
            $wporg_not_listed++; // not on wordpress.org — premium or custom plugin
        } elseif (!empty($info['last_updated'])) {
            $updated = strtotime($info['last_updated']);
            if ($updated && $updated < $two_years_ago) {
                $wporg_stale[$pname] = gmdate('Y-m-d', $updated) . (isset($info['tested']) ? ', tested up to WP ' . $info['tested'] : '');
            }
        }
    }
    heading('WordPress.org plugin status:');
    row('  Checked', $wporg_checked . ' of ' . count($active_plugins) . " ($wporg_not_listed not on wordpress.org)");
    if ($wporg_failed) row('  Lookups failed', $wporg_failed, 'INFO');
    if ($wporg_stopped) note('Stopped after 25 seconds — remaining plugins were not checked');
    foreach ($wporg_closed as $name => $reason) {
        row('  ' . substr($name, 0, 40), "CLOSED on wordpress.org ($reason)", 'BAD');
    }
    foreach ($wporg_stale as $name => $when) {
        row('  ' . substr($name, 0, 40), "no update since $when", 'WARN');
    }
    if (!$wporg_closed && !$wporg_stale && $wporg_checked) {
        good('No closed or abandoned plugins found');
    }
}

// ─────────────────────────────────────────────────────────────
// 5. WP QUERY & HOOK STATS (WordPress boot)
// ─────────────────────────────────────────────────────────────
// Two views of how much work plugins/theme add while WordPress loads:
//   - database queries run during boot (counted from the snapshot taken
//     straight after wp-load, so this script's own queries are excluded)
//   - hook callbacks: code attached to WordPress events, and who attached it
// Neither measures time spent per callback — wp-profile-diag.sh does that.
section('5. WP QUERY & HOOK STATS');
note('Measured while WordPress loads (up to wp_loaded) — no page is rendered, so a real page view runs more than this.');
note('Callback counts show how much code is attached, not how slow it is. For timings, run wp-profile-diag.sh.');

// ── Database queries during boot ──────────────────────────────
// With a persistent object cache (Memcached on Pressable) most options and
// settings come from the cache, so WordPress should need very few database
// queries to boot. Rough guide only: up to ~30 is normal, 30–100 suggests
// something is bypassing the cache, 100+ is heavy for every uncached request.
heading('Database queries while WordPress loads:');
$boot_query_status = $diag_boot_queries > 100 ? 'BAD' : ($diag_boot_queries > 30 ? 'WARN' : 'OK');
row('Queries during boot', $diag_boot_queries, $boot_query_status);
if ($boot_query_status === 'OK') {
    note('Low — settings are being served from the object cache as expected.');
} elseif ($boot_query_status === 'WARN') {
    note('Higher than expected. Usually a plugin reading data the object cache can\'t hold, or querying directly on every load.');
} else {
    note('Heavy — every uncached page view pays for these before any content is built. Find the source below (needs SAVEQUERIES).');
}

$savequeries_on = defined('SAVEQUERIES') && SAVEQUERIES;

// Results used by the summary (stay empty without SAVEQUERIES)
$boot_db_time     = null; // total DB time during boot, seconds
$slow_boot_query  = null; // slowest query during boot: [seconds, source]
$query_patterns   = [];   // repeated query shapes: pattern => [count, identical count, source]
$queries_by_src   = [];   // source => [count, seconds]

if (!$savequeries_on || empty($wpdb->queries)) {
    row('SAVEQUERIES', 'Not enabled', 'INFO');
    note("For per-query detail (slowest, repeated, which plugin), temporarily add define('SAVEQUERIES', true); to wp-config.php, re-run, then remove it.");
} else {
    // Only the queries WordPress ran while loading, not this script's own
    $boot_queries = array_slice($wpdb->queries, 0, $diag_boot_queries);
    $boot_db_time = array_sum(array_column($boot_queries, 1));
    row('SAVEQUERIES', 'Enabled — remember to remove it after diagnosis', 'WARN');
    row('Database time during boot', ms($boot_db_time),
        $boot_db_time > 0.3 ? 'BAD' : ($boot_db_time > 0.1 ? 'WARN' : 'OK'));
    if ($boot_queries) {
        row('Average per query', ms($boot_db_time / count($boot_queries)));
    }

    // Attribute every query to the plugin/theme that triggered it, and group
    // queries by their shape to find repeats.
    $attributed = []; // index => [source, frame]
    foreach ($boot_queries as $i => $q) {
        $attributed[$i] = query_source((string) ($q[2] ?? ''));
        $src = $attributed[$i][0];
        $queries_by_src[$src][0] = ($queries_by_src[$src][0] ?? 0) + 1;
        $queries_by_src[$src][1] = ($queries_by_src[$src][1] ?? 0) + (float) $q[1];

        $pattern = query_pattern((string) $q[0]);
        if (!isset($query_patterns[$pattern])) {
            $query_patterns[$pattern] = ['count' => 0, 'exact' => [], 'source' => $src];
        }
        $query_patterns[$pattern]['count']++;
        $query_patterns[$pattern]['exact'][md5((string) $q[0])] = true;
    }

    // Who runs the queries
    if ($queries_by_src) {
        uasort($queries_by_src, fn($a, $b) => $b[0] <=> $a[0]);
        heading('Boot queries by source:');
        foreach ($queries_by_src as $src => [$count, $time]) {
            row('  ' . $src, sprintf('%d queries, %s', $count, ms($time)));
        }
        note('"wp-core" means WordPress itself ran the query (often loading settings or the current user).');
    }

    // Slowest individual queries, with who ran them
    $order = array_keys($boot_queries);
    usort($order, fn($a, $b) => $boot_queries[$b][1] <=> $boot_queries[$a][1]);
    if ($order) {
        $top = $order[0];
        $slow_boot_query = [(float) $boot_queries[$top][1], $attributed[$top][0]];
    }
    heading('Slowest 5 queries during boot:');
    foreach (array_slice($order, 0, 5) as $i) {
        [$src, $frame] = $attributed[$i];
        item(sprintf('    %-9s %s via %s', ms($boot_queries[$i][1]), $src, substr($frame, 0, 60)));
        item('              ' . substr(preg_replace('/\s+/', ' ', trim($boot_queries[$i][0])), 0, 140));
    }
    note('Anything over ~50ms at boot is worth investigating — it runs on every uncached request.');

    // Repeated query shapes (same query, different values) — N+1 pattern
    $query_patterns = array_filter($query_patterns, fn($p) => $p['count'] >= 3);
    uasort($query_patterns, fn($a, $b) => $b['count'] <=> $a['count']);
    if ($query_patterns) {
        heading('Repeated queries (same query run 3+ times):');
        $shown = 0;
        foreach ($query_patterns as $pattern => $p) {
            if ($shown++ >= 5) break;
            $exact = count($p['exact']);
            $kind  = $exact === 1 ? 'identical every time' : "$exact different values";
            item(sprintf('    ×%-4d %s (%s)', $p['count'], $p['source'], $kind));
            item('              ' . substr($pattern, 0, 140));
        }
        note('Identical repeats could be cached. Many variations of one query usually means one query per item in a loop — fetching them together is faster.');
    } else {
        good('No repeated queries during boot');
    }
}

// ── Hook callbacks ────────────────────────────────────────────
// $wp_filter is WordPress's global hook registry, populated as plugins
// and themes call add_action()/add_filter() during load. By the time
// this runs (after plugins_loaded + init) it reflects every callback
// registered for this request.
global $wp_filter;

$total_callbacks  = 0;
$hooks_by_count   = []; // hook_name => callback count
$hook_added       = []; // hook_name => callbacks added by plugins/theme/mu-plugins
$hook_sources     = []; // hook_name => [source => count]
$callbacks_by_src = []; // source => callback count

// Find the file a callback lives in, so it can be attributed to a plugin/theme
$callback_file = function ($fn): ?string {
    try {
        if (is_string($fn) && str_contains($fn, '::')) {
            [$cls, $meth] = explode('::', $fn, 2);
            return (new ReflectionMethod($cls, $meth))->getFileName() ?: null;
        }
        if (is_string($fn) && function_exists($fn)) {
            return (new ReflectionFunction($fn))->getFileName() ?: null;
        }
        if (is_array($fn) && count($fn) === 2) {
            $cls = is_object($fn[0]) ? get_class($fn[0]) : $fn[0];
            return (new ReflectionMethod($cls, $fn[1]))->getFileName() ?: null;
        }
        if ($fn instanceof Closure) {
            return (new ReflectionFunction($fn))->getFileName() ?: null;
        }
        if (is_object($fn) && method_exists($fn, '__invoke')) {
            return (new ReflectionMethod($fn, '__invoke'))->getFileName() ?: null;
        }
    } catch (Throwable $e) {
        // Fall through — counted as "unknown" below
    }
    return null;
};

if (isset($wp_filter)) {
    foreach ($wp_filter as $hook_name => $hook_obj) {
        if (!is_object($hook_obj) || !isset($hook_obj->callbacks)) continue;
        $hook_name = (string) $hook_name;
        foreach ($hook_obj->callbacks as $callbacks) {
            foreach ($callbacks as $cb_data) {
                $file = $callback_file($cb_data['function'] ?? null);
                $src  = $file ? source_of_file($file) : 'unknown';
                $total_callbacks++;
                $hooks_by_count[$hook_name]        = ($hooks_by_count[$hook_name] ?? 0) + 1;
                $hook_sources[$hook_name][$src]    = ($hook_sources[$hook_name][$src] ?? 0) + 1;
                $callbacks_by_src[$src]            = ($callbacks_by_src[$src] ?? 0) + 1;
                if (is_added_source($src)) {
                    $hook_added[$hook_name] = ($hook_added[$hook_name] ?? 0) + 1;
                }
            }
        }
    }
}

$added_callbacks = array_sum($hook_added);
$core_callbacks  = $total_callbacks - $added_callbacks;

heading('Hook callbacks:');
row('Hooks with callbacks', count($hooks_by_count));
row('Total hook callbacks', number_format($total_callbacks), $total_callbacks >= 5000 ? 'WARN' : 'OK');
row('  from WordPress core/platform', number_format($core_callbacks));
// Rough guide for code added on top of WordPress: <1,000 light,
// 1,000–3,000 moderate, 3,000+ heavy.
$added_status = $added_callbacks > 3000 ? 'WARN' : ($added_callbacks > 1000 ? 'INFO' : 'OK');
row('  added by plugins/theme/mu-plugins', number_format($added_callbacks), $added_status);
note('A callback is a piece of plugin or theme code attached to a WordPress event. More callbacks = more code loaded and checked on every uncached request.');
if ($added_status === 'OK') {
    note('Light — plugins and theme add relatively little.');
} elseif ($added_status === 'INFO') {
    note('Moderate — typical of a site with a page builder, WooCommerce or many plugins.');
} else {
    note('Heavy — plugins/theme attach a lot of code. Check the sources below for the biggest contributors.');
}

// ── Callbacks by source ──────────────────────────────────────
$top_added_src = null; // [source, count, share of added callbacks %]
if ($callbacks_by_src) {
    arsort($callbacks_by_src);
    heading('Callbacks by source:');
    $shown = 0;
    $rest_count = 0;
    $rest_srcs  = 0;
    foreach ($callbacks_by_src as $src => $count) {
        if ($top_added_src === null && is_added_source($src) && $added_callbacks > 0) {
            $top_added_src = [$src, $count, round($count / $added_callbacks * 100)];
        }
        if ($shown++ >= 15) { $rest_count += $count; $rest_srcs++; continue; }
        row('  ' . $src, sprintf('%s (%d%%)', number_format($count), round($count / max(1, $total_callbacks) * 100)));
    }
    if ($rest_srcs) {
        item(sprintf('    … %d other sources (%s callbacks)', $rest_srcs, number_format($rest_count)));
    }
    if (isset($callbacks_by_src['unknown'])) {
        note('"unknown" = callbacks whose code location couldn\'t be determined (e.g. internal PHP functions).');
    }
    if ($top_added_src && $top_added_src[2] >= 30 && $top_added_src[1] >= 300) {
        warn(sprintf('%s accounts for %d%% of all plugin/theme callbacks — the biggest single contributor.',
            $top_added_src[0], $top_added_src[2]));
    }
}

// ── Hooks that run on every page ─────────────────────────────
// These are where added callbacks actually cost time on normal page views.
// "many times per page" hooks (e.g. gettext, which runs once for every
// translated string) multiply any attached code by hundreds or thousands.
$tag = fn(string $s) => $is_cli ? " \033[0;33m[$s]\033[0m" : " [$s]";
$top_sources = function (string $hook) use ($hook_sources): string {
    $srcs = array_filter($hook_sources[$hook] ?? [], fn($s) => is_added_source($s), ARRAY_FILTER_USE_KEY);
    arsort($srcs);
    $parts = [];
    foreach (array_slice($srcs, 0, 3, true) as $s => $c) $parts[] = "$s $c";
    return $parts ? implode(', ', $parts) : 'core only';
};

$hot_hooks        = []; // hook => added callbacks, for hooks that run on every page
$repeat_hook_hits = []; // "many times per page" hooks with 3+ added callbacks
foreach ($hooks_by_count as $hook => $count) {
    $ctx = hook_context($hook);
    if ($ctx === 'once per page' || $ctx === 'many times per page') {
        $hot_hooks[$hook] = $hook_added[$hook] ?? 0;
        if ($ctx === 'many times per page' && ($hook_added[$hook] ?? 0) >= 3) {
            $repeat_hook_hits[$hook] = $hook_added[$hook];
        }
    }
}
arsort($hot_hooks);
$hot_hooks = array_filter($hot_hooks, fn($n) => $n > 0);

if ($hot_hooks) {
    heading('Hooks that run on every page view (most plugin/theme code first):');
    $shown = 0;
    foreach ($hot_hooks as $hook => $added) {
        if ($shown++ >= 12) break;
        $ctx  = hook_context($hook);
        $line = sprintf('    %-32s %4d total, %4d added — %s',
            substr($hook, 0, 32), $hooks_by_count[$hook], $added, $ctx);
        // Flag: repeated hooks with several added callbacks, or busy once-per-page hooks
        if (($ctx === 'many times per page' && $added >= 3) || $added >= 50) $line .= $tag('WARN');
        item($line);
        item('        top: ' . $top_sources($hook));
    }
    note('"added" = callbacks from plugins/theme/mu-plugins. These run on every uncached page view.');
    if ($repeat_hook_hits) {
        note('Hooks marked "many times per page" run once per string/link/block — e.g. gettext runs for every translated string, so even small callbacks add up.');
    }
}

// ── Busiest situational hooks ─────────────────────────────────
// Registered, but only run in specific situations — useful context, but they
// don't slow down normal front-end page views.
$situational = array_filter($hook_added,
    fn($n, $hook) => !in_array(hook_context((string) $hook), ['once per page', 'many times per page'], true),
    ARRAY_FILTER_USE_BOTH);
arsort($situational);
if ($situational) {
    heading('Busiest other hooks (only run in certain situations):');
    $shown = 0;
    foreach ($situational as $hook => $added) {
        if ($shown++ >= 8) break;
        item(sprintf('    %-32s %4d added — %s', substr((string) $hook, 0, 32), $added, hook_context((string) $hook)));
    }
    note('These only run in the admin, on save, over REST/AJAX, etc., so they rarely affect visitors.');
}

// ─────────────────────────────────────────────────────────────
// 5b. PHP CODE FOOTPRINT
// ─────────────────────────────────────────────────────────────
// How much PHP code WordPress has to load to boot this site, and who it belongs
// to. Every uncached page view loads (at least) this much code, so it's a good
// proxy for "how heavy is this site" — and the main signal for User OPcache.
// Uses the snapshot taken straight after WordPress loaded, before this script
// did any work of its own.
section('5b. PHP CODE FOOTPRINT');
note('Measured at WordPress boot — front-end templates and admin-only code are not included, so real page views load more.');
$GLOBALS['out'][] = '';

$inc_by_src   = []; // source => ['files' => int, 'bytes' => int]
foreach ($diag_boot_included as $f) {
    $src = source_of_file($f);
    $inc_by_src[$src]['files'] = ($inc_by_src[$src]['files'] ?? 0) + 1;
    $inc_by_src[$src]['bytes'] = ($inc_by_src[$src]['bytes'] ?? 0) + (is_file($f) ? (int) filesize($f) : 0);
}
// Exclude WP-CLI's own files (and this script) so CLI and web runs are comparable
$site_files = 0; $site_bytes = 0; $plugin_files = 0;
foreach ($inc_by_src as $src => $info) {
    if ($src === 'wp-cli' || $src === 'other (platform/WP-CLI)') continue;
    $site_files += $info['files'];
    $site_bytes += $info['bytes'];
    if (str_starts_with($src, 'plugin: ')) $plugin_files += $info['files'];
}
row('PHP files loaded at boot', number_format($site_files) . ' (' . bytes($site_bytes) . ')',
    $site_files > 800 ? 'WARN' : ($site_files > 500 ? 'INFO' : 'OK'));
row('  …of which from plugins', number_format($plugin_files));

uasort($inc_by_src, fn($a, $b) => $b['files'] <=> $a['files']);
heading('Files loaded by source (top 12):');
$shown = 0;
foreach ($inc_by_src as $src => $info) {
    if ($shown++ >= 12) break;
    row('  ' . substr($src, 0, 40), number_format($info['files']) . ' files, ' . bytes($info['bytes']),
        str_starts_with($src, 'plugin: ') && $info['files'] > 150 ? 'WARN' : '');
}
// The heaviest plugin by file count — named in the summary
$heaviest_plugin = null;
foreach ($inc_by_src as $src => $info) {
    if (str_starts_with($src, 'plugin: ')) { $heaviest_plugin = [substr($src, 8), $info['files']]; break; }
}

// Memory used to boot WordPress, compared with the PHP limit (-1 = unlimited)
$mem_limit_bytes = wp_convert_hr_to_bytes(ini_get('memory_limit'));
$boot_mem_pct    = $mem_limit_bytes > 0 ? round($diag_boot_peak / $mem_limit_bytes * 100) : null;
row('Peak memory at boot', bytes($diag_boot_peak) . ($boot_mem_pct !== null ? " ($boot_mem_pct% of " . ini_get('memory_limit') . ')' : ' (no PHP limit)'),
    $boot_mem_pct !== null && $boot_mem_pct > 70 ? 'WARN' : 'OK');
if ($diag_boot_time !== null) {
    row('Time to boot WordPress', ms($diag_boot_time), $diag_boot_time > 1.0 ? 'WARN' : 'INFO');
    if ($is_cli) note('Under WP-CLI this includes WP-CLI\'s own start-up time');
}

// PHP files on disk for the code this site actually runs (core + active plugins
// + active theme + mu-plugins). Compared with opcache.max_accelerated_files in
// web mode: if there are more files than OPcache slots, some never get cached.
$php_files_on_disk = null;
if ($opt_quick) {
    row('PHP files on disk', 'skipped (quick mode)', 'INFO');
} else {
    $count_php = function (string $dir): int {
        if (!is_dir($dir)) return 0;
        $n = 0;
        try {
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
            foreach ($it as $f) {
                if ($f->isFile() && strtolower($f->getExtension()) === 'php') $n++;
            }
        } catch (UnexpectedValueException $e) {
            // Unreadable directory — report it rather than silently under-counting
            note('Could not fully scan ' . $dir . ': ' . $e->getMessage());
        }
        return $n;
    };
    $scan_dirs = [ABSPATH . 'wp-includes', ABSPATH . 'wp-admin', WPMU_PLUGIN_DIR, get_stylesheet_directory()];
    if (get_template_directory() !== get_stylesheet_directory()) $scan_dirs[] = get_template_directory();
    foreach (array_unique($active_dirs) as $d) {
        if (is_dir(WP_PLUGIN_DIR . '/' . $d)) $scan_dirs[] = WP_PLUGIN_DIR . '/' . $d;
    }
    $php_files_on_disk = 0;
    foreach ($scan_dirs as $d) $php_files_on_disk += $count_php($d);
    row('PHP files on disk (core + active code)', number_format($php_files_on_disk));
    $max_accel = isset($opc['directives']['opcache.max_accelerated_files']) ? (int) $opc['directives']['opcache.max_accelerated_files'] : null;
    if ($max_accel) {
        $fits = $php_files_on_disk < $max_accel;
        row('  vs opcache.max_accelerated_files', number_format($max_accel), $fits ? 'OK' : 'WARN');
        if (!$fits) note('More PHP files than OPcache slots — some files will be recompiled on every request');
    }
}

// ─────────────────────────────────────────────────────────────
// 6. CRON
// ─────────────────────────────────────────────────────────────
section('6. WP-CRON');

row('DISABLE_WP_CRON', defined('DISABLE_WP_CRON') && DISABLE_WP_CRON ? 'Yes (using server cron)' : 'No (HTTP cron)',
    defined('DISABLE_WP_CRON') && DISABLE_WP_CRON ? 'OK' : 'INFO');
row('ALTERNATE_WP_CRON', defined('ALTERNATE_WP_CRON') && ALTERNATE_WP_CRON ? 'Yes' : 'No');

$cron_jobs  = _get_cron_array();
$total_jobs = 0;
$overdue    = 0;
$now        = time();
$hook_counts     = []; // hook_name => count of scheduled instances
$hook_schedules  = []; // hook_name => [schedule_name, ...]
$fast_hooks      = []; // hook_name => interval_seconds (flagged if < 300s / 5min)

// Known WP core cron hooks — not worth flagging individually
$core_cron_hooks = [
    'wp_scheduled_delete', 'wp_update_plugins', 'wp_update_themes',
    'wp_update_user_counts', 'wp_delete_temp_updater_backups',
    'wp_scheduled_auto_draft_delete', 'delete_expired_transients',
    'recovery_mode_clean_expired_keys', 'wp_privacy_delete_old_export_files',
    'wp_site_health_scheduled_check', 'wp_https_detection',
    'wp_version_check', 'wp_maybe_auto_update',
];

// Get registered schedules to look up interval
$schedules = wp_get_schedules();

$oldest_overdue = null; // earliest past-due timestamp → how far behind cron is
$recurring_seen = [];   // "hook|args-key" => number of copies of a recurring event
if (is_array($cron_jobs)) {
    foreach ($cron_jobs as $timestamp => $hooks) {
        if ($timestamp < $now) {
            $overdue++;
            $oldest_overdue = $oldest_overdue === null ? $timestamp : min($oldest_overdue, $timestamp);
        }
        foreach ($hooks as $hook_name => $events) {
            $count = count($events);
            $total_jobs += $count;
            $hook_counts[$hook_name] = ($hook_counts[$hook_name] ?? 0) + $count;

            // Capture schedule name and check for fast scheduling.
            // $key is WordPress's md5 of the event's arguments, so the same hook +
            // key appearing at several timestamps = the same recurring event
            // scheduled more than once (a common plugin bug that piles up work).
            foreach ($events as $key => $event) {
                $sched = $event['schedule'] ?? null;
                if ($sched) {
                    $recurring_seen["$hook_name|$key"] = ($recurring_seen["$hook_name|$key"] ?? 0) + 1;
                    $hook_schedules[$hook_name][] = $sched;
                    $interval = $schedules[$sched]['interval'] ?? ($event['interval'] ?? null);
                    if ($interval && (int)$interval < 300) {
                        // Flag if runs more often than every 5 minutes
                        $fast_hooks[$hook_name] = (int)$interval;
                    }
                }
            }
        }
    }
}
row('Scheduled cron events', $total_jobs);
row('Overdue timestamps',    $overdue, $overdue > 10 ? 'WARN' : 'OK');

// How far behind is the oldest overdue event? A few minutes is normal; hours
// means cron isn't running regularly (or a job keeps failing and blocking it).
$cron_lag = $oldest_overdue !== null ? $now - $oldest_overdue : 0;
if ($oldest_overdue !== null) {
    $lag_label = $cron_lag >= 3600 ? round($cron_lag / 3600, 1) . ' hours' : round($cron_lag / 60) . ' min';
    row('Oldest overdue event', "$lag_label late", $cron_lag > 3600 ? 'WARN' : 'OK');
    if ($cron_lag > 3600) note('Cron does not appear to be running regularly — check DISABLE_WP_CRON / server cron and for failing jobs');
}

// The whole cron schedule is stored in ONE autoloaded option, so it's loaded on
// every request. Duplicated or orphaned events make it grow.
$cron_option_bytes = (int) $wpdb->get_var("SELECT LENGTH(option_value) FROM {$wpdb->options} WHERE option_name = 'cron'");
row("'cron' option size", bytes($cron_option_bytes), $cron_option_bytes > 1048576 ? 'BAD' : ($cron_option_bytes > 204800 ? 'WARN' : 'OK'));

// Duplicated recurring events
$cron_duplicates = []; // hook => extra copies
foreach ($recurring_seen as $hk => $copies) {
    if ($copies > 1) {
        $h = explode('|', $hk)[0];
        $cron_duplicates[$h] = ($cron_duplicates[$h] ?? 0) + ($copies - 1);
    }
}
if ($cron_duplicates) {
    arsort($cron_duplicates);
    heading('Recurring events scheduled more than once (duplicates):');
    foreach (array_slice($cron_duplicates, 0, 10, true) as $h => $extra) {
        row('  ' . substr($h, 0, 50), "$extra extra cop" . ($extra === 1 ? 'y' : 'ies'), 'WARN');
    }
}

// Orphaned events: scheduled hooks that nothing is listening to — usually left
// behind by a plugin that was removed. They still run (doing nothing) and bloat
// the cron option. Caveat: a few plugins only attach cron callbacks in admin or
// on specific requests, so treat this as "worth checking", not proof.
$cron_orphans = [];
foreach (array_keys($hook_counts) as $h) {
    if (!in_array($h, $core_cron_hooks, true) && !has_action($h)) {
        $cron_orphans[$h] = $hook_counts[$h];
    }
}
if ($cron_orphans) {
    arsort($cron_orphans);
    heading('Scheduled hooks with no callback registered (possibly orphaned):');
    foreach (array_slice($cron_orphans, 0, 10, true) as $h => $n) {
        [$owner, $dirs] = attribute_name($h);
        $state = $plugin_state($dirs);
        row('  ' . substr($h, 0, 50), "$n event(s)  [$owner" . ($state !== 'n/a' ? ", $state" : '') . ']', 'INFO');
    }
    note('Best-effort: some plugins only register cron callbacks in admin — confirm before removing (wp cron event delete <hook>)');
}

// Fast-scheduling hooks
if ($fast_hooks) {
    heading('Hooks scheduled more often than every 5 minutes:');
    foreach ($fast_hooks as $hook => $interval) {
        $every = $interval >= 60 ? round($interval / 60, 1) . ' min' : $interval . 's';
        warn("  $hook (every $every)");
    }
}

// Top hooks by scheduled instance count, excluding core
arsort($hook_counts);
$plugin_cron = array_filter(
    $hook_counts,
    fn($name) => !in_array($name, $core_cron_hooks),
    ARRAY_FILTER_USE_KEY
);

if ($plugin_cron) {
    heading('Cron hook breakdown (non-core, by instance count):');
    $shown = 0;
    foreach ($plugin_cron as $hook => $count) {
        if ($shown++ >= 20) break;
        // Resolve schedule label
        $scheds = array_unique($hook_schedules[$hook] ?? []);
        $sched_label = $scheds ? implode('/', $scheds) : 'once';
        $flag = '';
        if ($count > 10) $flag = ' [WARN: many instances]';
        item(sprintf("    %-50s %d × %s%s",
            substr($hook, 0, 50), $count, $sched_label, $flag));
    }
} else {
    good('No non-core cron hooks found');
}

// ─────────────────────────────────────────────────────────────
// 6b. ACTION SCHEDULER
// ─────────────────────────────────────────────────────────────
// Action Scheduler is a background job queue bundled with WooCommerce and many
// other plugins (WP Mail SMTP, Rank Math, MailPoet…). It runs via WP-Cron. A
// growing backlog of past-due or failed actions is a very common cause of slow
// admin, high CPU and database bloat.
section('6b. ACTION SCHEDULER');
$as_table      = $wpdb->prefix . 'actionscheduler_actions';
$as_logs_table = $wpdb->prefix . 'actionscheduler_logs';
$as_exists     = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($as_table))) === $as_table;
$as_counts     = []; // status => count
$as_past_due   = null;
$as_size       = 0;
$as_oldest_complete_days = null;
if (!$as_exists) {
    note('Action Scheduler tables not found — section skipped');
} else {
    // 'status' is indexed, so grouping by it is cheap even on large tables
    foreach ($wpdb->get_results("SELECT status, COUNT(*) AS cnt FROM `$as_table` GROUP BY status") ?: [] as $s) {
        $as_counts[$s->status] = (int) $s->cnt;
    }
    foreach (['pending', 'in-progress', 'complete', 'failed', 'canceled'] as $st) {
        if (!isset($as_counts[$st])) continue;
        $flag = '';
        if ($st === 'failed')   $flag = $as_counts[$st] > 1000 ? 'WARN' : 'OK';
        if ($st === 'complete') $flag = $as_counts[$st] > 100000 ? 'WARN' : 'OK';
        row(ucfirst($st) . ' actions', number_format($as_counts[$st]), $flag);
    }
    // Past-due = should have run over an hour ago but hasn't
    $as_past_due = (int) $wpdb->get_var("
        SELECT COUNT(*) FROM `$as_table`
        WHERE status = 'pending' AND scheduled_date_gmt < (UTC_TIMESTAMP() - INTERVAL 1 HOUR)
    ");
    row('Past-due pending (>1 h late)', number_format($as_past_due),
        $as_past_due > 1000 ? 'BAD' : ($as_past_due > 100 ? 'WARN' : 'OK'));

    $as_size = ($table_sizes[$as_table] ?? 0) + ($table_sizes[$as_logs_table] ?? 0);
    row('Tables size (actions + logs)', bytes($as_size), $as_size > 104857600 ? 'WARN' : 'OK');

    // Completed actions should be purged after 30 days by default. Much older
    // ones mean the clean-up isn't running (usually because cron isn't).
    $oldest_complete = $wpdb->get_var("SELECT MIN(scheduled_date_gmt) FROM `$as_table` WHERE status = 'complete'");
    if ($oldest_complete) {
        $as_oldest_complete_days = (int) floor((time() - strtotime($oldest_complete . ' UTC')) / 86400);
        row('Oldest completed action', "$as_oldest_complete_days days old", $as_oldest_complete_days > 45 ? 'WARN' : 'OK');
        if ($as_oldest_complete_days > 45) note('Default retention is 30 days — the clean-up task does not appear to be running');
    }

    // Which hooks make up the backlog — tells you which plugin to look at
    if (($as_counts['pending'] ?? 0) + ($as_counts['failed'] ?? 0) > 0) {
        if ($heavy_ok($as_table)) {
            $as_hooks = $wpdb->get_results("
                SELECT hook, status, COUNT(*) AS cnt FROM `$as_table`
                WHERE status IN ('pending', 'failed')
                GROUP BY hook, status ORDER BY cnt DESC LIMIT 10
            ") ?: [];
            if ($as_hooks) {
                heading('Top pending/failed hooks:');
                foreach ($as_hooks as $h) {
                    [$owner] = attribute_name($h->hook);
                    item(sprintf("    %-50s %8s %-8s [%s]", substr($h->hook, 0, 50), number_format((int) $h->cnt), $h->status, $owner));
                }
            }
        } else {
            row('Top pending/failed hooks', $heavy_skip_reason($as_table), 'INFO');
        }
    }
}

// ─────────────────────────────────────────────────────────────
// 7. ASSET & HTTP DELIVERY
// ─────────────────────────────────────────────────────────────
section('7. ASSETS & DELIVERY');

global $wp_scripts, $wp_styles;
$script_count = isset($wp_scripts->registered) ? count($wp_scripts->registered) : 0;
$style_count  = isset($wp_styles->registered)  ? count($wp_styles->registered)  : 0;
row('Registered scripts', $script_count, $script_count > 100 ? 'WARN' : 'OK');
row('Registered styles',  $style_count,  $style_count  > 80  ? 'WARN' : 'OK');

// Enqueued. Under WP-CLI the front-end hook (wp_enqueue_scripts) never fires, so
// the queue is always empty — the real counts come from the homepage HTML
// analysis in section 8 instead.
$enqueued_scripts = $enqueued_styles = null;
if ($is_cli) {
    row('Enqueued scripts/styles', 'not measurable under WP-CLI — see homepage HTML in section 8', 'INFO');
} else {
    $enqueued_scripts = isset($wp_scripts->queue) ? count($wp_scripts->queue) : 0;
    $enqueued_styles  = isset($wp_styles->queue)  ? count($wp_styles->queue)  : 0;
    row('Enqueued scripts', $enqueued_scripts, $enqueued_scripts > 20 ? 'WARN' : 'OK');
    row('Enqueued styles',  $enqueued_styles,  $enqueued_styles  > 15 ? 'WARN' : 'OK');
    note('Counted while running this script, not a real page view — see homepage HTML in section 8 for real counts');
}

// ─────────────────────────────────────────────────────────────
// 8. REACHABILITY & HEADERS (self HTTP check)
// ─────────────────────────────────────────────────────────────
section('8. HTTP SELF-CHECK (TTFB & CACHE HEADERS)');

$home_url = get_home_url();
// Append a unique query string to guarantee a cache miss (bypasses Batcache and edge cache).
$bust_qs  = (strpos($home_url, '?') !== false ? '&' : '?') . 'nocache=' . time() . '&_=' . mt_rand(100000, 999999);
$bust_url = $home_url . $bust_qs;
note("Making HTTP request to: $bust_url");
note("Cache-busting query string ensures an uncached response for accurate TTFB.");
note("Second request (below) uses the plain home URL to check warm-cache behaviour.");
$GLOBALS['out'][] = '';

// Initialise cache-header vars — populated inside the response block, read in summary.
$x_nananana  = null; // from 1st request (no-cache)
$x_ac        = null; // from 1st request
$x_nananana2 = null; // from 2nd request (warm)
$x_ac2       = null; // from 2nd request

$start_http = microtime(true);
$response = wp_remote_get($bust_url, [
    'timeout'    => 15,
    'user-agent' => 'WPPerfDiag/' . WP_PERF_DIAG_VERSION,
    'headers'    => ['Cache-Control' => 'no-cache, no-store', 'Pragma' => 'no-cache'],
    'sslverify'  => false,
]);
$ttfb = microtime(true) - $start_http;

if (is_wp_error($response)) {
    bad('HTTP request failed: ' . $response->get_error_message());
} else {
    $code    = wp_remote_retrieve_response_code($response);
    $headers = wp_remote_retrieve_headers($response);
    $body    = wp_remote_retrieve_body($response);

    row('HTTP Status',  $code, $code === 200 ? 'OK' : 'WARN');
    row('TTFB (uncached)', ms($ttfb), $ttfb > 1.5 ? 'BAD' : ($ttfb > 0.6 ? 'WARN' : 'OK'));
    row('Response size', bytes(strlen($body)));

    // ── Homepage HTML analysis ───────────────────────────────
    // What the browser actually has to download and run on the homepage.
    $home_html = analyse_html($body, (string) wp_parse_url($home_url, PHP_URL_HOST));
    heading('Homepage HTML (what visitors download):');
    row('  HTML size', bytes($home_html['html_bytes']), $home_html['html_bytes'] > 512000 ? 'WARN' : 'OK');
    row('  External scripts', $home_html['scripts'], $home_html['scripts'] > 20 ? 'WARN' : 'OK');
    row('  Render-blocking scripts in <head>', $home_html['blocking_head_scripts'], $home_html['blocking_head_scripts'] > 5 ? 'WARN' : 'OK');
    row('  Inline JavaScript', bytes($home_html['inline_script_bytes']), $home_html['inline_script_bytes'] > 102400 ? 'WARN' : 'OK');
    row('  Stylesheets', $home_html['stylesheets'], $home_html['stylesheets'] > 15 ? 'WARN' : 'OK');
    row('  Inline CSS', bytes($home_html['inline_style_bytes']), $home_html['inline_style_bytes'] > 102400 ? 'WARN' : 'OK');
    row('  Images', $home_html['images'] . ' (' . $home_html['images_lazy'] . ' lazy-loaded, ' . $home_html['images_no_dims'] . ' missing width/height)',
        $home_html['images_no_dims'] > 5 ? 'INFO' : 'OK');
    $tp = count($home_html['third_party_hosts']);
    row('  Third-party domains', $tp, $tp > 10 ? 'WARN' : 'OK');
    if ($tp) note(implode(', ', array_slice($home_html['third_party_hosts'], 0, 12)) . ($tp > 12 ? ', …' : ''));
    note('For full front-end analysis (Core Web Vitals, PageSpeed) use wp-frontend-diag.sh');
    $GLOBALS['out'][] = '';

    // Cache-related headers
    $cache_headers = [
        'x-nananana', 'x-ac',
        'x-cache', 'x-cache-status', 'x-varnish',
        'x-fastly-request-id', 'cf-cache-status', 'age',
        'cache-control', 'pragma', 'expires',
        'x-cacheable', 'x-wp-cf-super-cache', 'x-wpe-request-id',
        'x-powered-by', 'server', 'x-litespeed-cache',
        'x-kinsta-cache', 'x-served-by', 'x-cache-hits',
        'surrogate-control', 'x-proxy-cache', 'vary',
    ];

    heading('Cache & CDN headers:');
    foreach ($cache_headers as $h) {
        $val = $headers->offsetGet($h);
        if ($val) {
            row("  $h", $val);
        }
    }
    $GLOBALS['out'][] = '';

    // Batcache (x-nananana)
    $x_nananana = $headers->offsetGet('x-nananana');
    if ($x_nananana) {
        if (stripos($x_nananana, 'Batcache-Hit') !== false) {
            good("Batcache HIT (x-nananana: $x_nananana)");
        } elseif (stripos($x_nananana, 'Batcache-Set') !== false) {
            warn("Batcache not HIT (x-nananana: $x_nananana)");
            note('Page was just cached — it should serve as a HIT on the next request');
        } else {
            warn("Batcache not HIT (x-nananana: $x_nananana)");
        }
    } else {
        bad('x-nananana header absent — Batcache may not be running or is bypassed');
    }

    // Edge cache (x-ac)
    $x_ac = $headers->offsetGet('x-ac');
    if ($x_ac) {
        if (stripos($x_ac, 'HIT') !== false) {
            good("Edge cache HIT (x-ac: $x_ac)");
        } elseif (stripos($x_ac, 'MISS') !== false) {
            row('Edge cache MISS (x-ac)', $x_ac, 'WARN');
            note('Not yet in edge cache — try a second request');
        } elseif (stripos($x_ac, 'BYPASS') !== false) {
            bad("Edge cache BYPASS (x-ac: $x_ac) — caching is being skipped");
        } else {
            row('x-ac (unexpected value)', $x_ac, 'WARN');
        }
    } else {
        bad('x-ac header absent — ensure edge cache is enabled');
    }

    // Other Edge/CDN cache status
    $cf_status   = $headers->offsetGet('cf-cache-status');
    $x_cache     = $headers->offsetGet('x-cache');
    $cache_ctrl  = $headers->offsetGet('cache-control');

    if ($cf_status)  row('Cloudflare cache status', $cf_status, in_array(strtoupper($cf_status), ['HIT', 'REVALIDATED', 'UPDATING']) ? 'OK' : 'INFO');
    if ($x_cache)    row('Edge cache (x-cache)', $x_cache, stripos($x_cache, 'HIT') !== false ? 'OK' : 'INFO');
    if ($cache_ctrl && (stripos($cache_ctrl, 'no-store') !== false || stripos($cache_ctrl, 'no-cache') !== false)) {
        warn("Cache-Control: $cache_ctrl — this prevents caching. Check if intentional.");
    }

    // Second request to check if cache kicks in
    $GLOBALS['out'][] = '';
    note("Making second request to check cache hit...");
    $start2   = microtime(true);
    $response2 = wp_remote_get($home_url, [
        'timeout'    => 15,
        'user-agent' => 'WPPerfDiag/' . WP_PERF_DIAG_VERSION,
        'sslverify'  => false,
    ]);
    $ttfb2 = microtime(true) - $start2;

    if (!is_wp_error($response2)) {
        $headers2 = wp_remote_retrieve_headers($response2);
        row('TTFB (2nd request)', ms($ttfb2), $ttfb2 > 1.0 ? 'WARN' : 'OK');
        $speedup = $ttfb > 0 ? round((($ttfb - $ttfb2) / $ttfb) * 100) : 0;
        row('Speed improvement', "$speedup% faster on 2nd request", $speedup > 30 ? 'OK' : 'INFO');

        $age = $headers2->offsetGet('age');
        if ($age) row('Cache Age header', $age . 's');

        $x_nananana2 = $headers2->offsetGet('x-nananana');
        $x_ac2       = $headers2->offsetGet('x-ac');

        if ($x_nananana2) {
            if (stripos($x_nananana2, 'Batcache-Hit') !== false) {
                good("Batcache HIT (x-nananana: $x_nananana2)");
            } elseif (stripos($x_nananana2, 'Batcache-Set') !== false) {
                warn("Batcache not HIT (x-nananana: $x_nananana2)");
                note('Page was just cached — it should serve as a HIT on the next request');
                $edge_hit_on_2nd = $x_ac2 && stripos($x_ac2, 'HIT') !== false;
                if ($edge_hit_on_2nd) {
                    note('Edge cache is a HIT — the edge is likely serving the cached page. Verify with a third request to confirm a Batcache HIT.');
                }
            } else {
                warn("Batcache not HIT (x-nananana: $x_nananana2)");
            }
        }

        if ($x_ac2) row('x-ac (2nd request)', $x_ac2,
            stripos($x_ac2, 'HIT') !== false ? 'OK' : 'WARN');

        $cf2 = $headers2->offsetGet('cf-cache-status');
        if ($cf2) row('Cloudflare (2nd request)', $cf2, in_array(strtoupper($cf2), ['HIT', 'REVALIDATED']) ? 'OK' : 'INFO');
    }
}

// ── Response times across page types ─────────────────────────
// The homepage is often the best-optimised page. Testing one of each main page
// type shows whether posts, archives, shop pages or the REST API are slower.
// For each URL: several cache-busted requests (median = typical uncached PHP
// time), then two normal requests to see whether it caches.
$template_results = []; // label => [uncached median, warm, batcache, edge, cookies]
heading('Response times by page type:');
$targets = ['Homepage' => $home_url];
if (!$opt_quick) {
    $latest_post = get_posts(['numberposts' => 1, 'post_type' => 'post', 'post_status' => 'publish', 'fields' => 'ids']);
    if ($latest_post) $targets['Latest post'] = get_permalink($latest_post[0]);
    $front_id = (int) get_option('page_on_front');
    $a_page = get_posts(['numberposts' => 1, 'post_type' => 'page', 'post_status' => 'publish', 'fields' => 'ids',
                         'orderby' => 'modified', 'exclude' => $front_id ? [$front_id] : []]);
    if ($a_page) $targets['A page'] = get_permalink($a_page[0]);
    $top_cat = get_terms(['taxonomy' => 'category', 'orderby' => 'count', 'order' => 'DESC', 'number' => 1, 'hide_empty' => true]);
    if ($top_cat && !is_wp_error($top_cat)) {
        $cat_link = get_term_link($top_cat[0]);
        if (is_string($cat_link)) $targets['Category archive'] = $cat_link;
    }
    if (class_exists('WooCommerce') && function_exists('wc_get_page_permalink')) {
        $targets['Shop page'] = wc_get_page_permalink('shop');
        $a_product = get_posts(['numberposts' => 1, 'post_type' => 'product', 'post_status' => 'publish', 'fields' => 'ids']);
        if ($a_product) $targets['A product'] = get_permalink($a_product[0]);
    }
    $targets['REST API root'] = rest_url();
} else {
    note('Quick mode: homepage only, one sample');
}
$samples = $opt_quick ? 1 : 3;
$anon_cookie_names = []; // cookie names set on ANY anonymous response — used in 8b
foreach ($targets as $label => $url) {
    if (!$url || !is_string($url)) continue;
    $times = []; $last = null;
    for ($i = 0; $i < $samples; $i++) {
        [$t, $r] = timed_get($url, true);
        if (is_wp_error($r)) { $last = $r; break; }
        $times[] = $t; $last = $r;
        $anon_cookie_names = array_merge($anon_cookie_names, cookie_names($r));
    }
    if (is_wp_error($last)) {
        row('  ' . $label, 'request failed: ' . $last->get_error_message(), 'WARN');
        continue;
    }
    $code = wp_remote_retrieve_response_code($last);
    // Two warm requests: the first may populate the cache, the second should hit it
    $warm_t = null; $wr = null;
    for ($i = 0; $i < 2; $i++) {
        [$warm_t, $wr] = timed_get($url, false);
        $anon_cookie_names = array_merge($anon_cookie_names, cookie_names($wr));
    }
    $med   = median($times);
    // A header sent more than once comes back as an array — join it into one string
    $hdr   = fn($r, $name) => is_wp_error($r) ? '' : implode(', ', (array) wp_remote_retrieve_header($r, $name));
    $bc    = $hdr($wr, 'x-nananana');
    $edge  = $hdr($wr, 'x-ac');
    $ckies = is_wp_error($wr) ? [] : cookie_names($wr);
    $template_results[$label] = ['uncached' => $med, 'warm' => $warm_t, 'batcache' => $bc, 'edge' => $edge, 'cookies' => $ckies, 'code' => $code];
    $status = $med > 1.5 ? 'BAD' : ($med > 0.6 ? 'WARN' : 'OK');
    $bc_short = $bc === '' ? 'none' : (stripos($bc, 'Hit') !== false ? 'HIT' : (stripos($bc, 'Set') !== false ? 'SET' : $bc));
    row('  ' . $label,
        sprintf('%s | uncached %s | warm %s | batcache %s | edge %s%s',
            $code, ms($med), $warm_t !== null ? ms($warm_t) : 'n/a', $bc_short, $edge ?: 'none',
            $ckies ? ' | sets cookies: ' . implode(', ', $ckies) : ''),
        $status);
}
note("Uncached = median of $samples cache-busted request(s). Warm = second normal request.");
$anon_cookie_names = array_values(array_unique($anon_cookie_names));
$slow_templates = array_filter($template_results, fn($r) => $r['uncached'] !== null && $r['uncached'] > 0.6);
$home_uncached  = $template_results['Homepage']['uncached'] ?? ($ttfb ?? null);

// ─────────────────────────────────────────────────────────────
// 8b. COOKIES
// ─────────────────────────────────────────────────────────────
section('8b. COOKIES');

// Part 1: cookies the SITE sets for an anonymous (logged-out) visitor. Any cookie
// on an anonymous response usually stops Batcache and the edge cache from caching
// that page, so this is the important check. Works in both WP-CLI and web mode.
heading('Cookies set for anonymous visitors (from the self-check requests):');
if ($anon_cookie_names) {
    foreach ($anon_cookie_names as $cn) {
        [$owner] = attribute_name($cn);
        row('  ' . $cn, "[$owner]", 'BAD');
    }
    note('Cookies on logged-out page views usually prevent page caching — find the plugin setting them and limit it to pages that need it');
} else {
    good('No cookies set for anonymous visitors');
}

// Part 2: cookies the browser sent with THIS request (web mode only — under
// WP-CLI there's no browser, so there are never any). Values are never shown:
// they can include login session tokens.
heading('Cookies sent by your browser with this request:');
if ($is_cli) {
    note('Not applicable under WP-CLI (no browser)');
} elseif (empty($_COOKIE)) {
    good('No cookies sent with this request');
} else {
    $all_cookies     = $_COOKIE;
    $wp_cookies      = [];
    $woo_cookies     = [];
    $other_cookies   = [];

    foreach ($all_cookies as $name => $value) {
        if (stripos($name, 'woocommerce_') === 0) {
            $woo_cookies[$name] = $value;
        } elseif (stripos($name, 'wp_') === 0 || stripos($name, 'wordpress_') === 0) {
            $wp_cookies[$name] = $value;
        } else {
            $other_cookies[$name] = $value;
        }
    }

    row('Total cookies present', count($all_cookies));
    $GLOBALS['out'][] = '';

    if ($wp_cookies) {
        bad('WordPress cookies present (' . count($wp_cookies) . ') — request will bypass page cache:');
        foreach ($wp_cookies as $name => $value) {
            $display = '(value hidden, ' . (is_scalar($value) ? strlen((string) $value) : 0) . ' chars)'; // never print values — may be login tokens
            row('  ' . $name, $display);
        }
        note('wp_/wordpress_ cookies are typically set on login. If seen on anonymous requests, a plugin may be misusing sessions.');
        $GLOBALS['out'][] = '';
    }

    if ($woo_cookies) {
        bad('WooCommerce cookies present (' . count($woo_cookies) . ') — request will bypass page cache:');
        foreach ($woo_cookies as $name => $value) {
            $display = '(value hidden, ' . (is_scalar($value) ? strlen((string) $value) : 0) . ' chars)'; // never print values — may be login tokens
            row('  ' . $name, $display);
        }
        note('woocommerce_ cookies on non-cart/checkout pages suggest session handling is too broad.');
        $GLOBALS['out'][] = '';
    }

    if ($other_cookies) {
        row('Other cookies (' . count($other_cookies) . ')', '');
        foreach ($other_cookies as $name => $value) {
            $display = '(value hidden, ' . (is_scalar($value) ? strlen((string) $value) : 0) . ' chars)'; // never print values — may be login tokens
            row('  ' . $name, $display);
        }
    }

    if ($wp_cookies || $woo_cookies) {
        $GLOBALS['out'][] = '';
        warn('Cache-breaking cookies detected. If this is an anonymous/logged-out request, investigate which plugin is setting these.');
    }
}


section('9. WP-CONFIG CONSTANTS');

$wp_config_checks = [
    'WP_CACHE'              => [true,  'Should be true for page caching'],
    'SAVEQUERIES'           => [false, 'Should be false in production'],
    'WP_DEBUG'              => [false, 'Should be false in production'],
    'WP_DEBUG_DISPLAY'      => [false, 'Should be false in production'],
    'EMPTY_TRASH_DAYS'      => [null,  'Consider setting (default 30)'],
    'WP_POST_REVISIONS'     => [null,  'Consider limiting (e.g. 5-10)'],
    'DISABLE_WP_CRON'       => [true,  'Consider using server cron instead'],
];

foreach ($wp_config_checks as $const => $info) {
    [$expected, $note_text] = $info;
    if (!defined($const)) {
        row($const, 'not defined', 'INFO');
    } else {
        $val = constant($const);
        $display = is_bool($val) ? ($val ? 'true' : 'false') : $val;
        $status = 'OK';
        if ($expected !== null && $val !== $expected) $status = 'WARN';
        row($const, $display, $status);
    }
    note($note_text);
}

// ─────────────────────────────────────────────────────────────
// 10. FILESYSTEM
// ─────────────────────────────────────────────────────────────
section('10. FILESYSTEM');

$wp_content = WP_CONTENT_DIR;
$upload_dir = wp_upload_dir()['basedir'] ?? null;

// wp-content total size
$site_size_raw = shell_exec("du -sh " . escapeshellarg($wp_content) . " 2>/dev/null");
$site_size = $site_size_raw ? trim(explode("\t", $site_size_raw)[0]) : 'unavailable';
row('wp-content total size', $site_size);

// uploads total size
if ($upload_dir && is_dir($upload_dir)) {
    $uploads_size_raw = shell_exec("du -sh " . escapeshellarg($upload_dir) . " 2>/dev/null");
    $uploads_size = $uploads_size_raw ? trim(explode("\t", $uploads_size_raw)[0]) : 'unavailable';
    row('uploads total size', $uploads_size);
}

// Top 10 directories within wp-content by size
heading('Top 10 directories in wp-content by size:');
$dir_sizes_raw = shell_exec("du -hsx " . escapeshellarg($wp_content) . "/* 2>/dev/null | sort -rh | head -n 10");
if ($dir_sizes_raw) {
    foreach (explode("\n", trim($dir_sizes_raw)) as $line) {
        if (!$line) continue;
        [$size, $path] = explode("\t", $line, 2);
        row('  ' . basename($path), trim($size));
    }
} else {
    $GLOBALS['out'][] = '  (unavailable — shell_exec may be disabled)';
}

// Writability checks
$GLOBALS['out'][] = '';
$write_paths = [
    'WP_CONTENT_DIR' => WP_CONTENT_DIR,
    'Uploads dir'    => $upload_dir ?? 'unknown',
];
foreach ($write_paths as $label => $path) {
    row($label . ' writable', is_writable($path) ? 'Yes' : 'No');
}

// Upload year folders (rough indicator of media library age/volume)
if ($upload_dir && is_dir($upload_dir)) {
    $years = glob($upload_dir . '/[0-9][0-9][0-9][0-9]', GLOB_ONLYDIR);
    row('Upload year folders', count($years ?: []));
}

// ── Media library checks ─────────────────────────────────────
heading('Media library:');

// Total media items
$total_media = $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'attachment'");
row('  Total media items', $total_media, (int)$total_media > 10000 ? 'WARN' : 'OK');

// Unattached media (post_parent = 0)
$unattached_media = $wpdb->get_var("
    SELECT COUNT(*) FROM {$wpdb->posts}
    WHERE post_type = 'attachment'
    AND post_status = 'inherit'
    AND post_parent = 0
");
row('  Unattached media items', $unattached_media,
    (int)$unattached_media > 1000 ? 'WARN' : ((int)$unattached_media > 100 ? 'INFO' : 'OK'));
if ((int)$unattached_media > 100) {
    note('Unattached media is not necessarily a problem, but large counts may indicate orphaned uploads');
}

// Large image files on disk (>2 MB) via find — walks the whole uploads folder,
// so it's skipped in quick mode
if ($opt_quick) {
    row('  Images >2 MB on disk', 'skipped (quick mode)', 'INFO');
} elseif ($upload_dir && is_dir($upload_dir)) {
    $large_files_raw = shell_exec("find " . escapeshellarg($upload_dir) . " -type f \\( -iname '*.jpg' -o -iname '*.jpeg' -o -iname '*.png' -o -iname '*.gif' -o -iname '*.webp' \\) -size +2M 2>/dev/null | wc -l");
    $large_file_count = $large_files_raw ? (int)trim($large_files_raw) : null;
    if ($large_file_count !== null) {
        row('  Images >2 MB on disk', $large_file_count,
            $large_file_count > 50 ? 'WARN' : ($large_file_count > 20 ? 'INFO' : 'OK'));
        if ($large_file_count > 0) {
            // Show up to 5 examples, largest first
            $large_examples_raw = shell_exec("find " . escapeshellarg($upload_dir) . " -type f \\( -iname '*.jpg' -o -iname '*.jpeg' -o -iname '*.png' -o -iname '*.gif' -o -iname '*.webp' \\) -size +2M -printf '%s\t%p\n' 2>/dev/null | sort -rn | head -5");
            if ($large_examples_raw) {
                heading('Largest images on disk:');
                foreach (explode("\n", trim($large_examples_raw)) as $line) {
                    if (!$line) continue;
                    [$size_bytes, $fpath] = explode("\t", $line, 2);
                    $rel = ltrim(str_replace($upload_dir, '', $fpath), '/');
                    row('    ' . substr($rel, 0, 55), bytes((int)$size_bytes));
                }
            }
        }
    } else {
        row('  Images >2 MB on disk', 'unavailable (find/shell_exec disabled)', 'INFO');
    }
}

// ── Media pipeline ───────────────────────────────────────────
// Every image upload is saved once per registered image size, so lots of sizes
// multiply disk usage and upload processing time. Modern formats (WebP/AVIF)
// are much smaller than JPEG/PNG if the server's image library supports them.
heading('Media pipeline:');
$image_sizes = function_exists('wp_get_registered_image_subsizes') ? wp_get_registered_image_subsizes() : [];
$image_size_count = count($image_sizes);
row('  Registered image sizes', $image_size_count, $image_size_count > 12 ? 'WARN' : 'OK');
if ($image_size_count > 12) {
    note('Each upload creates ' . ($image_size_count + 1) . ' files — unused sizes from themes/plugins can be removed');
}
if (function_exists('_wp_image_editor_choose')) {
    // Private core function, but stable for many years — tells us Imagick vs GD
    $editor = _wp_image_editor_choose();
    row('  Image editor library', $editor ? str_replace('WP_Image_Editor_', '', $editor) : 'none available', $editor ? 'OK' : 'WARN');
}
foreach (['image/webp' => 'WebP', 'image/avif' => 'AVIF'] as $mime => $fmt) {
    $supported = wp_image_editor_supports(['mime_type' => $mime]);
    row("  $fmt support", $supported ? 'Yes' : 'No', $supported ? 'OK' : 'INFO');
}
// Big-image threshold: since WP 5.3, uploads larger than 2560px are scaled down.
// A plugin/theme returning false here disables that, keeping huge originals.
$big_threshold = apply_filters('big_image_size_threshold', 2560, [0, 0], '', 0);
row('  Big image threshold', $big_threshold ? $big_threshold . 'px' : 'disabled', $big_threshold ? 'OK' : 'WARN');
if (!$big_threshold) note('Full-size originals are kept unscaled — large uploads will be served at full size');

// ── Error log checks ─────────────────────────────────────────
heading('Error logs:');

// WP debug.log
$debug_log = WP_CONTENT_DIR . '/debug.log';
if (file_exists($debug_log)) {
    $debug_size = filesize($debug_log);
    row('  debug.log size', bytes($debug_size),
        $debug_size > 5242880 ? 'WARN' : ($debug_size > 524288 ? 'INFO' : 'OK'));
    if ($debug_size > 5242880) {
        note('debug.log is large — rotate or clear it, and ensure WP_DEBUG_LOG is off in production');
    }
} else {
    row('  debug.log', 'not found', 'INFO');
    note('Absence is normal when WP_DEBUG_LOG is off');
}

// PHP error log
$php_error_log = ini_get('error_log');
if ($php_error_log && file_exists($php_error_log)) {
    $php_log_size = filesize($php_error_log);
    row('  PHP error_log size', bytes($php_log_size),
        $php_log_size > 10485760 ? 'WARN' : ($php_log_size > 1048576 ? 'INFO' : 'OK'));
} elseif ($php_error_log) {
    row('  PHP error_log', 'configured but not found: ' . basename($php_error_log), 'INFO');
} else {
    row('  PHP error_log', 'not configured', 'INFO');
    note('Absence is normal on managed hosting where logs are handled at server level');
}

// ─────────────────────────────────────────────────────────────
// 11. WORDPRESS SITE HEALTH
// ─────────────────────────────────────────────────────────────
section('11. WORDPRESS SITE HEALTH');
array_pop($GLOBALS['out']); // section() adds a trailing blank; heading() adds its own, so remove one

// ── Post & page counts ───────────────────────────────────────
$post_types = get_post_types(['public' => true], 'objects');
heading('Published content counts:');
$total_published_content = 0;
foreach ($post_types as $pt) {
    $counts = wp_count_posts($pt->name);
    $published = (int)($counts->publish ?? 0);
    if ($published === 0) continue; // skip empty post types
    if ($pt->name !== 'attachment') $total_published_content += $published;
    $flag = ($published > 5000 && !in_array($pt->name, ['post', 'page', 'attachment']))
        ? 'WARN' : 'OK';
    row('  ' . $pt->label . ' (' . $pt->name . ')', number_format($published) . ' published', $flag);
    // Show other statuses if notable
    foreach (['draft', 'pending', 'future', 'trash'] as $status) {
        $cnt = (int)($counts->$status ?? 0);
        if ($cnt > 100) {
            row('    → ' . $status, number_format($cnt), 'INFO');
        }
    }
}

// ── Users by role ────────────────────────────────────────────
heading('Users by role:');
global $wp_roles;
if (!isset($wp_roles)) {
    $wp_roles = new WP_Roles();
}
$total_users = 0;
foreach (array_keys($wp_roles->roles) as $role) {
    $count = $wpdb->get_var($wpdb->prepare("
        SELECT COUNT(*) FROM {$wpdb->users} u
        INNER JOIN {$wpdb->usermeta} um ON u.ID = um.user_id
        WHERE um.meta_key = %s
        AND um.meta_value LIKE %s
    ", $wpdb->prefix . 'capabilities', '%"' . $role . '"%'));
    if ((int)$count === 0) continue;
    $flag = ($role === 'subscriber' && (int)$count > 10000) ? 'WARN' : 'OK';
    row('  ' . $role, number_format((int)$count), $flag);
    $total_users += (int)$count;
}
row('  Total (approx)', number_format($total_users));
if ($total_users > 10000) {
    note('Large user bases can slow admin queries; ensure proper indexing');
}

// ── Active theme details ─────────────────────────────────────
$theme = wp_get_theme();
$parent = $theme->parent();
heading('Active theme:');
// Fetch theme update transient once — keyed by stylesheet (directory name)
$theme_updates = get_site_transient('update_themes');
$theme_stylesheet  = $theme->get_stylesheet();   // child theme dir
$parent_stylesheet = $parent ? $parent->get_stylesheet() : null; // parent dir

$theme_new_ver  = $theme_updates->response[$theme_stylesheet]['new_version']  ?? null;
$parent_new_ver = $parent_stylesheet
    ? ($theme_updates->response[$parent_stylesheet]['new_version'] ?? null)
    : null;

row('  Theme name',    $theme->get('Name'));
$theme_ver_display = $theme->get('Version');
if ($theme_new_ver) {
    $theme_ver_display .= " (update available: $theme_new_ver)";
}
row('  Theme version', $theme_ver_display, $theme_new_ver ? 'WARN' : 'OK');

row('  Is child theme', $parent ? 'Yes (parent: ' . $parent->get('Name') . ')' : 'No');
if ($parent) {
    $parent_ver_display = $parent->get('Version');
    if ($parent_new_ver) {
        $parent_ver_display .= " (update available: $parent_new_ver)";
    }
    row('  Parent theme version', $parent_ver_display, $parent_new_ver ? 'WARN' : 'OK');
}

// Flag known resource-heavy themes
$heavy_themes = ['Divi', 'Avada', 'BeTheme', 'Enfold', 'X', 'Jupiter', 'Bridge', 'TheGem'];
$theme_name = $theme->get('Name');
$parent_name = $parent ? $parent->get('Name') : '';
foreach ($heavy_themes as $ht) {
    if (stripos($theme_name, $ht) !== false || stripos($parent_name, $ht) !== false) {
        warn("  '$ht' is a known resource-heavy theme — ensure adequate caching");
        break;
    }
}

// Count template/PHP files in theme
$theme_dir = $theme->get_stylesheet_directory();
$theme_php_files = glob($theme_dir . '/*.php');
$theme_file_count = $theme_php_files ? count($theme_php_files) : 0;
row('  Theme PHP files (root)', $theme_file_count);

// ── Orphaned term relationships ──────────────────────────────
$GLOBALS['out'][] = '';
$orphaned_terms = $wpdb->get_var("
    SELECT COUNT(*) FROM {$wpdb->term_relationships} tr
    LEFT JOIN {$wpdb->posts} p ON p.ID = tr.object_id
    WHERE p.ID IS NULL
");
row('Orphaned term relationships', $orphaned_terms,
    (int)$orphaned_terms > 500 ? 'WARN' : ((int)$orphaned_terms > 0 ? 'INFO' : 'OK'));

// ── Multisite-specific ───────────────────────────────────────
if (is_multisite()) {
    heading('Multisite:');
    $site_count = get_sites(['count' => true]);
    row('  Network sites', $site_count, (int)$site_count > 100 ? 'INFO' : 'OK');
    $blog_table = $wpdb->blogs;
    $archived   = $wpdb->get_var("SELECT COUNT(*) FROM $blog_table WHERE archived = '1'");
    $deleted    = $wpdb->get_var("SELECT COUNT(*) FROM $blog_table WHERE deleted = '1'");
    row('  Archived sites', $archived);
    row('  Deleted sites',  $deleted);
}

// ─────────────────────────────────────────────────────────────
// 12. WOOCOMMERCE (only if WooCommerce is active)
// ─────────────────────────────────────────────────────────────
section('12. WOOCOMMERCE');
if (!class_exists('WooCommerce')) {
    note('WooCommerce not detected — section skipped');
} else {

    // WC version — check update_plugins transient for available update
    $wc_current_ver = defined('WC_VERSION') ? WC_VERSION : (WC()->version ?? 'unknown');
    $wc_new_ver = $update_transient->response['woocommerce/woocommerce.php']->new_version ?? null;
    $wc_ver_display = $wc_current_ver;
    if ($wc_new_ver && version_compare($wc_current_ver, $wc_new_ver, '<')) {
        $wc_ver_display .= " (update available: $wc_new_ver)";
    }
    row('WooCommerce version', $wc_ver_display, ($wc_new_ver && version_compare($wc_current_ver, $wc_new_ver, '<')) ? 'WARN' : 'OK');

    // ── HPOS (High-Performance Order Storage) ───────────────
    $hpos_enabled = get_option('woocommerce_feature_hpos_enabled') === 'yes'
        || (function_exists('wc_get_container') && class_exists('\Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController'));
    // More reliable: check the feature flag option
    $hpos_option = get_option('woocommerce_custom_orders_table_enabled', 'no');
    row('HPOS (Custom Orders Table)', $hpos_option === 'yes' ? 'Enabled' : 'Disabled (legacy post table)',
        $hpos_option === 'yes' ? 'OK' : 'INFO');

    // ── Product counts ───────────────────────────────────────
    $product_counts = wp_count_posts('product');
    $published_products = (int)($product_counts->publish ?? 0);
    row('Published products', number_format($published_products),
        $published_products > 10000 ? 'WARN' : 'OK');
    if ($published_products > 10000) {
        note('Large product catalogs may benefit from dedicated query optimisation and object caching');
    }

    // ── Order counts by status ───────────────────────────────
    heading('Order counts by status:');
    $total_order_count = 0;
    if ($hpos_option === 'yes') {
        // HPOS: orders are in wc_orders table
        $orders_table = $wpdb->prefix . 'wc_orders';
        $order_statuses = $wpdb->get_results("
            SELECT status, COUNT(*) AS cnt
            FROM `$orders_table`
            WHERE type = 'shop_order'
            GROUP BY status
            ORDER BY cnt DESC
        ");
        if ($order_statuses) {
            foreach ($order_statuses as $s) {
                $total_order_count += (int)$s->cnt;
                row('  ' . $s->status, number_format((int)$s->cnt),
                    in_array($s->status, ['wc-on-hold', 'wc-pending']) && (int)$s->cnt > 100 ? 'WARN' : 'OK');
            }
        }
    } else {
        // Legacy: orders in wp_posts
        $wc_statuses = ['wc-pending', 'wc-processing', 'wc-on-hold', 'wc-completed', 'wc-cancelled', 'wc-refunded', 'wc-failed'];
        foreach ($wc_statuses as $status) {
            $cnt = $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'shop_order' AND post_status = %s",
                $status
            ));
            if ((int)$cnt === 0) continue;
            $total_order_count += (int)$cnt;
            $flag = in_array($status, ['wc-on-hold', 'wc-pending']) && (int)$cnt > 100 ? 'WARN' : 'OK';
            row('  ' . $status, number_format((int)$cnt), $flag);
        }
    }

    // ── Sessions table ───────────────────────────────────────
    $GLOBALS['out'][] = '';
    $sessions_table = $wpdb->prefix . 'woocommerce_sessions';
    $sessions_exists = $wpdb->get_var("SHOW TABLES LIKE '$sessions_table'") === $sessions_table;
    if ($sessions_exists) {
        $sess_count = $wpdb->get_var("SELECT COUNT(*) FROM `$sessions_table`");
        $sess_table_info = $wpdb->get_row("SHOW TABLE STATUS LIKE '$sessions_table'");
        $sess_size = $sess_table_info ? (int)$sess_table_info->Data_length + (int)$sess_table_info->Index_length : 0;
        row('WC sessions (total)', number_format((int)$sess_count),
            (int)$sess_count > 10000 ? 'WARN' : 'OK');
        row('WC sessions table size', bytes($sess_size));

        // Abandoned sessions (session_expiry in the past = expired, or > 24h old)
        $abandoned = $wpdb->get_var("
            SELECT COUNT(*) FROM `$sessions_table`
            WHERE session_expiry < UNIX_TIMESTAMP()
        ");
        row('WC expired sessions', number_format((int)$abandoned),
            (int)$abandoned > 1000 ? 'WARN' : ((int)$abandoned > 0 ? 'INFO' : 'OK'));
        if ((int)$abandoned > 1000) {
            note('Expired sessions bloat the DB — run: wp wc session delete --all or use WooCommerce built-in cleanup');
        }
    } else {
        row('WC sessions table', 'not found', 'INFO');
    }

    // ── Active payment gateways ──────────────────────────────
    $gateways_raw = get_option('woocommerce_gateway_order', []);
    // Get enabled gateways more reliably from individual gateway options
    $enabled_gateways = [];
    if (function_exists('WC')) {
        $available_gateways = WC()->payment_gateways ? WC()->payment_gateways->get_available_payment_gateways() : [];
        foreach ($available_gateways as $gw_id => $gw) {
            $enabled_gateways[] = $gw->get_title() . ' (' . $gw_id . ')';
        }
    }
    if ($enabled_gateways) {
        heading('Active payment gateways:');
        foreach ($enabled_gateways as $gw) {
            item("    $gw");
        }
    } else {
        row('Active payment gateways', 'none detected', 'WARN');
    }

    // ── WooCommerce cron jobs ────────────────────────────────
    $GLOBALS['out'][] = '';
    $wc_cron_jobs = [];
    $overdue_wc_cron = 0;
    if (is_array($cron_jobs)) {
        foreach ($cron_jobs as $timestamp => $hooks) {
            foreach ($hooks as $hook_name => $events) {
                if (str_starts_with($hook_name, 'woocommerce_') || str_starts_with($hook_name, 'wc_')) {
                    $wc_cron_jobs[$hook_name] = ($wc_cron_jobs[$hook_name] ?? 0) + count($events);
                    if ($timestamp < $now) $overdue_wc_cron++;
                }
            }
        }
    }
    row('WC cron hook types', count($wc_cron_jobs));
    row('WC overdue cron events', $overdue_wc_cron, $overdue_wc_cron > 5 ? 'WARN' : 'OK');
    if ($wc_cron_jobs) {
        arsort($wc_cron_jobs);
        heading('WooCommerce cron hooks:');
        foreach (array_slice($wc_cron_jobs, 0, 15, true) as $hook => $count) {
            item(sprintf("    %-55s %d instance(s)", substr($hook, 0, 55), $count));
        }
    }
}

// ─────────────────────────────────────────────────────────────
// 13. OUTBOUND HTTP HEALTH
// ─────────────────────────────────────────────────────────────
section('13. OUTBOUND HTTP');

// Check common endpoints WP uses
$endpoints = [
    'api.wordpress.org'   => 'https://api.wordpress.org/core/version-check/1.7/',
    'downloads.wordpress.org' => 'https://downloads.wordpress.org/',
];

foreach ($endpoints as $label => $url) {
    $t = microtime(true);
    $r = wp_remote_head($url, ['timeout' => 5, 'sslverify' => false]);
    $elapsed = microtime(true) - $t;
    $code = is_wp_error($r) ? $r->get_error_message() : wp_remote_retrieve_response_code($r);
    row($label, "$code in " . ms($elapsed), is_int($code) && $code < 400 ? 'OK' : 'WARN');
}

// Check if site can do loopback
$loopback = wp_remote_get(admin_url('admin-ajax.php'), [
    'timeout'   => 5,
    'sslverify' => false,
    'body'      => ['action' => 'heartbeat'],
]);
$lb_ok = !is_wp_error($loopback) && wp_remote_retrieve_response_code($loopback) < 500;
row('Loopback (admin-ajax)', $lb_ok ? 'OK' : (is_wp_error($loopback) ? $loopback->get_error_message() : 'Failed'),
    $lb_ok ? 'OK' : 'WARN');


// ─────────────────────────────────────────────────────────────
// 14. USER OPCACHE ASSESSMENT
// ─────────────────────────────────────────────────────────────
// User OPcache keeps the site's compiled PHP code in memory so it doesn't have
// to be recompiled on every uncached request. It helps most on sites that load
// a lot of PHP code. It is currently only available on Premium sites.
// This script does NOT check whether it's already enabled — it only looks for
// signs that the site would benefit, and reminds you to verify first.
section('14. USER OPCACHE ASSESSMENT');

$has_builder = !empty(array_filter($found_perf_plugins, fn($p) => $p[1] === 'builder'));
$opc_signals = []; // human-readable reasons the site would benefit
if ($site_files >= 600)               $opc_signals[] = number_format($site_files) . ' PHP files loaded at boot';
if (count($active_plugins) >= 30)     $opc_signals[] = count($active_plugins) . ' active plugins';
if ($has_builder)                     $opc_signals[] = 'page builder active';
if (class_exists('WooCommerce'))      $opc_signals[] = 'WooCommerce active';
if ($home_uncached !== null && $home_uncached >= 0.6) $opc_signals[] = 'uncached homepage takes ' . ms($home_uncached);
if ($total_callbacks >= 5000)         $opc_signals[] = number_format($total_callbacks) . ' hook callbacks';

// Recommend with 2+ signals, or on its own if the code footprint is very large
$user_opcache_recommended = count($opc_signals) >= 2 || $site_files >= 1000;
$user_opcache_strength    = count($opc_signals) >= 3 ? 'strong' : 'moderate';

if ($user_opcache_recommended) {
    row('User OPcache', "worth considering ($user_opcache_strength case)", 'WARN');
    foreach ($opc_signals as $s) note($s);
} else {
    row('User OPcache', 'not a priority for this site', 'OK');
    note('Not enough PHP code being loaded for User OPcache to make a noticeable difference'
        . ($opc_signals ? ' (signals: ' . implode(', ', $opc_signals) . ')' : ''));
}
note('User OPcache is currently only available on Premium sites.');
if ($user_opcache_recommended) {
    note('This script does not check whether User OPcache is enabled — verify that it isn\'t already on before recommending it.');
}

// ─────────────────────────────────────────────────────────────
// SUMMARY
// ─────────────────────────────────────────────────────────────
section('SUMMARY & RECOMMENDATIONS');

// Each issue is added with add_issue(impact, internal text, customer wording).
//   high   — directly hurts speed for visitors or risks the site's health
//   medium — noticeable overhead or a growing problem
//   low    — housekeeping / good practice
// Customer wording is written so it can be pasted to a customer as-is.

// ── Page caching ─────────────────────────────────────────────
// Batcache: use the warm (2nd) request header for the most reliable signal
$batcache_hit   = $x_nananana2 !== null && stripos($x_nananana2, 'Batcache-Hit') !== false;
$batcache_set   = ($x_nananana !== null && stripos($x_nananana, 'Batcache-Set') !== false)
               || ($x_nananana2 !== null && stripos($x_nananana2, 'Batcache-Set') !== false);
$batcache_seen  = $x_nananana !== null || $x_nananana2 !== null;
if (!$batcache_hit && !$batcache_set && !$batcache_seen && $is_batcache)
    add_issue('high', 'Batcache drop-in is present but x-nananana header was absent — Batcache may be bypassed',
        'Your pages don\'t appear to be served from our page cache, so every visit is being built from scratch. We\'d like to look into what is bypassing the cache.');
elseif (!$batcache_hit && $batcache_set)
    add_issue('medium', 'Batcache SET on warm request — cache was written but a HIT was not confirmed');
elseif (!$batcache_seen && !$is_batcache)
    add_issue('high', 'No Batcache drop-in detected and x-nananana absent — page caching is likely not active',
        'Page caching doesn\'t appear to be active on your site, which means every visit is built from scratch. Enabling it is usually the single biggest speed improvement available.');
if ($is_batcache && !$bc_customised)
    add_issue('low', 'Batcache cache lifetime not extended — add customisations to wp-config.php (max_age=86400, seconds=0, times=1)',
        'We can extend how long pages stay in the page cache, so more visitors get a fast cached page instead of waiting for it to be rebuilt.');

// Edge cache (x-ac)
$edge_hit    = ($x_ac2 !== null && stripos($x_ac2, 'HIT') !== false)
            || ($x_ac !== null && stripos($x_ac, 'HIT') !== false);
$edge_bypass = ($x_ac !== null && stripos($x_ac, 'BYPASS') !== false)
            || ($x_ac2 !== null && stripos($x_ac2, 'BYPASS') !== false);
$edge_miss   = !$edge_hit && !$edge_bypass
            && (($x_ac !== null && stripos($x_ac, 'MISS') !== false)
                || ($x_ac2 !== null && stripos($x_ac2, 'MISS') !== false));
if ($edge_bypass)
    add_issue('high', 'Edge cache BYPASS (x-ac) — caching is being skipped; investigate cache-busting cookies or headers',
        'Our edge cache is being bypassed for your pages, so visitors aren\'t getting the fastest possible response. This is usually caused by a plugin setting cookies or headers that disable caching.');
elseif ($edge_miss)
    add_issue('medium', 'Edge cache MISS on warm request (x-ac) — page may not be caching at the edge');
elseif ($x_ac === null && $x_ac2 === null)
    add_issue('medium', 'x-ac header absent — ensure edge cache is enabled',
        'The edge cache doesn\'t appear to be enabled for your site. Turning it on serves cached pages from a location closer to your visitors.');

if ($anon_cookie_names)
    add_issue('high', 'Cookies set for anonymous visitors (' . implode(', ', $anon_cookie_names) . ') — these usually prevent page caching',
        'Your site sets cookies (' . implode(', ', $anon_cookie_names) . ') for visitors who aren\'t logged in. This usually stops pages from being cached, so each visit is slower. The plugin setting them can normally be configured to only do so where needed (for example, on the basket or checkout).');

// ── Response times ───────────────────────────────────────────
if ($slow_templates) {
    $slow_list = implode(', ', array_map(fn($l, $r) => "$l " . ms($r['uncached']), array_keys($slow_templates), $slow_templates));
    $worst = max(array_map(fn($r) => $r['uncached'], $slow_templates));
    add_issue($worst > 1.5 ? 'high' : 'medium', "Slow uncached response times: $slow_list",
        'Some of your pages take a long time to generate when they aren\'t already cached (' . $slow_list . '). Every visitor who isn\'t served from cache — including logged-in users and shoppers — waits that long before the page starts loading. Reducing plugin load and database bloat (see below) will bring this down.');
}

// ── User OPcache ─────────────────────────────────────────────
if ($user_opcache_recommended)
    add_issue('medium', 'Consider User OPcache (Premium sites only) — ' . implode(', ', $opc_signals) . '. Verify whether it is already enabled before recommending.',
        'Your site loads a large amount of PHP code on every uncached page view (' . implode(', ', $opc_signals) . '). User OPcache keeps that code compiled in memory between requests, which can noticeably reduce the time your server spends building each page. Please note that User OPcache is currently only available on Premium sites.');

// ── Database ─────────────────────────────────────────────────
if ($alloptions_risk === 'BAD')
    add_issue('high', 'alloptions is ' . bytes($alloptions_bytes) . ' — too big for Memcached (~1 MB limit); every request reloads options from the DB',
        'Your site\'s settings that load on every page (' . bytes($alloptions_bytes) . ') have grown too large to fit in the object cache, so they\'re read from the database on every single request. Cleaning these up should give a noticeable speed improvement'
        . ($top_autoload_owner ? ' — the largest share comes from ' . $top_autoload_owner . '.' : '.'));
elseif ($alloptions_risk === 'WARN')
    add_issue('medium', 'alloptions is ' . bytes($alloptions_bytes) . ' — approaching the Memcached 1 MB item limit');
if ($autoload_kb > 200)
    add_issue($autoload_kb > 800 ? 'high' : 'medium',
        "Autoloaded options are large ({$autoload_kb} KB)" . ($top_autoload_owner ? " — largest source: $top_autoload_owner" : '') . ' — see breakdown in section 2',
        "Your site loads {$autoload_kb} KB of settings on every page view" . ($top_autoload_owner ? ", much of it from $top_autoload_owner" : '') . '. Reducing this — often by clearing out data left by old plugins — speeds up every request.');
// Multisite: other sites in the network with large autoloaded options
if ($ms_autoload_bad)
    add_issue('high', count($ms_autoload_bad) . ' site(s) in the network have over 800 KB of autoloaded options: '
        . implode(', ', array_slice($ms_autoload_bad, 0, 5)) . ' — see network table in section 2',
        'Some sites in your network load a very large amount of settings on every page view, close to or over the limit our object cache can store. Those sites will be slower until the data is reduced — often by clearing out settings left behind by old plugins.');
if ($ms_autoload_warn)
    add_issue('medium', count($ms_autoload_warn) . ' site(s) in the network have over 200 KB of autoloaded options: '
        . implode(', ', array_slice($ms_autoload_warn, 0, 5)));
if ($huge_autoloads)
    add_issue('medium', count($huge_autoloads) . ' individual autoloaded option(s) over 100 KB: '
        . implode(', ', array_map(fn($r) => $r->option_name, array_slice($huge_autoloads, 0, 5))));
if ((int)$expired_transients > 100)
    add_issue('low', "Many expired transients ({$expired_transients}) — run WP-CLI: wp transient delete --expired"
        . (is_multisite() && $expired_site > 0 ? ' (and add --network for the network-wide site transients)' : ''));
if ((int)$revision_count > 500)
    add_issue('low', "High revision count ({$revision_count}) — set WP_POST_REVISIONS in wp-config.php",
        'Your database is storing ' . number_format((int) $revision_count) . ' old copies of posts and pages. Limiting how many revisions are kept will keep the database lean.');
// Recommend limiting revisions if a page builder is active or total content is high
$high_content_count = ($total_published_content ?? 0) >= 500;
if (!defined('WP_POST_REVISIONS') || WP_POST_REVISIONS === true || (is_int(WP_POST_REVISIONS) && WP_POST_REVISIONS > 10)) {
    if ($has_builder || $high_content_count) {
        $rev_reasons = [];
        if ($has_builder)        $rev_reasons[] = 'page builder detected';
        if ($high_content_count) $rev_reasons[] = number_format($total_published_content) . ' published posts/pages';
        add_issue('low', 'Consider setting WP_POST_REVISIONS to 5–10 (' . implode(', ', $rev_reasons) . ') — revisions can accumulate quickly and bloat the database');
    }
}
if ((int)$spam_comments > 500)
    add_issue('low', 'High spam comment count — empty spam from Dashboard > Comments');
if ($postmeta_by_owner && $top_postmeta_owner && reset($postmeta_by_owner) > 104857600)
    add_issue('medium', "$top_postmeta_owner accounts for " . bytes(reset($postmeta_by_owner)) . ' of postmeta',
        "$top_postmeta_owner stores " . bytes(reset($postmeta_by_owner)) . ' of data against your posts and pages. It\'s worth checking that plugin\'s settings for options to clean up old data.');
if (isset($orphaned_postmeta) && (int)$orphaned_postmeta > 1000)
    add_issue('low', "Large orphaned postmeta count ({$orphaned_postmeta} rows) — safe to clean up");
if (isset($orphaned_usermeta) && (int)$orphaned_usermeta > 500)
    add_issue('low', "Orphaned usermeta rows ({$orphaned_usermeta}) — may indicate plugin cleanup issues");
if (isset($orphaned_terms) && (int)$orphaned_terms > 500)
    add_issue('low', "Orphaned term relationships ({$orphaned_terms}) — run wp term recount");
if (isset($fragmented) && count($fragmented) > 0)
    add_issue('low', count($fragmented) . ' fragmented table(s) detected — consider OPTIMIZE TABLE');
if (isset($index_issues) && $index_issues > 0)
    add_issue('medium', "$index_issues missing core table index(es) detected");
if ($myisam_tables)
    add_issue('medium', count($myisam_tables) . ' MyISAM table(s) — convert to InnoDB (ALTER TABLE … ENGINE=InnoDB)',
        'Some of your database tables use an older storage format (MyISAM) that locks the whole table whenever it\'s written to. Converting them to InnoDB avoids slow-downs when the site is busy.');
if (count($charset_counts) > 1)
    add_issue('low', 'Mixed table character sets (' . implode(', ', array_keys($charset_counts)) . ') — standardise on utf8mb4');
if ($leftover_tables) {
    $lt_bytes = array_sum(array_column($leftover_tables, 'bytes'));
    add_issue('low', 'Tables from inactive/removed plugins: ' . implode(', ', array_keys($leftover_tables)) . ' (' . bytes($lt_bytes) . ')',
        'Your database still contains ' . bytes($lt_bytes) . ' of tables from plugins that are no longer active (' . implode(', ', array_keys($leftover_tables)) . '). Once you\'ve confirmed they\'re no longer needed, removing them makes backups faster and smaller.');
}
if ($big_log_tables)
    add_issue('medium', 'Large log tables: ' . implode(', ', array_map(fn($n, $s) => "$n (" . bytes($s) . ')', array_keys($big_log_tables), $big_log_tables)),
        'Some plugins are keeping large logs in your database (' . bytes(array_sum($big_log_tables)) . ' in total). Reducing the log retention in those plugins\' settings will shrink the database and speed up backups.');

// ── Cron & Action Scheduler ──────────────────────────────────
if (!(defined('DISABLE_WP_CRON') && DISABLE_WP_CRON))
    add_issue('low', 'WP-Cron runs on HTTP requests — consider DISABLE_WP_CRON with server cron');
if (isset($fast_hooks) && count($fast_hooks) > 0)
    add_issue('low', count($fast_hooks) . ' cron hook(s) running more often than every 5 min');
if ($cron_lag > 3600)
    add_issue('medium', 'Oldest overdue cron event is ' . round($cron_lag / 3600, 1) . ' hours late — cron isn\'t running regularly',
        'Scheduled tasks on your site (such as publishing scheduled posts, sending emails and clean-up jobs) are running late. We\'d recommend checking how scheduled tasks are being triggered.');
if ($cron_option_bytes > 204800)
    add_issue($cron_option_bytes > 1048576 ? 'high' : 'medium', "The 'cron' option is " . bytes($cron_option_bytes) . ' — loaded on every request');
if ($cron_duplicates)
    add_issue('medium', array_sum($cron_duplicates) . ' duplicated recurring cron event(s): ' . implode(', ', array_slice(array_keys($cron_duplicates), 0, 5)),
        'Some scheduled tasks have been scheduled several times over, so the same work is being repeated. This is usually a plugin bug and the duplicates can be cleared safely.');
if (count($cron_orphans) >= 5)
    add_issue('low', count($cron_orphans) . ' scheduled cron hook(s) with no callback (possibly from removed plugins) — review section 6');
if ($as_exists) {
    if ($as_past_due > 100)
        add_issue($as_past_due > 1000 ? 'high' : 'medium', number_format($as_past_due) . ' Action Scheduler actions are over an hour past due',
            'Your site has a backlog of ' . number_format($as_past_due) . ' background tasks that should already have run. A backlog like this adds load to the server and can delay things like order emails and stock updates.');
    if (($as_counts['failed'] ?? 0) > 1000)
        add_issue('medium', number_format($as_counts['failed']) . ' failed Action Scheduler actions — see top hooks in section 6b');
    if (($as_counts['complete'] ?? 0) > 100000 || ($as_oldest_complete_days ?? 0) > 45)
        add_issue('medium', 'Action Scheduler is retaining ' . number_format($as_counts['complete'] ?? 0) . ' completed actions (' . bytes($as_size) . ') — the clean-up task is not keeping up',
            'Your site is keeping a large history of completed background tasks (' . bytes($as_size) . '). Clearing this out reduces database size and speeds up the admin area.');
}

// ── Plugins, themes & core ───────────────────────────────────
if ($wporg_closed)
    add_issue('high', 'Active plugin(s) closed on wordpress.org: ' . implode(', ', array_keys($wporg_closed)),
        'The following plugins have been removed from the WordPress.org plugin directory: ' . implode(', ', array_keys($wporg_closed)) . '. Plugins are often closed because of unfixed security issues, so we\'d recommend replacing them.');
if ($wporg_stale)
    add_issue('medium', 'Active plugin(s) not updated in 2+ years: ' . implode(', ', array_keys($wporg_stale)),
        'These plugins haven\'t been updated by their developers in over two years: ' . implode(', ', array_keys($wporg_stale)) . '. They may no longer be maintained, which can cause compatibility, performance and security problems over time.');
if ($heaviest_plugin && $heaviest_plugin[1] > 150)
    add_issue('low', "Heaviest plugin by code loaded: {$heaviest_plugin[0]} ({$heaviest_plugin[1]} PHP files at boot)");
if (defined('WP_DEBUG') && WP_DEBUG)
    add_issue('medium', 'WP_DEBUG is ON in production');
if (isset($php_minimum) && $php_minimum && version_compare(PHP_VERSION, $php_minimum, '<'))
    add_issue('high', 'PHP ' . PHP_VERSION . " is below WordPress minimum ($php_minimum) — upgrade urgently");
elseif (isset($php_recommended) && $php_recommended && version_compare(PHP_VERSION, $php_recommended, '<'))
    add_issue('medium', 'PHP ' . PHP_VERSION . " is below WordPress recommended version ($php_recommended)");
if (isset($wp_latest_ver) && $wp_latest_ver && version_compare($wp_current_ver, $wp_latest_ver, '<'))
    add_issue('medium', "WordPress is outdated ($wp_current_ver → $wp_latest_ver)",
        "Your site is running WordPress $wp_current_ver; the latest version is $wp_latest_ver. Updating brings performance and security improvements.");
if (isset($theme_new_ver) && $theme_new_ver)
    add_issue('low', "Active theme \"" . $theme->get('Name') . "\" has an update available (→ $theme_new_ver)");
if (isset($parent_new_ver) && $parent_new_ver)
    add_issue('low', "Parent theme \"" . $parent->get('Name') . "\" has an update available (→ $parent_new_ver)");
if ($plugins_needing_update > 0)
    add_issue('low', "$plugins_needing_update plugin(s) have updates available — see section 4");
if (isset($wc_new_ver) && $wc_new_ver && isset($wc_current_ver) && version_compare($wc_current_ver, $wc_new_ver, '<'))
    add_issue('medium', "WooCommerce is outdated ($wc_current_ver → $wc_new_ver)");
if (isset($hpos_option) && $hpos_option !== 'yes' && isset($total_order_count) && $total_order_count >= 500)
    add_issue('medium', "HPOS (High-Performance Order Storage) is not enabled — with " . number_format($total_order_count) . " orders, enabling it will improve order query performance (WooCommerce → Settings → Advanced → Features)",
        'WooCommerce\'s High-Performance Order Storage isn\'t enabled. With ' . number_format($total_order_count) . ' orders, switching it on (WooCommerce → Settings → Advanced → Features) will make order searches and the orders screen noticeably faster.');

// ── Queries & hooks (section 5) ──────────────────────────────
if ($diag_boot_queries > 100)
    add_issue('medium', "$diag_boot_queries database queries while WordPress loads — something is bypassing the object cache or querying on every load",
        'Your site runs an unusually high number of database queries every time WordPress starts up, before any page content is built. Reducing these (usually by finding the plugin responsible) will speed up every uncached page view.');
elseif ($diag_boot_queries > 30)
    add_issue('low', "$diag_boot_queries database queries while WordPress loads (expected ~30 or fewer with an object cache)");
if ($slow_boot_query && $slow_boot_query[0] > 0.05)
    add_issue('medium', 'Slow query during boot: ' . ms($slow_boot_query[0]) . ' from ' . $slow_boot_query[1] . ' — runs on every uncached request',
        'One database query that runs on every uncached page load is slow (' . ms($slow_boot_query[0]) . '). It comes from ' . $slow_boot_query[1] . ', so it is worth checking that plugin\'s settings or asking its developer about it.');
// Repeated queries from plugins/theme only — core repeats aren't actionable.
// $query_patterns is sorted by count, so stop at the first one under 10.
$repeat_flagged = 0;
foreach ($query_patterns as $p) {
    if ($p['count'] < 10 || $repeat_flagged >= 3) break;
    if (!is_added_source($p['source'])) continue;
    $repeat_flagged++;
    add_issue('low', "The same query (with different values) ran {$p['count']} times during boot from {$p['source']} — likely a loop that could be batched or cached");
}
if ($added_callbacks > 3000)
    add_issue('low', 'Plugins/theme add ' . number_format($added_callbacks) . ' hook callbacks — a heavy code footprint on every uncached request'
        . ($top_added_src ? " (largest: {$top_added_src[0]}, {$top_added_src[2]}%)" : ''),
        'Your plugins and theme attach a large amount of code to WordPress, which runs on every uncached page view. Reviewing whether every plugin is still needed, or replacing heavy plugins with lighter alternatives, would reduce this.');
if ($repeat_hook_hits) {
    arsort($repeat_hook_hits);
    $rh = [];
    foreach (array_slice($repeat_hook_hits, 0, 3, true) as $h => $n) $rh[] = "$h ($n)";
    add_issue('low', 'Plugin/theme code attached to hooks that run many times per page: ' . implode(', ', $rh) . ' — small costs multiply quickly');
}

// ── Front end (homepage HTML) ────────────────────────────────
if (isset($home_html)) {
    if ($home_html['scripts'] > 20 || $home_html['stylesheets'] > 15)
        add_issue('medium', "Homepage loads {$home_html['scripts']} scripts and {$home_html['stylesheets']} stylesheets — check for plugins loading assets site-wide",
            "Your homepage loads {$home_html['scripts']} JavaScript files and {$home_html['stylesheets']} stylesheets. Many plugins load their files on every page even where they aren't used; trimming these will make pages load faster in the browser.");
    if ($home_html['blocking_head_scripts'] > 5)
        add_issue('low', "{$home_html['blocking_head_scripts']} render-blocking scripts in <head> — consider defer/async");
    if (count($home_html['third_party_hosts']) > 10)
        add_issue('low', count($home_html['third_party_hosts']) . ' third-party domains on the homepage — each adds connection overhead');
}

// ── Media & logs ─────────────────────────────────────────────
if (isset($large_file_count) && $large_file_count > 50)
    add_issue('low', "$large_file_count images >2 MB found — consider optimising or off-loading media",
        "There are $large_file_count images over 2 MB in your media library. Compressing them (or using an image optimisation plugin) will make pages that use them load faster.");
if ($image_size_count > 12)
    add_issue('low', "$image_size_count registered image sizes — each upload creates " . ($image_size_count + 1) . ' files');
if (!$big_threshold)
    add_issue('low', 'big_image_size_threshold is disabled — full-size uploads are kept unscaled');
if (isset($debug_size) && $debug_size > 5242880)
    add_issue('low', 'debug.log is very large (' . bytes($debug_size) . ') — investigate and rotate');
if (isset($php_log_size) && $php_log_size > 10485760)
    add_issue('low', 'PHP error_log is very large (' . bytes($php_log_size) . ') — investigate and rotate');

// ── PHP OPcache health (web mode only) ───────────────────────
if ($opcache_stats && (($oom_restarts ?? 0) + ($hash_restarts ?? 0)) > 0)
    add_issue('medium', "PHP OPcache has restarted (OOM: $oom_restarts, hash: $hash_restarts) — it is running out of memory or key slots");

// ── Positives ────────────────────────────────────────────────

// Caching
if ($batcache_hit)                  add_win('Batcache is working — confirmed HIT on warm request (x-nananana)');
if ($is_batcache && $bc_customised) add_win('Batcache cache lifetime extended in wp-config.php (' . implode(', ', $bc_parts ?? []) . ')');
if ($edge_hit)                      add_win('Edge cache is working — confirmed HIT (x-ac)');
if (!$anon_cookie_names)            add_win('No cookies set for anonymous visitors');
if ($alloptions_risk === null && $memcached_like) add_win('alloptions fits comfortably in Memcached (' . bytes($alloptions_bytes) . ')');

// Performance
if (isset($ttfb) && $ttfb < 0.3)    add_win('Excellent TTFB (' . ms($ttfb) . ')');
if ($template_results && !$slow_templates) add_win('All tested page types respond in under 600ms uncached');
if ($diag_boot_queries <= 30)      add_win('Low database query count while WordPress loads (' . $diag_boot_queries . ')');

// PHP / WordPress versions
if (isset($php_recommended) && !version_compare(PHP_VERSION, $php_recommended, '<'))
    add_win('PHP ' . PHP_VERSION . ' meets WordPress recommended version');
if (isset($wp_latest_ver) && $wp_latest_ver && !version_compare($wp_current_ver, $wp_latest_ver, '<'))
    add_win('WordPress is up to date (' . $wp_current_ver . ')');

// Plugins
if ($plugins_needing_update === 0) add_win('All plugins are up to date');
if (!$opt_quick && !$wporg_closed && !$wporg_stale) add_win('No closed or abandoned plugins found on wordpress.org');

// Theme
if (isset($theme_new_ver) && !$theme_new_ver && isset($parent_new_ver) && !$parent_new_ver)
    add_win('Active theme is up to date');
elseif (isset($theme_new_ver) && !$theme_new_ver && !$parent)
    add_win('Active theme is up to date');

// DB health
if (isset($orphaned_postmeta) && (int)$orphaned_postmeta === 0) add_win('No orphaned postmeta');
if (isset($orphaned_usermeta) && (int)$orphaned_usermeta === 0) add_win('No orphaned usermeta');
if (isset($fragmented) && count($fragmented) === 0)             add_win('No table fragmentation detected');
if (isset($index_issues) && $index_issues === 0)                add_win('All core table indexes present');
if ($tables && !$myisam_tables)                                 add_win('All tables use InnoDB');
if ((int)$expired_transients === 0)                             add_win('No expired transients in DB');
if ((int)$revision_count <= 100)                                add_win('Post revision count is healthy (' . $revision_count . ')');
if ($autoload_kb <= 200)                                        add_win('Autoloaded options size is healthy (' . $autoload_kb . ' KB)');

// Cron
if (isset($fast_hooks) && count($fast_hooks) === 0) add_win('No unusually fast cron scheduling');
if ($overdue === 0)                                  add_win('No overdue cron events');
if (!$cron_duplicates)                               add_win('No duplicated recurring cron events');
if ($as_exists && $as_past_due !== null && $as_past_due <= 100) add_win('Action Scheduler queue is keeping up');

// WooCommerce (only meaningful if WC is active)
if (class_exists('WooCommerce')) {
    if (isset($wc_new_ver) && !($wc_new_ver && version_compare($wc_current_ver, $wc_new_ver, '<')))
        add_win('WooCommerce is up to date (' . ($wc_current_ver ?? '') . ')');
    if (isset($abandoned) && (int)$abandoned === 0)
        add_win('No expired WooCommerce sessions');
    if (isset($hpos_option) && $hpos_option === 'yes')
        add_win('HPOS (High-Performance Order Storage) is enabled');
}

// ── Print summary ────────────────────────────────────────────
// Sort issues by impact (usort is stable in PHP 8, so order within a level is kept)
$impact_rank = ['high' => 0, 'medium' => 1, 'low' => 2];
usort($GLOBALS['issues'], fn($a, $b) => $impact_rank[$a['impact']] <=> $impact_rank[$b['impact']]);
$issues = $GLOBALS['issues'];
$wins   = $GLOBALS['wins'];

if ($wins) {
    $GLOBALS['out'][] = $is_cli ? "\033[1;38;2;182;29;111m  ✓ Positives:\033[0m" : '  ✓ Positives:';
    foreach ($wins as $w) good("  $w");
}
$GLOBALS['out'][] = '';
if ($is_cli) {
    note('PHP OPcache statistics are only available when run via browser');
    $GLOBALS['out'][] = '';
}
if ($issues) {
    $GLOBALS['out'][] = $is_cli ? "\033[1;38;2;182;29;111m  ⚠ Issues/Recommendations (highest impact first):\033[0m" : '  ⚠ Issues/Recommendations (highest impact first):';
    foreach ($issues as $i) warn('  [' . strtoupper($i['impact']) . '] ' . $i['text']);

    // Customer-ready wording for the issues that have it, in the same order
    $customer_items = array_values(array_filter($issues, fn($i) => $i['customer'] !== ''));
    if ($customer_items) {
        $GLOBALS['out'][] = '';
        $GLOBALS['out'][] = $is_cli ? "\033[1;38;2;182;29;111m  ✎ Suggested customer wording:\033[0m" : '  ✎ Suggested customer wording:';
        note('Review before sending — figures and plugin names are detected automatically.');
        foreach ($customer_items as $n => $i) {
            item('    ' . ($n + 1) . '. ' . $i['customer']);
        }
    }
} else {
    good('  No major issues detected!');
}

$GLOBALS['out'][] = '';
$GLOBALS['out'][] = sprintf('  Completed in %s', ms(microtime(true) - WP_PERF_DIAG_START));
$GLOBALS['data']['summary'] = ['issues' => $issues, 'wins' => $wins];

// ── Output ────────────────────────────────────────────────────
if (!$is_cli && !headers_sent()) {
    header($opt_json ? 'Content-Type: application/json; charset=utf-8' : 'Content-Type: text/plain; charset=utf-8');
    // Diagnostic output should never be cached by a proxy or the browser
    header('Cache-Control: no-store, private');
}

// Flush any buffered output that may be suppressing our content
while (ob_get_level() > 0) {
    ob_end_clean();
}

if ($opt_json) {
    $GLOBALS['data']['meta']['duration_seconds'] = round(microtime(true) - WP_PERF_DIAG_START, 2);
    $full_output = wp_json_encode($GLOBALS['data'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if ($full_output === false) {
        // Report the failure rather than printing nothing
        $full_output = '{"error": "JSON encoding failed: ' . addslashes(json_last_error_msg()) . '"}';
    }
    $full_output .= "\n";
} else {
    $full_output = implode("\n", $GLOBALS['out']) . "\n";
}
echo $full_output;

// ── Save report ───────────────────────────────────────────────
// WP-CLI only. In web mode the working directory is normally the public web
// root, so a saved report would be downloadable by anyone who guessed the name —
// and it contains the database name, plugin versions and other details.
$save_style = $is_cli ? "\033[3;38;2;136;146;160m" : '';
$save_reset = $is_cli ? "\033[0m" : '';
if (!$is_cli) {
    if (!$opt_json) echo "  Report not saved in web mode (it would be publicly accessible) — copy it from this page.\n";
    return;
}
if ($opt_json) {
    $plain_output = $full_output;
} else {
    // Strip ANSI escape codes, then replace UTF-8 box-drawing/symbol chars with ASCII
    // equivalents so the saved file is readable in any editor regardless of encoding.
    $plain_output = preg_replace('/\033\[[0-9;]*m/', '', $full_output);
    $plain_output = strtr($plain_output, [
        '┌' => '+', '─' => '-', '┐' => '+',
        '└' => '+', '┘' => '+', '│' => '|',
        '—' => '--', '–' => '-',
        '→' => '->',
        '…' => '...',
        '×' => 'x',
        '↳' => '>',
        '⚠' => '!',
        '✓' => '+',
        '✗' => 'x',
        '✎' => '*',
    ]);
}
$report_filename = 'wp-perf-diag-' . date('Y-m-d-His') . '-' . parse_url(get_site_url(), PHP_URL_HOST) . ($opt_json ? '.json' : '.txt');
$report_path = getcwd() . '/' . $report_filename;
if (file_put_contents($report_path, $plain_output) !== false) {
    // In JSON mode this goes to STDERR so piping the JSON (e.g. into jq) still works
    $msg = $save_style . "  Report saved: $report_filename" . $save_reset . "\n";
    $opt_json ? fwrite(STDERR, $msg) : print($msg);
} else {
    $msg = $save_style . "  Could not write report to: $report_path" . $save_reset . "\n";
    $opt_json ? fwrite(STDERR, $msg) : print($msg);
}
