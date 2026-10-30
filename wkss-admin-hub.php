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
defined( 'WKSS_ADMIN_HUB_ASSET_VERSION' ) || define( 'WKSS_ADMIN_HUB_ASSET_VERSION', 'ms039-hub-assets-1.0.1' );
defined( 'WKSS_ADMIN_HUB_ASSET_IMPLEMENTATION' ) || define( 'WKSS_ADMIN_HUB_ASSET_IMPLEMENTATION', 'ms039-hub-assets-1.0.1' );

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
		global $menu;
		foreach ( (array) $menu as $menu_item ) {
			if ( isset( $menu_item[2] ) && 'woocommerce' === $menu_item[2] ) {
				return 'woocommerce';
			}
		}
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
		global $menu, $submenu;
		$parent_slug = wkss_admin_hub_parent_slug();
		if ( 'woocommerce' === $parent_slug ) {
			foreach ( isset( $submenu['woocommerce'] ) ? (array) $submenu['woocommerce'] : array() as $submenu_item ) {
				if ( isset( $submenu_item[2] ) && WKSS_ADMIN_HUB_SLUG === $submenu_item[2] ) {
					return;
				}
			}
			add_submenu_page( 'woocommerce', 'WKSS', 'WKSS', WKSS_ADMIN_HUB_CAPABILITY, WKSS_ADMIN_HUB_SLUG, 'wkss_render_admin_hub_page' );
			return;
		}
		foreach ( (array) $menu as $menu_item ) {
			if ( isset( $menu_item[2] ) && WKSS_ADMIN_HUB_SLUG === $menu_item[2] ) {
				return;
			}
		}
		add_menu_page( 'WKSS', 'WKSS', WKSS_ADMIN_HUB_CAPABILITY, WKSS_ADMIN_HUB_SLUG, 'wkss_render_admin_hub_page', 'dashicons-admin-generic', 58 );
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
		global $submenu;
		if ( ! wkss_admin_hub_contract_is_compatible() ) {
			return;
		}
		if ( 'woocommerce' !== wkss_admin_hub_parent_slug() ) {
			wkss_admin_hub_ensure_parent();
			return;
		}

		wkss_admin_hub_ensure_parent();
		$existing = array();
		foreach ( isset( $submenu['woocommerce'] ) ? (array) $submenu['woocommerce'] : array() as $item ) {
			if ( isset( $item[2] ) ) {
				$existing[ $item[2] ] = true;
			}
		}
		foreach ( isset( $submenu[ WKSS_ADMIN_HUB_SLUG ] ) ? (array) $submenu[ WKSS_ADMIN_HUB_SLUG ] : array() as $item ) {
			if ( isset( $item[2] ) && WKSS_ADMIN_HUB_SLUG !== $item[2] && ! isset( $existing[ $item[2] ] ) ) {
				$submenu['woocommerce'][] = $item;
				$existing[ $item[2] ] = true;
			}
		}
		unset( $submenu[ WKSS_ADMIN_HUB_SLUG ] );
		remove_menu_page( WKSS_ADMIN_HUB_SLUG );
	}
}

if ( ! function_exists( 'wkss_admin_hub_parent_file' ) ) {
	function wkss_admin_hub_parent_file( $parent_file ) {
		if ( ! wkss_admin_hub_contract_is_compatible() ) {
			return $parent_file;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only menu highlighting; no state change.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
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
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only menu highlighting; no state change.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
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
		if ( ! wkss_admin_hub_contract_is_compatible() || 'woocommerce' !== wkss_admin_hub_parent_slug() ) {
			return;
		}

		$handle = WKSS_ADMIN_HUB_ASSET_ID;
		$style_registered = wp_style_is( $handle, 'registered' );
		$script_registered = wp_script_is( $handle, 'registered' );
		if ( $style_registered xor $script_registered ) {
			$GLOBALS['wkss_admin_hub_asset_conflict'] = 'partial-registration';
			return;
		}

		if ( $style_registered && $script_registered ) {
			global $wp_styles, $wp_scripts;
			$style = isset( $wp_styles->registered[ $handle ] ) ? $wp_styles->registered[ $handle ] : null;
			$script = isset( $wp_scripts->registered[ $handle ] ) ? $wp_scripts->registered[ $handle ] : null;
			if ( ! $style || ! $script || WKSS_ADMIN_HUB_ASSET_VERSION !== (string) $style->ver || WKSS_ADMIN_HUB_ASSET_VERSION !== (string) $script->ver ) {
				$GLOBALS['wkss_admin_hub_asset_conflict'] = 'version-mismatch';
				return;
			}
			$style_contract = isset( $style->extra['wkss_admin_hub_contract'] ) ? (string) $style->extra['wkss_admin_hub_contract'] : '';
			$script_contract = isset( $script->extra['wkss_admin_hub_contract'] ) ? (string) $script->extra['wkss_admin_hub_contract'] : '';
			$style_implementation = isset( $style->extra['wkss_admin_hub_implementation'] ) ? (string) $style->extra['wkss_admin_hub_implementation'] : '';
			$script_implementation = isset( $script->extra['wkss_admin_hub_implementation'] ) ? (string) $script->extra['wkss_admin_hub_implementation'] : '';
			$style_provider = isset( $style->extra['wkss_admin_hub_provider'] ) ? (string) $style->extra['wkss_admin_hub_provider'] : '';
			$script_provider = isset( $script->extra['wkss_admin_hub_provider'] ) ? (string) $script->extra['wkss_admin_hub_provider'] : '';
			if ( WKSS_ADMIN_HUB_CONTRACT_VERSION !== $style_contract || $style_contract !== $script_contract || WKSS_ADMIN_HUB_ASSET_IMPLEMENTATION !== $style_implementation || $style_implementation !== $script_implementation || '' === $style_provider || $style_provider !== $script_provider ) {
				$GLOBALS['wkss_admin_hub_asset_conflict'] = 'provider-or-content-mismatch';
				return;
			}
			wp_enqueue_style( $handle );
			wp_enqueue_script( $handle );
			$GLOBALS['wkss_admin_hub_asset_provider'] = $style_provider;
			return;
		}

		$base_url = plugin_dir_url( __FILE__ ) . 'assets/';
		wp_register_style( $handle, $base_url . 'wkss-admin-hub.css', array(), WKSS_ADMIN_HUB_ASSET_VERSION );
		wp_register_script( $handle, $base_url . 'wkss-admin-hub.js', array(), WKSS_ADMIN_HUB_ASSET_VERSION, true );
		wp_style_add_data( $handle, 'wkss_admin_hub_contract', WKSS_ADMIN_HUB_CONTRACT_VERSION );
		wp_script_add_data( $handle, 'wkss_admin_hub_contract', WKSS_ADMIN_HUB_CONTRACT_VERSION );
		wp_style_add_data( $handle, 'wkss_admin_hub_implementation', WKSS_ADMIN_HUB_ASSET_IMPLEMENTATION );
		wp_script_add_data( $handle, 'wkss_admin_hub_implementation', WKSS_ADMIN_HUB_ASSET_IMPLEMENTATION );
		wp_style_add_data( $handle, 'wkss_admin_hub_provider', 'wkss-japan-address-helper' );
		wp_script_add_data( $handle, 'wkss_admin_hub_provider', 'wkss-japan-address-helper' );

		$slugs = array();
		foreach ( wkss_admin_hub_get_entries() as $entry ) {
			if ( WKSS_ADMIN_HUB_SLUG !== $entry['slug'] && current_user_can( $entry['capability'] ) ) {
				$slugs[] = $entry['slug'];
			}
		}
		$config = array(
			'contractVersion' => WKSS_ADMIN_HUB_CONTRACT_VERSION,
			'assetVersion' => WKSS_ADMIN_HUB_ASSET_VERSION,
			'slugs' => array_values( array_unique( $slugs ) ),
		);
		wp_add_inline_script( $handle, 'window.wkssAdminHubConfig=window.wkssAdminHubConfig||' . wp_json_encode( $config ) . ';', 'before' );
		wp_enqueue_style( $handle );
		wp_enqueue_script( $handle );
		$GLOBALS['wkss_admin_hub_asset_provider'] = 'wkss-japan-address-helper';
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
		remove_action( 'admin_enqueue_scripts', 'wkss_admin_hub_enqueue_assets' );
		if ( empty( $GLOBALS['wkss_admin_hub_contract_hooks_registered'] ) && wkss_admin_hub_contract_is_compatible() ) {
			add_action( 'admin_init', 'wkss_admin_hub_maybe_upgrade', 5 );
			add_action( 'admin_menu', 'wkss_admin_hub_ensure_parent', 70 );
			add_action( 'admin_menu', 'wkss_admin_hub_reconcile_parent', 998 );
			add_action( 'admin_menu', 'wkss_admin_hub_sort_registered_submenus', 999 );
			add_filter( 'parent_file', 'wkss_admin_hub_parent_file', 999 );
			add_filter( 'submenu_file', 'wkss_admin_hub_submenu_file', 999 );
			add_action( 'admin_enqueue_scripts', 'wkss_admin_hub_enqueue_assets', 20 );
			$GLOBALS['wkss_admin_hub_contract_hooks_registered'] = true;
		}
	}
}

if ( empty( $GLOBALS['wkss_admin_hub_contract_boot_registered'] ) ) {
	$GLOBALS['wkss_admin_hub_contract_boot_registered'] = true;
	add_action( 'plugins_loaded', 'wkss_admin_hub_remove_legacy_hooks', PHP_INT_MAX );
}
