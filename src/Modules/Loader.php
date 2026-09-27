<?php
/**
 * Enabled-module loader.
 *
 * @package LMSCrafter\FeaturePack
 */

namespace LMSCrafter\FeaturePack\Modules;

use LMSCrafter\FeaturePack\Compatibility\CompatibilityEvaluator;
use LMSCrafter\FeaturePack\Modules\Course\CourseStepsNavigationMenus;
use LMSCrafter\FeaturePack\Modules\Course\CourseTaxonomyArchives;
use LMSCrafter\FeaturePack\Modules\Navigation\AutocompleteAfterFormSubmission;
use LMSCrafter\FeaturePack\Modules\WordPress\FrontEndLogin;
use LMSCrafter\FeaturePack\Modules\WordPress\MenuItemVisibility;
use LMSCrafter\FeaturePack\Settings\DesignRepository;
use LMSCrafter\FeaturePack\Settings\Repository;
use LMSCrafter\FeaturePack\Settings\SchemaValidator;

defined( 'ABSPATH' ) || exit;

final class Loader {
	/**
	 * Modules whose filters must exist before LearnDash builds its objects.
	 *
	 * These classes are loaded without resolving the translated registry because
	 * WordPress 6.7+ does not permit just-in-time translation loading this early.
	 */
	private const EARLY_MODULES = array(
		'autocomplete-on-gravity-form-submission' => AutocompleteAfterFormSubmission::class,
		'course-steps-navigation-menus'           => CourseStepsNavigationMenus::class,
		'learndash-taxonomy-archives'             => CourseTaxonomyArchives::class,
		'menu-item-visibility'                    => MenuItemVisibility::class,
	);

	/** @var Registry|null */
	private $registry;
	/** @var Repository|null */
	private $repository;
	/** @var CompatibilityEvaluator */
	private $compatibility;
	/** @var DesignRepository|null */
	private $design_repository;
	/** @var array */
	private $loaded = array();
	/** @var array<string,bool> */
	private $early_only = array();

	public function __construct( ?Registry $registry, ?Repository $repository, CompatibilityEvaluator $compatibility, ?DesignRepository $design_repository = null ) {
		$this->registry          = $registry;
		$this->repository        = $repository;
		$this->compatibility     = $compatibility;
		$this->design_repository = $design_repository;

		if ( null === $this->design_repository && $registry instanceof Registry && $repository instanceof Repository ) {
			$this->design_repository = new DesignRepository( new SchemaValidator() );
		}
	}

	/**
	 * Attach translated registry and settings services after WordPress reaches init.
	 *
	 * @param Registry         $registry Translated module registry.
	 * @param Repository       $repository Validated module settings repository.
	 * @param DesignRepository $design_repository Global frontend design settings.
	 * @return void
	 */
	public function attach_runtime( Registry $registry, Repository $repository, DesignRepository $design_repository ) {
		$this->registry          = $registry;
		$this->repository        = $repository;
		$this->design_repository = $design_repository;
	}

	/**
	 * Instantiate compatible enabled modules exactly once.
	 *
	 * @return void
	 */
	public function load_enabled_modules() {
		if ( ! $this->registry instanceof Registry || ! $this->repository instanceof Repository ) {
			return;
		}

		foreach ( $this->registry->all() as $definition ) {
			$this->load_definition( $definition );
		}
	}

	/**
	 * Load the narrow pre-LearnDash registration allowlist.
	 *
	 * @return void
	 */
	public function load_early_modules() {
		foreach ( self::EARLY_MODULES as $id => $class_name ) {
			if ( 'menu-item-visibility' !== $id && ! $this->compatibility->has_learndash() ) {
				continue;
			}
			// Apply the same ownership conflict the settings card reports. The
			// early phase cannot build translated definitions, so check the
			// option-only conflict directly instead of evaluate().
			if ( 'menu-item-visibility' === $id && $this->compatibility->has_uncanny_menu_item_visibility() ) {
				continue;
			}
			if ( isset( $this->loaded[ $id ] ) ) {
				continue;
			}

			$settings = $this->early_settings( $id );
			if ( null === $settings || ! class_exists( $class_name ) ) {
				continue;
			}

			$module = $this->instantiate_module( $class_name, $settings, false );
			if ( ! $module instanceof ModuleInterface ) {
				continue;
			}

			if ( 'autocomplete-on-gravity-form-submission' === $id && method_exists( $module, 'register_early' ) ) {
				$module->register_early();
				$this->early_only[ $id ] = true;
			} else {
				$module->register();
			}
			$this->loaded[ $id ] = $module;
		}
	}

	/**
	 * Read and sanitize the tiny pre-init settings allowlist without translations.
	 *
	 * @param string $id Early module ID.
	 * @return array|null Clean settings, or null when the module is disabled.
	 */
	private function early_settings( $id ) {
		$stored = get_option( Repository::OPTION_NAME, array() );
		$raw    = is_array( $stored ) && isset( $stored['modules'][ $id ] ) && is_array( $stored['modules'][ $id ] )
			? $stored['modules'][ $id ]
			: array();

		if ( ! $this->canonical_boolean( isset( $raw['enabled'] ) ? $raw['enabled'] : false ) ) {
			return null;
		}

		$settings = isset( $raw['settings'] ) && is_array( $raw['settings'] ) ? $raw['settings'] : array();
		if ( 'menu-item-visibility' === $id ) {
			return array();
		}

		if ( 'autocomplete-on-gravity-form-submission' === $id ) {
			return array();
		}

		if ( 'course-steps-navigation-menus' === $id ) {
			return array(
				'lessons' => $this->canonical_boolean( isset( $settings['lessons'] ) ? $settings['lessons'] : false ),
				'topics'  => $this->canonical_boolean( isset( $settings['topics'] ) ? $settings['topics'] : false ),
				'quizzes' => $this->canonical_boolean( isset( $settings['quizzes'] ) ? $settings['quizzes'] : false ),
			);
		}

		$allowed_modes = array( 'native', 'enabled', 'disabled' );
		$mode_fields   = array(
			'course_category_mode',
			'course_tag_mode',
			'lesson_category_mode',
			'lesson_tag_mode',
			'topic_category_mode',
			'topic_tag_mode',
			'quiz_category_mode',
			'quiz_tag_mode',
		);
		$normalized    = array();

		foreach ( $mode_fields as $field ) {
			if ( ! array_key_exists( $field, $settings ) ) {
				$normalized[ $field ] = 'enabled';
				continue;
			}

			if ( ! is_scalar( $settings[ $field ] ) ) {
				$normalized[ $field ] = 'native';
				continue;
			}

			$mode                 = sanitize_key( (string) $settings[ $field ] );
			$normalized[ $field ] = in_array( $mode, $allowed_modes, true ) ? $mode : 'native';
		}

		return $normalized;
	}

	/**
	 * Accept only the scalar values stored by the repository or submitted by a
	 * WordPress checkbox. Corrupted arrays, objects, and strings fail closed.
	 *
	 * @param mixed $value Candidate value.
	 * @return bool
	 */
	private function canonical_boolean( $value ) {
		return true === $value || 1 === $value || '1' === $value;
	}

	/**
	 * Instantiate one enabled compatible module once.
	 *
	 * @param ModuleDefinition $definition Approved definition.
	 * @return void
	 */
	private function load_definition( ModuleDefinition $definition ) {
		$id = $definition->id();

		if ( ! $this->repository->is_enabled( $id ) ) {
			return;
		}

		$availability = $this->compatibility->evaluate( $definition );
		$class_name   = $definition->class_name();

		if ( ! $availability['available'] || '' === $class_name || ! class_exists( $class_name ) ) {
			return;
		}

		if ( isset( $this->loaded[ $id ] ) ) {
			if ( ! empty( $this->early_only[ $id ] ) ) {
				$this->loaded[ $id ]->register();
				unset( $this->early_only[ $id ] );
			}
			return;
		}

		$module = $this->instantiate_module( $class_name, $this->repository->module_settings( $id ) );

		if ( ! $module instanceof ModuleInterface ) {
			return;
		}

		$module->register();
		$this->loaded[ $id ] = $module;
	}

	/**
	 * Build a module and inject shared compatibility state where its adapters need it.
	 *
	 * @param string              $class_name Module class.
	 * @param array<string,mixed> $settings Sanitized module settings.
	 * @param bool                $include_design Whether translated global design settings are safe to resolve.
	 * @return object
	 */
	private function instantiate_module( $class_name, array $settings, $include_design = true ) {
		if ( AutocompleteAfterFormSubmission::class === $class_name ) {
			return new $class_name( $settings, $this->compatibility );
		}
		if ( $include_design && FrontEndLogin::class === $class_name && $this->design_repository instanceof DesignRepository ) {
			return new $class_name( $settings, null, $this->design_repository->settings() );
		}

		$design_settings = $include_design && $this->design_repository instanceof DesignRepository
			? $this->design_repository->settings()
			: array();

		return new $class_name( $include_design ? array_merge( $settings, $design_settings ) : $settings );
	}
}
