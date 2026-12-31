<?php
/**
 * Fired during plugin deactivation.
 *
 * Deactivating is safe and reversible: we never drop the submissions table or
 * delete any data here. Because the capture side is only ever a set of runtime
 * hooks, not loading them is enough to stop capturing. Data removal happens
 * only on uninstall, and only when the admin has opted in (see uninstall.php).
 *
 * @package FormVault
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class DFV_Deactivator
 */
class DFV_Deactivator {

	/**
	 * Run on deactivation. The single, obvious home for cleanup that must stay
	 * non-destructive.
	 */
	public static function deactivate() {
		// No data is removed on deactivation by design. Only the timer of the daily clean-up goes.
		wp_clear_scheduled_hook( 'dfv_cleanup' );
	}
}
