<?php
/**
 * Plugin composition root.
 *
 * @package LMSCrafter\FeaturePack
 */

namespace LMSCrafter\FeaturePack;

use LMSCrafter\FeaturePack\Admin\ControlsPage;
use LMSCrafter\FeaturePack\Admin\AssetManager;
use LMSCrafter\FeaturePack\Admin\DesignCustomizer;
use LMSCrafter\FeaturePack\Admin\DesignSaveHandler;
use LMSCrafter\FeaturePack\Admin\SaveHandler;
use LMSCrafter\FeaturePack\Compatibility\CompatibilityEvaluator;
use LMSCrafter\FeaturePack\Compatibility\PageCacheCompatibility;
use LMSCrafter\FeaturePack\Modules\Loader;
use LMSCrafter\FeaturePack\Modules\Registry;
use LMSCrafter\FeaturePack\Privacy\PrivacyIntegration;
use LMSCrafter\FeaturePack\Settings\DesignRepository;
use LMSCrafter\FeaturePack\Settings\Repository;
use LMSCrafter\FeaturePack\Settings\SchemaValidator;

defined( 'ABSPATH' ) || exit;

final class Bootstrap {
	/** @var self|null */
	private static $instance;

	/** @var bool */
	private $early_booted = false;

	/** @var bool */
	private $booted = false;

	/** @var CompatibilityEvaluator|null */
	private $compatibility;

	/** @var Loader|null */
	private $loader;

	/**
	 * Get the singleton composition root.
	 *
	 * @return self
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Register the narrow untranslated pre-init module allowlist once.
	 *
	 * LearnDash and selected form builders construct registration objects before
	 * `init`. This phase deliberately avoids the translated module registry so
	 * WordPress 6.7+ never has to load this plugin's text domain too early.
	 *
	 * @return void
	 */
	public function boot_early() {
		if ( $this->early_booted ) {
			return;
		}

		$this->early_booted  = true;
		$this->compatibility = new CompatibilityEvaluator();
		$this->loader        = new Loader( null, null, $this->compatibility );
		$this->loader->load_early_modules();
	}

	/**
	 * Register translated services and load normal enabled modules once.
	 *
	 * The main plugin file invokes this on `init`, which is the first WordPress
	 * lifecycle boundary where just-in-time translation loading is supported.
	 * Calling it directly remains safe because it first preserves the early
	 * module phase and reuses the same loader instance.
	 *
	 * @return void
	 */
	public function boot() {
		if ( $this->booted ) {
			return;
		}

		if ( ! $this->early_booted ) {
			$this->boot_early();
		}

		$this->booted = true;

		$registry      = new Registry();
		$validator     = new SchemaValidator();
		$repository    = new Repository( $registry, $validator );
		$design        = new DesignRepository( $validator );
		$compatibility = $this->compatibility instanceof CompatibilityEvaluator ? $this->compatibility : new CompatibilityEvaluator();
		$loader        = $this->loader instanceof Loader ? $this->loader : new Loader( null, null, $compatibility );
		$assets        = new AssetManager();
		$controls      = new ControlsPage( $registry, $repository, $compatibility, $assets, null, null, $design );
		$save_handler  = new SaveHandler( $repository );
		$design_save   = new DesignSaveHandler( $design );
		$customizer    = new DesignCustomizer( $design );
		$privacy       = new PrivacyIntegration();
		$page_cache    = new PageCacheCompatibility();

		$assets->register();
		$controls->register();
		$save_handler->register();
		$design_save->register();
		$customizer->register();
		$privacy->register();
		$page_cache->register();
		\LMSCrafter\FeaturePack\Modules\Course\CompletedStepAccess::register_revocation_hooks();
		\LMSCrafter\FeaturePack\Modules\Course\BulkCourseAccess::register_change_watch();
		add_action( 'admin_init', array( $design, 'maybe_migrate_legacy' ), 1 );

		$loader->attach_runtime( $registry, $repository, $design );
		$loader->load_enabled_modules();
		add_action( 'admin_init', array( $this, 'maybe_flush_rewrite_rules' ), 100 );
		add_filter( 'plugin_action_links_' . plugin_basename( LMSCFP_FILE ), array( $this, 'action_links' ) );
	}

	/**
	 * Refresh rewrite rules once after archive routing settings change.
	 *
	 * This runs on the next administrator request, after LearnDash has registered
	 * its taxonomies using the newly saved Vital Addons configuration.
	 *
	 * @return void
	 */
	public function maybe_flush_rewrite_rules() {
		if ( ! current_user_can( 'manage_options' ) || ! get_option( Repository::REWRITE_FLUSH_OPTION, false ) ) {
			return;
		}

		// Deleting first acts as a simple claim: concurrent admin requests that
		// already observed the marker cannot both perform the expensive rebuild.
		if ( ! delete_option( Repository::REWRITE_FLUSH_OPTION ) ) {
			return;
		}

		flush_rewrite_rules( false );
	}

	/**
	 * Add a direct Settings link on the Plugins screen.
	 *
	 * @param array $links Existing action links.
	 * @return array
	 */
	public function action_links( $links ) {
		$url = admin_url( 'admin.php?page=vital-addons-for-learndash' );

		array_unshift(
			$links,
			sprintf(
				'<a href="%1$s">%2$s</a>',
				esc_url( $url ),
				esc_html__( 'Settings', 'vital-addons-for-learndash' )
			)
		);

		return $links;
	}
}
