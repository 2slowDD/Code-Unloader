<?php
/**
 * Regression tests for group enable / disable (1.4.13).
 *
 * update_group() used to run activate_group_items() whenever `enabled` was
 * truthy, so re-saving an already-enabled group re-created every snapshot rule
 * the user had deleted from it, and purged the whole page cache. It also left
 * the per-group object-cache entry stale. These tests drive update_group()
 * against an in-memory stand-in for $wpdb and check which work it does for
 * each (stored state, requested state) pair.
 */

declare(strict_types=1);

const ABSPATH = __DIR__ . '/';

$GLOBALS['cu_test_done']    = false;
$GLOBALS['cu_test_hooks']   = array();
$GLOBALS['cu_test_cache']   = array();
$GLOBALS['cu_test_deleted'] = array();

register_shutdown_function(static function (): void {
	if (! $GLOBALS['cu_test_done']) {
		fwrite(STDERR, "FAIL: group-enable-transition-test stopped before its end marker\n");
		exit(1);
	}
});

function assert_true(bool $condition, string $message): void {
	if (! $condition) {
		fwrite(STDERR, "FAIL: {$message}\n");
		exit(1);
	}
}

function wp_cache_get(string $key) { return $GLOBALS['cu_test_cache'][ $key ] ?? false; }
function wp_cache_set(string $key, $value): bool { $GLOBALS['cu_test_cache'][ $key ] = $value; return true; }
function wp_cache_delete(string $key): bool { $GLOBALS['cu_test_deleted'][] = $key; unset($GLOBALS['cu_test_cache'][ $key ]); return true; }
function get_current_user_id(): int { return 1; }
function current_time(string $type, bool $gmt = false): string { return '2026-12-04 12:00:00'; }
function wp_json_encode($data) { return json_encode($data); }
function is_wp_error($thing): bool { return false; }
function add_action(string $hook, $callback): void { $GLOBALS['cu_test_hooks'][ $hook ][] = $callback; }
function do_action(string $hook, ...$args): void {}

/** In-memory stand-in for the parts of wpdb that update_group() and its helpers touch. */
class FakeWpdb {
	public string $prefix = 'wp_';
	public array $groups  = array();
	public array $queries = array();
	public array $inserts = array();

	public function prepare(string $query, ...$args): string {
		$i = 0;
		return preg_replace_callback('/%[sd]/', function (array $m) use (&$i, $args): string {
			$v = $args[ $i++ ];
			return '%d' === $m[0] ? (string) (int) $v : "'" . $v . "'";
		}, $query);
	}
	public function get_var(string $sql) {
		$this->queries[] = $sql;
		if (preg_match('/SELECT enabled FROM wp_cu_groups WHERE id = (\d+)/', $sql, $m)) {
			return isset($this->groups[ (int) $m[1] ]) ? (string) $this->groups[ (int) $m[1] ]['enabled'] : null;
		}
		return null;
	}
	public function get_row(string $sql) {
		$this->queries[] = $sql;
		if (preg_match('/FROM wp_cu_groups WHERE id = (\d+)/', $sql, $m)) {
			return isset($this->groups[ (int) $m[1] ]) ? (object) $this->groups[ (int) $m[1] ] : null;
		}
		return null;
	}
	public function get_results(string $sql) { $this->queries[] = $sql; return array(); }
	public function get_col(string $sql) { $this->queries[] = $sql; return array(); }
	public function update(string $table, array $data, array $where) {
		if ('wp_cu_groups' === $table && isset($this->groups[ $where['id'] ])) {
			$this->groups[ $where['id'] ] = array_merge($this->groups[ $where['id'] ], $data);
			return 1;
		}
		return 0;
	}
	public function insert(string $table, array $data, $format = null) { $this->inserts[] = array($table, $data); return 1; }
	public function query(string $sql) { $this->queries[] = $sql; return 0; }

	public function ran(string $needle): bool {
		foreach ($this->queries as $q) {
			if (false !== strpos($q, $needle)) {
				return true;
			}
		}
		return false;
	}
	public function logged(): array {
		return array_values(array_map(static fn($i) => $i[1]['action'], array_filter($this->inserts, static fn($i) => 'wp_cu_log' === $i[0])));
	}
}

require_once __DIR__ . '/../src/Core/CachePurger.php';
require_once __DIR__ . '/../src/Core/RuleRepository.php';

use CodeUnloader\Core\RuleRepository;

const ACTIVATE_SQL   = 'FROM wp_cu_group_items WHERE group_id';   // get_group_items() inside activate_group_items()
const DEACTIVATE_SQL = 'INNER JOIN wp_cu_group_items gi';          // deactivate_group_items()

/** Run update_group() on a fresh fake DB where group 7 is stored with $stored_enabled. */
function run_case(int $stored_enabled, array $data): FakeWpdb {
	global $wpdb;
	\CodeUnloader\Core\CachePurger::flush(); // end the previous case's request, as shutdown would
	$wpdb = new FakeWpdb();
	$wpdb->groups[7] = array('id' => 7, 'name' => 'G', 'description' => '', 'enabled' => $stored_enabled);
	$GLOBALS['cu_test_hooks']   = array();
	$GLOBALS['cu_test_deleted'] = array();
	$GLOBALS['cu_test_cache']   = array('cdunloader_group_7' => (object) array('id' => 7, 'enabled' => $stored_enabled, 'name' => 'stale'));
	assert_true(true === RuleRepository::update_group(7, $data), 'update_group returns true for an existing group');
	return $wpdb;
}

function purge_queued(): bool {
	return ! empty($GLOBALS['cu_test_hooks']['shutdown']);
}

// --- Enabled group re-saved as enabled: the FU item 3 bug. ---
foreach (array(1, '1', true) as $value) {
	$db = run_case(1, array('enabled' => $value));
	assert_true(! $db->ran(ACTIVATE_SQL), 'enable on an already-enabled group must not re-create its snapshot rules (' . var_export($value, true) . ')');
	assert_true(array() === $db->logged(), 'no group_activate log entry when nothing changed');
	assert_true(! purge_queued(), 'no cache purge when nothing changed');
}

// --- Disabled → enabled: activates, logs, purges. ---
$db = run_case(0, array('enabled' => 1));
assert_true($db->ran(ACTIVATE_SQL), 'off → on activates the group items');
assert_true(array('group_activate') === $db->logged(), 'off → on logs group_activate');
assert_true(purge_queued(), 'off → on queues a cache purge');

// --- Enabled → disabled: deactivates, logs, purges. ---
$db = run_case(1, array('enabled' => 0));
assert_true($db->ran(DEACTIVATE_SQL), 'on → off deactivates the group items');
assert_true(array('group_deactivate') === $db->logged(), 'on → off logs group_deactivate');
assert_true(purge_queued(), 'on → off queues a cache purge');

// --- Disabled group re-saved as disabled ("0" as REST may send it). ---
$db = run_case(0, array('enabled' => '0'));
assert_true(! $db->ran(DEACTIVATE_SQL) && array() === $db->logged() && ! purge_queued(), 'off → off does nothing');

// --- Rename only: no state read, no (de)activation. ---
$db = run_case(1, array('name' => 'New name'));
assert_true(! $db->ran('SELECT enabled FROM'), 'a rename does not read the enabled state');
assert_true(! $db->ran(ACTIVATE_SQL) && ! $db->ran(DEACTIVATE_SQL) && ! purge_queued(), 'a rename does not (de)activate');

// --- The per-group cache entry is dropped, so get_group() reads the new row. ---
$db = run_case(0, array('enabled' => 1));
assert_true(in_array('cdunloader_group_7', $GLOBALS['cu_test_deleted'], true), 'update_group drops the cdunloader_group_7 cache entry');
$group = RuleRepository::get_group(7);
assert_true(null !== $group && 1 === (int) $group->enabled && 'G' === $group->name, 'get_group() after update_group() returns the stored row, not the stale cache');

$GLOBALS['cu_test_done'] = true;
echo "group-enable-transition-test: OK\n";
