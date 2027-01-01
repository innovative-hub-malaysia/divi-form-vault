<?php
/**
 * Updates.
 *
 * This plugin is distributed by Innovative Hub from GitHub, NOT hosted on
 * wordpress.org. The bundled plugin-update-checker library reads the GitHub
 * Releases of the repositories below and offers a new version through the
 * normal WordPress update flow (Plugins screen notice + one-click update). It
 * owns the update-transient entry and the "View details" popup for our slug
 * and excludes the plugin from the wp.org update request, so a same-named
 * wordpress.org plugin can never be offered in its place.
 *
 * Two repositories, one code. A website that still has the old main file
 * (divi-form-vault.php) must get a zip with that same file in it: WordPress
 * switches a plugin off when its main file is gone after an update. So such a
 * website stays with the old repository until a person moves it.
 *
 * Only our zip of the latest Release is ever installed, never the source archive of
 * a tag or a branch: it has another main file.
 *
 * Every zip is signed, with the same key as GuardNgin. The key for signing is not on GitHub, so a stolen GitHub login is
 * not enough to bring code to the websites. A signature is good for one zip, one version and one of the two folders. Both
 * signatures are on the Release of the new repository, because 1.2.0 takes the first file of a Release, whatever it is.
 *
 * Auto-updates are ON by default so every site picks up a Release on its own.
 * Opt out per site with the Updates setting (Settings tab), or hard-disable
 * with DFV_DISABLE_AUTO_UPDATE = true in wp-config.php (wins over the setting).
 *
 * Releasing: bump the Version header + DFV_VERSION, tag `vX.Y.Z`, and publish a
 * GitHub Release with the built zip attached (bin/build-release.sh does it for
 * both repositories).
 *
 * @package FormVault
 */

defined( 'ABSPATH' ) || exit;

use YahnisElsts\PluginUpdateChecker\v5\PucFactory;

/**
 * Class DFV_Updates
 */
class DFV_Updates {

	/** Public key of the releases (Ed25519, base64). The same as in bin/sign-release.php and in GuardNgin. */
	const PUBLIC_KEY = 'MKZAOxkaoIEmvlnHNmPo6AXb8LH+hJkvQHo0mKKNn7w=';

	/** Where the signatures of both zips are. */
	const SIGNATURES = 'https://github.com/innovative-hub-malaysia/form-vault/releases/download/';

	/**
	 * Where the updates of a copy come from.
	 *
	 * The main file decides, not the folder: only the main file must be the same after an update, and a folder can have
	 * another name (divi-form-vault-1, divi-form-vault-main).
	 *
	 * @param string $file Main file of this copy.
	 * @return array repo (address), slug, asset (pattern for the name of the zip).
	 */
	public static function source( $file ) {
		$slug = DFV_Copies::OLD === basename( $file ) ? 'divi-form-vault' : 'form-vault';
		return array(
			'repo'  => 'https://github.com/innovative-hub-malaysia/' . $slug . '/',
			'slug'  => $slug,
			'asset' => '/^' . $slug . '-[\d.]+\.zip$/',
		);
	}

	/**
	 * Hook registration (runs on every load, with or without a form plugin).
	 */
	public static function init() {
		require_once DFV_PLUGIN_DIR . 'lib/plugin-update-checker/plugin-update-checker.php';

		$source  = self::source( DFV_PLUGIN_FILE );
		$checker = PucFactory::buildUpdateChecker( $source['repo'], DFV_PLUGIN_FILE, $source['slug'] );
		// Only our zip attached to the Release, never GitHub's source archive (its
		// top folder and main file are wrong, so the plugin would be switched off).
		$api = $checker->getVcsApi();
		$api->enableReleaseAssets( $source['asset'], $api::REQUIRE_RELEASE_ASSETS );
		$checker->addFilter( 'vcs_update_detection_strategies', array( __CLASS__, 'only_release' ) );

		add_filter( 'auto_update_plugin', array( __CLASS__, 'auto_update' ), 10, 2 );
		// The last one: it also looks at a zip that another plugin has downloaded.
		add_filter( 'upgrader_pre_download', array( __CLASS__, 'download' ), PHP_INT_MAX, 4 );
	}

	/**
	 * When GitHub does not answer the question for the latest release, the library goes on with the latest tag and then
	 * with the branch, and offers their source archive. No update is better: the next check is a few hours later.
	 *
	 * @param array $strategies Name => callback.
	 * @return array
	 */
	public static function only_release( $strategies ) {
		return array_intersect_key( $strategies, array( \YahnisElsts\PluginUpdateChecker\v5p7\Vcs\Api::STRATEGY_LATEST_RELEASE => true ) );
	}

	/**
	 * Download an update of this plugin and look at its signature, before WordPress unpacks it. For the automatic update,
	 * for a click and for WP-CLI. A zip that a person uploads by hand is not looked at.
	 *
	 * @param bool|string|WP_Error $reply    Answer of another plugin: a file it has downloaded already.
	 * @param string               $package  Address of the zip.
	 * @param object               $upgrader Not used.
	 * @param array                $extra    What is updated.
	 * @return bool|string|WP_Error File, or the reason to stop.
	 */
	public static function download( $reply, $package, $upgrader = null, $extra = array() ) {
		if ( ! is_array( $extra ) || ! isset( $extra['plugin'] ) || DFV_PLUGIN_BASENAME !== $extra['plugin'] || is_wp_error( $reply ) ) {
			return $reply;
		}
		$offers  = get_site_transient( 'update_plugins' );
		$version = isset( $offers->response[ DFV_PLUGIN_BASENAME ]->new_version ) ? (string) $offers->response[ DFV_PLUGIN_BASENAME ]->new_version : '';
		$slug    = static::slug();
		if ( ! version_compare( $version, DFV_VERSION, '>' ) ) {
			return self::refused( __( 'the offered version is not newer', 'form-vault' ) );
		}
		// Any owner: the repository can move, and only the signature counts.
		$v = preg_quote( $version, '~' );
		if ( ! preg_match( '~^https://github\.com/[\w.-]+/' . $slug . '/releases/download/(v?' . $v . '/' . $slug . '-' . $v . '\.zip)$~D', (string) $package, $m ) ) {
			return self::refused( __( 'GitHub gave no complete answer, please try again later', 'form-vault' ) );
		}
		$answer = wp_safe_remote_get( self::SIGNATURES . $m[1] . '.sig', array( 'timeout' => 15, 'limit_response_size' => 1024 ) );
		if ( is_wp_error( $answer ) || 200 !== (int) wp_remote_retrieve_response_code( $answer ) ) {
			return self::refused( __( 'its signature is missing', 'form-vault' ) );
		}
		$file = is_string( $reply ) && '' !== $reply ? $reply : download_url( $package, 300 );
		if ( is_wp_error( $file ) ) {
			return $file;
		}
		if ( ! static::signed( $file, $slug, $version, wp_remote_retrieve_body( $answer ) ) ) {
			wp_delete_file( $file );
			return self::refused( __( 'its signature is wrong', 'form-vault' ) );
		}
		return $file;
	}

	/**
	 * Which of the two zips is ours?
	 *
	 * @return string form-vault or divi-form-vault.
	 */
	protected static function slug() {
		return self::source( DFV_PLUGIN_FILE )['slug'];
	}

	/**
	 * Reason for WordPress to stop.
	 *
	 * @param string $why Reason.
	 * @return WP_Error
	 */
	private static function refused( $why ) {
		/* translators: %s: reason. */
		return new WP_Error( 'form_vault_signature', sprintf( __( 'Form Vault was not updated: %s. Nothing changed on this website.', 'form-vault' ), $why ) );
	}

	/**
	 * Is this the zip of this version for this folder, signed with our key? The version is in it, so an old zip cannot come
	 * back as a new one.
	 *
	 * @param string $file      Zip.
	 * @param string $slug      form-vault or divi-form-vault.
	 * @param string $version   Version.
	 * @param string $signature Signature, base64.
	 * @return bool
	 */
	public static function signed( $file, $slug, $version, $signature ) {
		$key       = base64_decode( static::PUBLIC_KEY, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
		$signature = base64_decode( trim( (string) $signature ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
		if ( ! is_file( $file ) || ! is_string( $key ) || 32 !== strlen( $key ) || ! is_string( $signature ) || 64 !== strlen( $signature ) ) {
			return false;
		}
		try {
			// WordPress brings this function when PHP does not have it.
			return true === sodium_crypto_sign_verify_detached( $signature, $slug . " release\n" . $version . "\n" . hash_file( 'sha256', $file ), $key );
		} catch ( Throwable $e ) {
			return false;
		}
	}

	/**
	 * Auto-update this plugin unless the site opted out.
	 *
	 * Two opt-outs, in order: the wp-config constant (an ops override that no
	 * admin can flip back from the UI) wins when defined; otherwise the
	 * `auto_update` setting on the Settings tab (default on).
	 *
	 * @param bool|null $update Whether to auto-update.
	 * @param object    $item   The update offer.
	 * @return bool|null
	 */
	public static function auto_update( $update, $item ) {
		if ( ! is_object( $item ) || ! isset( $item->plugin ) || DFV_PLUGIN_BASENAME !== $item->plugin ) {
			return $update;
		}
		if ( defined( 'DFV_DISABLE_AUTO_UPDATE' ) ) {
			return ! DFV_DISABLE_AUTO_UPDATE;
		}
		// Read the option directly rather than through DFV_Settings: this class
		// loads before the plugin core, and a fallback of "true" when the core
		// is not booted would silently ignore a site that switched updates off.
		$saved = get_option( 'dfv_settings', array() );
		return ! ( is_array( $saved ) && array_key_exists( 'auto_update', $saved ) && ! $saved['auto_update'] );
	}
}
