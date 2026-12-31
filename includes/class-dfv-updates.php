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
