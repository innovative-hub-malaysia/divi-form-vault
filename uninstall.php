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

// Our own folder, with the files of Divi forms. Only names that we made.
$dfv_dir = wp_upload_dir( null, false )['basedir'] . '/form-vault-files';
foreach ( array( $dfv_dir . '/new', $dfv_dir ) as $dfv_folder ) {
	if ( is_link( $dfv_folder ) || ! is_dir( $dfv_folder ) ) {
		continue;
	}
	foreach ( (array) scandir( $dfv_folder ) as $dfv_file ) {
		if ( preg_match( '/^(fv-[0-9a-f]{32}|[0-9a-f]{64})\.(jpg|png|pdf)$/D', (string) $dfv_file ) ) {
			wp_delete_file( $dfv_folder . '/' . $dfv_file );
		}
	}
	if ( array_diff( (array) scandir( $dfv_folder ), array( '.', '..', '.htaccess', 'index.php', 'check.pdf', 'new' ) ) || is_dir( $dfv_folder . '/new' ) ) {
		continue; // Something of somebody else is in it. Then it stays closed.
	}
	foreach ( array( '.htaccess', 'index.php', 'check.pdf' ) as $dfv_file ) {
		wp_delete_file( $dfv_folder . '/' . $dfv_file );
	}
	@rmdir( $dfv_folder ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- false is no harm.
}

// Remove our options.
foreach ( array( 'dfv_settings', 'dfv_version', 'dfv_db_version', 'dfv_install_error', 'dfv_import_state', 'dfv_import_copied', 'dfv_checked', 'dfv_folded', 'dfv_onboarding_pending', 'dfv_saving_since', 'dfv_delete_plan', 'dfv_cleanup_log', 'dfv_files_left', 'dfv_files_log', 'form_vault_home' ) as $dfv_option ) {
	delete_option( $dfv_option );
}
wp_clear_scheduled_hook( 'dfv_cleanup' );
delete_transient( 'dfv_import_result' );
delete_transient( 'dfv_upload_open' );
