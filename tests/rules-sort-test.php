<?php
/**
 * Regression tests for sorting the Rules tab (1.4.13).
 *
 * The Rules tab advertised sortable URL / Handle / Date headers, but the query
 * always ordered newest first, so clicking a header changed nothing. Sorting is
 * now a fixed ORDER BY CASE template per query with the allowlisted key bound
 * as a value (no column name ever enters the SQL text). These tests check the
 * request → sort mapping, that every advertised column is accepted, and the
 * finished SQL of all three query branches through a positional prepare()
 * stand-in, so a mis-ordered argument shows up in the wrong CASE.
 */

declare(strict_types=1);

const ABSPATH = __DIR__ . '/';

$GLOBALS['cu_test_done'] = false;
register_shutdown_function(static function (): void {
	if (! $GLOBALS['cu_test_done']) {
		fwrite(STDERR, "FAIL: rules-sort-test stopped before its end marker\n");
		exit(1);
	}
});

/** Minimal WP_List_Table: just what RulesListTable::prepare_items() calls. */
class WP_List_Table {
	public array $items = array();
	public array $_column_headers = array();
	public function get_pagenum(): int { return 1; }
	public function set_pagination_args(array $args): void {}
}

function get_user_option(string $name) { return 10; }
function wp_unslash($value) { return $value; }
function sanitize_key($key): string { return preg_replace('/[^a-z0-9_\-]/', '', strtolower((string) $key)); }
function sanitize_text_field($str): string { return trim((string) $str); }
function __(string $text, string $domain = ''): string { return $text; }

function wp_cache_get(string $key) { return false; }
function wp_cache_set(string $key, $value): bool { return true; }

require_once __DIR__ . '/../src/Admin/RulesListTable.php';
require_once __DIR__ . '/../src/Core/RuleRepository.php';

use CodeUnloader\Admin\RulesListTable;
use CodeUnloader\Core\RuleRepository;

function assert_true(bool $condition, string $message): void {
	if (! $condition) {
		fwrite(STDERR, "FAIL: {$message}\n");
		exit(1);
	}
}

function assert_contains(string $needle, string $haystack, string $message): void {
	if (false === strpos($haystack, $needle)) {
		fwrite(STDERR, "FAIL: {$message}\nExpected to find: {$needle}\nIn SQL:\n{$haystack}\n");
		exit(1);
	}
}

class FakeWpdb {
	public string $prefix = 'wp_';
	public array $queries = array();

	public function prepare(string $query, ...$args): string {
		$i = 0;
		$out = preg_replace_callback('/%[sd]/', function (array $m) use (&$i, $args): string {
			if (! array_key_exists($i, $args)) {
				fwrite(STDERR, "FAIL: prepare() ran out of arguments at placeholder #{$i}\n");
				exit(1);
			}
			$v = $args[ $i++ ];
			return '%d' === $m[0] ? (string) (int) $v : "'" . $v . "'";
		}, $query);
		assert_true($i === count($args), 'prepare() left ' . (count($args) - $i) . ' unused argument(s)');
		return $out;
	}
	public function esc_like(string $t): string { return $t; }
	public function query(string $sql) { $this->queries[] = $sql; return true; }
	public function get_results(string $sql) { $this->queries[] = $sql; return array(); }
	public function get_var(string $sql) { $this->queries[] = $sql; return 0; }

	public function rows_sql(): string {
		foreach ($this->queries as $q) {
			if (false !== strpos($q, 'LIMIT')) { return $q; }
		}
		return '';
	}
}

function rows_sql(array $filters, string $orderby, string $order): string {
	$GLOBALS['wpdb'] = new FakeWpdb();
	RuleRepository::get_rules_filtered($filters, 10, 1, $orderby, $order);
	$GLOBALS['cu_last_sql'] = $GLOBALS['wpdb']->rows_sql();
	return $GLOBALS['cu_last_sql'];
}

// --- Request → sort mapping. ---
assert_true(array('orderby' => 'created_at', 'order' => 'desc') === RulesListTable::resolve_order(array()), 'no sort → newest first');
assert_true(array('orderby' => 'url_pattern', 'order' => 'asc') === RulesListTable::resolve_order(array('orderby' => 'url_pattern', 'order' => 'asc')), 'URL ascending is kept');
assert_true(array('orderby' => 'asset_handle', 'order' => 'desc') === RulesListTable::resolve_order(array('orderby' => 'asset_handle', 'order' => 'sideways')), 'an unknown direction → desc');
assert_true(array('orderby' => 'created_at', 'order' => 'desc') === RulesListTable::resolve_order(array('orderby' => 'id', 'order' => 'asc')), 'a column that is not offered → default sort');

// --- Every advertised sortable column is accepted, under the key WordPress sends. ---
$table = (new ReflectionClass(RulesListTable::class))->newInstanceWithoutConstructor();
foreach ($table->get_sortable_columns() as $column => $spec) {
	$key = is_array($spec) ? $spec[0] : $spec;
	assert_true($key === RulesListTable::resolve_order(array('orderby' => $key, 'order' => 'asc'))['orderby'], "advertised sortable column '{$column}' must be honoured");
}

// --- Finished SQL, all three branches. ---
$branches = array('All Groups' => array(), 'Ungrouped' => array('group_id' => -1), 'one group' => array('group_id' => 7));
foreach ($branches as $name => $filters) {
	$asc = rows_sql($filters, 'url_pattern', 'asc');
	assert_contains("CASE 'url_pattern' WHEN 'url_pattern' THEN r.url_pattern WHEN 'asset_handle' THEN r.asset_handle END ASC", $asc, "{$name}: URL ascending binds the ASC case");
	assert_contains("CASE '' WHEN 'url_pattern' THEN r.url_pattern WHEN 'asset_handle' THEN r.asset_handle END DESC", $asc, "{$name}: URL ascending leaves the DESC case inactive");
	assert_contains("CASE WHEN '' = 'asc'", $asc, "{$name}: URL ascending leaves the date case inactive");
	assert_contains('LIMIT 10 OFFSET 0', $asc, "{$name}: paging arguments stay in place");

	$desc = rows_sql($filters, 'asset_handle', 'desc');
	assert_contains("CASE '' WHEN 'url_pattern' THEN r.url_pattern WHEN 'asset_handle' THEN r.asset_handle END ASC", $desc, "{$name}: handle descending leaves the ASC case inactive");
	assert_contains("CASE 'asset_handle' WHEN 'url_pattern' THEN r.url_pattern WHEN 'asset_handle' THEN r.asset_handle END DESC", $desc, "{$name}: handle descending binds the DESC case");

	$oldest = rows_sql($filters, 'created_at', 'asc');
	assert_contains("CASE WHEN 'asc' = 'asc'", $oldest, "{$name}: date ascending binds the date case");

	$default = rows_sql($filters, 'created_at', 'desc');
	assert_true(false === strpos($default, "CASE 'url_pattern'") && false === strpos($default, "CASE 'asset_handle'") && false !== strpos($default, "CASE WHEN '' = 'asc'"), "{$name}: default sort binds no case");

	$hostile = rows_sql($filters, 'r.id; DROP TABLE wp_cu_rules', 'asc');
	assert_true(false === strpos($hostile, 'DROP'), "{$name}: an orderby outside the allowlist never reaches the SQL");
}

// --- The real request path: a header click's query string reaches the SQL. ---
$_REQUEST = array('orderby' => 'url_pattern', 'order' => 'asc');
$GLOBALS['wpdb'] = new FakeWpdb();
$table->prepare_items();
assert_contains("CASE 'url_pattern' WHEN 'url_pattern' THEN r.url_pattern WHEN 'asset_handle' THEN r.asset_handle END ASC", $GLOBALS['wpdb']->rows_sql(), 'prepare_items() passes the clicked sort to the query');

$_REQUEST = array('orderby' => 'ASSET_HANDLE', 'order' => 'DESC');
$GLOBALS['wpdb'] = new FakeWpdb();
$table->prepare_items();
assert_contains("CASE 'asset_handle' WHEN 'url_pattern' THEN r.url_pattern WHEN 'asset_handle' THEN r.asset_handle END DESC", $GLOBALS['wpdb']->rows_sql(), 'prepare_items() normalises case through sanitize_key');

$GLOBALS['cu_test_done'] = true;
echo "rules-sort-test: OK\n";
