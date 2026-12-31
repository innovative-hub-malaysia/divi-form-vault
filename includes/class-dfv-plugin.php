<?php
/**
 * Main plugin loader (singleton).
 *
 * Wires the always-on modules and connects the form sources that are there. The
 * capture core is builder-agnostic, so the loader deliberately keeps a clean
 * split:
 *
 *   - Admin surface (settings, and later the submissions list + analytics) is
 *     always available so a site owner can read past leads and adjust config
 *     even if no form plugin is active.
 *   - Each source (Divi, Contact Form 7) attaches its hooks ONLY when its
 *     builder is active. Without any we show a single admin notice and no-op
 *     the capture side rather than firing errors.
 *
 * @package FormVault
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class DFV_Plugin
 */
final class DFV_Plugin {

	/**
	 * Singleton instance.
	 *
	 * @var DFV_Plugin|null
	 */
	protected static $instance = null;

	/**
	 * Get / create the instance.
	 *
	 * @return DFV_Plugin
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
			self::$instance->boot();
		}
		return self::$instance;
	}

	/**
	 * Load dependencies and attach modules.
	 */
	protected function boot() {
		$this->includes();
		$this->load_textdomain();

		// Keep the table schema current on plugin update, without needing a
		// re-activation. Cheap: it only runs dbDelta when the stored version
		// differs from the code version.
		DFV_Install::maybe_upgrade();
		DFV_Install::remember_start();

		DFV_Cleanup::init();
		DFV_Privacy::init();

		// Admin surface is always on (read past leads / adjust config even if
		// no form plugin is active).
		if ( is_admin() ) {
			DFV_UI::init();
			DFV_Admin_List::init();
			DFV_Settings_Page::init();
			DFV_Onboarding::init();
			add_action( 'admin_notices', array( __CLASS__, 'install_error_notice' ) );
		}

		// Without a form to read from we surface one clear notice and stop
		// before attaching any capture hooks - a safe no-op.
		$sources = self::sources();
		if ( ! $sources ) {
			add_action( 'admin_notices', array( __CLASS__, 'no_form_notice' ) );
			return;
		}

		// --- Attach the capture side. ---------------------------------------.
		if ( in_array( 'divi', $sources, true ) ) {
			$divi = new DFV_Source_Divi();
			$divi->register();
		}
		if ( in_array( 'cf7', $sources, true ) ) {
			$cf7 = new DFV_Source_CF7();
			$cf7->register();
		}

		DFV_Attribution::init();
		DFV_Spam::init();
		DFV_GA4::init();
	}

	/**
	 * Require class files.
	 */
	protected function includes() {
		require_once DFV_PLUGIN_DIR . 'includes/class-dfv-settings.php';
		require_once DFV_PLUGIN_DIR . 'includes/class-dfv-store.php';
		require_once DFV_PLUGIN_DIR . 'includes/class-dfv-files.php';
		require_once DFV_PLUGIN_DIR . 'includes/class-dfv-marks.php';
		require_once DFV_PLUGIN_DIR . 'includes/capture/interface-dfv-source.php';
		require_once DFV_PLUGIN_DIR . 'includes/capture/class-dfv-capture.php';
		require_once DFV_PLUGIN_DIR . 'includes/capture/class-dfv-source-divi.php';
		require_once DFV_PLUGIN_DIR . 'includes/capture/class-dfv-source-cf7.php';
		require_once DFV_PLUGIN_DIR . 'includes/class-dfv-attribution.php';
		require_once DFV_PLUGIN_DIR . 'includes/class-dfv-spam.php';
		require_once DFV_PLUGIN_DIR . 'includes/class-dfv-ga4.php';
		require_once DFV_PLUGIN_DIR . 'includes/class-dfv-formtest.php';
		require_once DFV_PLUGIN_DIR . 'includes/class-dfv-cleanup.php';
		require_once DFV_PLUGIN_DIR . 'includes/class-dfv-privacy.php';

		if ( is_admin() ) {
			require_once DFV_PLUGIN_DIR . 'includes/class-dfv-import.php';
			require_once DFV_PLUGIN_DIR . 'includes/class-dfv-onboarding.php';
			require_once DFV_PLUGIN_DIR . 'includes/admin/class-dfv-ui.php';
			require_once DFV_PLUGIN_DIR . 'includes/admin/class-dfv-fields.php';
			require_once DFV_PLUGIN_DIR . 'includes/admin/class-dfv-csv.php';
			require_once DFV_PLUGIN_DIR . 'includes/admin/class-dfv-admin-list.php';
			require_once DFV_PLUGIN_DIR . 'includes/admin/class-dfv-admin-analytics.php';
			require_once DFV_PLUGIN_DIR . 'includes/admin/class-dfv-settings-page.php';
		}
	}

	/**
	 * Load translations. The text domain is form-vault in both folders.
	 */
	protected function load_textdomain() {
		load_plugin_textdomain(
			'form-vault',
			false,
			plugin_basename( DFV_PLUGIN_DIR . 'languages' )
		);
	}

	/**
	 * The form sources that are active on this website.
	 *
	 * @return string[] divi, cf7.
	 */
	public static function sources() {
		return array_keys(
			array_filter(
				array(
					'divi' => self::divi_is_active(),
					'cf7'  => self::cf7_is_active(),
				)
			)
		);
	}

	/**
	 * Is Contact Form 7 active?
	 *
	 * @return bool
	 */
	public static function cf7_is_active() {
		return defined( 'WPCF7_VERSION' ) && class_exists( 'WPCF7_Submission' );
	}

	/**
	 * Is Divi (theme or the Divi Builder plugin) active?
	 *
	 * Divi's builder core defines these constants / functions once it loads,
	 * whether it arrives via the Divi or Extra theme or the standalone Divi
	 * Builder plugin. We check the presence of the builder, not a specific
	 * version. The exact contact-form submit hook is confirmed against the
	 * installed version in Stage 1 - this guard only answers "is Divi here".
	 *
	 * @return bool
	 */
	public static function divi_is_active() {
		if ( defined( 'ET_BUILDER_VERSION' ) || defined( 'ET_CORE_VERSION' ) ) {
			return true;
		}

		if ( function_exists( 'et_setup_theme' ) || class_exists( 'ET_Builder_Element' ) ) {
			return true;
		}

		// Fallback: the active theme (or its parent) is Divi or Extra.
		$theme    = wp_get_theme();
		$names    = array( strtolower( (string) $theme->get( 'Name' ) ), strtolower( (string) $theme->get_template() ) );
		$divi_set = array( 'divi', 'extra' );

		return (bool) array_intersect( $names, $divi_set );
	}

	/**
	 * RED notice when the submissions table could not be created - a vault
	 * that cannot store is never allowed to be silent (the first-deploy lesson:
	 * dbDelta failed quietly and every capture/import insert died unseen).
	 */
	public static function install_error_notice() {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}
		$error = get_option( DFV_Install::ERROR_OPTION );
		if ( empty( $error ) ) {
			if ( ! DFV_Install::table_exists() ) {
				echo '<div class="notice notice-error"><p><strong>Form Vault:</strong> ';
				esc_html_e( 'the table with the enquiries is missing in the database, so new enquiries are NOT saved. The forms and their emails still work. Put back a backup of the database that has this table. Without a backup: switch Form Vault off and on again, then it starts with an empty table.', 'form-vault' );
				echo '</p></div>';
			}
			return;
		}
		echo '<div class="notice notice-error"><p><strong>Form Vault:</strong> ';
		printf(
			/* translators: %s: database error. */
			esc_html__( 'the table for the enquiries could not be created, so NOTHING can be stored (capture and import both fail). Database said: %s - share this with the developer. The plugin retries on every page load until it succeeds.', 'form-vault' ),
			'<code>' . esc_html( $error ) . '</code>'
		);
		echo '</p></div>';
	}

	/**
	 * Admin notice shown when there is no form to read from.
	 *
	 * Non-blocking: the plugin still stores/serves any existing data; only the
	 * live capture is inert.
	 */
	public static function no_form_notice() {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}
		echo '<div class="notice notice-warning"><p><strong>Form Vault:</strong> ';
		esc_html_e( 'No supported form found. New enquiries are not saved. Form Vault works with the forms of Divi and of Contact Form 7. Your existing enquiries and settings are still here.', 'form-vault' );
		echo '</p></div>';
	}
}
