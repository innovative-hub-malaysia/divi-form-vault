<?php
/**
 * Public functions for other plugins, for example GuardNgin. They only read, except form_vault_import_step() and the
 * three form_vault_mark_*().
 *
 * Use them with function_exists(), and not before the hook `init`. Not in the main file: PHP declares a function there
 * even when the file stops at its first lines, and then a second copy of this plugin would be a fatal error.
 *
 * And there is the action form_vault_import_complete: every enquiry of the old plugin is here now.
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
 *     @type int[]    $unsent        Leads whose email was not sent, or maybe not, and nobody said "done" in Form Vault:
 *                                   open = how many, first and last = when the first and the last one came. Each enquiry
 *                                   once, also when the old plugin saved it twice.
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
		'unsent'        => array(
			'open'  => 0,
			'first' => 0,
			'last'  => 0,
		),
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
		$status['unsent']  = DFV_Store::span( array( 'mail' => 'open', 'is_spam' => DFV_Store::LEAD ) );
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

/**
 * How far is the import from the old plugins "Divi Contact Form DB" and "Advanced CF7 DB"? Only reads, and gives only
 * numbers and the names of these plugins. A website can have both: then all numbers are for both together.
 *
 * @return array {
 *     @type int      $found    Enquiries in the old plugins now, without the trash.
 *     @type string[] $plugins  Names of the old plugins that have them, also when they are off or deleted.
 *     @type bool     $readable Did the database answer? If not, the other values say nothing.
 *     @type bool     $running  It began and is not at the end.
 *     @type bool     $done     It came to the end.
 *     @type bool     $complete Every enquiry of the old plugins was copied. Only then an old plugin may be switched off.
 *     @type int      $moved    How many of them were copied, also those that somebody deleted here later.
 *     @type int      $left     How many could not be copied. They are only in the old plugins.
 * }
 */
function form_vault_import_status() {
	if ( ! class_exists( 'DFV_Store', false ) ) {
		return array(
			'found'    => 0,
			'plugins'  => array(),
			'readable' => false,
			'running'  => false,
			'done'     => false,
			'complete' => false,
			'moved'    => 0,
			'left'     => 0,
		);
	}
	require_once DFV_PLUGIN_DIR . 'includes/class-dfv-import.php';
	return DFV_Import::numbers();
}

/**
 * Copy the next piece of the old enquiries. Call it again while `running` is true, also in a later request: it goes on
 * where it stopped, and nothing is copied twice. It changes nothing in the old plugin and does not switch it off.
 *
 * It does not ask who calls. The caller must check the rights of the person, and the nonce.
 *
 * @return array As form_vault_import_status(), and ok: false = nothing was copied now. Another window does it at this
 *               moment, the database did not answer, or there are no old enquiries.
 */
function form_vault_import_step() {
	$ok = false;
	if ( class_exists( 'DFV_Store', false ) && DFV_Install::table_exists() ) {
		require_once DFV_PLUGIN_DIR . 'includes/class-dfv-import.php';
		$ok = '' === DFV_Import::run()['error'];
		if ( $ok ) {
			delete_option( 'dfv_onboarding_pending' ); // The offer in wp-admin to do it.
		}
	}
	return form_vault_import_status() + array( 'ok' => $ok );
}

/**
 * Mark leads whose email did not go out. They are under "Needs you now" in Form Vault until a person says "done".
 *
 * What Contact Form 7 says about its own leads, spam and tests stay as they are. A lead that a person marked as done is
 * not opened again. It does not ask who calls.
 *
 * @param int[] $times Unix times: every lead that was saved in one of these seconds.
 * @param int   $id    And the lead with this number, from the action dfv_submission_captured.
 * @return int How many of these enquiries are known as not sent now, also the ones that are done. Two copies of the old
 *             plugin count once.
 */
function form_vault_mark_unsent( array $times, $id = 0 ) {
	return class_exists( 'DFV_Marks', false ) && DFV_Install::table_exists() ? DFV_Marks::mark( 'failed', $times, (int) $id ) : 0;
}

/**
 * Mark leads whose email went out. The same as form_vault_mark_unsent(), but a lead that is known as not sent stays so.
 *
 * @param int[] $times Unix times: every lead that was saved in one of these seconds.
 * @param int   $id    And the lead with this number.
 * @return int How many of these enquiries are known as sent now.
 */
function form_vault_mark_sent( array $times, $id = 0 ) {
	return class_exists( 'DFV_Marks', false ) && DFV_Install::table_exists() ? DFV_Marks::mark( 'sent', $times, (int) $id ) : 0;
}

/**
 * Every email that failed in this time was given to form_vault_mark_unsent(). A lead of this time without a mark is shown
 * as "No failure found" and not as "Not checked yet". It does not say that its email was sent.
 *
 * Call it as often as needed, the periods are put together. They are forgotten when new enquiries of the old plugin come
 * in, because nobody compared these: after the action form_vault_import_complete give the whole time again.
 *
 * @param int $from Unix time.
 * @param int $to   Unix time. A later time than now counts as now.
 * @return bool Was it saved?
 */
function form_vault_mark_checked( $from, $to ) {
	return class_exists( 'DFV_Marks', false ) && DFV_Marks::checked( $from, $to );
}
