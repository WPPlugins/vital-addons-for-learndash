<?php
/**
 * Lightweight PSR-4-compatible autoloader for the distributable plugin.
 *
 * @package LMSCrafter\FeaturePack
 */

namespace LMSCrafter\FeaturePack;

defined( 'ABSPATH' ) || exit;

final class Autoloader {
	private const PREFIX = 'LMSCrafter\\FeaturePack\\';

	/**
	 * Register the class loader.
	 *
	 * @return void
	 */
	public static function register() {
		spl_autoload_register( array( __CLASS__, 'load' ) );
	}

	/**
	 * Load one plugin class.
	 *
	 * @param string $class_name Fully qualified class name.
	 * @return void
	 */
	public static function load( $class_name ) {
		if ( 0 !== strpos( $class_name, self::PREFIX ) ) {
			return;
		}

		$relative = substr( $class_name, strlen( self::PREFIX ) );
		$file     = __DIR__ . '/' . str_replace( '\\', '/', $relative ) . '.php';

		if ( is_readable( $file ) ) {
			require_once $file;
		}
	}
}
