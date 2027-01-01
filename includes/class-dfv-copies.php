<?php
/**
 * Two copies of this plugin on one website.
 *
 * The plugin was called "Divi Form Vault" until 1.2.0, in the folder divi-form-vault. Websites with that folder keep
 * it, and get new versions for that folder, until a person moves them to the folder form-vault. While a website is
 * being moved, both folders are there. Then:
 *
 *   - the copy that WordPress loads first works, the other one stops at the top of its main file,
 *   - wp-admin says which copy can be switched off,
 *   - deleting one copy never deletes the leads as long as the other one is still there, or another plugin that has
 *     Form Vault inside.
 *
 * This file is loaded by every copy, also by one that does not work. So it needs nothing else of the plugin.
 *
 * @package FormVault
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'DFV_Copies', false ) ) :

	/**
	 * Class DFV_Copies
	 */
	class DFV_Copies {

		/**
		 * Main file of the plugin today, and the one of the old folder.
		 */
		const MAIN = 'form-vault.php';
		const OLD  = 'divi-form-vault.php';

		/**
		 * Option: plugin file of another plugin that has Form Vault inside, for example "name/name.php". That plugin writes
		 * it. Then the leads belong to it too, also while it is switched off.
		 */
		const HOME = 'form_vault_home';

		/**
		 * Hooks. Safe to call once per copy.
		 */
		public static function init() {
			if ( has_action( 'pre_uninstall_plugin', array( __CLASS__, 'before_uninstall' ) ) ) {
				return;
			}
			add_action( 'pre_uninstall_plugin', array( __CLASS__, 'before_uninstall' ) );
			add_action( 'admin_notices', array( __CLASS__, 'notice' ) );
			add_filter( 'plugin_row_meta', array( __CLASS__, 'folder' ), 10, 2 );
		}

		/**
		 * Two copies have the same name on the Plugins page, so say which folder each of them has.
		 *
		 * @param string[] $meta Texts in the row of a plugin.
		 * @param string   $file Plugin file.
		 * @return string[]
		 */
		public static function folder( $meta, $file ) {
			$installed = self::installed();
			if ( count( $installed ) > 1 && in_array( $file, $installed, true ) ) {
				/* translators: %s: folder of the plugin. */
				$meta[] = esc_html( sprintf( __( 'Folder: %s', 'form-vault' ), dirname( $file ) ) );
			}
			return $meta;
		}

		/**
		 * Every copy that is on the server, active or not.
		 *
		 * @return string[] Plugin files.
		 */
		public static function installed() {
			$out = array();
			foreach ( array( self::MAIN, self::OLD ) as $main ) {
				foreach ( (array) glob( WP_PLUGIN_DIR . '/*/' . $main ) as $path ) {
					$out[] = basename( dirname( $path ) ) . '/' . $main;
				}
			}
			return $out;
		}

		/**
		 * Does another copy stay when the one in this folder is deleted? The folder form-vault counts also when its
		 * files are not complete: somebody is just moving the website.
		 *
		 * @param string $folder Folder that is deleted.
		 * @return bool
		 */
		public static function another( $folder ) {
			foreach ( self::installed() as $file ) {
				if ( dirname( $file ) !== $folder ) {
					return true;
				}
			}
			return ( 'form-vault' !== $folder && is_dir( WP_PLUGIN_DIR . '/form-vault' ) ) || self::inside_another( $folder );
		}

		/**
		 * Does another plugin have Form Vault inside, and does it stay when this folder is deleted? In doubt yes: leads that
		 * are kept can be deleted later, the other way round is not possible.
		 *
		 * @param string $folder Folder that is deleted.
		 * @return bool
		 */
		protected static function inside_another( $folder ) {
			if ( defined( 'DFV_PLUGIN_FILE' ) ) {
				$works = realpath( DFV_PLUGIN_FILE ); // The copy that works now.
				$gone  = realpath( WP_PLUGIN_DIR . '/' . $folder );
				if ( ! $works || ! $gone || 0 !== strpos( $works, $gone . DIRECTORY_SEPARATOR ) ) {
					return true;
				}
			}
			$home = get_option( self::HOME );
			return is_string( $home ) && '' !== $home && dirname( $home ) !== $folder && is_file( WP_PLUGIN_DIR . '/' . $home );
		}

		/**
		 * Every copy that is switched on, for this site or for the network.
		 *
		 * @return string[] Plugin files.
		 */
		public static function active() {
			$active = (array) get_option( 'active_plugins', array() );
			if ( is_multisite() ) {
				$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
			}
			return array_values( array_unique( array_intersect( self::installed(), $active ) ) );
		}

		/**
		 * The copy that can be switched off: the old folder. With two new folders, the one that does not work now.
		 *
		 * @param string[] $active  Active copies.
		 * @param string   $working Plugin file of the copy that works.
		 * @return string Plugin file, empty when there is only one copy.
		 */
		public static function spare( array $active, $working ) {
			if ( count( $active ) < 2 ) {
				return '';
			}
			foreach ( $active as $file ) {
				if ( self::OLD === basename( $file ) ) {
					return $file;
				}
			}
			$idle = array_values( array_diff( $active, array( $working ) ) );
			return $idle[0];
		}

		/**
		 * Say in wp-admin that one copy is enough.
		 */
		public static function notice() {
			if ( ! current_user_can( 'activate_plugins' ) ) {
				return;
			}
			$spare = self::spare( self::active(), defined( 'DFV_PLUGIN_BASENAME' ) ? DFV_PLUGIN_BASENAME : '' );
			if ( '' === $spare ) {
				return;
			}
			$head    = get_file_data( WP_PLUGIN_DIR . '/' . $spare, array( 'version' => 'Version' ) );
			$version = (string) $head['version'];
			$is_old  = version_compare( $version, '2.0.0', '<' );
			$folder  = dirname( $spare );
			$steps   = array(
				/* translators: %s: folder of the plugin. */
				sprintf( __( 'Switch off the one in the folder %s.', 'form-vault' ), $folder ),
				__( 'Look at the list of submissions: all leads are still there.', 'form-vault' ),
				/* translators: %s: folder of the plugin. */
				sprintf( __( 'Delete the one in the folder %s, while the other one is switched on. WordPress asks if you want to delete "its data" too: your leads stay.', 'form-vault' ), $folder ),
			);
			if ( $is_old ) {
				/* translators: %s: folder of the plugin. */
				array_unshift( $steps, sprintf( __( 'Update the one in the folder %s to version 2.0.0 or newer.', 'form-vault' ), $folder ) );
			}
			echo '<div class="notice notice-warning"><p><strong>Form Vault:</strong> ';
			esc_html_e( 'this plugin is on your website twice, and one is enough. Your leads and settings stay when you do it in this order:', 'form-vault' );
			foreach ( $steps as $i => $step ) {
				echo '<br>' . (int) ( $i + 1 ) . '. ' . esc_html( $step );
			}
			if ( $is_old ) {
				/* translators: %s: version of the plugin. */
				echo '<br>' . esc_html( sprintf( __( 'Version %s does not know about the other one. When it is deleted while no newer version is switched on, and "Delete all data on uninstall" is on, all leads are deleted.', 'form-vault' ), $version ) );
			}
			echo '</p></div>';
		}

		/**
		 * A plugin is about to be deleted.
		 *
		 * The uninstall file of 1.2.0 and older does not know about a second copy. With "Delete all data on uninstall"
		 * on, it would delete the leads that the other copy works with. For the rest of this request that setting
		 * reads as "off" when another copy stays.
		 *
		 * @param string $plugin Plugin file.
		 */
		public static function before_uninstall( $plugin ) {
			remove_filter( 'option_dfv_settings', array( __CLASS__, 'keep_leads' ), PHP_INT_MAX );
			$file = plugin_basename( $plugin );
			if ( in_array( basename( $file ), array( self::MAIN, self::OLD ), true ) && self::another( dirname( $file ) ) ) {
				add_filter( 'option_dfv_settings', array( __CLASS__, 'keep_leads' ), PHP_INT_MAX );
			}
		}

		/**
		 * The settings, with "Delete all data on uninstall" off.
		 *
		 * @param mixed $settings Saved settings.
		 * @return mixed
		 */
		public static function keep_leads( $settings ) {
			if ( is_array( $settings ) ) {
				$settings['purge_on_uninstall'] = false;
			}
			return $settings;
		}
	}

endif;
