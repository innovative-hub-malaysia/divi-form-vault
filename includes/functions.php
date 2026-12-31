<?php
/**
 * Public functions for other plugins, for example GuardNgin. They only read.
 *
 * Use them with function_exists(), and not before the hook `init`. Not in the main file: PHP declares a function there
 * even when the file stops at its first lines, and then a second copy of this plugin would be a fatal error.
 *
 * @package FormVault
 */

defined( 'ABSPATH' ) || exit;

/**
 * State of the vault in numbers. Never a name, an email address or a text of a visitor.
 *
 * Times are Unix times, 0 = there is none. Leads are submissions that are not spam and not a test.
 *
 * @return array {
 *     @type string   $version       Version of this plugin.
 *     @type string[] $sources       Forms it saves now: divi, cf7. Empty = it saves nothing.
 *     @type bool     $healthy       Is the table there and can it be read?
 *     @type int      $saves_since   Since when this website saves its enquiries.
 *     @type int      $leads_30_days Leads in the last 30 days.
 *     @type int      $last_lead     Time of the last lead.
 *     @type int      $oldest_lead   Time of the oldest lead.
 * }
 */
function form_vault_status() {
	$status = array(
		'version'       => DFV_VERSION,
		'sources'       => array(),
		'healthy'       => false,
		'saves_since'   => 0,
		'leads_30_days' => 0,
		'last_lead'     => 0,
		'oldest_lead'   => 0,
	);
	if ( ! class_exists( 'DFV_Store', false ) || ! class_exists( 'DFV_Plugin', false ) ) {
		return $status;
	}
	$status['sources']     = DFV_Plugin::sources();
	$status['saves_since'] = (int) get_option( DFV_Install::SINCE_OPTION );
	$numbers               = DFV_Install::table_exists() ? DFV_Store::numbers() : null;
	if ( $numbers ) {
		$status['healthy'] = ! get_option( DFV_Install::ERROR_OPTION );
		$status            = array_merge( $status, $numbers );
	}
	return $status;
}

/**
 * Did a test of this form arrive in the vault?
 *
 * For a plugin that sent a test itself: remember the time, send the test, then ask. No secret and no number has to go
 * through the form for this.
 *
 * @param string|int $form_id Form: the post ID of a form of Contact Form 7, or the ID of a Divi form.
 * @param int        $since   Unix time just before the test was sent.
 * @return bool
 */
function form_vault_has_test( $form_id, $since ) {
	return class_exists( 'DFV_Store', false ) && DFV_Install::table_exists() && DFV_Store::has_test( (string) $form_id, (int) $since );
}
