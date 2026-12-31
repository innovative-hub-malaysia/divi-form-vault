<?php
/**
 * Settings (wp-admin) - three tabs, sectioned.
 *
 * Restructured 2026-07-28: the old six thin tabs + a standalone Privacy
 * page collapsed into TWO tabs so every screen has real content:
 *
 *   1. Settings       - how capture behaves: status strip, Attribution,
 *                       Spam protection, GA4 tracking, Updates. One form,
 *                       one save.
 *   2. Data & Privacy - the data itself: what is stored (IP/UA), CSV export,
 *                       how long leads are kept, manual delete tools
 *                       (PDPA), the legacy import, and uninstall behaviour.
 *   3. Guide          - (1.2.0) a read-only FAQ for whoever runs the site
 *                       after us: what the plugin does, the screens, the
 *                       states, and the usual "why is X not happening".
 *                       No form. Linked from the plugin row on the Plugins
 *                       screen so it is findable without a handover call.
 *
 * Option keys are unchanged (no migration). New concerns should join an
 * existing tab as a section first; only promote a new tab when a section
 * clearly outgrows this structure.
 *
 * @package FormVault
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class DFV_Settings_Page
 */
class DFV_Settings_Page {

	const CAP        = 'manage_options';
	const MENU_SLUG  = 'dfv-settings';
	const NONCE_ACT  = 'dfv_save_settings';
	const NONCE_NAME = 'dfv_settings_nonce';

	/**
	 * Nonce action for the data tools (delete). Kept as its own action so a
	 * settings-save nonce can never authorise a deletion.
	 */
	const NONCE_DATA = 'dfv_privacy_action';

	/**
	 * Hook registration.
	 */
	public static function init() {
		add_action( 'admin_post_dfv_save_settings', array( __CLASS__, 'handle_save' ) );
		add_action( 'admin_post_dfv_privacy_delete', array( __CLASS__, 'handle_delete' ) );
		add_filter( 'plugin_action_links_' . DFV_PLUGIN_BASENAME, array( __CLASS__, 'action_links' ) );
		// Priority 20: after the update checker has appended "Check for updates".
		add_filter( 'plugin_row_meta', array( __CLASS__, 'row_meta' ), 20, 2 );
	}

	/**
	 * Add a "Settings" link to the plugin row on the Plugins screen.
	 *
	 * @param array $links Existing action links.
	 * @return array
	 */
	public static function action_links( $links ) {
		$url      = admin_url( 'admin.php?page=' . self::MENU_SLUG );
		$settings = '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Settings', 'form-vault' ) . '</a>';
		array_unshift( $links, $settings );
		return $links;
	}

	/**
	 * Add a "FAQ" link to the plugin row meta (the "Version | By | View
	 * details | Check for updates" line), leading to the Guide tab.
	 *
	 * @param array  $links Existing meta links.
	 * @param string $file  Plugin basename the row is for.
	 * @return array
	 */
	public static function row_meta( $links, $file ) {
		if ( DFV_PLUGIN_BASENAME !== $file ) {
			return $links;
		}
		$url     = admin_url( 'admin.php?page=' . self::MENU_SLUG . '&tab=guide' );
		$links[] = '<a href="' . esc_url( $url ) . '">' . esc_html__( 'FAQ', 'form-vault' ) . '</a>';
		return $links;
	}

	/**
	 * The tabs.
	 *
	 * @return array slug => label
	 */
	protected static function tabs() {
		return array(
			'general' => __( 'Settings', 'form-vault' ),
			'data'    => __( 'Data & Privacy', 'form-vault' ),
			'guide'   => __( 'Guide', 'form-vault' ),
		);
	}

	/**
	 * Resolve the current tab from the query string.
	 *
	 * @return string
	 */
	protected static function current_tab() {
		$tabs = self::tabs();
		$tab  = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'general'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- tab routing only.
		return isset( $tabs[ $tab ] ) ? $tab : 'general';
	}

	/**
	 * Render the page.
	 */
	public static function render() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to manage these settings.', 'form-vault' ) );
		}

		$tabs = self::tabs();
		$cur  = self::current_tab();
		$s    = DFV_Settings::all();

		DFV_UI::open( __( 'Settings', 'form-vault' ) );

		if ( isset( $_GET['dfv_saved'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only flag.
			echo '<div class="notice notice-success inline"><p>' . esc_html__( 'Settings saved.', 'form-vault' ) . '</p></div>';
		}
		if ( isset( $_GET['dfv_deleted'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only counter.
			echo '<div class="notice notice-success inline"><p>';
			printf(
				/* translators: %d: deleted rows. */
				esc_html__( '%d enquiries deleted for good.', 'form-vault' ),
				absint( $_GET['dfv_deleted'] ) // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			);
			echo '</p></div>';
		}

		echo '<nav class="fv-pills" aria-label="' . esc_attr__( 'Settings', 'form-vault' ) . '">';
		foreach ( $tabs as $slug => $label ) {
			$url = admin_url( 'admin.php?page=' . self::MENU_SLUG . '&tab=' . $slug );
			printf(
				'<a href="%s" class="fv-pill"%s>%s</a>',
				esc_url( $url ),
				( $slug === $cur ) ? ' aria-current="page"' : '',
				esc_html( $label )
			);
		}
		echo '</nav><div class="fv-set fv-tools">';

		if ( 'data' === $cur ) {
			self::render_data_tab( $s );
		} elseif ( 'guide' === $cur ) {
			self::render_guide_tab();
		} else {
			self::render_general_tab( $s );
		}

		echo '</div>';
		DFV_UI::close();
	}

	// =====================================================================
	// Tab 1: Settings (behaviour)
	// =====================================================================

	/**
	 * Status strip + Attribution + Spam + GA4, one form.
	 *
	 * @param array $s Settings.
	 */
	protected static function render_general_tab( $s ) {
		// --- Status strip. -------------------------------------------------.
		$names = array(
			'divi' => 'Divi',
			'cf7'  => 'Contact Form 7',
		);
		$found = array_intersect_key( $names, array_flip( DFV_Plugin::sources() ) );
		echo '<p class="fv-is">';
		if ( $found ) {
			/* translators: %s: names of form plugins. */
			echo DFV_UI::sign( 'sent' ) . ' ' . esc_html( sprintf( __( 'Found: %s. Every form that a visitor sends is saved by itself. There is no form to build or connect.', 'form-vault' ), implode( ', ', $found ) ) );
		} else {
			echo DFV_UI::sign( 'no' ) . ' ' . esc_html__( 'No supported form found, so new enquiries are not saved. Form Vault works with Divi and Contact Form 7. Existing enquiries and settings are still here.', 'form-vault' );
		}
		echo '</p>';

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="dfv_save_settings">';
		echo '<input type="hidden" name="tab" value="general">';
		wp_nonce_field( self::NONCE_ACT, self::NONCE_NAME );

		// --- Attribution. --------------------------------------------------.
		self::card();
		echo '<h2>' . esc_html__( 'Attribution', 'form-vault' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'Each enquiry is saved with the campaign and the page that brought it.', 'form-vault' ) . '</p>';
		echo '<table class="form-table" role="presentation"><tbody>';

		echo '<tr><th scope="row"><label for="dfv_attribution_model">' . esc_html__( 'Attribution model', 'form-vault' ) . '</label></th><td>';
		$models = array(
			'last'  => __( 'Last touch', 'form-vault' ),
			'first' => __( 'First touch', 'form-vault' ),
			'both'  => __( 'Store both (show last touch)', 'form-vault' ),
		);
		echo '<select name="attribution_model" id="dfv_attribution_model">';
		foreach ( $models as $val => $label ) {
			printf( '<option value="%s"%s>%s</option>', esc_attr( $val ), selected( $s['attribution_model'], $val, false ), esc_html( $label ) );
		}
		echo '</select>';
		echo '<p class="description">' . esc_html__( 'Recommended: store both and show last touch by default.', 'form-vault' ) . '</p>';
		echo '</td></tr>';

		echo '<tr><th scope="row"><label for="dfv_attribution_cookie_days">' . esc_html__( 'Attribution window (days)', 'form-vault' ) . '</label></th><td>';
		echo '<input type="number" min="1" max="730" name="attribution_cookie_days" id="dfv_attribution_cookie_days" value="' . esc_attr( $s['attribution_cookie_days'] ) . '" class="small-text">';
		echo '<p class="description">' . esc_html__( 'How long a visitor keeps their campaign attribution before it expires.', 'form-vault' ) . '</p>';
		echo '</td></tr>';
		echo '</tbody></table>';

		echo '</div>';

		// --- Spam protection. ----------------------------------------------.
		self::card();
		echo '<h2>' . esc_html__( 'Spam protection', 'form-vault' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'What looks like spam is only marked, never blocked. It is under "Spam" in the list and is not counted.', 'form-vault' ) . '</p>';
		echo '<table class="form-table" role="presentation"><tbody>';
		self::checkbox_row( 'honeypot_enabled', __( 'Honeypot', 'form-vault' ), __( 'A hidden field that only bots fill in (forms of Divi).', 'form-vault' ), $s['honeypot_enabled'] );
		self::checkbox_row( 'spam_heuristics', __( 'Typical texts', 'form-vault' ), __( 'Many links, code for forums, random letters.', 'form-vault' ), $s['spam_heuristics'] );
		echo '</tbody></table>';

		echo '</div>';

		// --- GA4 tracking. -------------------------------------------------.
		self::card();
		echo '<h2>' . esc_html__( 'GA4 tracking', 'form-vault' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'Google Analytics gets the event generate_lead for each enquiry, with its page, form, campaign and device. Not for spam and tests.', 'form-vault' ) . '</p>';
		echo '<table class="form-table" role="presentation"><tbody>';
		self::checkbox_row( 'ga4_enabled', __( 'generate_lead event', 'form-vault' ), __( 'Send the event for each enquiry.', 'form-vault' ), $s['ga4_enabled'] );
		self::checkbox_row( 'ga4_cf7', __( 'Contact Form 7', 'form-vault' ), __( 'Also for the forms of Contact Form 7. Leave this off when the website already counts these forms itself, for example with Google Tag Manager. Two events would double your conversions.', 'form-vault' ), $s['ga4_cf7'] );
		echo '<tr><th scope="row"><label for="dfv_ga4_measurement_id">' . esc_html__( 'Measurement ID', 'form-vault' ) . '</label></th><td>';
		echo '<input type="text" name="ga4_measurement_id" id="dfv_ga4_measurement_id" value="' . esc_attr( $s['ga4_measurement_id'] ) . '" class="regular-text" placeholder="G-XXXXXXXXXX">';
		echo '<p class="description">' . esc_html__( 'Leave this empty when the website has Google Tag Manager: it gets the event. Only a website without it needs an ID here.', 'form-vault' ) . '</p>';
		echo '</td></tr>';
		echo '</tbody></table>';

		echo '</div>';

		// --- Updates. ------------------------------------------------------.
		self::card();
		echo '<h2>' . esc_html__( 'Updates', 'form-vault' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'New versions are published as GitHub Releases and offered on the Plugins screen like any other plugin.', 'form-vault' ) . '</p>';
		echo '<table class="form-table" role="presentation"><tbody>';
		if ( defined( 'DFV_DISABLE_AUTO_UPDATE' ) ) {
			// The constant is an ops override; show the state, do not offer a switch that would not work.
			echo '<tr><th scope="row">' . esc_html__( 'Automatic updates', 'form-vault' ) . '</th><td>';
			echo '<p>' . esc_html( DFV_DISABLE_AUTO_UPDATE ? __( 'Disabled by DFV_DISABLE_AUTO_UPDATE in wp-config.php. Remove that line to control it here.', 'form-vault' ) : __( 'Forced on by DFV_DISABLE_AUTO_UPDATE in wp-config.php. Remove that line to control it here.', 'form-vault' ) ) . '</p>';
			echo '</td></tr>';
		} else {
			self::checkbox_row( 'auto_update', __( 'Automatic updates', 'form-vault' ), __( 'Install new versions automatically (recommended). When off, updates are still offered on the Plugins screen for you to install by hand.', 'form-vault' ), $s['auto_update'] );
		}
		echo '</tbody></table></div>';

		echo '<div class="fv-btns"><button class="fv-btn fv-main">' . esc_html__( 'Save changes', 'form-vault' ) . '</button></div>';
		echo '</form>';
	}

	// =====================================================================
	// Tab 2: Data & Privacy
	// =====================================================================

	/**
	 * What is stored + export + manual delete tools + legacy import +
	 * uninstall behaviour.
	 *
	 * @param array $s Settings.
	 */
	protected static function render_data_tab( $s ) {
		// --- Storage settings (one form incl. uninstall behaviour). --------.
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="dfv_save_settings">';
		echo '<input type="hidden" name="tab" value="data">';
		wp_nonce_field( self::NONCE_ACT, self::NONCE_NAME );

		self::card();
		echo '<h2>' . esc_html__( 'What is stored', 'form-vault' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'The fields of the form and where the visitor came from are always saved. These two are your choice, because they are personal data (PDPA).', 'form-vault' ) . '</p>';
		echo '<table class="form-table" role="presentation"><tbody>';
		self::checkbox_row( 'store_ip', __( 'IP address', 'form-vault' ), __( 'Helps to find spam.', 'form-vault' ), $s['store_ip'] );
		self::checkbox_row( 'store_user_agent', __( 'Browser', 'form-vault' ), __( 'Name of the browser. The kind of device is saved in any case.', 'form-vault' ), $s['store_user_agent'] );
		echo '</tbody></table></div>';

		self::retention();

		self::card();
		echo '<h2>' . esc_html__( 'Uninstall', 'form-vault' ) . '</h2>';
		echo '<table class="form-table" role="presentation"><tbody>';
		self::checkbox_row( 'purge_on_uninstall', __( 'Delete all data on uninstall', 'form-vault' ), DFV_Files::here()
			/* translators: %s: a folder. */
			? sprintf( __( 'Off: the enquiries stay in the database when the plugin is deleted. On: they go with it, for good. The files in the folder %s stay in both cases.', 'form-vault' ), 'uploads/' . DFV_Files::FOLDER )
			: __( 'Off: the enquiries stay in the database when the plugin is deleted. On: they go with it, for good.', 'form-vault' ), $s['purge_on_uninstall'] );
		echo '</tbody></table></div>';

		echo '<div class="fv-btns"><button class="fv-btn fv-main">' . esc_html__( 'Save changes', 'form-vault' ) . '</button></div>';
		echo '</form>';

		// --- Export. -------------------------------------------------------.
		self::card();
		echo '<h2>' . esc_html__( 'Export', 'form-vault' ) . '</h2>';
		$export_all = wp_nonce_url( admin_url( 'admin-post.php?action=dfv_export_csv' ), DFV_Admin_List::NONCE_ACT );
		echo '<p><a href="' . esc_url( $export_all ) . '" class="fv-btn">' . esc_html__( 'Download everything for Excel', 'form-vault' ) . '</a></p>';
		echo '<p class="description">' . esc_html__( 'With spam and tests. Only some of them? Search for them under "Enquiries" and press "Download this list for Excel".', 'form-vault' ) . '</p>';

		echo '</div>';

		// --- Delete (bulk by date range - the only delete that belongs in
		// Settings; single rows and per-email cleanups are done on the
		// Submissions list via its filters, row Delete, and bulk actions). ---.
		self::card();
		echo '<h2>' . esc_html__( 'Delete', 'form-vault' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'All enquiries of these days are deleted at once, for good. Download them first if you need them. To delete only some, open them under "Enquiries", or press "Choose several" there.', 'form-vault' ) . '</p>';

		$action_url = admin_url( 'admin-post.php' );
		$question   = DFV_Files::here() ? __( 'Delete all enquiries of these days for good? Files of old enquiries are deleted with them. Nobody can bring them back.', 'form-vault' ) : __( 'Delete all enquiries of these days for good? Nobody can bring them back.', 'form-vault' );
		$confirm    = 'return confirm(' . esc_js( wp_json_encode( $question ) ) . ');';

		echo '<form method="post" action="' . esc_url( $action_url ) . '" onsubmit="' . esc_attr( $confirm ) . '">';
		wp_nonce_field( self::NONCE_DATA );
		echo '<input type="hidden" name="action" value="dfv_privacy_delete"><input type="hidden" name="mode" value="range">';
		echo '<div class="fv-btns"><label>' . esc_html__( 'From', 'form-vault' ) . ' <input type="date" name="from" required></label> <label>' . esc_html__( 'to', 'form-vault' ) . ' <input type="date" name="to" required></label>';
		echo '<button class="fv-btn">' . esc_html__( 'Delete these days', 'form-vault' ) . '</button></div>';
		echo '</form></div>';

		self::files();

		// --- Legacy import (only while old data is detectable). -------------.
		if ( class_exists( 'DFV_Import' ) ) {
			$srcs = DFV_Import::sources();
			if ( $srcs ) {
				self::card();
				echo '<h2 id="dfv_import">' . esc_html__( 'Import from the old plugin', 'form-vault' ) . '</h2>';
				$state = DFV_Import::state();
				$url   = wp_nonce_url( admin_url( 'admin-post.php?action=dfv_run_import' ), DFV_Onboarding::NONCE_ACT );
				if ( $state['running'] ) {
					/* translators: 1: number so far, 2: number of all. */
					echo '<p><strong>' . esc_html( sprintf( __( 'Copying: %1$s of %2$s.', 'form-vault' ), number_format_i18n( $state['total'] ), number_format_i18n( array_sum( array_column( $srcs, 'count' ) ) ) ) ) . '</strong> ' . esc_html__( 'Please keep this page open. If you close it, you can go on later with the button.', 'form-vault' ) . '</p>';
				} else {
					echo '<p>' . esc_html( DFV_Onboarding::offer_text( $srcs ) ) . '</p>';
				}
				$trash = DFV_Import::in_trash( $srcs );
				if ( $trash ) {
					/* translators: %s: number of enquiries. */
					echo '<p>' . esc_html( sprintf( __( 'In the trash of the old plugin, not copied: %s.', 'form-vault' ), number_format_i18n( $trash ) ) ) . '</p>';
				}
				if ( $state['total'] && $state['last_run'] ) { // Version 1 saved no total.
					/* translators: 1: date and time, 2: result. */
					echo '<p>' . esc_html( sprintf( __( 'Last import, %1$s: %2$s', 'form-vault' ), DFV_Store::local_time( $state['last_run'] ), DFV_Onboarding::result_text( $state ) ) ) . '</p>';
				}
				// Skip diagnostics: show what the unmappable rows actually
				// contain, so the schema can be mapped instead of re-guessed.
				if ( ! empty( $state['diag'] ) && is_array( $state['diag'] ) ) {
					echo '<div class="fv-diag">';
					echo '<p><strong>' . esc_html__( 'Why some were not copied (for the developer):', 'form-vault' ) . '</strong></p>';
					foreach ( $state['diag'] as $d ) {
						if ( ! is_array( $d ) ) {
							continue;
						}
						echo '<p>';
						if ( isset( $d['meta_keys'] ) || isset( $d['content_len'] ) ) {
							echo esc_html( sprintf(
								'#%d [%s] %s | title: %s | meta: %s | content: %d chars%s',
								isset( $d['id'] ) ? (int) $d['id'] : 0,
								isset( $d['status'] ) ? (string) $d['status'] : '',
								isset( $d['reason'] ) ? (string) $d['reason'] : '',
								isset( $d['title'] ) && '' !== $d['title'] ? (string) $d['title'] : '(none)',
								! empty( $d['meta_keys'] ) ? implode( ', ', array_map( 'strval', (array) $d['meta_keys'] ) ) : '(none)',
								isset( $d['content_len'] ) ? (int) $d['content_len'] : 0,
								! empty( $d['content_head'] ) ? ( ' | head: ' . $d['content_head'] ) : ''
							) );
						} else {
							echo esc_html( sprintf(
								'#%d %s',
								isset( $d['id'] ) ? (int) $d['id'] : 0,
								isset( $d['reason'] ) ? (string) $d['reason'] : ''
							) );
						}
						echo '</p>';
					}
					echo '</div>';
				}
				echo '<p><a id="dfv_import_go" href="' . esc_url( $url ) . '" class="fv-btn">' . ( $state['running'] ? esc_html__( 'Continue', 'form-vault' ) : esc_html__( 'Copy the enquiries', 'form-vault' ) ) . '</a></p>';
				if ( $state['running'] && isset( $_GET['go'] ) && wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['go'] ) ), DFV_Onboarding::NONCE_ACT ) ) {
					echo '<script>location.replace( document.getElementById( "dfv_import_go" ).href );</script>'; // The next piece of an import that a person started.
				}
				echo '</div>';
			}
		}
	}

	// =====================================================================
	// Shared bits + handlers
	// =====================================================================

	// =====================================================================
	// Tab 3: Guide (FAQ)
	// =====================================================================

	/**
	 * A read-only FAQ. Written for the person who inherits the site, not for
	 * us: plain language, one answer per question, no form. Keep it accurate
	 * to the code - a wrong guide costs more than no guide.
	 */
	protected static function render_guide_tab() {
		$data     = '<a href="' . esc_url( admin_url( 'admin.php?page=' . self::MENU_SLUG . '&tab=data' ) ) . '">' . esc_html__( 'Data & Privacy', 'form-vault' ) . '</a>';
		$sections = array(
			array(
				'title' => __( 'What this plugin does', 'form-vault' ),
				'items' => array(
					array(
						__( 'Why is it installed?', 'form-vault' ),
						__( 'The forms of Divi and Contact Form 7 only send an email and keep nothing. When that email is lost, the enquiry is lost. Form Vault saves every enquiry in the database of this website, with the page and the campaign that brought it. The emails go out as before.', 'form-vault' ),
					),
					array(
						__( 'Do I need to build or connect a form?', 'form-vault' ),
						__( 'No. Every form of Divi and Contact Form 7 on this website is saved by itself. Form Vault never changes a form or its email.', 'form-vault' ),
					),
					array(
						__( 'Where do I find things?', 'form-vault' ),
						sprintf(
							/* translators: 1: link to Enquiries, 2: link to Numbers, 3: link to Settings. */
							__( 'In the menu on the left, under Form Vault: %1$s, %2$s and %3$s.', 'form-vault' ),
							'<a href="' . esc_url( admin_url( 'admin.php?page=' . DFV_Admin_List::MENU_SLUG ) ) . '">' . esc_html__( 'Enquiries', 'form-vault' ) . '</a>',
							'<a href="' . esc_url( admin_url( 'admin.php?page=' . DFV_Admin_Analytics::MENU_SLUG ) ) . '">' . esc_html__( 'Numbers', 'form-vault' ) . '</a>',
							'<a href="' . esc_url( admin_url( 'admin.php?page=' . self::MENU_SLUG ) ) . '">' . esc_html__( 'Settings', 'form-vault' ) . '</a>'
						),
					),
				),
			),
			array(
				'title' => __( 'The enquiries', 'form-vault' ),
				'items' => array(
					array(
						__( 'What is "Needs you now"?', 'form-vault' ),
						__( 'These people sent a form, but the email to you did not go out, or maybe not. Perhaps nobody knows about them. Open one, press "Copy the enquiry" and send it to the person who answers for this website. Then press "Done". It leaves "Needs you now", and nothing is deleted. A click on "Undo" takes it back.', 'form-vault' ),
					),
					array(
						__( 'What do the words next to an enquiry mean?', 'form-vault' ),
						__( 'Not sent = the email did not go out. Maybe not sent = the server stopped while it was sending. Sent = the mail server took the email; if somebody read it, we cannot see. No failure found = GuardNgin looked in the records of the website and found no failed email. Not checked yet = nobody looked so far. Not sent, done = somebody takes care of this person.', 'form-vault' ),
					),
					array(
						__( 'How does Form Vault know if an email went out?', 'form-vault' ),
						__( 'Contact Form 7 says it. Divi does not. For Divi, and for old enquiries, the plugin GuardNgin compares them with the records of the plugin that sends the emails.', 'form-vault' ),
					),
					array(
						__( 'What is "New"?', 'form-vault' ),
						__( 'Nobody has opened this enquiry yet. The number in the menu counts these. Open it, and it is not new any more.', 'form-vault' ),
					),
					array(
						__( 'What is a "Test"?', 'form-vault' ),
						__( 'A form where one field is IHTEST or starts with this word, or a test by the plugin GuardNgin. It is not counted and is deleted after 30 days. Is it a real enquiry? Open it and press "This is a real enquiry", then it stays.', 'form-vault' ),
					),
					array(
						__( 'A real enquiry is under Spam. What now?', 'form-vault' ),
						__( 'Open it and press "This is not spam". Then it is counted again. Nothing was blocked: the visitor saw the normal thank-you message, and the email went out as always.', 'form-vault' ),
					),
					array(
						__( 'How do I change many at once?', 'form-vault' ),
						__( 'Press "Choose several" above the list, tick them and press a button. You can delete them there too. Nobody can bring deleted ones back.', 'form-vault' ),
					),
					array(
						__( 'How do I find one?', 'form-vault' ),
						__( 'Write a name, an email address or a word in the search field. It looks in every field of the form. You can also choose a form or a time. A Divi form has no name of its own, so it has the name of its page, with a number when there are two forms on the page.', 'form-vault' ),
					),
					array(
						__( 'How do I get them into Excel?', 'form-vault' ),
						sprintf(
							/* translators: %s: link to the tab. */
							__( 'Press "Download this list for Excel" above the list. The file has exactly what the list shows, with one column for each field. Everything, with spam and tests, is on the tab %s.', 'form-vault' ),
							$data
						),
					),
					array(
						__( 'What does "saved twice" mean?', 'form-vault' ),
						__( 'The old plugin "Divi Contact Form DB" saved many enquiries two times. Form Vault shows and counts each one once. The second copy is kept, and it goes when you delete the first one.', 'form-vault' ),
					),
				),
			),
			array(
				'title' => __( 'The numbers', 'form-vault' ),
				'items' => array(
					array(
						__( 'What is counted?', 'form-vault' ),
						__( 'Enquiries without spam and tests, each one once. "Last 30 days" ends today. The bars for pages, forms and campaigns count all since the first one. Point at a day to see its number.', 'form-vault' ),
					),
					array(
						__( 'Why is "Came from" empty?', 'form-vault' ),
						__( 'A visitor has a campaign only after a click on a link with utm_source, utm_medium and utm_campaign in it. Put these into every advert, email and social link. A visitor who comes in another way has none.', 'form-vault' ),
					),
				),
			),
			array(
				'title' => __( 'The settings', 'form-vault' ),
				'items' => array(
					array(
						__( 'Attribution model and window', 'form-vault' ),
						__( 'A cookie remembers the campaign of a visitor for the number of days in the window. "Last touch" is the last campaign before the form was sent, "First touch" the first one. Normally both are saved and the last one is shown.', 'form-vault' ),
					),
					array(
						__( 'Spam protection', 'form-vault' ),
						__( 'It only marks, it never blocks. So a mistake costs one click and never an enquiry. The captcha of the form works as before. What Contact Form 7 itself calls spam is not saved.', 'form-vault' ),
					),
					array(
						__( 'GA4 tracking', 'form-vault' ),
						__( 'Google Analytics and Google Ads can count the event generate_lead as a conversion. With Google Tag Manager on the website, leave the Measurement ID empty. Contact Form 7 has a switch of its own: leave it off when the website counts these forms already.', 'form-vault' ),
					),
					array(
						__( 'Automatic updates', 'form-vault' ),
						__( 'New versions come by themselves within about 12 hours. Switch it off under Settings > Updates if somebody has to test them first. Then you find them on the Plugins page and install them by hand. The link "Enable auto-updates" of WordPress does nothing for Form Vault, only the setting here does.', 'form-vault' ),
					),
				),
			),
			array(
				'title' => __( 'Data and privacy', 'form-vault' ),
				'items' => array(
					array(
						__( 'What personal data is saved?', 'form-vault' ),
						sprintf(
							/* translators: %s: link to the tab. */
							__( 'What the visitor wrote in the form, the IP address and the name of the browser. The last two can be switched off on the tab %s. Nothing is sent to anybody, except the event for Google Analytics when it is on.', 'form-vault' ),
							$data
						),
					),
					array(
						__( 'Somebody wants their data deleted (PDPA).', 'form-vault' ),
						__( 'Search for the name or the email address, open the enquiry and press "Delete". Or use Tools > Erase Personal Data in WordPress: it deletes every enquiry in which one field is exactly this email address. Tools > Export Personal Data makes a copy for this person. Is the old plugin still there? Delete the enquiry there first.', 'form-vault' ),
					),
					array(
						__( 'How long are enquiries kept?', 'form-vault' ),
						__( '5 years. On the tab "Data & Privacy" you can choose 1 to 10 years, or "Keep until I delete them". Older ones are deleted for good, some every day. After an update, after an import of old ones, after you choose a shorter time, or after more than 30 days without a visitor, this starts only 30 days later, and a notice tells you before. Form tests are deleted after 30 days.', 'form-vault' ),
					),
					array(
						__( 'What happens when the plugin is deleted?', 'form-vault' ),
						__( 'The enquiries stay in the database. Only when "Delete all data on uninstall" is ticked on the tab "Data & Privacy", they go too.', 'form-vault' ),
					),
				),
			),
			array(
				'title' => __( 'When something is wrong', 'form-vault' ),
				'items' => array(
					array(
						__( 'An enquiry is not here.', 'form-vault' ),
						__( 'Look at these, one after the other. 1: the tab "Settings" says "Found" and names the plugin of your form. 2: it is under "Spam" or "Tests". 3: the form is of another plugin than Divi or Contact Form 7. 4: Contact Form 7 called it spam, or the form has the setting do_not_store. 5: a plugin for cache or security stopped the form. Then there is no email either.', 'form-vault' ),
					),
					array(
						__( 'The dates are wrong.', 'form-vault' ),
						__( 'They follow Settings > General > Timezone of WordPress. When they are some hours off, correct it there.', 'form-vault' ),
					),
					array(
						__( 'Where are the enquiries of "Divi Contact Form DB" or "Advanced CF7 DB"?', 'form-vault' ),
						__( 'They can be copied with one button: Settings > Data & Privacy > Import from the old plugin. The old plugin keeps its own copy, and pressing the button again never makes doubles. Files that visitors sent stay in the folder of "Advanced CF7 DB", so keep that folder. You can download a file on the page of its enquiry. When you delete the enquiry in Form Vault, its file is deleted too. A copied enquiry that you delete in Form Vault does not come back. If you deleted it before the update to version 2, it can, and the text above the button says so. The time in "Keep enquiries for" counts for them too, but not in the first 30 days, and a notice says how many go and when.', 'form-vault' ),
					),
					array(
						__( 'Whom can I ask?', 'form-vault' ),
						__( 'Innovative Hub makes this plugin. "View details" on the Plugins page shows the version and what is new.', 'form-vault' ),
					),
				),
			),
		);

		echo '<div class="fv-guide fv-tools">';
		$allowed = array( 'a' => array( 'href' => array() ) );
		foreach ( $sections as $section ) {
			echo '<div class="fv-card fv-box"><div><h2>' . esc_html( $section['title'] ) . '</h2>';
			foreach ( $section['items'] as $item ) {
				echo '<details><summary>' . esc_html( $item[0] ) . '</summary><p>' . wp_kses( $item[1], $allowed ) . '</p></details>';
			}
			echo '</div></div>';
		}
		echo '</div>';
	}

	/**
	 * How long leads are kept: what happens now in words, the choice, and what was deleted.
	 */
	protected static function retention() {
		$years   = DFV_Cleanup::years();
		$start   = DFV_Cleanup::start();
		$choices = DFV_Cleanup::choices();
		$all     = DFV_Store::age();

		self::card();
		echo '<h2>' . esc_html__( 'How long enquiries are kept', 'form-vault' ) . '</h2>';
		echo '<p>';
		if ( $years ) {
			/* translators: %s: time, for example 5 years. */
			echo '<strong>' . esc_html( sprintf( __( 'Enquiries older than %s are deleted for good, some every day.', 'form-vault' ), $choices[ $years ] ) ) . '</strong>';
			if ( $start > time() ) {
				/* translators: %s: date. */
				echo ' ' . esc_html( sprintf( __( 'This starts on %s. Until then nothing is deleted.', 'form-vault' ), DFV_Cleanup::day( $start ) ) );
			}
		} else {
			echo '<strong>' . esc_html__( 'Enquiries are kept until a person deletes them.', 'form-vault' ) . '</strong>';
		}
		echo '<br>';
		/* translators: %s: number of enquiries. */
		echo esc_html( sprintf( __( 'Enquiries here: %s.', 'form-vault' ), number_format_i18n( $all['count'] ) ) );
		if ( $all['count'] ) {
			/* translators: %s: date. */
			echo ' ' . esc_html( sprintf( __( 'The oldest one is of %s.', 'form-vault' ), DFV_Store::local_time( $all['oldest'], 'Y-m-d' ) ) );
		}
		if ( $years ) {
			/* translators: 1: time, for example 5 years, 2: number of enquiries. */
			echo ' ' . esc_html( sprintf( __( 'Older than %1$s now: %2$s.', 'form-vault' ), $choices[ $years ], number_format_i18n( DFV_Store::count_older( DFV_Cleanup::limit( $years, time() ) ) ) ) );
		}
		echo '</p>';

		echo '<table class="form-table" role="presentation"><tbody>';
		echo '<tr><th scope="row"><label for="dfv_keep_years">' . esc_html__( 'Keep enquiries for', 'form-vault' ) . '</label></th><td>';
		echo '<select name="keep_years" id="dfv_keep_years">';
		foreach ( $choices as $value => $label ) {
			if ( $value ) {
				/* translators: 1: time, for example 5 years, 2: number of enquiries. */
				$label = sprintf( __( '%1$s (older now: %2$s)', 'form-vault' ), $label, number_format_i18n( DFV_Store::count_older( DFV_Cleanup::limit( $value, time() ) ) ) );
			}
			printf( '<option value="%d"%s>%s</option>', (int) $value, selected( $years, $value, false ), esc_html( $label ) );
		}
		echo '</select>';
		echo '<p class="description">' . esc_html__( 'The number of older ones is what will be deleted. That includes spam and the ones from the old plugin, and nobody can bring them back. When you choose a shorter time, the deletion starts 30 days later, so you can still change it or download them. Form tests are always deleted after 30 days.', 'form-vault' ) . ( DFV_Files::here() ? ' ' . esc_html__( 'Files of enquiries from "Advanced CF7 DB" are deleted with them.', 'form-vault' ) : '' ) . '</p>';
		echo '</td></tr></tbody></table>';

		$log = array_reverse( DFV_Cleanup::log() );
		if ( $log ) {
			echo '<details><summary>' . esc_html__( 'What was deleted by age', 'form-vault' ) . '</summary><p>';
			foreach ( $log as $line ) {
				/* translators: 1: date, 2: number of enquiries, 3: number of form tests. */
				echo esc_html( sprintf( __( '%1$s: enquiries %2$s, form tests %3$s', 'form-vault' ), DFV_Cleanup::day( $line['time'] ), number_format_i18n( $line['leads'] ), number_format_i18n( $line['tests'] ) ) ) . '<br>';
			}
			echo '</p></details>';
		}
		echo '</div>';
	}

	/**
	 * The files of visitors in the folder of the old plugin "Advanced CF7 DB": how many, and which were deleted.
	 */
	protected static function files() {
		$count = DFV_Files::count();
		$log   = array_reverse( DFV_Files::log() );
		if ( ! $log && ( ! $count || ! $count['all'] ) ) {
			return;
		}
		self::card();
		echo '<h2>' . esc_html__( 'Files of visitors', 'form-vault' ) . '</h2>';
		if ( $count ) {
			/* translators: 1: a folder, 2: number of files. */
			echo '<p>' . esc_html( sprintf( __( 'Files in the folder %1$s: %2$s. They came through the old plugin "Advanced CF7 DB".', 'form-vault' ), 'uploads/' . DFV_Files::FOLDER, number_format_i18n( $count['all'] ) ) );
			if ( $count['alone'] ) {
				/* translators: %s: number of files. */
				echo '<br>' . esc_html( sprintf( __( 'Files that belong to no enquiry in Form Vault: %s. They stay. Perhaps their enquiry is not copied yet, or somebody deleted it in the old plugin.', 'form-vault' ), number_format_i18n( $count['alone'] ) ) );
			}
			echo '</p>';
		}
		echo '<p class="description">' . esc_html__( 'You can download a file on the page of its enquiry. A file is deleted together with its enquiry.', 'form-vault' ) . '</p>';
		$stuck = DFV_Files::warning();
		if ( '' !== $stuck ) {
			echo '<p><strong>' . esc_html( $stuck ) . '</strong></p>';
		}
		if ( $log ) {
			echo '<details><summary>' . esc_html__( 'Which files were deleted', 'form-vault' ) . '</summary><p>';
			foreach ( $log as $line ) {
				/* translators: 1: date and time, 2: number of an enquiry. */
				echo esc_html( sprintf( __( '%1$s: a file of enquiry number %2$s, deleted together with it', 'form-vault' ), DFV_Store::local_time( gmdate( 'Y-m-d H:i:s', $line['time'] ) ), $line['id'] ) ) . '<br>';
			}
			echo '</p></details>';
		}
		echo '</div>';
	}

	/**
	 * Start of a card with one subject. The caller ends it.
	 */
	protected static function card() {
		echo '<div class="fv-card fv-box">';
	}

	/**
	 * A checkbox settings row.
	 *
	 * @param string $name  Field name / setting key.
	 * @param string $label Row label.
	 * @param string $desc  Description under the checkbox.
	 * @param bool   $on    Current value.
	 */
	protected static function checkbox_row( $name, $label, $desc, $on ) {
		echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td>';
		echo '<label><input type="checkbox" name="' . esc_attr( $name ) . '" value="1"' . checked( (bool) $on, true, false ) . '> ' . esc_html( $desc ) . '</label>';
		echo '</td></tr>';
	}

	/**
	 * Persist the submitted tab, merged into the existing settings.
	 */
	public static function handle_save() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to save these settings.', 'form-vault' ) );
		}
		check_admin_referer( self::NONCE_ACT, self::NONCE_NAME );

		$tab      = isset( $_POST['tab'] ) ? sanitize_key( wp_unslash( $_POST['tab'] ) ) : 'general';
		$settings = DFV_Settings::all();

		if ( 'data' === $tab ) {
			$settings['store_ip']           = ! empty( $_POST['store_ip'] );
			$settings['store_user_agent']   = ! empty( $_POST['store_user_agent'] );
			$settings['purge_on_uninstall'] = ! empty( $_POST['purge_on_uninstall'] );
			$settings['keep_years']         = DFV_Cleanup::valid( isset( $_POST['keep_years'] ) ? sanitize_text_field( wp_unslash( $_POST['keep_years'] ) ) : 0 );
		} else {
			$model                               = isset( $_POST['attribution_model'] ) ? sanitize_key( wp_unslash( $_POST['attribution_model'] ) ) : 'both';
			$settings['attribution_model']       = in_array( $model, array( 'last', 'first', 'both' ), true ) ? $model : 'both';
			$days                                = isset( $_POST['attribution_cookie_days'] ) ? absint( $_POST['attribution_cookie_days'] ) : 90;
			$settings['attribution_cookie_days'] = max( 1, min( 730, $days ) );
			$settings['honeypot_enabled']        = ! empty( $_POST['honeypot_enabled'] );
			$settings['spam_heuristics']         = ! empty( $_POST['spam_heuristics'] );
			$settings['ga4_enabled']             = ! empty( $_POST['ga4_enabled'] );
			$settings['ga4_cf7']                 = ! empty( $_POST['ga4_cf7'] );
			$settings['ga4_measurement_id']      = isset( $_POST['ga4_measurement_id'] ) ? sanitize_text_field( wp_unslash( $_POST['ga4_measurement_id'] ) ) : '';
			if ( ! defined( 'DFV_DISABLE_AUTO_UPDATE' ) ) {
				// Under the constant the checkbox is not rendered; keep the stored value untouched.
				$settings['auto_update'] = ! empty( $_POST['auto_update'] );
			}
		}

		DFV_Settings::save( $settings );
		DFV_Cleanup::sync();

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'      => self::MENU_SLUG,
					'tab'       => $tab,
					'dfv_saved' => '1',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Run a delete tool (Data & Privacy tab).
	 */
	public static function handle_delete() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to delete data.', 'form-vault' ) );
		}
		check_admin_referer( self::NONCE_DATA );

		$mode    = isset( $_POST['mode'] ) ? sanitize_key( wp_unslash( $_POST['mode'] ) ) : '';
		$deleted = 0;

		// Range-only by design: single rows and per-email cleanups live on the
		// Submissions list (filter -> row Delete / bulk delete).
		if ( 'range' === $mode && ! empty( $_POST['from'] ) && ! empty( $_POST['to'] ) ) {
			$deleted = DFV_Store::delete_by(
				array(
					'date_from' => sanitize_text_field( wp_unslash( $_POST['from'] ) ),
					'date_to'   => sanitize_text_field( wp_unslash( $_POST['to'] ) ),
				)
			);
		}

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'        => self::MENU_SLUG,
					'tab'         => 'data',
					'dfv_deleted' => (int) $deleted,
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}
}
