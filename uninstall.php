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

// Another copy of this plugin is still here (the old or the new folder, or inside another plugin): it goes on with the
// same leads and settings.
require_once __DIR__ . '/includes/class-dfv-copies.php';
// The own folder says which copy this is. WP_UNINSTALL_PLUGIN does not: when several plugins are deleted at once, it
// stays the name of the first one.
if ( DFV_Copies::another( basename( __DIR__ ) ) ) {
	return;
}
// The same question about the option of DFV_Copies::HOME, without the class: when an older copy was deleted in the same
// request, its class is loaded, and it does not know the option.
$dfv_home = get_option( 'form_vault_home' );
if ( is_string( $dfv_home ) && '' !== $dfv_home && dirname( $dfv_home ) !== basename( __DIR__ ) && is_file( WP_PLUGIN_DIR . '/' . $dfv_home ) ) {
	return;
}

$dfv_settings     = get_option( 'dfv_settings', array() );
$dfv_should_purge = is_array( $dfv_settings ) && ! empty( $dfv_settings['purge_on_uninstall'] );

if ( ! $dfv_should_purge ) {
	return;
}

// Drop our custom table. The files of visitors in the folder of an old plugin stay: they are not ours, and the setting says so.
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
delete_option( 'dfv_checked' );
delete_option( 'dfv_folded' );
delete_option( 'dfv_onboarding_pending' );
delete_option( 'dfv_saving_since' );
delete_option( 'dfv_delete_plan' );
delete_option( 'dfv_cleanup_log' );
delete_option( 'dfv_files_left' );
delete_option( 'dfv_files_log' );
delete_option( 'form_vault_home' );
wp_clear_scheduled_hook( 'dfv_cleanup' );
delete_transient( 'dfv_import_result' );
