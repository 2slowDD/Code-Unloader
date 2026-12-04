<?php
declare( strict_types=1 );

namespace CodeUnloader\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * CachePurger
 *
 * After a rule is created or deleted, the pages that rule matches should have
 * their cache cleared so the change takes effect without a manual flush.
 * Supports WP Rocket, LiteSpeed Cache, W3 Total Cache, WP Super Cache,
 * WP Fastest Cache, Autoptimize, Breeze, SG Optimizer, Nginx Helper,
 * Cloudflare, and generic action hooks for others.
 *
 * Purges are batched per request (1.4.13). purge_for_rule(), purge_url() and
 * purge_all() only queue work; flush() runs once at `shutdown`. A request that
 * creates or deletes many rules (bulk import, AI Assets Scanner Sync / Push /
 * Undo, enabling a group) therefore purges once instead of once per rule:
 *   - any wildcard / regex rule, any purge_all(), or more than MAX_URL_PURGES
 *     distinct URLs  → one full purge;
 *   - otherwise      → each distinct URL once, plus the cache plugins that can
 *     only clear everything (WP Fastest Cache, Autoptimize, Breeze, Cloudflare)
 *     once for the whole batch.
 */
class CachePurger {

	/** Above this many distinct URLs in one request, one full purge replaces the per-URL purges. */
	public const MAX_URL_PURGES = 50;

	/** @var array<string,true> Distinct URLs queued for a single-URL purge. */
	private static array $pending_urls = [];

	/** @var array<string,array{0:string,1:string}> Distinct (url_pattern, match_type) pairs queued by purge_for_rule(). */
	private static array $pending_rules = [];

	/** True when this request needs a full purge. */
	private static bool $pending_all = false;

	/** True while flush() is registered on `shutdown` and has not run yet. */
	private static bool $flush_scheduled = false;

	/**
	 * Queue a purge for a rule's URL (exact match rules) or sitewide
	 * (wildcard/regex rules where we can't know all affected URLs cheaply).
	 *
	 * @param string $url_pattern  The stored url_pattern value from the rule.
	 * @param string $match_type   'exact', 'wildcard', or 'regex'.
	 */
	public static function purge_for_rule( string $url_pattern, string $match_type ): void {
		if ( 'exact' === $match_type ) {
			self::$pending_urls[ $url_pattern ] = true;
		} else {
			// Wildcard/regex can affect many URLs — purge everything.
			self::$pending_all = true;
		}
		self::$pending_rules[ $match_type . "\x1f" . $url_pattern ] = [ $url_pattern, $match_type ];
		self::schedule_flush();
	}

	/** Queue a single-URL purge. */
	public static function purge_url( string $url ): void {
		self::$pending_urls[ $url ] = true;
		self::schedule_flush();
	}

	/** Queue a full-site purge. */
	public static function purge_all(): void {
		self::$pending_all = true;
		self::schedule_flush();
	}

	/**
	 * Run every queued purge now. Hooked on `shutdown`; callers that need the
	 * purge to finish before they continue may call it directly.
	 */
	public static function flush(): void {
		self::$flush_scheduled = false;

		$urls  = array_keys( self::$pending_urls );
		$rules = self::$pending_rules;
		$all   = self::$pending_all;

		// Reset before purging so a purge hook that queues more work starts a fresh batch.
		self::$pending_urls  = [];
		self::$pending_rules = [];
		self::$pending_all   = false;

		if ( ! $all && empty( $urls ) ) {
			return;
		}

		if ( $all || count( $urls ) > self::MAX_URL_PURGES ) {
			self::run_purge_all();
		} else {
			foreach ( $urls as $url ) {
				self::run_url_purge( (string) $url );
			}
			self::run_sitewide_only_purges();
		}

		foreach ( $rules as $rule ) {
			do_action( 'code_unloader_after_cache_purge', $rule[0], $rule[1] );
		}
	}

	/** Register flush() on `shutdown` once per batch. */
	private static function schedule_flush(): void {
		if ( self::$flush_scheduled ) {
			return;
		}
		self::$flush_scheduled = true;
		add_action( 'shutdown', [ self::class, 'flush' ] );
	}

	// -------------------------------------------------------------------------
	// Single-URL purge
	// -------------------------------------------------------------------------

	/** Purge one URL in every cache plugin that can purge by URL. */
	private static function run_url_purge( string $url ): void {
		// WP Rocket
		if ( function_exists( 'rocket_clean_post' ) ) {
			$post_id = url_to_postid( $url );
			if ( $post_id ) {
				rocket_clean_post( $post_id );
			}
		}
		if ( function_exists( 'rocket_clean_files' ) ) {
			rocket_clean_files( [ $url ] );
		}

		// LiteSpeed Cache
		if ( class_exists( '\LiteSpeed\Purge' ) ) {
			do_action( 'litespeed_purge_url', $url ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Third-party plugin hook.
		}

		// WP Super Cache
		if ( function_exists( 'wpsc_delete_url_cache' ) ) {
			wpsc_delete_url_cache( $url );
		}

		// W3 Total Cache
		if ( function_exists( 'w3tc_flush_url' ) ) {
			w3tc_flush_url( $url );
		}

		// SG Optimizer (SiteGround)
		if ( function_exists( 'sg_cachepress_purge_cache' ) ) {
			sg_cachepress_purge_cache( $url );
		}

		// Nginx Helper
		if ( class_exists( '\Nginx_Helper' ) ) {
			do_action( 'rt_nginx_helper_purge_url', $url ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Third-party plugin hook
		}

		do_action( 'code_unloader_purge_url', $url );
	}

	/**
	 * Cache plugins that offer no per-URL purge: a URL change can only clear
	 * them entirely, so a batch of URL purges clears them once.
	 */
	private static function run_sitewide_only_purges(): void {
		// WP Fastest Cache
		if ( class_exists( '\WpFastestCache' ) && method_exists( '\WpFastestCache', 'deleteCache' ) ) {
			( new \WpFastestCache() )->deleteCache( true );
		}

		// Autoptimize
		if ( class_exists( '\autoptimizeCache' ) ) {
			\autoptimizeCache::clearall();
		}

		// Breeze (Cloudways)
		if ( class_exists( '\Breeze_Admin' ) ) {
			do_action( 'breeze_clear_all_cache' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Third-party plugin hook.
		}

		// Cloudflare (official plugin) has no on-demand purge by URL from outside the plugin.
		self::purge_cloudflare_all();
	}

	// -------------------------------------------------------------------------
	// Full-site purge
	// -------------------------------------------------------------------------

	private static function run_purge_all(): void {
		// WP Rocket
		if ( function_exists( 'rocket_clean_domain' ) ) {
			rocket_clean_domain();
		}

		// LiteSpeed Cache
		if ( class_exists( '\LiteSpeed\Purge' ) ) {
			do_action( 'litespeed_purge_all' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Third-party plugin hook.
		}

		// W3 Total Cache
		if ( function_exists( 'w3tc_flush_all' ) ) {
			w3tc_flush_all();
		}

		// WP Super Cache
		if ( function_exists( 'wp_cache_clear_cache' ) ) {
			wp_cache_clear_cache();
		}

		// SG Optimizer
		if ( function_exists( 'sg_cachepress_purge_cache' ) ) {
			sg_cachepress_purge_cache();
		}

		// Nginx Helper
		if ( class_exists( '\Nginx_Helper' ) ) {
			global $nginx_helper; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Third-party plugin global variable.
			if ( $nginx_helper && method_exists( $nginx_helper, 'purge_entire_cache' ) ) {
				$nginx_helper->purge_entire_cache();
			}
		}

		// WP Fastest Cache, Autoptimize, Breeze, Cloudflare.
		self::run_sitewide_only_purges();

		do_action( 'code_unloader_purge_all' );
	}

	// -------------------------------------------------------------------------
	// Cloudflare full-purge helper
	// -------------------------------------------------------------------------

	/**
	 * Trigger a full Cloudflare cache purge through the official plugin.
	 *
	 * The plugin reads its `cloudflare_purge_everything_actions` filter once,
	 * while it loads, so adding to that filter later (what this method did
	 * before 1.4.13) never purged anything. Its Hooks class builds its own API
	 * client in the constructor, and purgeCacheEverything() purges the zone
	 * when the plugin's cache features are on. Class name: Cloudflare\APO\…
	 * from plugin 4.14, CF\… before that.
	 */
	private static function purge_cloudflare_all(): void {
		foreach ( [ 'Cloudflare\\APO\\WordPress\\Hooks', 'CF\\WordPress\\Hooks' ] as $class ) {
			if ( ! class_exists( $class ) || ! method_exists( $class, 'purgeCacheEverything' ) ) {
				continue;
			}
			try {
				( new $class() )->purgeCacheEverything();
			} catch ( \Throwable $e ) {
				// A third-party purge failure must never break a rule save; the
				// cache simply expires on its own TTL.
				unset( $e );
			}
			return;
		}
	}
}
