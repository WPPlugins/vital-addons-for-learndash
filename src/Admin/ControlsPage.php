<?php
/**
 * Accessible single-page module controls.
 *
 * @package LMSCrafter\FeaturePack
 */

namespace LMSCrafter\FeaturePack\Admin;

use LMSCrafter\FeaturePack\Compatibility\CompatibilityEvaluator;
use LMSCrafter\FeaturePack\Compatibility\CourseTaxonomyArchiveDiagnostics;
use LMSCrafter\FeaturePack\Compatibility\SharedCourseStepsState;
use LMSCrafter\FeaturePack\Modules\ModuleDefinition;
use LMSCrafter\FeaturePack\Modules\Registry;
use LMSCrafter\FeaturePack\Settings\DesignRepository;
use LMSCrafter\FeaturePack\Settings\Repository;
use LMSCrafter\FeaturePack\Settings\SchemaValidator;
use LMSCrafter\FeaturePack\Support\SiteScopedUserMeta;

defined( 'ABSPATH' ) || exit;

final class ControlsPage {
	/** WordPress.org support forum, the free plugin's public help channel. */
	const SUPPORT_URL = 'https://wordpress.org/support/plugin/vital-addons-for-learndash/';

	/** WordPress.org review form for the free plugin. */
	const REVIEW_URL = 'https://wordpress.org/support/plugin/vital-addons-for-learndash/reviews/#new-post';

	/** Site option recording when this screen first showed an active module. */
	const RATING_STARTED_OPTION = 'lmscfp_rating_prompt_started';

	/** Site-scoped user meta recording that an administrator dismissed the review prompt. */
	const RATING_DISMISSED_META = '_lmscfp_rating_prompt_dismissed';

	/** Fourteen days, in seconds, before the review prompt can appear. */
	const RATING_DELAY = 1209600;

	/** @var Registry */
	private $registry;
	/** @var Repository */
	private $repository;
	/** @var CompatibilityEvaluator */
	private $compatibility;
	/** @var AssetManager */
	private $assets;
	/** @var SharedCourseStepsState */
	private $shared_steps_state;
	/** @var CourseTaxonomyArchiveDiagnostics */
	private $taxonomy_archive_diagnostics;
	/** @var DesignPage */
	private $design_page;
	/** @var bool */
	private $screen_registered = false;

	/**
	 * @param Registry                                 $registry Registry.
	 * @param Repository                               $repository Settings repository.
	 * @param CompatibilityEvaluator                   $compatibility Compatibility evaluator.
	 * @param AssetManager                             $assets Admin assets.
	 * @param SharedCourseStepsState|null              $shared_steps_state Optional detector for tests.
	 * @param CourseTaxonomyArchiveDiagnostics|null $taxonomy_archive_diagnostics Optional archive detector for tests.
	 * @param DesignRepository|null                  $design_repository Global design repository.
	 */
	public function __construct( Registry $registry, Repository $repository, CompatibilityEvaluator $compatibility, AssetManager $assets, $shared_steps_state = null, $taxonomy_archive_diagnostics = null, $design_repository = null ) {
		$this->registry                     = $registry;
		$this->repository                   = $repository;
		$this->compatibility                = $compatibility;
		$this->assets                       = $assets;
		$this->shared_steps_state           = $shared_steps_state instanceof SharedCourseStepsState
			? $shared_steps_state
			: new SharedCourseStepsState();
		$this->taxonomy_archive_diagnostics = $taxonomy_archive_diagnostics instanceof CourseTaxonomyArchiveDiagnostics
			? $taxonomy_archive_diagnostics
			: new CourseTaxonomyArchiveDiagnostics();
		$design_repository                  = $design_repository instanceof DesignRepository ? $design_repository : new DesignRepository( new SchemaValidator() );
		$this->design_page                  = new DesignPage( $design_repository );
	}

	/**
	 * Register the page under LearnDash, with a Settings fallback if LearnDash is absent.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'admin_menu', array( $this, 'add_menu' ), 90 );
		add_action( 'admin_post_lmscfp_dismiss_rating_prompt', array( $this, 'dismiss_rating_prompt' ) );
	}

	/**
	 * Add the menu entry and hand its precise screen hook to the asset manager.
	 *
	 * @return void
	 */
	public function add_menu() {
		$parent = $this->compatibility->has_learndash() ? 'learndash-lms' : 'options-general.php';
		$hook   = add_submenu_page(
			$parent,
			__( 'Vital Addons for LearnDash', 'vital-addons-for-learndash' ),
			__( 'Vital Addons', 'vital-addons-for-learndash' ),
			'manage_options',
			'vital-addons-for-learndash',
			array( $this, 'render' )
		);

		$this->assets->set_screen_hook( $hook );

		if ( is_string( $hook ) && '' !== $hook ) {
			add_action( 'load-' . $hook, array( $this, 'activate_screen' ), PHP_INT_MIN );
		}
	}

	/** Register styling for this screen without altering other admin notices. @return void */
	public function activate_screen() {
		if ( ! $this->screen_registered ) {
			$this->screen_registered = true;
			add_filter( 'admin_body_class', array( $this, 'add_admin_body_class' ) );
		}
	}

	/**
	 * Add an explicit ownership boundary for the exact Vital Addons screen.
	 *
	 * @param string $classes Existing WordPress administrator body classes.
	 * @return string
	 */
	public function add_admin_body_class( $classes ) {
		return trim( (string) $classes . ' lmscfp-admin-screen' );
	}

	/**
	 * Render the complete progressively enhanced control screen.
	 *
	 * @return void
	 */
	public function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$config      = $this->repository->all();
		$definitions = $this->registry->all();
		$counts      = $this->counts( $definitions, $config );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- View selection is read-only and allowlisted.
		$requested_view  = isset( $_GET['view'] ) && is_string( $_GET['view'] ) ? sanitize_key( wp_unslash( $_GET['view'] ) ) : 'modules';
		$extension_tabs  = ExtensionTabs::all();
		$view            = 'design' === $requested_view || isset( $extension_tabs[ $requested_view ] ) ? $requested_view : 'modules';
		$module_total    = count( $definitions );
		$product_name    = ! empty( $extension_tabs[ $view ]['product_name'] ) ? $extension_tabs[ $view ]['product_name'] : __( 'Vital Addons for LearnDash', 'vital-addons-for-learndash' );
		$product_description = ! empty( $extension_tabs[ $view ]['description'] ) ? $extension_tabs[ $view ]['description'] : __( 'Useful LearnDash controls, organized in one calm workspace.', 'vital-addons-for-learndash' );
		$product_version = ! empty( $extension_tabs[ $view ]['version'] ) ? $extension_tabs[ $view ]['version'] : LMSCFP_VERSION;
		if ( isset( $extension_tabs[ $view ] ) ) {
			$counts['active'] = $extension_tabs[ $view ]['active'];
			$module_total     = $extension_tabs[ $view ]['total'];
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only notice code; it cannot trigger a state change and is restricted to fixed values below.
		$notice = isset( $_GET['lmscfp_notice'] ) ? sanitize_key( wp_unslash( $_GET['lmscfp_notice'] ) ) : '';
		?>
		<div
			class="wrap lmscfp-wrap"
			id="lmscfp-app"
			data-unsaved-one="<?php echo esc_attr__( '1 unsaved change', 'vital-addons-for-learndash' ); ?>"
			<?php // translators: %d is the number of unsaved module-setting changes. ?>
			data-unsaved-many="<?php echo esc_attr__( '%d unsaved changes', 'vital-addons-for-learndash' ); ?>"
			data-no-changes="<?php echo esc_attr__( 'No unsaved changes', 'vital-addons-for-learndash' ); ?>"
			data-state-active="<?php echo esc_attr__( 'Active', 'vital-addons-for-learndash' ); ?>"
			data-state-inactive="<?php echo esc_attr__( 'Inactive', 'vital-addons-for-learndash' ); ?>"
			data-state-needs-setup="<?php echo esc_attr__( 'Needs setup', 'vital-addons-for-learndash' ); ?>"
		>

			<header class="lmscfp-hero">
				<div class="lmscfp-hero-copy">
					<img class="lmscfp-brand-mark" src="<?php echo esc_url( LMSCFP_URL . 'assets/vital-addons.svg' ); ?>" width="56" height="56" alt="">
					<p class="lmscfp-eyebrow"><?php esc_html_e( 'LearnDash site toolkit', 'vital-addons-for-learndash' ); ?></p>
					<div class="lmscfp-brand-lockup">
						<p class="lmscfp-page-title"><?php echo esc_html( $product_name ); ?></p>
						<p class="lmscfp-hero-byline">
							<span><?php esc_html_e( 'by', 'vital-addons-for-learndash' ); ?></span>
							<a href="<?php echo esc_url( 'https://lmscrafter.com/' ); ?>"><img src="<?php echo esc_url( LMSCFP_URL . 'assets/lmscrafter-logo.png' ); ?>" alt="<?php echo esc_attr__( 'LmsCrafter.com', 'vital-addons-for-learndash' ); ?>"></a>
						</p>
					</div>
					<p class="lmscfp-hero-description"><?php echo esc_html( $product_description ); ?></p>
					<p class="lmscfp-hero-version">
						<?php
						echo esc_html(
							sprintf(
								/* translators: %s: Vital Addons version. */
								__( 'Version %s', 'vital-addons-for-learndash' ),
								$product_version
							)
						);
						?>
					</p>
				</div>
				<div class="lmscfp-hero-status" aria-label="<?php echo esc_attr__( 'Plugin status', 'vital-addons-for-learndash' ); ?>">
					<div><strong><?php echo esc_html( $counts['active'] ); ?></strong><span><?php esc_html_e( 'Active', 'vital-addons-for-learndash' ); ?></span></div>
					<div><strong><?php echo esc_html( (string) $module_total ); ?></strong><span><?php esc_html_e( 'Modules', 'vital-addons-for-learndash' ); ?></span></div>
					<div><strong><?php echo esc_html( $this->compatibility->learndash_version() ? $this->compatibility->learndash_version() : '—' ); ?></strong><span><?php esc_html_e( 'LearnDash', 'vital-addons-for-learndash' ); ?></span></div>
				</div>
			</header>
			<h1 class="screen-reader-text"><?php echo esc_html( $product_name ); ?></h1>
			<hr class="wp-header-end">
			<div class="lmscfp-page-notices" data-lmscfp-page-notices>
				<?php $this->render_notice( $notice ); ?>
				<?php $this->maybe_render_rating_prompt( $view, $counts['active'] ); ?>
			</div>
			<details class="lmscfp-site-notices" data-lmscfp-site-notices hidden>
				<summary><?php esc_html_e( 'Site notices', 'vital-addons-for-learndash' ); ?> <span data-lmscfp-notice-count></span></summary>
				<div data-lmscfp-site-notice-list></div>
			</details>

			<nav class="lmscfp-primary-tabs" aria-label="<?php echo esc_attr__( 'Vital Addons sections', 'vital-addons-for-learndash' ); ?>">
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=vital-addons-for-learndash' ) ); ?>" <?php echo 'modules' === $view ? 'aria-current="page"' : ''; ?>><?php echo empty( $extension_tabs ) ? esc_html__( 'Modules', 'vital-addons-for-learndash' ) : esc_html__( 'Free Modules', 'vital-addons-for-learndash' ); ?></a>
				<?php foreach ( $extension_tabs as $tab_id => $tab ) : ?>
					<?php
					$tab_url = add_query_arg(
						array(
							'page' => 'vital-addons-for-learndash',
							'view' => $tab_id,
						),
						admin_url( 'admin.php' )
					);
					?>
					<a href="<?php echo esc_url( $tab_url ); ?>" <?php echo $tab_id === $view ? 'aria-current="page"' : ''; ?>><?php echo esc_html( $tab['label'] ); ?></a>
				<?php endforeach; ?>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=vital-addons-for-learndash&view=design' ) ); ?>" <?php echo 'design' === $view ? 'aria-current="page"' : ''; ?>><?php esc_html_e( 'Design', 'vital-addons-for-learndash' ); ?></a>
			</nav>

			<?php if ( isset( $extension_tabs[ $view ] ) ) : ?>
				<?php call_user_func( $extension_tabs[ $view ]['render'] ); ?>
			</div>
				<?php return; ?>
			<?php endif; ?>

			<?php if ( 'design' === $view ) : ?>
				<?php $this->design_page->render(); ?>
			</div>
				<?php return; ?>
			<?php endif; ?>

			<form class="lmscfp-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="lmscfp_save_settings">
				<input type="hidden" name="revision" value="<?php echo esc_attr( $config['revision'] ); ?>">
				<?php wp_nonce_field( 'lmscfp_save_settings', 'lmscfp_nonce' ); ?>

				<section class="lmscfp-toolbar" aria-label="<?php echo esc_attr__( 'Filter modules', 'vital-addons-for-learndash' ); ?>">
					<div class="lmscfp-search">
						<label class="screen-reader-text" for="lmscfp-search"><?php esc_html_e( 'Search modules', 'vital-addons-for-learndash' ); ?></label>
						<span aria-hidden="true">⌕</span>
						<input id="lmscfp-search" type="search" placeholder="<?php echo esc_attr__( 'Search modules…', 'vital-addons-for-learndash' ); ?>" autocomplete="off">
					</div>
					<div class="lmscfp-category-select">
						<label class="screen-reader-text" for="lmscfp-category-filter"><?php esc_html_e( 'Filter modules by category', 'vital-addons-for-learndash' ); ?></label>
						<select id="lmscfp-category-filter" data-category-filter>
							<option value="all"><?php esc_html_e( 'All categories', 'vital-addons-for-learndash' ); ?></option>
							<option value="course"><?php esc_html_e( 'Course', 'vital-addons-for-learndash' ); ?></option>
							<option value="navigation"><?php esc_html_e( 'Navigation', 'vital-addons-for-learndash' ); ?></option>
							<option value="learner"><?php esc_html_e( 'Learner', 'vital-addons-for-learndash' ); ?></option>
							<option value="wordpress"><?php esc_html_e( 'WordPress', 'vital-addons-for-learndash' ); ?></option>
						</select>
					</div>
					<?php $this->render_toolbar_actions( $this->repository->delete_data_on_uninstall() ); ?>
				</section>

				<div class="lmscfp-grid" id="lmscfp-grid">
					<?php foreach ( $definitions as $definition ) : ?>
						<?php $this->render_card( $definition, $config['modules'][ $definition->id() ] ); ?>
					<?php endforeach; ?>
				</div>

				<p class="lmscfp-empty" id="lmscfp-empty" hidden><?php esc_html_e( 'No modules match those filters.', 'vital-addons-for-learndash' ); ?></p>

				<div class="lmscfp-savebar" data-dirty="false">
					<div>
						<span class="lmscfp-save-dot" aria-hidden="true"></span>
						<strong id="lmscfp-change-count"><?php esc_html_e( 'No unsaved changes', 'vital-addons-for-learndash' ); ?></strong>
						<span><?php esc_html_e( 'Changes apply only after saving.', 'vital-addons-for-learndash' ); ?></span>
					</div>
					<div class="lmscfp-save-actions">
						<button class="button" type="reset" id="lmscfp-undo"><?php esc_html_e( 'Undo changes', 'vital-addons-for-learndash' ); ?></button>
						<button class="button button-primary" type="submit"><?php esc_html_e( 'Save changes', 'vital-addons-for-learndash' ); ?></button>
					</div>
				</div>
			</form>
		</div>
		<?php
	}

	/**
	 * @param ModuleDefinition[] $definitions Approved definitions.
	 * @param array              $config Current configuration.
	 * @return array
	 */
	private function counts( array $definitions, array $config ) {
		$active = 0;

		foreach ( $definitions as $definition ) {
			$availability = $this->compatibility->evaluate( $definition );
			if ( $availability['available'] && ! empty( $config['modules'][ $definition->id() ]['enabled'] ) ) {
				++$active;
			}
		}

		return array( 'active' => $active );
	}

	/**
	 * Render compact help and LMS Crafter product menus.
	 *
	 * @return void
	 */
	private function render_toolbar_actions( $delete_data_on_uninstall ) {
		$other_plugins = array(
			'lmsc-ldpr'      => __( 'Progress Reset', 'vital-addons-for-learndash' ),
			'lmsc-dashboard' => __( 'LD Dashboard Pro', 'vital-addons-for-learndash' ),
			'lmsc-intel'     => __( 'LearnDash AI Copilot', 'vital-addons-for-learndash' ),
		);
		?>
		<nav class="lmscfp-toolbar-actions" aria-label="<?php echo esc_attr__( 'Vital Addons resources', 'vital-addons-for-learndash' ); ?>">
			<details class="lmscfp-resource-menu">
				<summary><?php esc_html_e( 'Help', 'vital-addons-for-learndash' ); ?><span aria-hidden="true"></span></summary>
				<div class="lmscfp-resource-popover lmscfp-resource-popover--help">
					<strong><?php esc_html_e( 'Using Vital Addons', 'vital-addons-for-learndash' ); ?></strong>
					<p><?php esc_html_e( 'Enable a module, open Settings when available, then use Save changes. Details gives a short explanation without leaving this screen.', 'vital-addons-for-learndash' ); ?></p>
					<a href="<?php echo esc_url( self::SUPPORT_URL ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Ask in the support forum', 'vital-addons-for-learndash' ); ?><span class="screen-reader-text"> <?php esc_html_e( '(opens in a new tab)', 'vital-addons-for-learndash' ); ?></span></a>
					<?php if ( $this->compatibility->has_learndash() ) : ?>
						<a href="<?php echo esc_url( admin_url( 'admin.php?page=learndash-help' ) ); ?>"><?php esc_html_e( 'Open LearnDash Help', 'vital-addons-for-learndash' ); ?></a>
					<?php endif; ?>
					<div class="lmscfp-resource-data-retention">
						<strong><?php esc_html_e( 'Data on uninstall', 'vital-addons-for-learndash' ); ?></strong>
						<input type="hidden" name="lmscfp_delete_data_on_uninstall" value="0">
						<label>
							<input
								type="checkbox"
								name="lmscfp_delete_data_on_uninstall"
								value="1"
								data-global-setting="true"
								<?php checked( $delete_data_on_uninstall ); ?>
							>
							<span><?php esc_html_e( 'Delete Vital Addons settings and module metadata when the plugin is deleted.', 'vital-addons-for-learndash' ); ?></span>
						</label>
						<small><?php esc_html_e( 'Off by default. User-authored blocks, menu items, and third-party form configurations are retained.', 'vital-addons-for-learndash' ); ?></small>
					</div>
				</div>
			</details>
			<details class="lmscfp-resource-menu">
				<summary><?php esc_html_e( 'Other Plugins', 'vital-addons-for-learndash' ); ?><span aria-hidden="true"></span></summary>
				<div class="lmscfp-resource-popover">
					<?php foreach ( $other_plugins as $menu_slug => $label ) : ?>
						<?php $url = menu_page_url( $menu_slug, false ); ?>
						<?php if ( $url ) : ?>
							<a href="<?php echo esc_url( $url ); ?>"><?php echo esc_html( $label ); ?></a>
						<?php endif; ?>
					<?php endforeach; ?>
					<a href="<?php echo esc_url( admin_url( 'plugins.php' ) ); ?>"><?php esc_html_e( 'Manage plugins', 'vital-addons-for-learndash' ); ?></a>
				</div>
			</details>
		</nav>
		<?php
	}

	/**
	 * Render one module card.
	 *
	 * @param ModuleDefinition $definition Definition.
	 * @param array            $module_data Clean module settings.
	 * @return void
	 */
	private function render_card( ModuleDefinition $definition, array $module_data ) {
		$availability   = $this->compatibility->evaluate( $definition );
		$stored_enabled = ! empty( $module_data['enabled'] );
		$enabled        = $availability['available'] && $stored_enabled;
		$external_setup = $this->requires_external_setup( $definition, $module_data['settings'] );
		$needs_setup    = $enabled && ( $external_setup || $this->needs_setup( $definition, $module_data['settings'] ) );
		$state          = ! $availability['available'] ? 'unavailable' : ( $needs_setup ? 'needs-setup' : ( $enabled ? 'active' : 'inactive' ) );
		$state_label    = ! $availability['available'] && $definition->is_implemented()
			? ( 'conflict' === $availability['status'] ? __( 'Conflict', 'vital-addons-for-learndash' ) : __( 'Needs plugin', 'vital-addons-for-learndash' ) )
			: $this->state_label( $state );
		$id             = $definition->id();
		$search         = strtolower( $definition->title() . ' ' . $definition->description() );
		$has_settings   = ! empty( $definition->settings_schema() )
			|| 'bulk-course-access' === $id
			|| ( 'autocomplete-on-gravity-form-submission' === $id && $definition->is_implemented() );
		$dialog_id      = 'lmscfp-settings-' . $id;
		$details_id     = 'lmscfp-details-' . $id;
		?>
		<article
			class="lmscfp-card"
			id="lmscfp-module-<?php echo esc_attr( $id ); ?>"
			data-module-card
			data-category="<?php echo esc_attr( $definition->category() ); ?>"
			data-state="<?php echo esc_attr( $state ); ?>"
			data-search="<?php echo esc_attr( $search ); ?>"
			data-setup-requirement="<?php echo esc_attr( $definition->setup_requirement() ); ?>"
			data-force-needs-setup="<?php echo $external_setup ? 'true' : 'false'; ?>"
			tabindex="-1"
		>
			<div class="lmscfp-card-heading">
				<div>
					<h2><?php echo esc_html( $definition->title() ); ?></h2>
				</div>
				<label class="lmscfp-switch">
					<span class="screen-reader-text">
						<?php
						// translators: %s is a Vital Addons module title.
						echo esc_html( sprintf( __( 'Enable %s', 'vital-addons-for-learndash' ), $definition->title() ) );
						?>
					</span>
					<input
						type="hidden"
						name="modules[<?php echo esc_attr( $id ); ?>][enabled]"
						value="0"
					>
					<?php
					// An unavailable module cannot be newly enabled, but one that is
					// already switched on stays switchable so an administrator can
					// turn it off (for example to resolve a reported conflict).
					?>
					<input
						type="checkbox"
						name="modules[<?php echo esc_attr( $id ); ?>][enabled]"
						value="1"
						data-module-toggle="true"
						<?php checked( $stored_enabled ); ?>
						<?php disabled( ! $availability['available'] && ! $stored_enabled ); ?>
					>
					<span aria-hidden="true"></span>
				</label>
			</div>

			<p class="lmscfp-card-description"><?php echo esc_html( $definition->description() ); ?></p>

			<p class="screen-reader-text lmscfp-state lmscfp-state--<?php echo esc_attr( $state ); ?>" aria-live="polite"><?php echo esc_html( $state_label ); ?></p>

			<?php if ( 'needs-setup' === $state ) : ?>
				<p class="lmscfp-setup-note">
					<?php
					echo esc_html( $this->setup_note( $definition, $module_data['settings'], $external_setup ) );
					?>
				</p>
			<?php endif; ?>

			<?php if ( ! $availability['available'] ) : ?>
				<p class="lmscfp-dependency"><span aria-hidden="true">○</span><?php echo esc_html( $availability['reason'] ); ?></p>
			<?php endif; ?>

			<div class="lmscfp-card-actions<?php echo $has_settings ? '' : ' lmscfp-card-actions--details-only'; ?>">
				<?php if ( $has_settings ) : ?>
					<button
						type="button"
						class="lmscfp-card-action lmscfp-settings-trigger"
						data-settings-open
						aria-haspopup="dialog"
						aria-controls="<?php echo esc_attr( $dialog_id ); ?>"
					>
						<?php esc_html_e( 'Settings', 'vital-addons-for-learndash' ); ?>
					</button>
				<?php endif; ?>
				<button
					type="button"
					class="lmscfp-card-details-trigger"
					aria-haspopup="dialog"
					aria-controls="<?php echo esc_attr( $details_id ); ?>"
					data-details-open
				>
					<?php esc_html_e( 'Details', 'vital-addons-for-learndash' ); ?>
				</button>

				<dialog
					class="lmscfp-settings-dialog lmscfp-details-dialog"
					id="<?php echo esc_attr( $details_id ); ?>"
					aria-labelledby="<?php echo esc_attr( $details_id ); ?>-title"
					aria-describedby="<?php echo esc_attr( $details_id ); ?>-description"
					data-details-dialog
				>
					<div class="lmscfp-settings-dialog__surface">
						<header class="lmscfp-settings-dialog__header">
							<div>
								<p class="lmscfp-settings-dialog__eyebrow"><?php esc_html_e( 'Module details', 'vital-addons-for-learndash' ); ?></p>
								<h2 id="<?php echo esc_attr( $details_id ); ?>-title"><?php echo esc_html( $definition->title() ); ?></h2>
								<p id="<?php echo esc_attr( $details_id ); ?>-description"><?php echo esc_html( $definition->description() ); ?></p>
							</div>
							<button type="button" class="lmscfp-settings-dialog__close" data-details-close aria-label="<?php esc_attr_e( 'Close module details', 'vital-addons-for-learndash' ); ?>">×</button>
						</header>
						<div class="lmscfp-settings-dialog__body lmscfp-details-dialog__body" tabindex="0">
							<p class="lmscfp-details-dialog__copy"><?php echo esc_html( $definition->docs() ); ?></p>
							<dl class="lmscfp-details-dialog__facts">
								<div>
									<dt><?php esc_html_e( 'Category', 'vital-addons-for-learndash' ); ?></dt>
									<dd><?php echo esc_html( $definition->category_label() ); ?></dd>
								</div>
								<div>
									<dt><?php esc_html_e( 'Default state', 'vital-addons-for-learndash' ); ?></dt>
									<dd><?php esc_html_e( 'Disabled', 'vital-addons-for-learndash' ); ?></dd>
								</div>
							</dl>
						</div>
						<footer class="lmscfp-settings-dialog__footer lmscfp-details-dialog__footer">
							<a class="lmscfp-details-dialog__help" href="<?php echo esc_url( self::SUPPORT_URL ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Questions? Ask in the support forum', 'vital-addons-for-learndash' ); ?><span class="screen-reader-text"> <?php esc_html_e( '(opens in a new tab)', 'vital-addons-for-learndash' ); ?></span></a>
							<button type="button" class="button button-primary" data-details-close><?php esc_html_e( 'Close', 'vital-addons-for-learndash' ); ?></button>
						</footer>
					</div>
				</dialog>

				<?php if ( $has_settings ) : ?>
					<dialog
						class="lmscfp-settings-dialog"
						id="<?php echo esc_attr( $dialog_id ); ?>"
						aria-labelledby="<?php echo esc_attr( $dialog_id ); ?>-title"
						aria-describedby="<?php echo esc_attr( $dialog_id ); ?>-description"
						data-settings-dialog
					>
						<div class="lmscfp-settings-dialog__surface">
							<header class="lmscfp-settings-dialog__header">
								<div>
									<p class="lmscfp-settings-dialog__eyebrow"><?php esc_html_e( 'Module settings', 'vital-addons-for-learndash' ); ?></p>
									<h2 id="<?php echo esc_attr( $dialog_id ); ?>-title"><?php echo esc_html( $definition->title() ); ?></h2>
									<p id="<?php echo esc_attr( $dialog_id ); ?>-description"><?php echo esc_html( $definition->description() ); ?></p>
								</div>
								<button type="button" class="lmscfp-settings-dialog__close" data-settings-cancel aria-label="<?php esc_attr_e( 'Close settings without applying changes', 'vital-addons-for-learndash' ); ?>">×</button>
							</header>
							<div class="lmscfp-settings-dialog__body">
								<?php $this->render_settings( $definition, $module_data['settings'] ); ?>
							</div>
							<footer class="lmscfp-settings-dialog__footer">
								<p><?php echo 'bulk-course-access' === $id ? esc_html__( 'Bulk actions are immediate. Closing this window does not undo them. Your saved operation remains available here.', 'vital-addons-for-learndash' ) : esc_html__( 'Apply keeps these edits in the page. Use Save changes to store all module changes.', 'vital-addons-for-learndash' ); ?></p>
								<div>
									<?php if ( 'bulk-course-access' !== $id ) : ?>
									<button type="button" class="button" data-settings-cancel><?php esc_html_e( 'Cancel', 'vital-addons-for-learndash' ); ?></button>
									<?php endif; ?>
									<button type="button" class="button button-primary" data-settings-apply><?php echo 'bulk-course-access' === $id ? esc_html__( 'Close', 'vital-addons-for-learndash' ) : esc_html__( 'Apply settings', 'vital-addons-for-learndash' ); ?></button>
								</div>
							</footer>
						</div>
					</dialog>
				<?php endif; ?>
			</div>
		</article>
		<?php
	}

	/**
	 * @param ModuleDefinition $definition Module definition.
	 * @param array            $settings Current clean settings.
	 * @return void
	 */
	private function render_settings( ModuleDefinition $definition, array $settings ) {
		$schema = $definition->settings_schema();
		$id     = $definition->id();
		if ( 'bulk-course-access' === $id ) {
			\LMSCrafter\FeaturePack\Modules\Course\BulkCourseAccess::render_tool();
			return;
		}

		if ( 'course-steps-navigation-menus' === $definition->id() ) {
			$shared_steps_state = $this->shared_steps_state->get();
			if ( SharedCourseStepsState::ENABLED === $shared_steps_state ) {
				echo '<p class="lmscfp-settings-callout lmscfp-settings-callout--warning">' . esc_html__( 'Shared Course Steps is on, so step choices stay hidden because menu items cannot retain a course context. Existing lesson, topic, or quiz menu items are not removed automatically; review them before use.', 'vital-addons-for-learndash' ) . '</p>';
			} elseif ( SharedCourseStepsState::UNKNOWN === $shared_steps_state ) {
				echo '<p class="lmscfp-settings-callout lmscfp-settings-callout--warning">' . esc_html__( 'Vital Addons cannot verify Shared Course Steps, so step choices stay hidden. Existing menu items and REST-backed link search are unchanged.', 'vital-addons-for-learndash' ) . '</p>';
			} else {
				echo '<p class="lmscfp-settings-callout">' . esc_html__( 'Shared Course Steps is off. Checked types appear in Classic Menus, Customizer, and Navigation Link choices. Existing menu items and REST-backed link search remain unchanged.', 'vital-addons-for-learndash' ) . '</p>';
			}
		}

		if ( 'learndash-taxonomy-archives' === $definition->id() ) {
			$this->render_taxonomy_archive_diagnostics( $settings );
		}

		if ( 'front-end-login' === $id ) {
			$this->render_front_end_login_captcha_status( $settings );
		}

		if ( 'focus-mode-controls' === $id ) {
			$this->render_focus_mode_requirements( $settings );
		}

		if ( empty( $schema ) ) {
			if ( 'autocomplete-on-gravity-form-submission' === $definition->id() && $definition->is_implemented() ) {
				$this->render_form_completion_integrations();
				return;
			}

			printf(
				'<p>%s</p>',
				$definition->is_implemented()
					? esc_html__( 'No additional configuration is needed. Enable the module and save your changes.', 'vital-addons-for-learndash' )
					: esc_html__( 'Settings are unavailable for this module. Review Details for its requirements.', 'vital-addons-for-learndash' )
			);
			return;
		}

		$sections = array();
		foreach ( $schema as $key => $field ) {
			$section = isset( $field['section'] ) && '' !== trim( (string) $field['section'] )
				? (string) $field['section']
				: __( 'Settings', 'vital-addons-for-learndash' );
			if ( ! isset( $sections[ $section ] ) ) {
				$sections[ $section ] = array();
			}
			$sections[ $section ][ $key ] = $field;
		}

		$section_index = 0;
		foreach ( $sections as $section_label => $section_fields ) {
			++$section_index;
			$use_sections = count( $sections ) > 1;
			if ( $use_sections ) {
				?>
				<details class="lmscfp-settings-section" <?php echo 1 === $section_index ? 'open' : ''; ?>>
					<summary>
						<span><?php echo esc_html( $section_label ); ?></span>
						<small><?php echo esc_html( (string) count( $section_fields ) ); ?></small>
					</summary>
					<div class="lmscfp-settings-section__content">
				<?php
			}

			foreach ( $section_fields as $key => $field ) {
				$field_id   = 'lmscfp-' . $definition->id() . '-' . $key;
				$value      = isset( $settings[ $key ] ) ? $settings[ $key ] : $field['default'];
				$show_if    = isset( $field['show_if'] ) && is_array( $field['show_if'] ) ? $field['show_if'] : array();
				$show_key   = ! empty( $show_if ) ? (string) array_key_first( $show_if ) : '';
				$show_value = '' !== $show_key ? (string) $show_if[ $show_key ] : '';
				?>
			<div
				class="lmscfp-field"
				<?php if ( '' !== $show_key ) : ?>
					data-setting-conditional="true"
					data-show-if-field="<?php echo esc_attr( 'lmscfp-' . $definition->id() . '-' . $show_key ); ?>"
					data-show-if-value="<?php echo esc_attr( $show_value ); ?>"
				<?php endif; ?>
			>
				<?php if ( 'boolean' === $field['type'] ) : ?>
					<input type="hidden" name="modules[<?php echo esc_attr( $definition->id() ); ?>][settings][<?php echo esc_attr( $key ); ?>]" value="0">
					<label class="lmscfp-checkbox-control" for="<?php echo esc_attr( $field_id ); ?>">
						<input
							id="<?php echo esc_attr( $field_id ); ?>"
							type="checkbox"
							name="modules[<?php echo esc_attr( $definition->id() ); ?>][settings][<?php echo esc_attr( $key ); ?>]"
							value="1"
							data-setting-field="true"
							<?php checked( ! empty( $value ) ); ?>
						>
						<span><?php echo esc_html( $field['label'] ); ?></span>
					</label>
				<?php else : ?>
					<label for="<?php echo esc_attr( $field_id ); ?>"><?php echo esc_html( $field['label'] ); ?></label>
				<?php endif; ?>
				<?php if ( 'safe_html' === $field['type'] ) : ?>
					<textarea
						id="<?php echo esc_attr( $field_id ); ?>"
						name="modules[<?php echo esc_attr( $definition->id() ); ?>][settings][<?php echo esc_attr( $key ); ?>]"
						rows="5"
						data-setting-field="true"
						data-required="<?php echo ! empty( $field['required'] ) ? 'true' : 'false'; ?>"
					><?php echo esc_textarea( $value ); ?></textarea>
				<?php elseif ( 'boolean' === $field['type'] ) : ?>
					<?php // The checkbox is rendered with its label above. ?>
				<?php elseif ( 'color' === $field['type'] ) : ?>
					<input
						id="<?php echo esc_attr( $field_id ); ?>"
						type="color"
						name="modules[<?php echo esc_attr( $definition->id() ); ?>][settings][<?php echo esc_attr( $key ); ?>]"
						value="<?php echo esc_attr( $value ); ?>"
						data-setting-field="true"
					>
				<?php elseif ( 'secret' === $field['type'] ) : ?>
					<input
						id="<?php echo esc_attr( $field_id ); ?>"
						type="password"
						name="modules[<?php echo esc_attr( $definition->id() ); ?>][settings][<?php echo esc_attr( $key ); ?>]"
						value=""
						placeholder="<?php echo '' !== trim( (string) $value ) ? esc_attr__( 'Saved — leave blank to keep', 'vital-addons-for-learndash' ) : ''; ?>"
						autocomplete="new-password"
						data-setting-field="true"
						data-required="<?php echo ! empty( $field['required'] ) ? 'true' : 'false'; ?>"
					>
					<?php if ( '' !== trim( (string) $value ) ) : ?>
						<label class="lmscfp-secret-clear">
							<input
								type="checkbox"
								name="modules[<?php echo esc_attr( $definition->id() ); ?>][settings][<?php echo esc_attr( $key . '__clear' ); ?>]"
								value="1"
								data-setting-field="true"
							>
							<span><?php esc_html_e( 'Remove the saved key', 'vital-addons-for-learndash' ); ?></span>
						</label>
					<?php endif; ?>
				<?php elseif ( 'page_id' === $field['type'] ) : ?>
					<select
						id="<?php echo esc_attr( $field_id ); ?>"
						name="modules[<?php echo esc_attr( $definition->id() ); ?>][settings][<?php echo esc_attr( $key ); ?>]"
						data-setting-field="true"
						data-required="<?php echo ! empty( $field['required'] ) ? 'true' : 'false'; ?>"
					>
						<option value="0"><?php esc_html_e( 'None', 'vital-addons-for-learndash' ); ?></option>
						<?php
						foreach ( get_pages(
							array(
								'sort_column' => 'post_title',
								'sort_order'  => 'ASC',
								'post_status' => 'publish',
							)
						) as $page ) :
							?>
							<option value="<?php echo esc_attr( (string) $page->ID ); ?>" <?php selected( (int) $value, (int) $page->ID ); ?>><?php echo esc_html( get_the_title( $page->ID ) ); ?></option>
						<?php endforeach; ?>
					</select>
				<?php elseif ( ! empty( $field['options'] ) && is_array( $field['options'] ) ) : ?>
					<select
						id="<?php echo esc_attr( $field_id ); ?>"
						name="modules[<?php echo esc_attr( $definition->id() ); ?>][settings][<?php echo esc_attr( $key ); ?>]"
						data-setting-field="true"
						data-required="<?php echo ! empty( $field['required'] ) ? 'true' : 'false'; ?>"
					>
						<?php foreach ( $field['options'] as $option_value => $option_label ) : ?>
							<option value="<?php echo esc_attr( $option_value ); ?>" <?php selected( (string) $value, (string) $option_value ); ?>><?php echo esc_html( $option_label ); ?></option>
						<?php endforeach; ?>
					</select>
				<?php else : ?>
					<input
						id="<?php echo esc_attr( $field_id ); ?>"
						type="<?php echo 'url' === $field['type'] ? 'url' : 'text'; ?>"
						name="modules[<?php echo esc_attr( $definition->id() ); ?>][settings][<?php echo esc_attr( $key ); ?>]"
						value="<?php echo esc_attr( $value ); ?>"
						data-setting-field="true"
						data-required="<?php echo ! empty( $field['required'] ) ? 'true' : 'false'; ?>"
						<?php if ( ! empty( $field['maximum_length'] ) ) : ?>
							maxlength="<?php echo esc_attr( (string) absint( $field['maximum_length'] ) ); ?>"
						<?php endif; ?>
					>
				<?php endif; ?>
				<p class="description"><?php echo esc_html( $field['description'] ); ?></p>
			</div>
				<?php
			}

			if ( $use_sections ) {
				?>
					</div>
				</details>
				<?php
			}
		}

		if ( 'front-end-login' === $id ) {
			$this->render_front_end_login_2fa_status();
		}
	}

	/**
	 * Explain the two native LearnDash switches that determine whether Focus
	 * Mode and quiz comments can produce visible output.
	 *
	 * @param array $settings Current Focus Mode settings.
	 * @return void
	 */
	private function render_focus_mode_requirements( array $settings ) {
		$focus_mode_enabled      = $this->focus_mode_enabled();
		$quiz_comments_supported = $this->quiz_comments_supported();
		$focus_class             = true === $focus_mode_enabled
			? 'lmscfp-settings-callout'
			: 'lmscfp-settings-callout lmscfp-settings-callout--warning';
		$focus_message           = true === $focus_mode_enabled
			? __( 'LearnDash Focus Mode is enabled. These controls apply only while LearnDash renders its Focus Mode template.', 'vital-addons-for-learndash' )
			: ( false === $focus_mode_enabled
				? __( 'LearnDash Focus Mode is currently disabled. Enable it in LearnDash Design settings before expecting these controls on lessons, topics, quizzes, or assignments.', 'vital-addons-for-learndash' )
				: __( 'Vital Addons could not verify the LearnDash Focus Mode setting. Confirm it is enabled in LearnDash Design settings before testing this module.', 'vital-addons-for-learndash' ) );
		?>
		<p class="<?php echo esc_attr( $focus_class ); ?>">
			<?php echo esc_html( $focus_message ); ?>
			<a href="<?php echo esc_url( admin_url( 'admin.php?page=learndash_lms_settings' ) ); ?>"><?php esc_html_e( 'Review LearnDash Design settings', 'vital-addons-for-learndash' ); ?></a>
		</p>
		<?php

		$comments_class   = true === $quiz_comments_supported
			? 'lmscfp-settings-callout'
			: 'lmscfp-settings-callout lmscfp-settings-callout--warning';
		$comments_message = true === $quiz_comments_supported
			? __( 'LearnDash quiz comment support is enabled. Each quiz must also have an open comment status; Vital Addons then removes only Focus Mode’s additional quiz-comment restriction.', 'vital-addons-for-learndash' )
			: ( false === $quiz_comments_supported
				? __( 'LearnDash quiz comment support is currently disabled. Enable Comments under Quiz Custom Post Type Options and keep each intended quiz’s comment status open. Vital Addons does not rewrite quiz settings.', 'vital-addons-for-learndash' )
				: __( 'Vital Addons could not verify LearnDash quiz comment support. Enable Comments under Quiz Custom Post Type Options and keep each intended quiz’s comment status open before using this control.', 'vital-addons-for-learndash' ) );
		?>
		<p
			class="<?php echo esc_attr( $comments_class ); ?>"
			data-setting-conditional="true"
			data-show-if-field="lmscfp-focus-mode-controls-enable_quiz_comments"
			data-show-if-value="1"
			<?php if ( empty( $settings['enable_quiz_comments'] ) ) : ?>
				hidden
			<?php endif; ?>
		>
			<?php echo esc_html( $comments_message ); ?>
			<a href="<?php echo esc_url( admin_url( 'edit.php?post_type=sfwd-quiz&page=quizzes-options' ) ); ?>"><?php esc_html_e( 'Review Quiz Custom Post Type Options', 'vital-addons-for-learndash' ); ?></a>
		</p>
		<?php
	}

	/**
	 * Explain the native per-form setup and detected state of each supported
	 * Autocomplete After Form Submission adapter.
	 *
	 * @return void
	 */
	private function render_form_completion_integrations() {
		$report    = $this->compatibility->environment_report( true );
		$providers = array(
			array(
				'label'       => 'Gravity Forms',
				'ready'       => $this->compatibility->has_available_gravity_forms_adapter(),
				'report'      => $report['gravityforms'],
				'instruction' => $this->compatibility->has_uncanny_gravity_forms_autocomplete()
					? __( 'Uncanny Toolkit Pro currently owns Gravity Forms completion. Disable its Gravity Forms autocomplete module before using Vital Addons for this provider.', 'vital-addons-for-learndash' )
					: __( 'Requires Gravity Forms 2.5 or newer. Open the form’s Settings screen and enable Complete LearnDash step in the Vital Addons section.', 'vital-addons-for-learndash' ),
			),
			array(
				'label'       => 'Elementor Pro classic Form',
				'ready'       => $this->compatibility->has_elementor_forms(),
				'report'      => $report['elementor-forms'],
				'instruction' => __( 'Edit the classic Form widget and add Complete LearnDash Step under Actions After Submit. Atomic Forms are not supported yet.', 'vital-addons-for-learndash' ),
			),
			array(
				'label'       => 'Contact Form 7',
				'ready'       => $this->compatibility->has_contact_form_7(),
				'report'      => $report['contact-form-7'],
				'instruction' => __( 'Edit the contact form, open the Vital Addons for LearnDash tab, and enable LearnDash completion.', 'vital-addons-for-learndash' ),
			),
		);
		?>
		<p class="lmscfp-settings-callout"><?php esc_html_e( 'Enable the module here, then opt in only the individual forms that should complete their containing lesson or topic.', 'vital-addons-for-learndash' ); ?></p>
		<div class="lmscfp-settings-provider-list">
			<?php foreach ( $providers as $provider ) : ?>
				<?php
				$provider_status = $provider['ready']
					? __( 'Ready', 'vital-addons-for-learndash' )
					: ( 'conflict' === $provider['report']['status']
						? __( 'Owned by another module', 'vital-addons-for-learndash' )
						: ( 'unsupported' === $provider['report']['status']
						? __( 'Needs update', 'vital-addons-for-learndash' )
						: ( $provider['report']['installed'] ? __( 'Not ready', 'vital-addons-for-learndash' ) : __( 'Not detected', 'vital-addons-for-learndash' ) ) ) );
				?>
				<div class="lmscfp-settings-provider">
					<p>
						<strong><?php echo esc_html( $provider['label'] ); ?></strong>
						<span class="lmscfp-settings-provider__status">
							<?php echo esc_html( $provider_status ); ?>
						</span>
					</p>
					<p class="description"><?php echo esc_html( $provider['instruction'] ); ?></p>
				</div>
			<?php endforeach; ?>
		</div>
		<p class="description"><?php esc_html_e( 'Only accepted, validated submissions by logged-in learners with current course access can change progress. Validation failures, spam, invalid context, and already-complete retries do nothing. Gravity Forms and Elementor acceptance is not proof of email delivery. Contact Form 7 waits for its mail-sent lifecycle. An intentional skip-mail submission may complete because Contact Form 7 treats it as accepted; Demo Mode never writes learner progress.', 'vital-addons-for-learndash' ); ?></p>
		<?php
	}

	/**
	 * Explain whether the selected CAPTCHA provider can actually render and
	 * verify a challenge in the current installation.
	 *
	 * @param array $settings Current Front End Login settings.
	 * @return void
	 */
	private function render_front_end_login_captcha_status( array $settings ) {
		$current_provider = isset( $settings['captcha_provider'] ) ? sanitize_key( (string) $settings['captcha_provider'] ) : 'none';
		$adapter_ready    = $this->captcha_adapter_ready();
		$class_name       = 'lmscfp-settings-callout' . ( $adapter_ready ? '' : ' lmscfp-settings-callout--warning' );
		$message          = $adapter_ready
			? __( 'A CAPTCHA rendering and server-verification adapter is active. Test login, forgot-password, and reset-password forms after saving these credentials.', 'vital-addons-for-learndash' )
			: __( 'Credentials alone do not enable CAPTCHA protection. Without a compatible rendering and server-verification adapter, authentication fails closed. Choose None until an adapter is active.', 'vital-addons-for-learndash' );

		foreach ( array( 'google', 'turnstile' ) as $provider ) {
			?>
			<p
				class="<?php echo esc_attr( $class_name ); ?>"
				data-setting-conditional="true"
				data-show-if-field="lmscfp-front-end-login-captcha_provider"
				data-show-if-value="<?php echo esc_attr( $provider ); ?>"
				<?php if ( $provider !== $current_provider ) : ?>
					hidden
				<?php endif; ?>
			>
				<?php if ( ! $adapter_ready ) : ?>
					<strong><?php esc_html_e( 'Verification adapter required.', 'vital-addons-for-learndash' ); ?></strong>
				<?php endif; ?>
				<?php echo esc_html( $message ); ?>
			</p>
			<?php
		}
	}

	/**
	 * Render the optional WP 2FA integration state inside Front End Login settings.
	 *
	 * @return void
	 */
	private function render_front_end_login_2fa_status() {
		$version_detected = defined( 'WP_2FA_VERSION' );
		$login_ready      = class_exists( '\\WP2FA\\Authenticator\\Login' );
		$active           = $version_detected || $login_ready;
		$installed        = $active || ( defined( 'WP_PLUGIN_DIR' ) && file_exists( WP_PLUGIN_DIR . '/wp-2fa/wp-2fa.php' ) );
		$version          = $version_detected ? sanitize_text_field( (string) WP_2FA_VERSION ) : '';
		$callout_class    = 'lmscfp-settings-callout';
		$action_url       = '';
		$action_label     = '';

		if ( $login_ready ) {
			$status = '' !== $version
				? sprintf(
					/* translators: %s: detected WP 2FA version. */
					__( 'WP 2FA %s is active. Vital Addons delegates the second-factor challenge to its native full-page flow and disables AJAX automatically.', 'vital-addons-for-learndash' ),
					$version
				)
				: __( 'WP 2FA is active. Vital Addons delegates the second-factor challenge to its native full-page flow and disables AJAX automatically.', 'vital-addons-for-learndash' );
		} elseif ( $active ) {
			$callout_class .= ' lmscfp-settings-callout--warning';
			$status         = __( 'WP 2FA is detected, but its native login integration is not ready. Keep Vital Addons login redirects disabled until WP 2FA loads correctly.', 'vital-addons-for-learndash' );
			$action_url     = admin_url( 'plugins.php' );
			$action_label   = __( 'Review plugins', 'vital-addons-for-learndash' );
		} elseif ( $installed ) {
			$callout_class .= ' lmscfp-settings-callout--warning';
			$status         = __( 'WP 2FA is installed but inactive. Activate and configure it to use two-factor protection on the Vital Addons login form.', 'vital-addons-for-learndash' );
			$action_url     = admin_url( 'plugins.php?plugin_status=inactive&s=WP%202FA' );
			$action_label   = __( 'Review installed plugins', 'vital-addons-for-learndash' );
		} else {
			$status       = __( 'WP 2FA is optional and is not installed. Vital Addons continues with normal WordPress password authentication.', 'vital-addons-for-learndash' );
			$action_url   = admin_url( 'plugin-install.php?s=WP%202FA&tab=search&type=term' );
			$action_label = __( 'Find WP 2FA', 'vital-addons-for-learndash' );
		}
		?>
		<details class="lmscfp-settings-section lmscfp-settings-section--integration">
			<summary>
				<span><?php esc_html_e( 'Two-factor authentication', 'vital-addons-for-learndash' ); ?></span>
				<small><?php esc_html_e( 'Optional', 'vital-addons-for-learndash' ); ?></small>
			</summary>
			<div class="lmscfp-settings-section__content lmscfp-settings-integration">
				<p class="<?php echo esc_attr( $callout_class ); ?>"><?php echo esc_html( $status ); ?></p>
				<p><?php esc_html_e( 'Supported integration: WP 2FA Native verification. REST verification and passkey sign-in are not currently supported on Vital Addons’s custom form.', 'vital-addons-for-learndash' ); ?></p>
				<?php if ( '' !== $action_url ) : ?>
					<p><a class="button" href="<?php echo esc_url( $action_url ); ?>"><?php echo esc_html( $action_label ); ?></a></p>
				<?php endif; ?>
			</div>
		</details>
		<?php
	}

	/**
	 * Whether both halves of the fail-closed provider extension are connected.
	 *
	 * @return bool
	 */
	private function captcha_adapter_ready() {
		return false !== has_filter( 'lmscfp_frontend_login_captcha_markup' )
			&& false !== has_filter( 'lmscfp_frontend_login_captcha_verify' );
	}

	/**
	 * Show exact, read-only route compatibility results above taxonomy settings.
	 *
	 * @param array<string,mixed> $settings Current clean module settings.
	 * @return void
	 */
	private function render_taxonomy_archive_diagnostics( array $settings ) {
		$report = $this->taxonomy_archive_diagnostics->report( $settings );

		if ( ! empty( $report['ready'] ) ) {
			$message = empty( $report['selected'] )
				? __( 'No taxonomy is set to Enable public archives. Native and disabled modes do not require route compatibility setup.', 'vital-addons-for-learndash' )
				: __( 'Every selected LearnDash taxonomy is registered, and no duplicate taxonomy or post-type permalink base was detected. Vital Addons leaves third-party route order unchanged.', 'vital-addons-for-learndash' );
			echo '<p class="lmscfp-settings-callout">' . esc_html( $message ) . '</p>';
			return;
		}

		?>
		<details class="lmscfp-settings-callout lmscfp-settings-callout--warning lmscfp-taxonomy-diagnostics">
			<summary>
				<span>
					<strong><?php esc_html_e( 'Needs setup', 'vital-addons-for-learndash' ); ?></strong>
					<?php
					echo esc_html(
						sprintf(
							/* translators: %d is the number of taxonomy route compatibility issues. */
							__( '%d route issues detected', 'vital-addons-for-learndash' ),
							count( $report['issues'] )
						)
					);
					?>
				</span>
				<small><?php esc_html_e( 'Review exact conflicts', 'vital-addons-for-learndash' ); ?></small>
			</summary>
			<div class="lmscfp-taxonomy-diagnostics__content">
				<p><?php esc_html_e( 'The selected public archive modes below cannot all produce reliable routes in the current WordPress registration.', 'vital-addons-for-learndash' ); ?></p>
				<ul>
				<?php foreach ( $report['issues'] as $issue ) : ?>
					<li>
						<strong><?php echo esc_html( $issue['label'] ); ?>:</strong>
						<?php if ( 'missing' === $issue['type'] ) : ?>
							<?php
							echo esc_html(
								sprintf(
									/* translators: %s is a LearnDash taxonomy key. */
									__( 'LearnDash is not registering %s. Enable its native category or tag setting in LearnDash first.', 'vital-addons-for-learndash' ),
									(string) $issue['taxonomy']
								)
							);
							?>
						<?php elseif ( 'unroutable' === $issue['type'] ) : ?>
							<?php
							echo esc_html(
								sprintf(
									/* translators: %s is a LearnDash taxonomy key. */
									__( '%s has no usable permalink base. Save a unique LearnDash taxonomy base first.', 'vital-addons-for-learndash' ),
									(string) $issue['taxonomy']
								)
							);
							?>
						<?php else : ?>
							<?php
							$conflict_names = array();
							foreach ( $issue['conflicts'] as $conflict ) {
								$name             = '' !== $conflict['owner'] ? $conflict['owner'] . ' — ' : '';
								$name            .= $conflict['label'] . ' (' . $conflict['key'] . ', ';
								$name            .= 'taxonomy' === $conflict['kind']
									? __( 'taxonomy', 'vital-addons-for-learndash' )
									: __( 'post type', 'vital-addons-for-learndash' );
								$conflict_names[] = $name . ')';
							}

							echo esc_html(
								sprintf(
									/* translators: 1: permalink base, 2: conflicting registered taxonomies or post types. */
									__( '%1$s is also claimed by %2$s.', 'vital-addons-for-learndash' ),
									(string) $issue['base'],
									implode( ', ', $conflict_names )
								)
							);
							?>
						<?php endif; ?>
					</li>
				<?php endforeach; ?>
				</ul>
				<p>
					<?php esc_html_e( 'Give each affected route a unique base. Vital Addons will not reorder or take over another plugin’s rewrite rules.', 'vital-addons-for-learndash' ); ?>
					<a href="<?php echo esc_url( admin_url( 'options-permalink.php' ) ); ?>"><?php esc_html_e( 'Review permalink bases', 'vital-addons-for-learndash' ); ?></a>
				</p>
			</div>
		</details>
		<?php
	}

	/**
	 * Return the most useful visible card explanation for a setup state.
	 *
	 * @param ModuleDefinition $definition Module definition.
	 * @param array            $settings Current clean settings.
	 * @param bool             $external_setup Whether a compatibility blocker exists.
	 * @return string
	 */
	private function setup_note( ModuleDefinition $definition, array $settings, $external_setup ) {
		if ( 'front-end-login' === $definition->id() ) {
			$page_issue = $this->front_end_login_page_issue( $settings );
			if ( 'password-protected' === $page_issue ) {
				return __( 'Remove the password from the selected Login page or choose a different public page. Logged-out learners cannot use a password-protected login page.', 'vital-addons-for-learndash' );
			}
			if ( 'unavailable' === $page_issue ) {
				return __( 'Choose a public, published WordPress page for the Login page setting.', 'vital-addons-for-learndash' );
			}
		}

		if ( 'focus-mode-controls' === $definition->id() && $external_setup ) {
			$focus_mode_disabled = false === $this->focus_mode_enabled();
			$comments_blocked    = ! empty( $settings['enable_quiz_comments'] ) && false === $this->quiz_comments_supported();

			if ( $focus_mode_disabled && $comments_blocked ) {
				return __( 'Enable LearnDash Focus Mode and Quiz comments support before using the selected controls.', 'vital-addons-for-learndash' );
			}

			return $focus_mode_disabled
				? __( 'Enable LearnDash Focus Mode before using these controls.', 'vital-addons-for-learndash' )
				: __( 'Enable LearnDash Quiz comments support before using the quiz-comments control.', 'vital-addons-for-learndash' );
		}

		if ( 'learndash-taxonomy-archives' === $definition->id() && $external_setup ) {
			return $this->taxonomy_archive_diagnostics->card_message(
				$this->taxonomy_archive_diagnostics->report( $settings )
			);
		}

		if ( 'course-steps-navigation-menus' === $definition->id() && $external_setup ) {
			return SharedCourseStepsState::UNKNOWN === $this->shared_steps_state->get()
				? __( 'Vital Addons cannot verify the Shared Course Steps state, so type-specific step choices remain hidden for safety.', 'vital-addons-for-learndash' )
				: __( 'Disable LearnDash Shared Course Steps to use this module safely, then review any existing step menu items.', 'vital-addons-for-learndash' );
		}

		return __( 'Finish setup before using this module.', 'vital-addons-for-learndash' );
	}

	/**
	 * @param ModuleDefinition $definition Definition.
	 * @param array            $settings Current settings.
	 * @return bool
	 */
	private function needs_setup( ModuleDefinition $definition, array $settings ) {
		if ( 'email-sandbox-mode' === $definition->id() ) {
			$expires_at = (int) get_option( Repository::EMAIL_SANDBOX_EXPIRY_OPTION, 0 );
			return '0' !== (string) ( $settings['auto_expire_minutes'] ?? '60' ) && $expires_at <= time();
		}

		if ( 'front-end-login' === $definition->id() ) {
			if ( '' !== $this->front_end_login_page_issue( $settings ) ) {
				return true;
			}

			$provider = isset( $settings['captcha_provider'] ) ? sanitize_key( (string) $settings['captcha_provider'] ) : 'none';
			if ( 'google' === $provider ) {
				return ! $this->captcha_adapter_ready()
					|| empty( trim( (string) ( isset( $settings['recaptcha_site_key'] ) ? $settings['recaptcha_site_key'] : '' ) ) )
					|| empty( trim( (string) ( isset( $settings['recaptcha_secret_key'] ) ? $settings['recaptcha_secret_key'] : '' ) ) );
			}
			if ( 'turnstile' === $provider ) {
				return ! $this->captcha_adapter_ready()
					|| empty( trim( (string) ( isset( $settings['turnstile_site_key'] ) ? $settings['turnstile_site_key'] : '' ) ) )
					|| empty( trim( (string) ( isset( $settings['turnstile_secret_key'] ) ? $settings['turnstile_secret_key'] : '' ) ) );
			}
		}

		if ( 'any' === $definition->setup_requirement() && ! empty( $definition->settings_schema() ) ) {
			foreach ( $definition->settings_schema() as $key => $field ) {
				if ( 'boolean' === $field['type'] ) {
					if ( ! empty( $settings[ $key ] ) ) {
						return false;
					}

					continue;
				}

				if ( '' !== trim( (string) ( isset( $settings[ $key ] ) ? $settings[ $key ] : '' ) ) ) {
					return false;
				}
			}

			return true;
		}

		foreach ( $definition->settings_schema() as $key => $field ) {
			// Zero is a valid selection for whole-number Course Points Precision.
			if ( ! empty( $field['required'] ) && '' === trim( (string) ( $settings[ $key ] ?? '' ) ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Report a login-page choice that could lock logged-out users out of the
	 * authentication UI. An unselected page is valid because the shortcodes and
	 * block remain usable independently.
	 *
	 * @param array $settings Current Front End Login settings.
	 * @return string Empty when safe, otherwise a stable issue code.
	 */
	private function front_end_login_page_issue( array $settings ) {
		if ( ! isset( $settings['login_page'] ) || ! is_scalar( $settings['login_page'] ) ) {
			return isset( $settings['login_page'] ) ? 'unavailable' : '';
		}

		$page_id = absint( $settings['login_page'] );
		if ( $page_id <= 0 ) {
			return '';
		}

		$page = get_post( $page_id );
		if ( ! is_a( $page, 'WP_Post' ) || 'page' !== $page->post_type || 'publish' !== $page->post_status ) {
			return 'unavailable';
		}

		if ( '' !== $page->post_password ) {
			return 'password-protected';
		}

		return '';
	}

	/**
	 * Whether a module has a known external configuration blocker.
	 *
	 * @param ModuleDefinition $definition Definition.
	 * @param array            $settings Current clean settings.
	 * @return bool
	 */
	private function requires_external_setup( ModuleDefinition $definition, array $settings ) {
		if ( 'focus-mode-controls' === $definition->id() ) {
			return false === $this->focus_mode_enabled()
				|| ( ! empty( $settings['enable_quiz_comments'] ) && false === $this->quiz_comments_supported() );
		}

		if ( 'course-steps-navigation-menus' === $definition->id() ) {
			return $this->shared_steps_state->blocks_context_free_links();
		}

		if ( 'learndash-taxonomy-archives' === $definition->id() ) {
			$report = $this->taxonomy_archive_diagnostics->report( $settings );
			return empty( $report['ready'] );
		}

		return false;
	}

	/**
	 * Read LearnDash's native Focus Mode setting without changing it.
	 *
	 * @return bool|null True/false when known; null when the API is unavailable.
	 */
	private function focus_mode_enabled() {
		if (
			! class_exists( '\\LearnDash_Settings_Section' )
			|| ! is_callable( array( '\\LearnDash_Settings_Section', 'get_section_setting' ) )
		) {
			return null;
		}

		try {
			$value = \LearnDash_Settings_Section::get_section_setting( 'LearnDash_Settings_Theme_LD30', 'focus_mode_enabled' );
		} catch ( \Throwable $error ) {
			return null;
		}

		return 'yes' === $value;
	}

	/**
	 * Read LearnDash's native Quiz CPT comment-support decision.
	 *
	 * @return bool|null True/false when known; null when the API is unavailable.
	 */
	private function quiz_comments_supported() {
		if ( function_exists( 'learndash_post_type_supports_comments' ) ) {
			try {
				return (bool) learndash_post_type_supports_comments( 'sfwd-quiz' );
			} catch ( \Throwable $error ) {
				return null;
			}
		}

		return function_exists( 'post_type_supports' )
			? (bool) post_type_supports( 'sfwd-quiz', 'comments' )
			: null;
	}

	/**
	 * @param string $state State key.
	 * @return string
	 */
	private function state_label( $state ) {
		$labels = array(
			'active'      => __( 'Active', 'vital-addons-for-learndash' ),
			'inactive'    => __( 'Inactive', 'vital-addons-for-learndash' ),
			'needs-setup' => __( 'Needs setup', 'vital-addons-for-learndash' ),
			'unavailable' => __( 'Unavailable', 'vital-addons-for-learndash' ),
		);

		return isset( $labels[ $state ] ) ? $labels[ $state ] : $state;
	}

	/**
	 * Ask for a WordPress.org review once Vital Addons has been in use for two weeks.
	 *
	 * The prompt appears only on this screen, only to administrators who can
	 * manage the plugin, and never again once dismissed. No reward is offered.
	 *
	 * @param string $view   Current Vital Addons view.
	 * @param int    $active Number of active modules on this screen.
	 * @return void
	 */
	private function maybe_render_rating_prompt( $view, $active ) {
		if ( 'modules' !== $view || (int) $active < 1 ) {
			return;
		}

		$started = absint( get_option( self::RATING_STARTED_OPTION, 0 ) );
		if ( $started <= 0 ) {
			add_option( self::RATING_STARTED_OPTION, time(), '', false );
			return;
		}

		if ( time() - $started < self::RATING_DELAY ) {
			return;
		}

		$user_id = get_current_user_id();
		if ( $user_id <= 0 || '' !== (string) get_user_meta( $user_id, SiteScopedUserMeta::key( self::RATING_DISMISSED_META ), true ) ) {
			return;
		}
		?>
		<div class="notice notice-info lmscfp-notice lmscfp-rating-prompt">
			<p>
				<strong><?php esc_html_e( 'Is Vital Addons helping your LearnDash site?', 'vital-addons-for-learndash' ); ?></strong>
				<?php esc_html_e( 'A short review on WordPress.org helps other course creators find it. It takes about a minute.', 'vital-addons-for-learndash' ); ?>
			</p>
			<form class="lmscfp-rating-prompt__actions" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="lmscfp_dismiss_rating_prompt">
				<?php wp_nonce_field( 'lmscfp_dismiss_rating_prompt', 'lmscfp_rating_nonce' ); ?>
				<a class="button button-primary" href="<?php echo esc_url( self::REVIEW_URL ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Leave a review', 'vital-addons-for-learndash' ); ?><span class="screen-reader-text"> <?php esc_html_e( '(opens in a new tab)', 'vital-addons-for-learndash' ); ?></span></a>
				<button type="submit" class="button-link"><?php esc_html_e( 'Don’t show this again', 'vital-addons-for-learndash' ); ?></button>
			</form>
		</div>
		<?php
	}

	/**
	 * Remember that the current administrator dismissed the review prompt on this site.
	 *
	 * @return void
	 */
	public function dismiss_rating_prompt() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die(
				esc_html__( 'You are not allowed to manage Vital Addons.', 'vital-addons-for-learndash' ),
				'',
				array( 'response' => 403 )
			);
		}

		check_admin_referer( 'lmscfp_dismiss_rating_prompt', 'lmscfp_rating_nonce' );
		update_user_meta( get_current_user_id(), SiteScopedUserMeta::key( self::RATING_DISMISSED_META ), time() );

		wp_safe_redirect( admin_url( 'admin.php?page=vital-addons-for-learndash' ) );
		exit;
	}

	/**
	 * @param string $notice Notice code.
	 * @return void
	 */
	private function render_notice( $notice ) {
		if ( 'missing-reset-link' === $notice ) {
			echo '<div class="notice notice-error lmscfp-notice"><p>' . esc_html__( 'Settings were not saved. In Front End Login, include %Reset Link% as text or as the link address in the password reset email body.', 'vital-addons-for-learndash' ) . '</p></div>';
			return;
		}
		if ( 'save-error' === $notice ) {
			echo '<div class="notice notice-error lmscfp-notice"><p>' . esc_html__( 'The save could not be confirmed. Reload this page and try again. If these settings came from a newer version, update Vital Addons first.', 'vital-addons-for-learndash' ) . '</p></div>';
			return;
		}
		if ( 'design-saved' === $notice ) {
			echo '<div class="notice notice-success is-dismissible lmscfp-notice"><p>' . esc_html__( 'Vital Addons design saved.', 'vital-addons-for-learndash' ) . '</p></div>';
			return;
		}
		if ( 'design-stale' === $notice ) {
			echo '<div class="notice notice-error lmscfp-notice"><p>' . esc_html__( 'The design changed in another tab. Reload this page before saving again.', 'vital-addons-for-learndash' ) . '</p></div>';
			return;
		}
		if ( in_array( $notice, array( 'saved', 'saved-sample-cache', 'saved-redirect-cache', 'saved-access-cache', 'saved-resume-cache', 'saved-cache-boundaries' ), true ) ) {
			echo '<div class="notice notice-success is-dismissible lmscfp-notice"><p>' . esc_html__( 'Vital Addons settings saved.', 'vital-addons-for-learndash' ) . '</p></div>';

			if ( 'saved-sample-cache' === $notice ) {
				echo '<div class="notice notice-warning lmscfp-notice"><p><strong>'
					. esc_html__( 'Sample content login protection is now active.', 'vital-addons-for-learndash' )
					. '</strong> '
					. esc_html__( 'If this site uses full-page caching or a CDN, purge it now before relying on this protection. Vital Addons cannot invalidate or verify every external cache; pages cached before this save may still expose sample content to logged-out visitors.', 'vital-addons-for-learndash' )
					. '</p></div>';
			}

			if ( 'saved-redirect-cache' === $notice ) {
				echo '<div class="notice notice-warning lmscfp-notice"><p><strong>'
					. esc_html__( 'Not-Enrolled Redirect is now active.', 'vital-addons-for-learndash' )
					. '</strong> '
					. esc_html__( 'If this site uses full-page caching or a CDN, purge cached LearnDash course pages now. Vital Addons cannot invalidate or verify every external cache; a response cached before this save may bypass a retained per-course redirect.', 'vital-addons-for-learndash' )
					. '</p></div>';
			}

			if ( 'saved-access-cache' === $notice ) {
				echo '<div class="notice notice-warning lmscfp-notice"><p><strong>'
					. esc_html__( 'New course-access protections are now active.', 'vital-addons-for-learndash' )
					. '</strong> '
					. esc_html__( 'If this site uses full-page caching or a CDN, purge cached LearnDash course and sample-content pages now. Vital Addons cannot invalidate or verify every external cache; responses cached before this save may bypass the new protections.', 'vital-addons-for-learndash' )
					. '</p></div>';
			}

			if ( 'saved-resume-cache' === $notice ) {
				echo '<div class="notice notice-warning lmscfp-notice"><p><strong>'
					. esc_html__( 'Personalized Resume Learning output is now active.', 'vital-addons-for-learndash' )
					. '</strong> '
					. esc_html__( 'If this site uses full-page caching or a CDN, purge pages containing the Resume Learning shortcode, block, widget, or page-builder content now. Fresh Vital Addons responses are private and non-cacheable, but Vital Addons cannot invalidate or verify every external cache; personalized pages cached before this save may still be served.', 'vital-addons-for-learndash' )
					. '</p></div>';
			}

			if ( 'saved-cache-boundaries' === $notice ) {
				echo '<div class="notice notice-warning lmscfp-notice"><p><strong>'
					. esc_html__( 'New personalized and course-access boundaries are now active.', 'vital-addons-for-learndash' )
					. '</strong> '
					. esc_html__( 'If this site uses full-page caching or a CDN, purge cached LearnDash, sample-content, and Resume Learning pages now. Fresh protected responses use private cache controls, but Vital Addons cannot invalidate or verify every external cache; responses cached before this save may bypass the new boundaries.', 'vital-addons-for-learndash' )
					. '</p></div>';
			}
		} elseif ( 'stale' === $notice ) {
			echo '<div class="notice notice-error lmscfp-notice"><p>' . esc_html__( 'The settings changed in another tab. Reload this page before saving again.', 'vital-addons-for-learndash' ) . '</p></div>';
		}
	}
}
