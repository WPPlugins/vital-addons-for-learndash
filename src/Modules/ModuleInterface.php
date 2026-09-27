<?php
/**
 * Runtime module contract.
 *
 * @package LMSCrafter\FeaturePack
 */

namespace LMSCrafter\FeaturePack\Modules;

defined( 'ABSPATH' ) || exit;

interface ModuleInterface {
	/**
	 * Register runtime hooks for an enabled module.
	 *
	 * @return void
	 */
	public function register();
}
