<?php
/**
 * Stand-ins for third-party cache plugin classes, for tests/cache-purger-batch-test.php.
 * Lives outside the tests/*.php glob so CI does not run it as a test of its own.
 * Each stand-in counts its purge calls in $GLOBALS['cu_test_calls'].
 */

declare(strict_types=1);

namespace Cloudflare\APO\WordPress {
	class Hooks {
		public function purgeCacheEverything(): void {
			$GLOBALS['cu_test_calls']['cloudflare_apo'][] = true;
		}
	}
}

namespace CF\WordPress {
	class Hooks {
		public function purgeCacheEverything(): void {
			$GLOBALS['cu_test_calls']['cloudflare_legacy'][] = true;
		}
	}
}

namespace {
	class WpFastestCache {
		public function deleteCache( bool $minified = false ): void {
			$GLOBALS['cu_test_calls']['wpfc'][] = $minified;
		}
	}

	function rocket_clean_domain(): void {
		$GLOBALS['cu_test_calls']['rocket_domain'][] = true;
	}

	function rocket_clean_files( array $urls ): void {
		foreach ( $urls as $url ) {
			$GLOBALS['cu_test_calls']['rocket_files'][] = $url;
		}
	}
}
