<?php
declare( strict_types=1 );

namespace CodeUnloader\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use CodeUnloader\Core\RuleRepository;

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

class RulesListTable extends \WP_List_Table {

	/** Filter modes for the Rules screen toolbar. URL is the default view. */
	public const FILTER_MODE_URL   = 'url';
	public const FILTER_MODE_GROUP = 'group';

	public function __construct() {
		parent::__construct( [
			'singular' => 'rule',
			'plural'   => 'rules',
			'ajax'     => false,
		] );
	}

	public function get_columns(): array {
		return [
			'cb'          => '<input type="checkbox">',
			'url_pattern' => __( 'URL / Pattern', 'code-unloader' ),
			'match_type'  => __( 'Match', 'code-unloader' ),
			'asset_handle'=> __( 'Handle', 'code-unloader' ),
			'group_name'  => __( 'Group', 'code-unloader' ),
			'asset_type'  => __( 'Type', 'code-unloader' ),
			'device_type' => __( 'Device', 'code-unloader' ),
			'condition'   => __( 'Condition', 'code-unloader' ),
			'source_label'=> __( 'Source', 'code-unloader' ),
			'created_at'  => __( 'Date', 'code-unloader' ),
			'actions'     => __( 'Actions', 'code-unloader' ),
		];
	}

	public function get_sortable_columns(): array {
		return [
			'url_pattern'  => [ 'url_pattern', false ],
			'asset_handle' => [ 'asset_handle', false ],
			'created_at'   => [ 'created_at', true ],
		];
	}

	protected function get_bulk_actions(): array {
		return [
			'bulk-delete'        => __( 'Delete', 'code-unloader' ),
			'bulk-assign-group'  => __( 'Add to Group…', 'code-unloader' ),
		];
	}

	public function column_cb( $item ): string {
		return '<input type="checkbox" name="rule_ids[]" value="' . esc_attr( $item->id ) . '">';
	}

	public function column_url_pattern( $item ): string {
		$full      = (string) $item->url_pattern;
		$truncated = strlen( $full ) > 60 ? mb_substr( $full, 0, 57 ) . '…' : $full;

		// Link only navigable patterns: an exact match whose value is a full http(s) URL.
		// Wildcard/regex/relative patterns are not navigable — keep them as plain code.
		$scheme  = strtolower( (string) wp_parse_url( $full, PHP_URL_SCHEME ) );
		$host    = (string) wp_parse_url( $full, PHP_URL_HOST );
		$is_link = 'exact' === $item->match_type
			&& in_array( $scheme, [ 'http', 'https' ], true )
			&& '' !== $host;

		if ( $is_link ) {
			return sprintf(
				'<a href="%s" target="_blank" rel="noopener noreferrer" title="%s"><code>%s</code></a>',
				esc_url( $full ),
				esc_attr( $full ),
				esc_html( $truncated )
			);
		}

		return '<code title="' . esc_attr( $full ) . '">' . esc_html( $truncated ) . '</code>';
	}

	public function column_match_type( $item ): string {
		$classes = [ 'exact' => 'cu-pill-grey', 'wildcard' => 'cu-pill-blue', 'regex' => 'cu-pill-purple' ];
		$class   = $classes[ $item->match_type ] ?? 'cu-pill-grey';
		return '<span class="cu-pill ' . esc_attr( $class ) . '">' . esc_html( $item->match_type ) . '</span>';
	}

	public function column_asset_handle( $item ): string {
		$label = $item->label
			? '<br><em class="cu-rule-label">' . esc_html( $item->label ) . '</em>'
			: '';
		return esc_html( $item->asset_handle ) . $label;
	}

	public function column_group_name( $item ): string {
		// All Groups view returns group_names (unit-separator-delimited, \x1f);
		// specific group view returns group_name (single string).
		$names_string = $item->group_names ?? $item->group_name ?? '';
		if ( empty( $names_string ) ) {
			return '—';
		}
		// Split on unit separator (0x1f) — immune to commas in group names.
		$names = array_filter( array_map(
			static function ( string $name ): string { return trim( $name ); },
			explode( "\x1f", $names_string )
		) );
		if ( empty( $names ) ) {
			return '—';
		}
		$pills = array_map(
			static function ( string $name ): string {
				return '<span class="cu-pill cu-pill-teal">' . esc_html( $name ) . '</span>';
			},
			$names
		);
		return implode( ' ', $pills );
	}

	public function column_asset_type( $item ): string {
		$class = 'js' === $item->asset_type ? 'cu-badge-type-js' : 'cu-badge-type-css';
		return '<span class="cu-badge ' . esc_attr( $class ) . '">' . esc_html( strtoupper( $item->asset_type ) ) . '</span>';
	}

	public function column_device_type( $item ): string {
		return match ( $item->device_type ) {
			'desktop' => '🖥 Desktop',
			'mobile'  => '📱 Mobile',
			default   => '🌐 All',
		};
	}

	public function column_condition( $item ): string {
		if ( ! $item->condition_type ) {
			return '—';
		}
		$invert = $item->condition_invert ? ' <em>(inverted)</em>' : '';
		return esc_html( $item->condition_type ) . $invert;
	}

	public function column_source_label( $item ): string {
		return esc_html( $item->source_label ?: '—' );
	}

	public function column_created_at( $item ): string {
		return esc_html( $item->created_at );
	}

	public function column_actions( $item ): string {
		return '<button class="button button-small cu-delete-rule-btn" data-id="' . esc_attr( $item->id ) . '">'
			. esc_html__( 'Delete', 'code-unloader' ) . '</button>';
	}

	public function column_default( $item, $column_name ): string {
		return isset( $item->$column_name ) ? esc_html( (string) $item->$column_name ) : '—';
	}

	/**
	 * Which filter the Rules toolbar is currently driving: URL or Group.
	 *
	 * Anything other than an explicit "group" resolves to URL, so the screen
	 * opens on "All URLs" with no query string present.
	 *
	 * @param array $request Sanitized request values.
	 */
	public static function resolve_filter_mode( array $request ): string {
		return self::FILTER_MODE_GROUP === ( $request['filter_by'] ?? '' )
			? self::FILTER_MODE_GROUP
			: self::FILTER_MODE_URL;
	}

	/**
	 * Map sanitized request values to the filter set for get_rules_filtered().
	 *
	 * The screen filters by URL *or* by Group, never both. That exclusivity is
	 * enforced here rather than in the browser: whichever mode is inactive has
	 * its parameter dropped outright, so a stale or hand-edited query string
	 * cannot smuggle a second filter past the hidden <select>.
	 *
	 * Input is already sanitized by the caller — this method only decides which
	 * values survive, so it stays free of superglobals and can be tested directly.
	 *
	 * @param array $request Sanitized request values.
	 */
	public static function resolve_filters( array $request ): array {
		$is_group_mode = self::FILTER_MODE_GROUP === self::resolve_filter_mode( $request );

		return [
			'search'      => (string) ( $request['s'] ?? '' ),
			'match_type'  => (string) ( $request['match_type'] ?? '' ),
			'asset_type'  => (string) ( $request['asset_type'] ?? '' ),
			'group_id'    => $is_group_mode ? (int) ( $request['group_id'] ?? 0 ) : 0,
			'url_pattern' => $is_group_mode ? '' : (string) ( $request['url_pattern'] ?? '' ),
		];
	}

	/**
	 * Map sanitized request values to the sort for get_rules_filtered().
	 *
	 * Only the columns get_sortable_columns() offers are accepted; anything else,
	 * or no sort at all, is the default newest-first view.
	 *
	 * @param array $request Sanitized request values.
	 * @return array{orderby:string,order:string}
	 */
	public static function resolve_order( array $request ): array {
		$orderby = (string) ( $request['orderby'] ?? '' );
		if ( ! in_array( $orderby, [ 'url_pattern', 'asset_handle', 'created_at' ], true ) ) {
			return [ 'orderby' => 'created_at', 'order' => 'desc' ];
		}
		return [
			'orderby' => $orderby,
			'order'   => 'asc' === ( $request['order'] ?? '' ) ? 'asc' : 'desc',
		];
	}

	public function prepare_items(): void {
		// Read per-page from the user's saved screen option (set via the Screen Options panel).
		// Falls back to 10 if not set. Allowed values: 10, 20, 50.
		$saved    = (int) get_user_option( 'cdunloader_rules_per_page' );
		$per_page = in_array( $saved, [ 10, 20, 50 ], true ) ? $saved : 10;
		$page     = $this->get_pagenum();

		// Sanitize at the superglobal boundary; resolve_filters() then decides which
		// values apply. intval (not absint) on group_id — -1 is the Ungrouped view.
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- WP_List_Table filtering, no data modification.
		$request = [
			'filter_by'   => isset( $_REQUEST['filter_by'] ) ? sanitize_key( wp_unslash( $_REQUEST['filter_by'] ) ) : '',
			's'           => isset( $_REQUEST['s'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['s'] ) ) : '',
			'match_type'  => isset( $_REQUEST['match_type'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['match_type'] ) ) : '',
			'asset_type'  => isset( $_REQUEST['asset_type'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['asset_type'] ) ) : '',
			'group_id'    => isset( $_REQUEST['group_id'] ) ? intval( wp_unslash( $_REQUEST['group_id'] ) ) : 0,
			'url_pattern' => isset( $_REQUEST['url_pattern'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['url_pattern'] ) ) : '',
			'orderby'     => isset( $_REQUEST['orderby'] ) ? sanitize_key( wp_unslash( $_REQUEST['orderby'] ) ) : '',
			'order'       => isset( $_REQUEST['order'] ) ? sanitize_key( wp_unslash( $_REQUEST['order'] ) ) : '',
		];
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$filters = self::resolve_filters( $request );
		$sort    = self::resolve_order( $request );

		$result = RuleRepository::get_rules_filtered( array_filter( $filters ), $per_page, $page, $sort['orderby'], $sort['order'] );

		$this->items = $result['rows'];
		$this->set_pagination_args( [
			'total_items' => $result['total'],
			'per_page'    => $per_page,
		] );
		$this->_column_headers = [ $this->get_columns(), [], $this->get_sortable_columns() ];
	}
}
