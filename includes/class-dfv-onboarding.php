<?php
/**
 * First-activation onboarding: offer the one-click import.
 *
 * Flow (SPEC 5.1b): on first activation, if old "Divi Contact Form DB" data is
 * detected, an admin notice offers a one-click Import. It copies the history in
 * pieces, one per page load (the Data & Privacy tab shows how far it is), and
 * when everything is copied it deactivates the old plugin; if that is not
 * possible a clear manual-deactivation notice is shown instead. The old data is
 * always left intact.
 *
 * @package FormVault
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class DFV_Onboarding
 */
class DFV_Onboarding {

	const PENDING_OPTION = 'dfv_onboarding_pending';
	const NONCE_ACT      = 'dfv_run_import';

	/**
	 * Hook registration.
	 */
	public static function init() {
		DFV_Import::remember();
		add_action( 'admin_notices', array( __CLASS__, 'maybe_notice' ) );
		add_action( 'admin_post_dfv_run_import', array( __CLASS__, 'handle_import' ) );
		add_action( 'admin_post_dfv_dismiss_onboarding', array( __CLASS__, 'handle_dismiss' ) );
	}

	/**
	 * Render the onboarding / result notices.
	 */
	public static function maybe_notice() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		// Import-result notice - a TRUE one-shot: the result lives in a
		// transient that is deleted on first render, so a page refresh (or a
		// bookmarked URL) can never resurrect it. Never driven by query args.
		$result = get_transient( 'dfv_import_result' );
		if ( is_array( $result ) ) {
			delete_transient( 'dfv_import_result' );

			echo '<div class="notice ' . ( '' === $result['error'] && DFV_Import::complete( $result ) ? 'notice-success' : 'notice-warning' ) . ' is-dismissible"><p><strong>Form Vault:</strong> ';
			if ( '' !== $result['error'] ) {
				echo esc_html( $result['error'] ) . '</p></div>';
				return;
			}
			echo esc_html( self::result_text( $result ) );
			/* translators: %s: number of enquiries. */
			echo ' ' . esc_html( sprintf( __( 'New now: %s. The old copies are still there.', 'form-vault' ), number_format_i18n( $result['imported'] ) ) );
			if ( ! empty( $result['deactivated'] ) ) {
				echo ' ' . esc_html( _n( 'The old plugin is switched off now, because Form Vault saves every new enquiry.', 'The old plugins are switched off now, because Form Vault saves every new enquiry.', $result['deactivated'], 'form-vault' ) );
			} elseif ( DFV_Import::complete( $result ) && DFV_Import::active_plugins( array_keys( $result['ends'] ) ) ) {
				echo ' <strong>' . esc_html__( 'Please deactivate the old plugin on the Plugins page. It could not be switched off from here.', 'form-vault' ) . '</strong>';
			}
			echo '</p></div>';
			return;
		}

		// The standing onboarding offer.
		if ( ! get_option( self::PENDING_OPTION ) ) {
			return;
		}

		$state = DFV_Import::state();
		if ( ! empty( $state['done'] ) ) {
			delete_option( self::PENDING_OPTION );
			return;
		}

		$srcs = DFV_Import::sources();
		if ( ! $srcs ) {
			// Nothing detected - stay QUIET but keep the pending flag. Never
			// self-dismiss on a failed detection: if the old data exists in a
			// shape we learn about later (or the old plugin is activated
			// after us), the offer must still appear. Only a completed import
			// or an explicit "Not now" ends onboarding.
			return;
		}

		$import_url  = wp_nonce_url( admin_url( 'admin-post.php?action=dfv_run_import' ), self::NONCE_ACT );
		$dismiss_url = wp_nonce_url( admin_url( 'admin-post.php?action=dfv_dismiss_onboarding' ), self::NONCE_ACT );

		echo '<div class="notice notice-info"><p><strong>Form Vault:</strong> ';
		echo esc_html( self::offer_text( $srcs ) );
		echo '</p><p>';
		echo '<a href="' . esc_url( $import_url ) . '" class="button button-primary">' . esc_html__( 'Import now', 'form-vault' ) . '</a> ';
		echo '<a href="' . esc_url( $dismiss_url ) . '" class="button">' . esc_html__( 'Not now', 'form-vault' ) . '</a>';
		echo '</p></div>';
	}

	/**
	 * What the import will do. Shown before a person presses the button.
	 *
	 * @param array[] $srcs Descriptors, see DFV_Import::sources().
	 * @return string
	 */
	public static function offer_text( array $srcs ) {
		$text = '';
		foreach ( DFV_Import::plugins( $srcs ) as $i => $plugin ) {
			/* translators: 1: name of a plugin, 2: number of enquiries. */
			$text .= sprintf( _n( 'The old plugin "%1$s" saved %2$s enquiry here.', 'The old plugin "%1$s" saved %2$s enquiries here.', $srcs[ $i ]['count'], 'form-vault' ), $plugin, number_format_i18n( $srcs[ $i ]['count'] ) ) . ' ';
		}
		$text .= __( 'They can be copied into Form Vault, with their date and fields. Nothing is deleted there.', 'form-vault' );
		$text .= ' ' . ( DFV_Import::state()['unsure']
			? __( 'Pressing again never makes doubles. But enquiries that were deleted in Form Vault before the update to version 2 can come back.', 'form-vault' )
			: __( 'Pressing again never makes doubles, and never brings back a copied enquiry that you deleted here.', 'form-vault' ) );
		$text .= ' ' . __( 'Somebody asked to be erased? Delete their enquiry in the old plugin too.', 'form-vault' );
		if ( DFV_Import::has_files( $srcs ) ) {
			/* translators: %s: a folder. */
			$text .= ' ' . sprintf( __( 'Files that visitors sent stay in the folder %s, so keep that folder. You can download a file on the page of its enquiry. When you delete the enquiry in Form Vault later, its file is deleted too.', 'form-vault' ), 'uploads/' . DFV_Files::FOLDER );
		}
		$on = count( DFV_Import::active_plugins( array_column( $srcs, 'type' ) ) );
		if ( $on ) {
			$text .= ' ' . _n( 'When all of them are copied, the old plugin is switched off, so that a new enquiry is not saved twice. You can switch it on again.', 'When all of them are copied, the old plugins are switched off, so that a new enquiry is not saved twice. You can switch them on again.', $on, 'form-vault' );
			if ( DFV_Import::has_files( $srcs ) ) {
				$text .= ' ' . __( 'After that, a file that a visitor sends is only in the email: Form Vault keeps the name of a file, not the file.', 'form-vault' );
			}
		}
		return $text;
	}

	/**
	 * What the import did.
	 *
	 * @param array $state State of the import.
	 * @return string
	 */
	public static function result_text( array $state ) {
		/* translators: 1: number that are in Form Vault, 2: number in the old plugin. */
		$text = sprintf( __( '%1$s of %2$s old enquiries are in Form Vault.', 'form-vault' ), number_format_i18n( DFV_Import::there( $state ) ), number_format_i18n( $state['total'] + DFV_Import::late( $state ) ) );
		if ( $state['gone'] ) {
			/* translators: %s: number of enquiries. */
			$text .= ' ' . sprintf( __( 'Deleted in Form Vault, so not copied again: %s.', 'form-vault' ), number_format_i18n( $state['gone'] ) );
		}
		if ( $state['unmappable'] ) {
			/* translators: %s: number of enquiries. */
			$text .= ' ' . sprintf( __( '%s not copied, because there is no text in them.', 'form-vault' ), number_format_i18n( $state['unmappable'] ) );
		}
		if ( $state['failed'] ) {
			/* translators: %s: number of enquiries. */
			$text .= ' ' . sprintf( __( '%s not copied, because the database refused them. Please press the button again under Settings > Data & Privacy.', 'form-vault' ), number_format_i18n( $state['failed'] ) );
		}
		if ( DFV_Import::late( $state ) ) {
			/* translators: %s: number of enquiries. */
			$text .= ' ' . sprintf( __( '%s came during the import. Please press the button again under Settings > Data & Privacy.', 'form-vault' ), number_format_i18n( DFV_Import::late( $state ) ) );
		}
		return $text;
	}

	/**
	 * Copy one piece, or the last one, and then switch the old plugin off.
	 */
	public static function handle_import() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to run the import.', 'form-vault' ) );
		}
		check_admin_referer( self::NONCE_ACT );

		$result = DFV_Import::run();
		delete_option( self::PENDING_OPTION );
		if ( '' === $result['error'] && $result['running'] ) {
			wp_safe_redirect( admin_url( 'admin.php?page=dfv-settings&tab=data&go=' . wp_create_nonce( self::NONCE_ACT ) . '#dfv_import' ) );
			exit;
		}
		$result['deactivated'] = '' === $result['error'] && DFV_Import::complete( $result ) ? DFV_Import::switch_off( $result ) : 0; // Not while something is only in the old plugin.

		// One-shot result for the notice (consumed + deleted on first render).
		set_transient( 'dfv_import_result', $result, 5 * MINUTE_IN_SECONDS );

		wp_safe_redirect( admin_url( 'admin.php?page=' . DFV_Admin_List::MENU_SLUG ) );
		exit;
	}

	/**
	 * Dismiss the onboarding offer. The import stays available from Settings >
	 * Data & Privacy whenever legacy data is still detected.
	 */
	public static function handle_dismiss() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'form-vault' ) );
		}
		check_admin_referer( self::NONCE_ACT );
		delete_option( self::PENDING_OPTION );
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url() );
		exit;
	}
}
