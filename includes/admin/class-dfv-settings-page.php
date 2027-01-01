<?php
/**
 * Settings in wp-admin, three tabs: "Settings" (how enquiries are saved), "Data & Privacy" (what is kept, download, delete,
 * import) and "Guide" (DFV_Guide). Something new is first a card on a tab that is there, not a new tab.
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
			DFV_Guide::render();
		} else {
			self::render_general_tab( $s );
		}

		echo '</div>';
		DFV_UI::close();
	}

	/**
	 * Status strip + Attribution + Spam + GA4, one form.
	 *
	 * @param array $s Settings.
	 */
	protected static function render_general_tab( $s ) {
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

		self::form( 'general' );

		self::card( __( 'Attribution', 'form-vault' ), __( 'Each enquiry is saved with the campaign and the page that brought it.', 'form-vault' ), true );

		self::row( __( 'Attribution model', 'form-vault' ), 'dfv_attribution_model' );
		$models = array(
			'last'  => __( 'Last touch', 'form-vault' ),
			'first' => __( 'First touch', 'form-vault' ),
			'both'  => __( 'Store both (show last touch)', 'form-vault' ),
		);
		self::select( 'attribution_model', $models, $s['attribution_model'] );
		echo '<p class="description">' . esc_html__( 'Recommended: store both and show last touch by default.', 'form-vault' ) . '</p>';
		echo '</td></tr>';

		self::row( __( 'Attribution window (days)', 'form-vault' ), 'dfv_attribution_cookie_days' );
		echo '<input type="number" min="1" max="730" name="attribution_cookie_days" id="dfv_attribution_cookie_days" value="' . esc_attr( $s['attribution_cookie_days'] ) . '" class="small-text">';
		echo '<p class="description">' . esc_html__( 'How long a visitor keeps their campaign attribution before it expires.', 'form-vault' ) . '</p>';
		echo '</td></tr></tbody></table></div>';

		self::card( __( 'Spam protection', 'form-vault' ), __( 'What looks like spam is only marked, never blocked. It is under "Spam" in the list and is not counted.', 'form-vault' ), true );
		self::checkbox_row( 'honeypot_enabled', __( 'Honeypot', 'form-vault' ), __( 'A hidden field that only bots fill in (forms of Divi).', 'form-vault' ), $s['honeypot_enabled'] );
		self::checkbox_row( 'spam_heuristics', __( 'Typical texts', 'form-vault' ), __( 'Many links, code for forums, random letters.', 'form-vault' ), $s['spam_heuristics'] );
		echo '</tbody></table></div>';

		self::card( __( 'GA4 tracking', 'form-vault' ), __( 'Google Analytics gets the event generate_lead for each enquiry, with its page, form, campaign and device. Not for spam and tests.', 'form-vault' ), true );
		self::checkbox_row( 'ga4_enabled', __( 'generate_lead event', 'form-vault' ), __( 'Send the event for each enquiry.', 'form-vault' ), $s['ga4_enabled'] );
		self::checkbox_row( 'ga4_cf7', __( 'Contact Form 7', 'form-vault' ), __( 'Also for the forms of Contact Form 7. Leave this off when the website already counts these forms itself, for example with Google Tag Manager. Two events would double your conversions.', 'form-vault' ), $s['ga4_cf7'] );
		self::row( __( 'Measurement ID', 'form-vault' ), 'dfv_ga4_measurement_id' );
		echo '<input type="text" name="ga4_measurement_id" id="dfv_ga4_measurement_id" value="' . esc_attr( $s['ga4_measurement_id'] ) . '" class="regular-text" placeholder="G-XXXXXXXXXX">';
		echo '<p class="description">' . esc_html__( 'Leave this empty when the website has Google Tag Manager: it gets the event. Only a website without it needs an ID here.', 'form-vault' ) . '</p>';
		echo '</td></tr></tbody></table></div>';

		self::card( __( 'Updates', 'form-vault' ), __( 'New versions are published as GitHub Releases and offered on the Plugins screen like any other plugin.', 'form-vault' ), true );
		if ( defined( 'DFV_DISABLE_AUTO_UPDATE' ) ) {
			// The constant is an ops override; show the state, do not offer a switch that would not work.
			self::row( __( 'Automatic updates', 'form-vault' ) );
			echo '<p>' . esc_html( DFV_DISABLE_AUTO_UPDATE ? __( 'Disabled by DFV_DISABLE_AUTO_UPDATE in wp-config.php. Remove that line to control it here.', 'form-vault' ) : __( 'Forced on by DFV_DISABLE_AUTO_UPDATE in wp-config.php. Remove that line to control it here.', 'form-vault' ) ) . '</p>';
			echo '</td></tr>';
		} else {
			self::checkbox_row( 'auto_update', __( 'Automatic updates', 'form-vault' ), __( 'Install new versions automatically (recommended). When off, updates are still offered on the Plugins screen for you to install by hand.', 'form-vault' ), $s['auto_update'] );
		}
		echo '</tbody></table></div>';

		self::save_button();
	}

	/**
	 * What is stored + export + manual delete tools + legacy import +
	 * uninstall behaviour.
	 *
	 * @param array $s Settings.
	 */
	protected static function render_data_tab( $s ) {
		self::form( 'data' );

		self::card( __( 'What is stored', 'form-vault' ), __( 'The fields of the form and where the visitor came from are always saved. These two are your choice, because they are personal data (PDPA).', 'form-vault' ), true );
		self::checkbox_row( 'store_ip', __( 'IP address', 'form-vault' ), __( 'Helps to find spam.', 'form-vault' ), $s['store_ip'] );
		self::checkbox_row( 'store_user_agent', __( 'Browser', 'form-vault' ), __( 'Name of the browser. The kind of device is saved in any case.', 'form-vault' ), $s['store_user_agent'] );
		echo '</tbody></table></div>';

		self::retention();

		self::card( __( 'Uninstall', 'form-vault' ), '', true );
		self::checkbox_row( 'purge_on_uninstall', __( 'Delete all data on uninstall', 'form-vault' ), DFV_Files::here()
			/* translators: %s: a folder. */
			? sprintf( __( 'Off: the enquiries stay in the database when the plugin is deleted. On: they go with it, for good. The files in the folder %s of the old plugin stay in both cases.', 'form-vault' ), 'uploads/' . DFV_Files::FOLDER )
			: __( 'Off: the enquiries stay in the database when the plugin is deleted. On: they go with it, for good.', 'form-vault' ), $s['purge_on_uninstall'] );
		echo '</tbody></table></div>';

		self::save_button();

		self::card( __( 'Export', 'form-vault' ) );
		$export_all = wp_nonce_url( admin_url( 'admin-post.php?action=dfv_export_csv' ), DFV_Admin_List::NONCE_ACT );
		echo '<p><a href="' . esc_url( $export_all ) . '" class="fv-btn">' . esc_html__( 'Download everything for Excel', 'form-vault' ) . '</a></p>';
		echo '<p class="description">' . esc_html__( 'With spam and tests. Only some of them? Search for them under "Enquiries" and press "Download this list for Excel".', 'form-vault' ) . '</p>';

		echo '</div>';

		// Only by days. One enquiry, or all of one person, is deleted in the list of enquiries.
		self::card( __( 'Delete', 'form-vault' ), __( 'All enquiries of these days are deleted at once, for good. Download them first if you need them. To delete only some, open them under "Enquiries", or press "Choose several" there.', 'form-vault' ) );

		$action_url = admin_url( 'admin-post.php' );
		$question   = DFV_Files::any() ? __( 'Delete all enquiries of these days for good? The files that visitors sent are deleted with them. Nobody can bring them back.', 'form-vault' ) : __( 'Delete all enquiries of these days for good? Nobody can bring them back.', 'form-vault' );
		$confirm    = 'return confirm(' . esc_js( wp_json_encode( $question ) ) . ');';

		echo '<form method="post" action="' . esc_url( $action_url ) . '" onsubmit="' . esc_attr( $confirm ) . '">';
		wp_nonce_field( self::NONCE_DATA );
		echo '<input type="hidden" name="action" value="dfv_privacy_delete"><input type="hidden" name="mode" value="range">';
		echo '<div class="fv-btns"><label>' . esc_html__( 'From', 'form-vault' ) . ' <input type="date" name="from" required></label> <label>' . esc_html__( 'to', 'form-vault' ) . ' <input type="date" name="to" required></label>';
		echo '<button class="fv-btn">' . esc_html__( 'Delete these days', 'form-vault' ) . '</button></div>';
		echo '</form></div>';

		self::files();

		self::import();
	}

	/**
	 * The import, only while an old plugin has something.
	 */
	protected static function import() {
		$srcs = class_exists( 'DFV_Import' ) ? DFV_Import::sources() : array();
		if ( ! $srcs ) {
			return;
		}
		echo '<div class="fv-card fv-box"><h2 id="dfv_import">' . esc_html__( 'Import from the old plugin', 'form-vault' ) . '</h2>';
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
			foreach ( array_filter( $state['diag'], 'is_array' ) as $d ) {
				$text = '#' . ( isset( $d['id'] ) ? (int) $d['id'] : 0 );
				if ( isset( $d['meta_keys'] ) || isset( $d['content_len'] ) ) {
					$text .= sprintf(
						' [%s] %s | title: %s | meta: %s | content: %d chars%s',
						isset( $d['status'] ) ? (string) $d['status'] : '',
						isset( $d['reason'] ) ? (string) $d['reason'] : '',
						isset( $d['title'] ) && '' !== $d['title'] ? (string) $d['title'] : '(none)',
						! empty( $d['meta_keys'] ) ? implode( ', ', array_map( 'strval', (array) $d['meta_keys'] ) ) : '(none)',
						isset( $d['content_len'] ) ? (int) $d['content_len'] : 0,
						! empty( $d['content_head'] ) ? ' | head: ' . $d['content_head'] : ''
					);
				} else {
					$text .= ' ' . ( isset( $d['reason'] ) ? (string) $d['reason'] : '' );
				}
				echo '<p>' . esc_html( $text ) . '</p>';
			}
			echo '</div>';
		}
		echo '<p><a id="dfv_import_go" href="' . esc_url( $url ) . '" class="fv-btn">' . ( $state['running'] ? esc_html__( 'Continue', 'form-vault' ) : esc_html__( 'Copy the enquiries', 'form-vault' ) ) . '</a></p>';
		if ( $state['running'] && isset( $_GET['go'] ) && wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['go'] ) ), DFV_Onboarding::NONCE_ACT ) ) {
			echo '<script>location.replace( document.getElementById( "dfv_import_go" ).href );</script>'; // The next piece of an import that a person started.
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

		self::card( __( 'How long enquiries are kept', 'form-vault' ) );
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
		self::row( __( 'Keep enquiries for', 'form-vault' ), 'dfv_keep_years' );
		$older = array();
		foreach ( $choices as $value => $label ) {
			/* translators: 1: time, for example 5 years, 2: number of enquiries. */
			$older[ $value ] = $value ? sprintf( __( '%1$s (older now: %2$s)', 'form-vault' ), $label, number_format_i18n( DFV_Store::count_older( DFV_Cleanup::limit( $value, time() ) ) ) ) : $label;
		}
		self::select( 'keep_years', $older, $years );
		echo '<p class="description">' . esc_html__( 'The number of older ones is what will be deleted. That includes spam and the ones from the old plugin, and nobody can bring them back. When you choose a shorter time, the deletion starts 30 days later, so you can still change it or download them. Form tests are always deleted after 30 days.', 'form-vault' ) . ( DFV_Files::any() ? ' ' . esc_html__( 'The files that visitors sent are deleted with them.', 'form-vault' ) : '' ) . '</p>';
		echo '</td></tr></tbody></table>';

		$log = array();
		foreach ( array_reverse( DFV_Cleanup::log() ) as $line ) {
			/* translators: 1: date, 2: number of enquiries, 3: number of form tests. */
			$log[] = sprintf( __( '%1$s: enquiries %2$s, form tests %3$s', 'form-vault' ), DFV_Cleanup::day( $line['time'] ), number_format_i18n( $line['leads'] ), number_format_i18n( $line['tests'] ) );
		}
		self::log( __( 'What was deleted by age', 'form-vault' ), $log );
		echo '</div>';
	}

	/**
	 * The files of visitors: how many, and which were deleted. In the folder of the old plugin "Advanced CF7 DB", and in our
	 * own for the files of Divi forms.
	 */
	protected static function files() {
		$count = DFV_Files::count();
		$own   = DFV_Files::count( DFV_Files::OWN );
		$log   = array_reverse( DFV_Files::log() );
		if ( ! $log && ! $own && ( ! $count || ! $count['all'] ) ) {
			return;
		}
		self::card( __( 'Files of visitors', 'form-vault' ) );
		if ( $count ) {
			/* translators: 1: a folder, 2: number of files. */
			echo '<p>' . esc_html( sprintf( __( 'Files in the folder %1$s: %2$s. They came through the old plugin "Advanced CF7 DB".', 'form-vault' ), 'uploads/' . DFV_Files::FOLDER, number_format_i18n( $count['all'] ) ) );
			if ( $count['alone'] ) {
				/* translators: %s: number of files. */
				echo '<br>' . esc_html( sprintf( __( 'Files that belong to no enquiry in Form Vault: %s. They stay. Perhaps their enquiry is not copied yet, or somebody deleted it in the old plugin.', 'form-vault' ), number_format_i18n( $count['alone'] ) ) );
			}
			echo '</p>';
		}
		if ( $own ) {
			/* translators: 1: a folder, 2: number of files. */
			echo '<p>' . esc_html( sprintf( __( 'Files in the folder %1$s: %2$s. They came through a Divi form.', 'form-vault' ), 'uploads/' . DFV_Files::OWN, number_format_i18n( $own['all'] ) ) );
			if ( $own['alone'] ) {
				/* translators: %s: number of files. */
				echo '<br>' . esc_html( sprintf( __( 'Files that belong to no enquiry in Form Vault: %s. They stay. Perhaps the database is from an older backup.', 'form-vault' ), number_format_i18n( $own['alone'] ) ) );
			}
			echo '</p>';
			$open = DFV_Upload::is_open();
			if ( 'yes' === $open ) {
				/* translators: %s: a folder. */
				echo '<p><strong>' . esc_html( sprintf( __( 'This server does not close the folder %s for the public. The names of the files cannot be guessed, but please ask the person who runs the server to close it.', 'form-vault' ), 'uploads/' . DFV_Files::OWN ) ) . '</strong></p>';
			} elseif ( 'unknown' === $open ) {
				/* translators: %s: a folder. */
				echo '<p>' . esc_html( sprintf( __( 'Form Vault could not find out if the folder %s is closed for the public.', 'form-vault' ), 'uploads/' . DFV_Files::OWN ) ) . '</p>';
			}
		}
		echo '<p class="description">' . esc_html__( 'You can download a file on the page of its enquiry. A file is deleted together with its enquiry.', 'form-vault' ) . '</p>';
		$stuck = DFV_Files::warning();
		if ( '' !== $stuck ) {
			echo '<p><strong>' . esc_html( $stuck ) . '</strong></p>';
		}
		$lines = array();
		foreach ( $log as $line ) {
			/* translators: 1: date and time, 2: number of an enquiry. */
			$lines[] = sprintf( __( '%1$s: a file of enquiry number %2$s, deleted together with it', 'form-vault' ), DFV_Store::local_time( gmdate( 'Y-m-d H:i:s', $line['time'] ) ), $line['id'] );
		}
		self::log( __( 'Which files were deleted', 'form-vault' ), $lines );
		echo '</div>';
	}

	/**
	 * Start of a card with one subject. The caller ends it, and its table.
	 *
	 * @param string $title Title.
	 * @param string $text  Small text under it.
	 * @param bool   $table With the start of a table for settings.
	 */
	protected static function card( $title, $text = '', $table = false ) {
		echo '<div class="fv-card fv-box"><h2>' . esc_html( $title ) . '</h2>';
		if ( '' !== $text ) {
			echo '<p class="description">' . esc_html( $text ) . '</p>';
		}
		if ( $table ) {
			echo '<table class="form-table" role="presentation"><tbody>';
		}
	}

	/**
	 * Start of a row in that table. The caller ends it.
	 *
	 * @param string $label Label.
	 * @param string $id    ID of the field, when the label is for one.
	 */
	protected static function row( $label, $id = '' ) {
		$label = esc_html( $label );
		echo '<tr><th scope="row">' . ( '' !== $id ? '<label for="' . esc_attr( $id ) . '">' . $label . '</label>' : $label ) . '</th><td>';
	}

	/**
	 * Start of the form that saves the settings of a tab.
	 *
	 * @param string $tab Tab.
	 */
	protected static function form( $tab ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="dfv_save_settings"><input type="hidden" name="tab" value="' . esc_attr( $tab ) . '">';
		wp_nonce_field( self::NONCE_ACT, self::NONCE_NAME );
	}

	/**
	 * End of that form.
	 */
	protected static function save_button() {
		echo '<div class="fv-btns"><button class="fv-btn fv-main">' . esc_html__( 'Save changes', 'form-vault' ) . '</button></div></form>';
	}

	/**
	 * A list to choose from.
	 *
	 * @param string $name    Name of the setting. The ID has dfv_ in front.
	 * @param array  $choices Value => text.
	 * @param mixed  $now     Value of today.
	 */
	protected static function select( $name, array $choices, $now ) {
		echo '<select name="' . esc_attr( $name ) . '" id="dfv_' . esc_attr( $name ) . '">';
		foreach ( $choices as $value => $label ) {
			printf( '<option value="%s"%s>%s</option>', esc_attr( $value ), selected( $now, $value, false ), esc_html( $label ) );
		}
		echo '</select>';
	}

	/**
	 * What was deleted, one line for each. Closed until a click.
	 *
	 * @param string   $title Title.
	 * @param string[] $lines Lines.
	 */
	protected static function log( $title, array $lines ) {
		if ( $lines ) {
			echo '<details><summary>' . esc_html( $title ) . '</summary><p>' . implode( '<br>', array_map( 'esc_html', $lines ) ) . '<br></p></details>';
		}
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
		self::row( $label );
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
			$ticks                  = array( 'store_ip', 'store_user_agent', 'purge_on_uninstall' );
			$settings['keep_years'] = DFV_Cleanup::valid( isset( $_POST['keep_years'] ) ? sanitize_text_field( wp_unslash( $_POST['keep_years'] ) ) : 0 );
		} else {
			$model                               = isset( $_POST['attribution_model'] ) ? sanitize_key( wp_unslash( $_POST['attribution_model'] ) ) : 'both';
			$settings['attribution_model']       = in_array( $model, array( 'last', 'first', 'both' ), true ) ? $model : 'both';
			$days                                = isset( $_POST['attribution_cookie_days'] ) ? absint( $_POST['attribution_cookie_days'] ) : 90;
			$settings['attribution_cookie_days'] = max( 1, min( 730, $days ) );
			$settings['ga4_measurement_id']      = isset( $_POST['ga4_measurement_id'] ) ? sanitize_text_field( wp_unslash( $_POST['ga4_measurement_id'] ) ) : '';
			$ticks                               = array( 'honeypot_enabled', 'spam_heuristics', 'ga4_enabled', 'ga4_cf7' );
			if ( ! defined( 'DFV_DISABLE_AUTO_UPDATE' ) ) {
				$ticks[] = 'auto_update'; // With the constant it is not on the page, and the saved value stays.
			}
		}
		foreach ( $ticks as $key ) {
			$settings[ $key ] = ! empty( $_POST[ $key ] );
		}

		DFV_Settings::save( $settings );
		DFV_Cleanup::sync();

		self::go( $tab, 'dfv_saved', '1' );
	}

	/**
	 * Back to the page, with a message.
	 *
	 * @param string     $tab   Tab.
	 * @param string     $name  Message, see render().
	 * @param string|int $value Its value.
	 */
	protected static function go( $tab, $name, $value ) {
		$page = self::MENU_SLUG;
		wp_safe_redirect( add_query_arg( compact( 'page', 'tab' ) + array( $name => $value ), admin_url( 'admin.php' ) ) );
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

		if ( 'range' === $mode && ! empty( $_POST['from'] ) && ! empty( $_POST['to'] ) ) {
			$deleted = DFV_Store::delete_by(
				array(
					'date_from' => sanitize_text_field( wp_unslash( $_POST['from'] ) ),
					'date_to'   => sanitize_text_field( wp_unslash( $_POST['to'] ) ),
				)
			);
		}

		self::go( 'data', 'dfv_deleted', (int) $deleted );
	}
}
