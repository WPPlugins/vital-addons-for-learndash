<?php
/**
 * Plugin Name:       Vital Addons for LearnDash
 * Description:       Free LearnDash toolkit with 36 add-ons: autocomplete lessons, front-end login and redirects, certificates, resume button, breadcrumbs, Focus Mode.
 * Version:           1.0.3.1
 * Requires at least: 6.7
 * Requires PHP:      7.4
 * Author:            LMSCrafter
 * Author URI:        https://lmscrafter.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       vital-addons-for-learndash
 * Domain Path:       /languages
 *
 * @package LMSCrafter\FeaturePack
 */

defined( 'ABSPATH' ) || exit;

define( 'LMSCFP_VERSION', '1.0.3.1' );
define( 'LMSCFP_FILE', __FILE__ );
define( 'LMSCFP_PATH', plugin_dir_path( __FILE__ ) );
define( 'LMSCFP_URL', plugin_dir_url( __FILE__ ) );

require_once LMSCFP_PATH . 'src/Autoloader.php';

LMSCrafter\FeaturePack\Autoloader::register();

register_activation_hook( LMSCFP_FILE, array( LMSCrafter\FeaturePack\Installer::class, 'activate' ) );
register_deactivation_hook( LMSCFP_FILE, array( LMSCrafter\FeaturePack\Installer::class, 'deactivate' ) );
add_action( 'wp_initialize_site', array( LMSCrafter\FeaturePack\Installer::class, 'initialize_site' ), 20, 2 );
add_action( 'wp_uninitialize_site', array( LMSCrafter\FeaturePack\Installer::class, 'uninitialize_site' ), 10, 1 );

add_action(
	'plugins_loaded',
	static function () {
		LMSCrafter\FeaturePack\Bootstrap::instance()->boot_early();
	},
	-20
);

add_action(
	'init',
	static function () {
		LMSCrafter\FeaturePack\Bootstrap::instance()->boot();
	},
	20
);
