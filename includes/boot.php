<?php
/**
 * Start of Form Vault, wherever its folder is: as a plugin of its own, or inside another plugin.
 *
 * It needs nothing before it. A second copy stops here, so only one works. Do not declare a function or a class in this
 * file: PHP would do that before it stops.
 *
 * What is NOT here belongs to the main file of the plugin: the updates, and switching it on and off. README.md, "Inside
 * another plugin", says what another plugin does instead.
 *
 * @package FormVault
 */

defined( 'ABSPATH' ) || exit;

// Before the check below, because a copy that does not work must also protect the enquiries. See the class.
require_once __DIR__ . '/class-dfv-copies.php';
DFV_Copies::init();

if ( defined( 'DFV_VERSION' ) ) {
	return;
}

define( 'DFV_VERSION', '2.4.1' );
defined( 'DFV_PLUGIN_FILE' ) || define( 'DFV_PLUGIN_FILE', __FILE__ ); // Inside another plugin there is no main file.
define( 'DFV_PLUGIN_DIR', dirname( __DIR__ ) . '/' );
define( 'DFV_PLUGIN_URL', plugin_dir_url( __DIR__ ) );
define( 'DFV_PLUGIN_BASENAME', plugin_basename( DFV_PLUGIN_FILE ) );

require_once DFV_PLUGIN_DIR . 'includes/functions.php';

// The installer owns the table schema + its version; it is used by both the
// activation hook and the runtime upgrade check, so load it unconditionally.
require_once DFV_PLUGIN_DIR . 'includes/class-dfv-install.php';

/**
 * Boot the plugin on `after_setup_theme` - deliberately NOT `plugins_loaded`.
 *
 * When Divi ships as the active theme (the common case), its builder constants
 * (ET_BUILDER_VERSION / ET_CORE_VERSION) and functions are only defined once
 * the theme loads, which happens after `plugins_loaded`. Booting at
 * `after_setup_theme` means the check for Divi sees it whether it
 * arrives as a theme (incl. white-labelled / renamed) or as the Divi Builder
 * plugin. This still runs well before `init` / `admin_menu`, so every module we
 * register lands in time.
 */
add_action(
	'after_setup_theme',
	static function () {
		require_once DFV_PLUGIN_DIR . 'includes/class-dfv-plugin.php';
		DFV_Plugin::instance();
	}
);
