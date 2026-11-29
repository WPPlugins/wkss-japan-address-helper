<?php
/** WKSS shared admin hub contract 1.0.0. */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$wkss_hub_required_api = array(
	'wkss_admin_hub_get_entries',
	'wkss_admin_hub_parent_slug',
	'wkss_admin_hub_ensure_parent',
	'wkss_admin_hub_add_submenu',
	'wkss_render_admin_hub_page',
);
$wkss_hub_had_api = false;
foreach ( $wkss_hub_required_api as $wkss_hub_function ) {
	if ( function_exists( $wkss_hub_function ) ) {
		$wkss_hub_had_api = true;
		break;
	}
}
$wkjpah_native_hub_can_own_api = ! $wkss_hub_had_api;
if (
	( defined( 'WKSS_ADMIN_HUB_CONTRACT_VERSION' ) && '1.0.0' !== WKSS_ADMIN_HUB_CONTRACT_VERSION ) ||
	( $wkss_hub_had_api && ! defined( 'WKSS_ADMIN_HUB_CONTRACT_VERSION' ) )
) {
	$GLOBALS['wkss_admin_hub_contract_conflict'] = true;
}
unset( $wkss_hub_required_api, $wkss_hub_function, $wkss_hub_had_api );

defined( 'WKSS_ADMIN_HUB_SLUG' ) || define( 'WKSS_ADMIN_HUB_SLUG', 'wkss' );
defined( 'WKSS_ADMIN_HUB_CAPABILITY' ) || define( 'WKSS_ADMIN_HUB_CAPABILITY', 'wkss_access_admin_menu' );
defined( 'WKSS_ADMIN_HUB_COLOR' ) || define( 'WKSS_ADMIN_HUB_COLOR', '#00AEEF' );
defined( 'WKSS_ADMIN_HUB_CONTRACT_VERSION' ) || define( 'WKSS_ADMIN_HUB_CONTRACT_VERSION', '1.0.0' );
defined( 'WKSS_ADMIN_HUB_CAPABILITY_SCHEMA_OPTION' ) || define( 'WKSS_ADMIN_HUB_CAPABILITY_SCHEMA_OPTION', 'wkss_admin_capability_schema_version' );
defined( 'WKSS_ADMIN_HUB_CAPABILITY_SCHEMA_VERSION' ) || define( 'WKSS_ADMIN_HUB_CAPABILITY_SCHEMA_VERSION', 1 );
defined( 'WKSS_ADMIN_HUB_ASSET_ID' ) || define( 'WKSS_ADMIN_HUB_ASSET_ID', 'wkss-admin-hub' );
defined( 'WKSS_ADMIN_HUB_ASSET_VERSION' ) || define( 'WKSS_ADMIN_HUB_ASSET_VERSION', 'ms039-native-hub-2.0.0' );
defined( 'WKSS_ADMIN_HUB_ASSET_IMPLEMENTATION' ) || define( 'WKSS_ADMIN_HUB_ASSET_IMPLEMENTATION', 'ms039-native-hub-2.0.0' );
if ( $wkjpah_native_hub_can_own_api && ! defined( 'WKSS_ADMIN_HUB_NATIVE_LAYOUT_VERSION' ) ) {
	define( 'WKSS_ADMIN_HUB_NATIVE_LAYOUT_VERSION', '2.0.0' );
}
unset( $wkjpah_native_hub_can_own_api );

if ( ! function_exists( 'wkss_admin_hub_get_entries' ) ) {
	function wkss_admin_hub_get_entries() {
		$raw_entries = apply_filters( 'wkss_admin_hub_entries', array() );
		$entries = array();
		$seen_slugs = array();
		if ( ! is_array( $raw_entries ) ) {
			return $entries;
		}
		foreach ( $raw_entries as $key => $entry ) {
			if ( ! is_string( $key ) || '' === $key || sanitize_key( $key ) !== $key || ! is_array( $entry ) ) {
				continue;
			}
			if ( ! array_key_exists( 'label', $entry ) || ! array_key_exists( 'slug', $entry ) || ! array_key_exists( 'capability', $entry ) || ! array_key_exists( 'order', $entry ) ) {
				continue;
			}
			if ( ! is_string( $entry['label'] ) || ! is_string( $entry['slug'] ) || ! is_string( $entry['capability'] ) || ! is_numeric( $entry['order'] ) ) {
				continue;
			}
			$label = sanitize_text_field( $entry['label'] );
			$slug = $entry['slug'];
			$capability = trim( $entry['capability'] );
			if ( '' === trim( $label ) || '' === $slug || sanitize_key( $slug ) !== $slug || '' === $capability || isset( $seen_slugs[ $slug ] ) ) {
				continue;
			}
			$seen_slugs[ $slug ] = true;
			$entries[ $key ] = array(
				'label' => $label,
				'slug' => $slug,
				'capability' => $capability,
				'order' => (int) $entry['order'],
			);
		}
		$keys = array_keys( $entries );
		usort(
			$keys,
			static function ( $left_key, $right_key ) use ( $entries ) {
				$left = $entries[ $left_key ];
				$right = $entries[ $right_key ];
				if ( $left['order'] !== $right['order'] ) {
					return $left['order'] <=> $right['order'];
				}
				$label_result = strcmp( $left['label'], $right['label'] );
				return 0 !== $label_result ? $label_result : strcmp( $left_key, $right_key );
			}
		);
		$sorted = array();
		foreach ( $keys as $key ) {
			$sorted[ $key ] = $entries[ $key ];
		}
		return $sorted;
	}
}

if ( ! function_exists( 'wkss_admin_hub_parent_slug' ) ) {
	function wkss_admin_hub_parent_slug() {
		return WKSS_ADMIN_HUB_SLUG;
	}
}

if ( ! function_exists( 'wkss_render_admin_hub_page' ) ) {
	function wkss_render_admin_hub_page() {
		if ( ! current_user_can( WKSS_ADMIN_HUB_CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'wkss-japan-address-helper' ), '', array( 'response' => 403 ) );
		}
		echo '<div class="wrap"><h1>WKSS</h1><div class="card"><ul>';
		foreach ( wkss_admin_hub_get_entries() as $entry ) {
			if ( current_user_can( $entry['capability'] ) ) {
				echo '<li><a href="' . esc_url( admin_url( 'admin.php?page=' . $entry['slug'] ) ) . '">' . esc_html( $entry['label'] ) . '</a></li>';
			}
		}
		echo '</ul></div></div>';
	}
}

if ( ! function_exists( 'wkss_admin_hub_ensure_parent' ) ) {
	function wkss_admin_hub_ensure_parent() {
		global $menu;
		foreach ( (array) $menu as $menu_item ) {
			if ( isset( $menu_item[2] ) && WKSS_ADMIN_HUB_SLUG === $menu_item[2] ) {
				return;
			}
		}
		add_menu_page( 'WKSS', 'WKSS', WKSS_ADMIN_HUB_CAPABILITY, WKSS_ADMIN_HUB_SLUG, 'wkss_render_admin_hub_page', 'dashicons-admin-generic', 58 );
	}
}

if ( ! function_exists( 'wkss_admin_hub_reorder_top_menu' ) ) {
	function wkss_admin_hub_reorder_top_menu( $menu_order ) {
		if ( ! is_array( $menu_order ) ) {
			return $menu_order;
		}
		$wkss_index = array_search( WKSS_ADMIN_HUB_SLUG, $menu_order, true );
		$woo_index  = array_search( 'woocommerce', $menu_order, true );
		if ( false === $wkss_index || false === $woo_index ) {
			return $menu_order;
		}
		array_splice( $menu_order, $wkss_index, 1 );
		$woo_index = array_search( 'woocommerce', $menu_order, true );
		array_splice( $menu_order, $woo_index + 1, 0, array( WKSS_ADMIN_HUB_SLUG ) );
		return $menu_order;
	}
}

if ( ! function_exists( 'wkss_admin_hub_add_submenu' ) ) {
	function wkss_admin_hub_add_submenu( $page_title, $menu_title, $capability, $slug, $callback ) {
		wkss_admin_hub_ensure_parent();
		return add_submenu_page( wkss_admin_hub_parent_slug(), $page_title, $menu_title, $capability, $slug, $callback );
	}
}

if ( ! function_exists( 'wkss_admin_hub_contract_is_compatible' ) ) {
	function wkss_admin_hub_contract_is_compatible() {
		if ( ! empty( $GLOBALS['wkss_admin_hub_contract_conflict'] ) || ! defined( 'WKSS_ADMIN_HUB_CONTRACT_VERSION' ) || '1.0.0' !== WKSS_ADMIN_HUB_CONTRACT_VERSION ) {
			return false;
		}
		$signatures = array(
			'wkss_admin_hub_get_entries' => 0,
			'wkss_admin_hub_parent_slug' => 0,
			'wkss_admin_hub_ensure_parent' => 0,
			'wkss_admin_hub_add_submenu' => 5,
			'wkss_render_admin_hub_page' => 0,
		);
		try {
			foreach ( $signatures as $function_name => $parameter_count ) {
				if ( ! is_callable( $function_name ) ) {
					return false;
				}
				$reflection = new ReflectionFunction( $function_name );
				if ( $parameter_count !== $reflection->getNumberOfParameters() || $parameter_count !== $reflection->getNumberOfRequiredParameters() ) {
					return false;
				}
			}
			$parent_slug = wkss_admin_hub_parent_slug();
			if ( 'woocommerce' !== $parent_slug && WKSS_ADMIN_HUB_SLUG !== $parent_slug ) {
				return false;
			}
			return is_array( wkss_admin_hub_get_entries() );
		} catch ( Throwable $error ) {
			return false;
		}
	}
}

if ( ! function_exists( 'wkss_admin_hub_grant_capability' ) ) {
	function wkss_admin_hub_grant_capability() {
		$administrator = get_role( 'administrator' );
		if ( $administrator && ! $administrator->has_cap( WKSS_ADMIN_HUB_CAPABILITY ) ) {
			$administrator->add_cap( WKSS_ADMIN_HUB_CAPABILITY );
		}
		update_option( WKSS_ADMIN_HUB_CAPABILITY_SCHEMA_OPTION, 1, false );
	}
}

if ( ! function_exists( 'wkss_admin_hub_maybe_upgrade' ) ) {
	function wkss_admin_hub_maybe_upgrade() {
		$administrator = get_role( 'administrator' );
		$stored = get_option( WKSS_ADMIN_HUB_CAPABILITY_SCHEMA_OPTION, null );
		if ( 1 === (int) $stored && $administrator && $administrator->has_cap( WKSS_ADMIN_HUB_CAPABILITY ) ) {
			return;
		}
		wkss_admin_hub_grant_capability();
	}
}

if ( ! function_exists( 'wkss_admin_hub_sort_registered_submenus' ) ) {
	function wkss_admin_hub_sort_registered_submenus() {
		global $submenu;
		if ( ! wkss_admin_hub_contract_is_compatible() ) {
			return;
		}
		$parent_slug = wkss_admin_hub_parent_slug();
		if ( empty( $submenu[ $parent_slug ] ) || ! is_array( $submenu[ $parent_slug ] ) ) {
			return;
		}
		$entries = wkss_admin_hub_get_entries();
		$entry_slugs = array();
		$entry_items = array();
		$remaining = array();
		$parent_offset = null;
		foreach ( $entries as $entry ) {
			$entry_slugs[] = $entry['slug'];
		}
		foreach ( array_values( $submenu[ $parent_slug ] ) as $item ) {
			$slug = isset( $item[2] ) ? $item[2] : '';
			if ( WKSS_ADMIN_HUB_SLUG === $slug ) {
				$parent_offset = count( $remaining );
				$remaining[] = $item;
			} elseif ( in_array( $slug, $entry_slugs, true ) && ! isset( $entry_items[ $slug ] ) ) {
				$entry_items[ $slug ] = $item;
			} else {
				$remaining[] = $item;
			}
		}
		$ordered = array();
		foreach ( $entries as $entry ) {
			if ( isset( $entry_items[ $entry['slug'] ] ) ) {
				$ordered[] = $entry_items[ $entry['slug'] ];
			}
		}
		if ( empty( $ordered ) ) {
			return;
		}
		$insert_at = null === $parent_offset ? count( $remaining ) : $parent_offset + 1;
		array_splice( $remaining, $insert_at, 0, $ordered );
		$submenu[ $parent_slug ] = $remaining;
	}
}

if ( ! function_exists( 'wkss_admin_hub_reconcile_parent' ) ) {
	function wkss_admin_hub_reconcile_parent() {
		if ( ! wkss_admin_hub_contract_is_compatible() ) {
			return;
		}
		wkss_admin_hub_ensure_parent();
	}
}

if ( ! function_exists( 'wkss_admin_hub_parent_file' ) ) {
	function wkss_admin_hub_parent_file( $parent_file ) {
		if ( ! wkss_admin_hub_contract_is_compatible() ) {
			return $parent_file;
		}
		global $pagenow;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only menu highlighting; no state change.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		if ( WKSS_ADMIN_HUB_SLUG === $page ) {
			return wkss_admin_hub_parent_slug();
		}
		// WAT's approved Tools entry keeps Tools as the current WordPress menu.
		if ( 'tools.php' === $pagenow ) {
			return $parent_file;
		}
		foreach ( wkss_admin_hub_get_entries() as $entry ) {
			if ( $page === $entry['slug'] ) {
				return wkss_admin_hub_parent_slug();
			}
		}
		return $parent_file;
	}
}

if ( ! function_exists( 'wkss_admin_hub_submenu_file' ) ) {
	function wkss_admin_hub_submenu_file( $submenu_file ) {
		if ( ! wkss_admin_hub_contract_is_compatible() ) {
			return $submenu_file;
		}
		global $pagenow;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only menu highlighting; no state change.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		if ( WKSS_ADMIN_HUB_SLUG === $page ) {
			return WKSS_ADMIN_HUB_SLUG;
		}
		if ( 'tools.php' === $pagenow ) {
			return $submenu_file;
		}
		foreach ( wkss_admin_hub_get_entries() as $entry ) {
			if ( $page === $entry['slug'] ) {
				return $entry['slug'];
			}
		}
		return $submenu_file;
	}
}


if ( ! function_exists( 'wkss_admin_hub_enqueue_assets' ) ) {
	function wkss_admin_hub_enqueue_assets() {
		// Native WordPress top-level/submenu rendering requires no shared CSS or JavaScript.
		return;
	}
}

/**
 * True only when the public API loaded for this request is the native layout.
 *
 * An older provider may win PHP's function declaration race. In that case WJAH
 * does not pretend it can safely re-parent callbacks registered by that API;
 * it disables the DOM transformer and preserves the standard legacy links.
 */
if ( ! function_exists( 'wkjpah_native_hub_layout_active' ) ) {
	function wkjpah_native_hub_layout_active() {
		if ( ! defined( 'WKSS_ADMIN_HUB_NATIVE_LAYOUT_VERSION' ) || '2.0.0' !== WKSS_ADMIN_HUB_NATIVE_LAYOUT_VERSION ) {
			return false;
		}
		return function_exists( 'wkss_admin_hub_parent_slug' ) && WKSS_ADMIN_HUB_SLUG === wkss_admin_hub_parent_slug();
	}
}

if ( ! function_exists( 'wkjpah_native_hub_disable_legacy_assets' ) ) {
	function wkjpah_native_hub_disable_legacy_assets() {
		$handle = defined( 'WKSS_ADMIN_HUB_ASSET_ID' ) ? WKSS_ADMIN_HUB_ASSET_ID : 'wkss-admin-hub';
		wp_dequeue_style( $handle );
		wp_dequeue_script( $handle );
		wp_deregister_style( $handle );
		wp_deregister_script( $handle );
	}
}

if ( ! function_exists( 'wkjpah_native_hub_enqueue_brand_style' ) ) {
	function wkjpah_native_hub_enqueue_brand_style() {
		wp_enqueue_style(
			'wkss-admin-hub-native-brand',
			plugin_dir_url( __FILE__ ) . 'assets/wkss-admin-hub-native.css',
			array(),
			'ms039-native-hub-brand-1.0.0'
		);
	}
}

if ( ! function_exists( 'wkjpah_native_hub_ensure_parent' ) ) {
	function wkjpah_native_hub_ensure_parent() {
		if ( wkjpah_native_hub_layout_active() ) {
			wkss_admin_hub_ensure_parent();
		}
	}
}

if ( ! function_exists( 'wkjpah_native_hub_reconcile_menu' ) ) {
	function wkjpah_native_hub_reconcile_menu() {
		if ( ! wkjpah_native_hub_layout_active() ) {
			return;
		}
		wkss_admin_hub_ensure_parent();
		wkss_admin_hub_sort_registered_submenus();
	}
}

if ( ! function_exists( 'wkjpah_native_hub_parent_file' ) ) {
	function wkjpah_native_hub_parent_file( $parent_file ) {
		return wkjpah_native_hub_layout_active() ? wkss_admin_hub_parent_file( $parent_file ) : $parent_file;
	}
}

if ( ! function_exists( 'wkjpah_native_hub_submenu_file' ) ) {
	function wkjpah_native_hub_submenu_file( $submenu_file ) {
		return wkjpah_native_hub_layout_active() ? wkss_admin_hub_submenu_file( $submenu_file ) : $submenu_file;
	}
}

if ( ! function_exists( 'wkjpah_native_hub_register_runtime_hooks' ) ) {
	function wkjpah_native_hub_register_runtime_hooks() {
		// Always stop the retired DOM transformer, including mixed-version requests.
		remove_action( 'admin_enqueue_scripts', 'wkss_admin_hub_enqueue_assets', 20 );
		remove_action( 'admin_head', 'wkss_admin_hub_admin_head' );
		remove_action( 'admin_head', 'wkss_admin_hub_admin_head_v3', 99 );
		remove_action( 'admin_footer', 'wkss_admin_hub_admin_footer', 999 );
		remove_action( 'admin_footer', 'wkss_admin_hub_admin_footer_v3', 1000 );
		add_action( 'admin_enqueue_scripts', 'wkjpah_native_hub_enqueue_brand_style', 19 );
		add_action( 'admin_enqueue_scripts', 'wkjpah_native_hub_disable_legacy_assets', PHP_INT_MAX );

		if ( ! wkjpah_native_hub_layout_active() || ! empty( $GLOBALS['wkjpah_native_hub_hooks_registered'] ) ) {
			return;
		}

		add_action( 'admin_init', 'wkss_admin_hub_maybe_upgrade', 5 );
		add_action( 'admin_menu', 'wkjpah_native_hub_ensure_parent', 70 );
		add_action( 'admin_menu', 'wkjpah_native_hub_reconcile_menu', 999 );
		add_filter( 'parent_file', 'wkjpah_native_hub_parent_file', 999 );
		add_filter( 'submenu_file', 'wkjpah_native_hub_submenu_file', 999 );
		add_filter( 'custom_menu_order', '__return_true' );
		add_filter( 'menu_order', 'wkss_admin_hub_reorder_top_menu', 999 );
		$GLOBALS['wkjpah_native_hub_hooks_registered'] = true;
	}
}

if ( ! function_exists( 'wkss_admin_hub_remove_legacy_hooks' ) ) {
	function wkss_admin_hub_remove_legacy_hooks() {
		remove_action( 'admin_menu', 'wkss_admin_hub_finalize_menu', 999 );
		remove_filter( 'parent_file', 'wkss_admin_hub_parent_file', 999 );
		remove_filter( 'submenu_file', 'wkss_admin_hub_submenu_file', 999 );
		remove_action( 'admin_head', 'wkss_admin_hub_admin_head' );
		remove_action( 'admin_head', 'wkss_admin_hub_admin_head_v3', 99 );
		remove_action( 'admin_footer', 'wkss_admin_hub_admin_footer', 999 );
		remove_action( 'admin_footer', 'wkss_admin_hub_admin_footer_v3', 1000 );
		remove_action( 'admin_enqueue_scripts', 'wkss_admin_hub_enqueue_assets', 20 );
		wkjpah_native_hub_register_runtime_hooks();
	}
}

if ( empty( $GLOBALS['wkss_admin_hub_contract_boot_registered'] ) ) {
	$GLOBALS['wkss_admin_hub_contract_boot_registered'] = true;
	add_action( 'plugins_loaded', 'wkss_admin_hub_remove_legacy_hooks', PHP_INT_MAX );
}

// This WJAH-specific bootstrap is deliberately independent from the shared
// first-provider global so an older provider cannot suppress the migration guard.
if ( empty( $GLOBALS['wkjpah_native_hub_boot_registered'] ) ) {
	$GLOBALS['wkjpah_native_hub_boot_registered'] = true;
	add_action( 'plugins_loaded', 'wkjpah_native_hub_register_runtime_hooks', PHP_INT_MAX );
}

