<?php
/**
 * Normal uninstall cleanup for WKSS Japan Address Helper.
 *
 * User settings and the postal-code database are intentionally retained so a
 * reinstall can resume operation. Administrators who need complete removal
 * must use the explicit complete-delete action before deleting the plugin.
 *
 * @package WKSS_Japan_Address_Helper
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'wkjpah_import_lock' );
delete_site_transient( 'wkjpah_update_consent' );

