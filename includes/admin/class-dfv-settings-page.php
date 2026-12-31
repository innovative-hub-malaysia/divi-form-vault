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
		add_action( 'admin_menu', array( __CLASS__, 'add_menu' ), 20 );
		add_action( 'admin_post_dfv_save_settings', array( __CLASS__, 'handle_save' ) );
		add_action( 'admin_post_dfv_privacy_delete', array( __CLASS__, 'handle_delete' ) );
		add_filter( 'plugin_action_links_' . DFV_PLUGIN_BASENAME, array( __CLASS__, 'action_links' ) );
		// Priority 20: after the update checker has appended "Check for updates".
		add_filter( 'plugin_row_meta', array( __CLASS__, 'row_meta' ), 20, 2 );
	}

	/**
	 * Register Settings under the Form Vault top-level menu (owned by the
	 * submissions screen). Late priority so it lands last in the submenu.
	 */
	public static function add_menu() {
		add_submenu_page(
			DFV_Admin_List::MENU_SLUG,
			__( 'Settings', 'form-vault' ),
			__( 'Settings', 'form-vault' ),
			self::CAP,
			self::MENU_SLUG,
			array( __CLASS__, 'render' )
		);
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

		echo '<div class="wrap">';
		echo '<h1>' . esc_html__( 'Form Vault Settings', 'form-vault' ) . '</h1>';

		if ( isset( $_GET['dfv_saved'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only flag.
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Settings saved.', 'form-vault' ) . '</p></div>';
		}
		if ( isset( $_GET['dfv_deleted'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only counter.
			echo '<div class="notice notice-success is-dismissible"><p>';
			printf(
				/* translators: %d: deleted rows. */
				esc_html__( '%d submissions permanently deleted.', 'form-vault' ),
				absint( $_GET['dfv_deleted'] ) // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			);
			echo '</p></div>';
		}

		echo '<h2 class="nav-tab-wrapper">';
		foreach ( $tabs as $slug => $label ) {
			$url = admin_url( 'admin.php?page=' . self::MENU_SLUG . '&tab=' . $slug );
			printf(
				'<a href="%s" class="nav-tab%s">%s</a>',
				esc_url( $url ),
				( $slug === $cur ) ? ' nav-tab-active' : '',
				esc_html( $label )
			);
		}
		echo '</h2>';

		if ( 'data' === $cur ) {
			self::render_data_tab( $s );
		} elseif ( 'guide' === $cur ) {
			self::render_guide_tab();
		} else {
			self::render_general_tab( $s );
		}

		echo '</div>';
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
		echo '<p style="margin:14px 0 4px">';
		if ( $found ) {
			/* translators: %s: names of form plugins. */
			echo '<span class="dashicons dashicons-yes-alt" style="color:#2f7d5b"></span> ' . esc_html( sprintf( __( 'Found: %s. Every form that a visitor sends is saved by itself. There is no form to build or connect.', 'form-vault' ), implode( ', ', $found ) ) );
		} else {
			echo '<span class="dashicons dashicons-warning" style="color:#b23b2e"></span> ' . esc_html__( 'No supported form found, so new enquiries are not saved. Form Vault works with Divi and Contact Form 7. Existing leads and settings are still here.', 'form-vault' );
		}
		echo '</p>';

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="dfv_save_settings">';
		echo '<input type="hidden" name="tab" value="general">';
		wp_nonce_field( self::NONCE_ACT, self::NONCE_NAME );

		// --- Attribution. --------------------------------------------------.
		self::divider();
		echo '<h2>' . esc_html__( 'Attribution', 'form-vault' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'Each lead records which campaign and page produced it - the reason this plugin exists.', 'form-vault' ) . '</p>';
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

		// --- Spam protection. ----------------------------------------------.
		self::divider();
		echo '<h2>' . esc_html__( 'Spam protection', 'form-vault' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'Suspect submissions are flagged, never blocked - they stay visible under the Spam filter and are excluded from lead figures.', 'form-vault' ) . '</p>';
		echo '<table class="form-table" role="presentation"><tbody>';
		self::checkbox_row( 'honeypot_enabled', __( 'Honeypot', 'form-vault' ), __( 'Flag bot submissions using a hidden honeypot field (forms of Divi).', 'form-vault' ), $s['honeypot_enabled'] );
		self::checkbox_row( 'spam_heuristics', __( 'Heuristics', 'form-vault' ), __( 'Flag high-confidence tells (link stuffing, bbcode, gibberish).', 'form-vault' ), $s['spam_heuristics'] );
		echo '</tbody></table>';

		// --- GA4 tracking. -------------------------------------------------.
		self::divider();
		echo '<h2>' . esc_html__( 'GA4 tracking', 'form-vault' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'Each genuine lead fires a GA4 generate_lead event carrying its page, form, campaign, and device.', 'form-vault' ) . '</p>';
		echo '<table class="form-table" role="presentation"><tbody>';
		self::checkbox_row( 'ga4_enabled', __( 'generate_lead event', 'form-vault' ), __( 'Fire the event on each genuine (non-spam) submission.', 'form-vault' ), $s['ga4_enabled'] );
		self::checkbox_row( 'ga4_cf7', __( 'Contact Form 7', 'form-vault' ), __( 'Also for the forms of Contact Form 7. Leave this off when the website already counts these forms itself, for example with Google Tag Manager. Two events would double your conversions.', 'form-vault' ), $s['ga4_cf7'] );
		echo '<tr><th scope="row"><label for="dfv_ga4_measurement_id">' . esc_html__( 'Measurement ID', 'form-vault' ) . '</label></th><td>';
		echo '<input type="text" name="ga4_measurement_id" id="dfv_ga4_measurement_id" value="' . esc_attr( $s['ga4_measurement_id'] ) . '" class="regular-text" placeholder="G-XXXXXXXXXX">';
		echo '<p class="description">' . esc_html__( 'Leave blank when the site already runs GTM - events ride the existing dataLayer. Set an ID only for a site with no tag manager.', 'form-vault' ) . '</p>';
		echo '</td></tr>';
		echo '</tbody></table>';

		// --- Updates. ------------------------------------------------------.
		self::divider();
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
		echo '</tbody></table>';

		submit_button( __( 'Save changes', 'form-vault' ) );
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

		echo '<h2>' . esc_html__( 'What is stored', 'form-vault' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'Form fields and attribution are always stored. These two are optional and PDPA-sensitive.', 'form-vault' ) . '</p>';
		echo '<table class="form-table" role="presentation"><tbody>';
		self::checkbox_row( 'store_ip', __( 'IP address', 'form-vault' ), __( 'Used by spam heuristics. Purgeable with the delete tools below.', 'form-vault' ), $s['store_ip'] );
		self::checkbox_row( 'store_user_agent', __( 'User agent', 'form-vault' ), __( 'Used to derive the device (desktop / mobile / tablet).', 'form-vault' ), $s['store_user_agent'] );
		echo '</tbody></table>';

		self::retention();

		self::divider();
		echo '<h2>' . esc_html__( 'Uninstall', 'form-vault' ) . '</h2>';
		echo '<table class="form-table" role="presentation"><tbody>';
		self::checkbox_row( 'purge_on_uninstall', __( 'Delete all data on uninstall', 'form-vault' ), __( 'Off by default - your leads survive deleting the plugin. Turn on only if removal must purge everything.', 'form-vault' ), $s['purge_on_uninstall'] );
		echo '</tbody></table>';

		submit_button( __( 'Save changes', 'form-vault' ) );
		echo '</form>';

		// --- Export. -------------------------------------------------------.
		self::divider();
		echo '<h2>' . esc_html__( 'Export', 'form-vault' ) . '</h2>';
		$export_all = wp_nonce_url( admin_url( 'admin-post.php?action=dfv_export_csv' ), DFV_Admin_List::NONCE_ACT );
		echo '<p><a href="' . esc_url( $export_all ) . '" class="button button-primary">' . esc_html__( 'Export ALL submissions (CSV)', 'form-vault' ) . '</a> ';
		echo esc_html__( 'For a filtered export, filter the Submissions list and use its Export CSV button.', 'form-vault' ) . '</p>';

		// --- Delete (bulk by date range - the only delete that belongs in
		// Settings; single rows and per-email cleanups are done on the
		// Submissions list via its filters, row Delete, and bulk actions). ---.
		self::divider();
		echo '<h2>' . esc_html__( 'Delete', 'form-vault' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'Deletion here is immediate and permanent. Export first if you need a record. To delete single submissions (or by email), filter the Submissions list and delete there.', 'form-vault' ) . '</p>';

		$action_url = admin_url( 'admin-post.php' );
		$confirm    = 'return confirm(' . esc_js( wp_json_encode( __( 'Permanently delete the matching submissions? This cannot be undone.', 'form-vault' ) ) ) . ');';
		$card       = 'margin:12px 0;padding:12px 16px;background:#fff;border:1px solid #dcdcde;border-radius:8px;max-width:640px';

		echo '<form method="post" action="' . esc_url( $action_url ) . '" onsubmit="' . esc_attr( $confirm ) . '" style="' . esc_attr( $card ) . '">';
		wp_nonce_field( self::NONCE_DATA );
		echo '<input type="hidden" name="action" value="dfv_privacy_delete"><input type="hidden" name="mode" value="range">';
		echo '<strong>' . esc_html__( 'By date range (submitted between, inclusive)', 'form-vault' ) . '</strong><br>';
		echo '<input type="date" name="from" required> - <input type="date" name="to" required> ';
		submit_button( __( 'Delete range', 'form-vault' ), 'delete', '', false );
		echo '</form>';

		// --- Legacy import (only while old data is detectable). -------------.
		if ( class_exists( 'DFV_Import' ) ) {
			$src = DFV_Import::detect();
			if ( $src ) {
				self::divider();
				echo '<h2 id="dfv_import">' . esc_html__( 'Import from the old plugin', 'form-vault' ) . '</h2>';
				$state = DFV_Import::state();
				$url   = wp_nonce_url( admin_url( 'admin-post.php?action=dfv_run_import' ), DFV_Onboarding::NONCE_ACT );
				if ( $state['running'] ) {
					/* translators: 1: number so far, 2: number of all. */
					echo '<p><strong>' . esc_html( sprintf( __( 'Copying: %1$s of %2$s.', 'form-vault' ), number_format_i18n( $state['total'] ), number_format_i18n( $src['count'] ) ) ) . '</strong> ' . esc_html__( 'Please keep this page open. If you close it, you can go on later with the button.', 'form-vault' ) . '</p>';
				} else {
					echo '<p>' . esc_html( DFV_Onboarding::offer_text( $src ) ) . '</p>';
				}
				$trash = DFV_Import::in_trash( $src );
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
					echo '<div style="background:#fff;border:1px solid #dcdcde;border-radius:8px;padding:10px 14px;max-width:760px;font-family:Consolas,monospace;font-size:12px">';
					echo '<p style="margin:0 0 6px;font-family:inherit"><strong>' . esc_html__( 'Why some were not copied (for the developer):', 'form-vault' ) . '</strong></p>';
					foreach ( $state['diag'] as $d ) {
						if ( ! is_array( $d ) ) {
							continue;
						}
						echo '<p style="margin:4px 0;font-family:inherit">';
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
				echo '<p><a id="dfv_import_go" href="' . esc_url( $url ) . '" class="button">' . ( $state['running'] ? esc_html__( 'Continue', 'form-vault' ) : esc_html__( 'Copy the enquiries', 'form-vault' ) ) . '</a></p>';
				if ( $state['running'] && isset( $_GET['go'] ) && wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['go'] ) ), DFV_Onboarding::NONCE_ACT ) ) {
					echo '<script>location.replace( document.getElementById( "dfv_import_go" ).href );</script>'; // The next piece of an import that a person started.
				}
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
		$subs      = admin_url( 'admin.php?page=' . DFV_Admin_List::MENU_SLUG );
		$analytics = admin_url( 'admin.php?page=' . DFV_Admin_Analytics::MENU_SLUG );
		$settings  = admin_url( 'admin.php?page=' . self::MENU_SLUG );
		$data      = $settings . '&tab=data';

		$sections = array(
			array(
				'title' => __( 'What this plugin does', 'form-vault' ),
				'items' => array(
					array(
						__( 'Why is it installed?', 'form-vault' ),
						__( 'The contact forms of Divi and Contact Form 7 only email a submission - they keep no copy. Form Vault records every submission in this site\'s own database as a lead, together with where it came from (UTM source / medium / campaign, landing page, referrer, the page it was sent from, and device). Emails still go out exactly as before.', 'form-vault' ),
					),
					array(
						__( 'Do I need to build or connect a form?', 'form-vault' ),
						__( 'No. Every form of Divi and Contact Form 7 on the site is saved by itself. The plugin never changes the form, its validation, or its notification email.', 'form-vault' ),
					),
					array(
						__( 'Where do I find things?', 'form-vault' ),
						sprintf(
							/* translators: 1: Submissions link, 2: Analytics link, 3: Settings link. */
							__( 'Everything is under the Form Vault menu on the left: %1$s (the leads), %2$s (what is working), and %3$s (this page). The number badge on the menu is how many leads are still unread.', 'form-vault' ),
							'<a href="' . esc_url( $subs ) . '">' . esc_html__( 'Submissions', 'form-vault' ) . '</a>',
							'<a href="' . esc_url( $analytics ) . '">' . esc_html__( 'Analytics', 'form-vault' ) . '</a>',
							'<a href="' . esc_url( $settings ) . '">' . esc_html__( 'Settings', 'form-vault' ) . '</a>'
						),
					),
				),
			),
			array(
				'title' => __( 'Working the leads', 'form-vault' ),
				'items' => array(
					array(
						__( 'What do New, Read and Spam mean?', 'form-vault' ),
						__( 'New = nobody has opened it yet. Read = someone opened the detail view, or it was marked as read. Spam = flagged as a suspect submission; it stays visible under the Spam filter and is left out of every lead count. Test = a form test, see below.', 'form-vault' ),
					),
					array(
						__( 'What does "Email not sent" mean?', 'form-vault' ),
						__( 'The visitor filled in the form, but the email to you did not go out. The lead here is the only copy, so please answer it from here, and ask us to check the email of the website. This is known for forms of Contact Form 7.', 'form-vault' ),
					),
					array(
						__( 'What is a "Test"?', 'form-vault' ),
						__( 'A submission with a field that is IHTEST or starts with that word, or a test that the plugin GuardNgin sent. It is in the list, but it is not counted as a lead and sends no GA4 event. It is deleted after 30 days. When a real enquiry looks like a test, choose Mark genuine and it stays.', 'form-vault' ),
					),
					array(
						__( 'How do I mark many leads at once?', 'form-vault' ),
						__( 'Tick the boxes in the Submissions list, choose Mark as read / Mark as unread / Mark spam / Mark genuine / Delete permanently from the Bulk actions menu, and click Apply. Delete cannot be undone.', 'form-vault' ),
					),
					array(
						__( 'A real enquiry was flagged as spam. What now?', 'form-vault' ),
						__( 'Open it (or tick it in the list) and choose Mark genuine. It rejoins the lead figures immediately. Spam flags are a hint, never a block - the sender always received the normal confirmation.', 'form-vault' ),
					),
					array(
						__( 'How do I find a particular lead?', 'form-vault' ),
						__( 'Use the search box above the list (it searches every submitted field) or narrow the list by form, campaign source, spam state, and date range with the filter bar. The date range follows the site\'s timezone setting. A Divi form has no name of its own, so it is called after its page, with a number when there are two forms on the page.', 'form-vault' ),
					),
					array(
						__( 'How do I get the leads into Excel or a CRM?', 'form-vault' ),
						sprintf(
							/* translators: %s: Data & Privacy link. */
							__( 'Export CSV at the top of the Submissions list exports exactly what the current filter shows. To export everything regardless of filter, use Export on the %s tab.', 'form-vault' ),
							'<a href="' . esc_url( $data ) . '">' . esc_html__( 'Data & Privacy', 'form-vault' ) . '</a>'
						),
					),
				),
			),
			array(
				'title' => __( 'Reading the Analytics page', 'form-vault' ),
				'items' => array(
					array(
						__( 'What is "Needs attention"?', 'form-vault' ),
						__( 'Genuine leads that are still unread after 3 days. It is the first thing on the page because an unanswered lead is the most expensive thing this plugin can show you. Opening a lead clears it from the list.', 'form-vault' ),
					),
					array(
						__( 'What do the tiles and bars count?', 'form-vault' ),
						__( 'Genuine (non-spam) leads only. "Last 30 days" is compared with the 30 days before it. The page, source, campaign, form and device breakdowns are all-time. Hover a bar in the Lead flow chart to see that day\'s number.', 'form-vault' ),
					),
					array(
						__( 'Why is the campaign breakdown empty?', 'form-vault' ),
						__( 'A lead only carries a campaign when the visitor arrived through a link with UTM parameters (utm_source, utm_medium, utm_campaign). Add them to every ad, email and social link and the breakdown fills in by itself. Direct visits and plain organic clicks have no UTM and show as untagged.', 'form-vault' ),
					),
				),
			),
			array(
				'title' => __( 'Settings explained', 'form-vault' ),
				'items' => array(
					array(
						__( 'Attribution model and window', 'form-vault' ),
						__( 'A visitor\'s campaign is remembered in a cookie for the number of days in the attribution window. "Last touch" credits the most recent campaign before the submission, "First touch" the very first one; the default stores both and shows last touch. Change this only if your reporting follows a specific model.', 'form-vault' ),
					),
					array(
						__( 'Spam protection', 'form-vault' ),
						__( 'Honeypot = a hidden field that only bots fill in. Heuristics = a few high-confidence tells such as link stuffing and gibberish. Both flag rather than block, so a mistake costs one click (Mark genuine), never a lost enquiry. The captcha or spam check of the form itself still runs first, unchanged. What Contact Form 7 calls spam is not saved.', 'form-vault' ),
					),
					array(
						__( 'GA4 tracking', 'form-vault' ),
						__( 'Each genuine lead fires a generate_lead event so it can be a conversion in Google Analytics and Google Ads. If the site runs Google Tag Manager, leave the Measurement ID blank - the event rides the existing dataLayer. Fill in a G- ID only on a site with no tag manager at all. For Contact Form 7 there is an own switch: leave it off when the website already counts these forms itself.', 'form-vault' ),
					),
					array(
						__( 'Automatic updates', 'form-vault' ),
						__( 'New versions are published as GitHub Releases and installed on their own within about 12 hours; this is on by default so every site stays current. Turn it off under Settings > Updates if this site needs updates tested first - new versions are then still offered on the Plugins screen for you to install by hand. Use the Check for updates link on the Plugins screen to look for a new version right now. The Enable / Disable auto-updates link WordPress shows on the Plugins screen does not control this plugin; the setting here does.', 'form-vault' ),
					),
				),
			),
			array(
				'title' => __( 'Data and privacy', 'form-vault' ),
				'items' => array(
					array(
						__( 'What personal data is stored?', 'form-vault' ),
						sprintf(
							/* translators: %s: Data & Privacy link. */
							__( 'Whatever the visitor typed into the form, plus their IP address and browser user agent (both can be switched off on the %s tab; they are used for spam detection and the device breakdown). Nothing is sent anywhere except the optional GA4 event.', 'form-vault' ),
							'<a href="' . esc_url( $data ) . '">' . esc_html__( 'Data & Privacy', 'form-vault' ) . '</a>'
						),
					),
					array(
						__( 'Someone asked us to delete their data (PDPA).', 'form-vault' ),
						__( 'Find their submissions in the list (search by name or email), tick them, and Delete permanently. Or use Tools > Erase Personal Data in WordPress: it deletes every submission in which one field is exactly that email address. Tools > Export Personal Data gives a person a copy. To clear a whole period, use Delete range on the Data & Privacy tab.', 'form-vault' ),
					),
					array(
						__( 'How long are leads kept?', 'form-vault' ),
						__( '5 years, unless you choose another time on the Data & Privacy tab: 1 to 10 years, or "Keep until I delete them". Older leads are deleted for good, some every day. After an update, an import of old leads, the choice of a shorter time or more than 30 days without a visitor, this starts only after 30 days, and a notice tells you before. Form tests are deleted after 30 days.', 'form-vault' ),
					),
					array(
						__( 'What happens if the plugin is deleted?', 'form-vault' ),
						__( 'By default the leads stay in the database so nothing is lost by accident. Tick "Delete all data on uninstall" on the Data & Privacy tab first if you really want a clean removal.', 'form-vault' ),
					),
				),
			),
			array(
				'title' => __( 'Troubleshooting', 'form-vault' ),
				'items' => array(
					array(
						__( 'A submission is not showing up.', 'form-vault' ),
						__( 'Check, in order: (1) the Settings tab says "Found" and names the plugin of your form; (2) the Spam and Tests filters in the Submissions list - it may be there; (3) that the form really is one of Divi or Contact Form 7, not of another form plugin; (4) that Contact Form 7 did not call it spam, and that the form does not have the setting do_not_store; (5) whether a caching or security plugin blocks the submission before the form sees it, in which case the notification email will not arrive either.', 'form-vault' ),
					),
					array(
						__( 'The dates look wrong.', 'form-vault' ),
						__( 'Every date follows Settings > General > Timezone in WordPress. If leads appear a few hours off, that setting is wrong for the site, not the plugin.', 'form-vault' ),
					),
					array(
						__( 'Where is the old "Divi Contact Form DB" data?', 'form-vault' ),
						__( 'If that plugin was on the site before, its enquiries can be copied into Form Vault with one button: Settings > Data & Privacy > Import from the old plugin. The old plugin keeps its own copy, and pressing the button again never makes doubles. A copied lead that you delete in Form Vault does not come back. If you deleted it before the update to version 2, it may, and the text above the button says so then. The old plugin still has its own copy: when a person asks you to erase their data, delete it there first. Old enquiries follow "Keep leads for" like all others: those that are too old are deleted, but not in the first 30 days, and a notice says how many and when.', 'form-vault' ),
					),
					array(
						__( 'Who do I contact?', 'form-vault' ),
						__( 'The plugin is built and maintained by Innovative Hub. The "View details" link on the Plugins screen shows the current version and its release notes.', 'form-vault' ),
					),
				),
			),
		);

		echo '<style>
			.dfv-guide{max-width:820px}
			.dfv-guide h2{font-size:15px;margin:26px 0 6px}
			.dfv-guide details{border-bottom:1px solid #dcdcde;padding:9px 0}
			.dfv-guide summary{cursor:pointer;font-weight:600;color:#1d2327}
			.dfv-guide summary:hover{color:#2271b1}
			.dfv-guide details p{margin:8px 0 2px;color:#3c434a;line-height:1.55}
		</style>';
		echo '<div class="dfv-guide">';
		echo '<p class="description" style="margin-top:14px">' . esc_html__( 'A short guide for whoever runs this site. Click a question to open it.', 'form-vault' ) . '</p>';
		$allowed = array( 'a' => array( 'href' => array() ) );
		foreach ( $sections as $section ) {
			echo '<h2>' . esc_html( $section['title'] ) . '</h2>';
			foreach ( $section['items'] as $item ) {
				echo '<details><summary>' . esc_html( $item[0] ) . '</summary><p>' . wp_kses( $item[1], $allowed ) . '</p></details>';
			}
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

		self::divider();
		echo '<h2>' . esc_html__( 'How long leads are kept', 'form-vault' ) . '</h2>';
		echo '<p>';
		if ( $years ) {
			/* translators: %s: time, for example 5 years. */
			echo '<strong>' . esc_html( sprintf( __( 'Leads older than %s are deleted for good, some every day.', 'form-vault' ), $choices[ $years ] ) ) . '</strong>';
			if ( $start > time() ) {
				/* translators: %s: date. */
				echo ' ' . esc_html( sprintf( __( 'This starts on %s. Until then nothing is deleted.', 'form-vault' ), DFV_Cleanup::day( $start ) ) );
			}
		} else {
			echo '<strong>' . esc_html__( 'Leads are kept until a person deletes them.', 'form-vault' ) . '</strong>';
		}
		echo '<br>';
		/* translators: %s: number of submissions. */
		echo esc_html( sprintf( __( 'Submissions here: %s.', 'form-vault' ), number_format_i18n( $all['count'] ) ) );
		if ( $all['count'] ) {
			/* translators: %s: date. */
			echo ' ' . esc_html( sprintf( __( 'The oldest one is of %s.', 'form-vault' ), DFV_Store::local_time( $all['oldest'], 'Y-m-d' ) ) );
		}
		if ( $years ) {
			/* translators: 1: time, for example 5 years, 2: number of submissions. */
			echo ' ' . esc_html( sprintf( __( 'Older than %1$s now: %2$s.', 'form-vault' ), $choices[ $years ], number_format_i18n( DFV_Store::count_older( DFV_Cleanup::limit( $years, time() ) ) ) ) );
		}
		echo '</p>';

		echo '<table class="form-table" role="presentation"><tbody>';
		echo '<tr><th scope="row"><label for="dfv_keep_years">' . esc_html__( 'Keep leads for', 'form-vault' ) . '</label></th><td>';
		echo '<select name="keep_years" id="dfv_keep_years">';
		foreach ( $choices as $value => $label ) {
			if ( $value ) {
				/* translators: 1: time, for example 5 years, 2: number of submissions. */
				$label = sprintf( __( '%1$s (older now: %2$s)', 'form-vault' ), $label, number_format_i18n( DFV_Store::count_older( DFV_Cleanup::limit( $value, time() ) ) ) );
			}
			printf( '<option value="%d"%s>%s</option>', (int) $value, selected( $years, $value, false ), esc_html( $label ) );
		}
		echo '</select>';
		echo '<p class="description">' . esc_html__( 'The number of older ones is what will be deleted. That includes spam and imported leads, and it cannot be undone. When you choose a shorter time, the deletion starts 30 days later, so you can still change it or export your leads. Form tests are always deleted after 30 days.', 'form-vault' ) . '</p>';
		echo '</td></tr></tbody></table>';

		$log = array_reverse( DFV_Cleanup::log() );
		if ( $log ) {
			echo '<details><summary>' . esc_html__( 'What was deleted by age', 'form-vault' ) . '</summary><p>';
			foreach ( $log as $line ) {
				/* translators: 1: date, 2: number of leads, 3: number of form tests. */
				echo esc_html( sprintf( __( '%1$s: leads %2$s, form tests %3$s', 'form-vault' ), DFV_Cleanup::day( $line['time'] ), number_format_i18n( $line['leads'] ), number_format_i18n( $line['tests'] ) ) ) . '<br>';
			}
			echo '</p></details>';
		}
	}

	/**
	 * The uniform section divider for the Data & Privacy tab.
	 */
	protected static function divider() {
		echo '<hr style="margin:24px 0">';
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
