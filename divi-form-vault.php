<?php
/**
 * Plugin Name:       Form Vault
 * Plugin URI:        https://www.innovativehub.com.my/
 * Update URI:        https://github.com/innovative-hub-malaysia/divi-form-vault/
 * Description:       Keeps a copy of every enquiry sent through a contact form (Divi, Contact Form 7), with its campaign, page and device, and a GA4 generate_lead event.
 * Version:           2.1.0
 * Requires at least: 5.8
 * Requires PHP:      7.4
 * Author:            Innovative Hub
 * Author URI:        https://www.innovativehub.com.my/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       form-vault
 * Domain Path:       /languages
 *
 * @package FormVault
 */

defined( 'ABSPATH' ) || exit;

/*
 * OLD NAMES THAT STAY. The plugin was "Divi Form Vault" until 1.2.0. Its leads and settings must simply be there after
 * the change of the name, so everything that is saved on a website or used by other code keeps its old name: the table
 * dfv_submissions, the options dfv_*, the prefix dfv_ / DFV_, the constants for wp-config.php (DFV_DISABLE_AUTO_UPDATE),
 * the cookies dfv_attr and dfv_lead_evt, the form field dfv_hp_website, the hooks dfv_*, the addresses of the screens in
 * wp-admin (dfv-submissions, dfv-analytics, dfv-settings) and the value divi_form_vault in GA4. Do not rename them.
 */

// Before the check below, because a copy that does not work must also protect the leads. See the class.
require_once __DIR__ . '/includes/class-dfv-copies.php';
DFV_Copies::init();

// Another copy works already. Nothing with a name may be declared in this file: PHP would do that before this line.
if ( defined( 'DFV_VERSION' ) ) {
	return;
}

define( 'DFV_VERSION', '2.1.0' );
define( 'DFV_PLUGIN_FILE', __FILE__ );
define( 'DFV_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'DFV_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'DFV_PLUGIN_BASENAME', plugin_basename( __FILE__ ) );

require_once DFV_PLUGIN_DIR . 'includes/functions.php';

// The installer owns the table schema + its version; it is used by both the
// activation hook and the runtime upgrade check, so load it unconditionally.
require_once DFV_PLUGIN_DIR . 'includes/class-dfv-install.php';

/**
 * Updates - loaded first, independent of any form plugin, so a new GitHub
 * Release is offered (and auto-installed) even when no form is found.
 */
require_once DFV_PLUGIN_DIR . 'includes/class-dfv-updates.php';
DFV_Updates::init();

/**
 * Activation: create the submissions table and seed default options.
 *
 * Non-destructive - it only creates our own table and options; it never
 * touches Divi, the theme, or any other plugin's data.
 */
register_activation_hook(
	__FILE__,
	static function () {
		require_once DFV_PLUGIN_DIR . 'includes/class-dfv-activator.php';
		DFV_Activator::activate();
	}
);

/**
 * Deactivation: intentionally a near no-op.
 *
 * We never drop the table or delete data on deactivation - only a purge on
 * uninstall (opt-in) removes anything. See uninstall.php.
 */
register_deactivation_hook(
	__FILE__,
	static function () {
		require_once DFV_PLUGIN_DIR . 'includes/class-dfv-deactivator.php';
		DFV_Deactivator::deactivate();
	}
);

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
