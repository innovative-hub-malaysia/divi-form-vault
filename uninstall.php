<?php
/**
 * Uninstall handler.
 *
 * Runs only when the user deletes the plugin from wp-admin. Respects the
 * "Delete all data on uninstall" setting: by default we KEEP the submissions
 * table and options (safe, non-destructive - a lead history is valuable and
 * PDPA deletion is meant to be a deliberate act). Only when the admin has
 * explicitly opted in do we drop the table and remove options.
 *
 * @package FormVault
 */

// Exit if not called by WordPress uninstall.
defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

// Another copy of this plugin is still here (the old or the new folder): it goes on with the same leads and settings.
require_once __DIR__ . '/includes/class-dfv-copies.php';
// The own folder says which copy this is. WP_UNINSTALL_PLUGIN does not: when several plugins are deleted at once, it
// stays the name of the first one.
if ( DFV_Copies::another( basename( __DIR__ ) ) ) {
	return;
}

$dfv_settings     = get_option( 'dfv_settings', array() );
$dfv_should_purge = is_array( $dfv_settings ) && ! empty( $dfv_settings['purge_on_uninstall'] );

if ( ! $dfv_should_purge ) {
	return;
}

// Drop our custom table.
if ( ! class_exists( 'DFV_Install', false ) ) {
	require_once __DIR__ . '/includes/class-dfv-install.php';
}
DFV_Install::drop_table();

// Remove our options.
delete_option( 'dfv_settings' );
delete_option( 'dfv_version' );
delete_option( 'dfv_db_version' );
delete_option( 'dfv_install_error' );
delete_option( 'dfv_import_state' );
delete_option( 'dfv_import_copied' );
delete_option( 'dfv_onboarding_pending' );
delete_option( 'dfv_saving_since' );
delete_option( 'dfv_delete_plan' );
delete_option( 'dfv_cleanup_log' );
wp_clear_scheduled_hook( 'dfv_cleanup' );
delete_transient( 'dfv_import_result' );
