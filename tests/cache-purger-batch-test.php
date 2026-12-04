<?php
/**
 * Regression tests for batched cache purging (1.4.13).
 *
 * Before 1.4.13 every created or deleted rule purged at once, so a request that
 * wrote N rules (AI Assets Scanner Sync / Push / Undo, import, group enable)
 * purged N times, and several cache plugins (WP Fastest Cache, Autoptimize,
 * Breeze, Cloudflare) can only clear everything. These tests drive CachePurger
 * the way WordPress does: purges are queued, then the callbacks registered on
 * `shutdown` are run, so a purge wired anywhere else would show up here.
 */

declare(strict_types=1);

const ABSPATH = __DIR__ . '/';

$GLOBALS['cu_test_done']  = false;
$GLOBALS['cu_test_calls'] = array();
$GLOBALS['cu_test_hooks'] = array();

// An exit() inside a required file would end the run with status 0 and no output.
register_shutdown_function(static function (): void {
	if (! $GLOBALS['cu_test_done']) {
		fwrite(STDERR, "FAIL: cache-purger-batch-test stopped before its end marker\n");
		exit(1);
	}
});

function assert_true(bool $condition, string $message): void {
	if (! $condition) {
		fwrite(STDERR, "FAIL: {$message}\n");
		exit(1);
	}
}

function calls(string $key): int {
	return count($GLOBALS['cu_test_calls'][ $key ] ?? array());
}

function add_action(string $hook, $callback): void {
	$GLOBALS['cu_test_hooks'][ $hook ][] = $callback;
}

function do_action(string $hook, ...$args): void {
	$GLOBALS['cu_test_calls'][ 'action:' . $hook ][] = $args;
}

function url_to_postid(string $url): int {
	return 0;
}

/** What WordPress does at the end of the request: run (and consume) the shutdown callbacks. */
function run_shutdown(): void {
	$callbacks = $GLOBALS['cu_test_hooks']['shutdown'] ?? array();
	$GLOBALS['cu_test_hooks']['shutdown'] = array();
	foreach ($callbacks as $callback) {
		call_user_func($callback);
	}
}

function reset_calls(): void {
	$GLOBALS['cu_test_calls'] = array();
}

require_once __DIR__ . '/fixtures/cache-plugin-stubs.php';
require_once __DIR__ . '/../src/Core/CachePurger.php';

use CodeUnloader\Core\CachePurger;

// --- 1. N exact rules on distinct URLs: nothing until shutdown, then one batch. ---
for ($i = 1; $i <= 30; $i++) {
	CachePurger::purge_for_rule("https://example.test/page-{$i}/", 'exact');
}
assert_true(0 === calls('rocket_files') + calls('wpfc') + calls('cloudflare_apo'), 'no purge may run before shutdown');
assert_true(1 === count($GLOBALS['cu_test_hooks']['shutdown'] ?? array()), 'flush is registered on shutdown exactly once per batch');
run_shutdown();
assert_true(30 === calls('rocket_files'), 'each distinct URL is purged once (got ' . calls('rocket_files') . ')');
assert_true(0 === calls('rocket_domain'), 'URL-only batch must not purge the whole domain');
assert_true(1 === calls('wpfc'), 'clear-everything plugins run once per batch, not per URL (got ' . calls('wpfc') . ')');
assert_true(1 === calls('cloudflare_apo'), 'Cloudflare is purged once per batch (got ' . calls('cloudflare_apo') . ')');
assert_true(0 === calls('cloudflare_legacy'), 'only the first Cloudflare Hooks class found is used');
assert_true(30 === calls('action:code_unloader_after_cache_purge'), 'after_cache_purge fires once per queued rule');
assert_true(30 === calls('action:code_unloader_purge_url'), 'code_unloader_purge_url fires once per URL');

// --- 2. Duplicate URLs collapse. ---
reset_calls();
for ($i = 0; $i < 5; $i++) {
	CachePurger::purge_for_rule('https://example.test/same/', 'exact');
}
run_shutdown();
assert_true(1 === calls('rocket_files'), 'the same URL queued five times is purged once');

// --- 3. One wildcard rule turns the batch into a single full purge. ---
reset_calls();
CachePurger::purge_for_rule('https://example.test/a/', 'exact');
CachePurger::purge_for_rule('/shop/*', 'wildcard');
CachePurger::purge_for_rule('https://example.test/b/', 'exact');
run_shutdown();
assert_true(1 === calls('rocket_domain'), 'wildcard → exactly one full purge');
assert_true(0 === calls('rocket_files'), 'a full purge replaces the per-URL purges');
assert_true(1 === calls('wpfc') && 1 === calls('cloudflare_apo'), 'full purge clears WPFC and Cloudflare once');
assert_true(1 === calls('action:code_unloader_purge_all'), 'code_unloader_purge_all fires once');
assert_true(3 === calls('action:code_unloader_after_cache_purge'), 'after_cache_purge still fires for each rule');

// --- 4. purge_all() from bulk paths, called several times, is one purge. ---
reset_calls();
CachePurger::purge_all();
CachePurger::purge_all();
CachePurger::purge_for_rule('https://example.test/c/', 'exact');
run_shutdown();
assert_true(1 === calls('rocket_domain'), 'repeated purge_all() in one request purges once');

// --- 5. More than MAX_URL_PURGES distinct URLs → one full purge. ---
reset_calls();
for ($i = 0; $i <= CachePurger::MAX_URL_PURGES; $i++) {
	CachePurger::purge_url("https://example.test/many-{$i}/");
}
run_shutdown();
assert_true(1 === calls('rocket_domain') && 0 === calls('rocket_files'), 'over the URL cap a single full purge runs');

// --- 6. A new batch after a flush is scheduled again; an empty flush does nothing. ---
reset_calls();
CachePurger::flush();
assert_true(0 === calls('rocket_domain') + calls('rocket_files') + calls('wpfc'), 'an empty flush purges nothing');
CachePurger::purge_url('https://example.test/later/');
assert_true(1 === count($GLOBALS['cu_test_hooks']['shutdown'] ?? array()), 'a batch queued after a flush registers on shutdown again');
run_shutdown();
assert_true(1 === calls('rocket_files'), 'the later batch is purged');

$GLOBALS['cu_test_done'] = true;
echo "cache-purger-batch-test: OK\n";
