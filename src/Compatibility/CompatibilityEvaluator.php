<?php
/**
 * Runtime dependency and environment compatibility reporting.
 *
 * @package LMSCrafter\FeaturePack
 */

namespace LMSCrafter\FeaturePack\Compatibility;

use LMSCrafter\FeaturePack\Modules\ModuleDefinition;

defined( 'ABSPATH' ) || exit;

final class CompatibilityEvaluator {
	private const UNCANNY_FRONTEND_LOGIN_CLASS         = 'uncanny_learndash_toolkit\\FrontendLoginPlus';
	private const UNCANNY_LOGIN_REDIRECT_CLASS         = 'uncanny_learndash_toolkit\\LoginRedirect';
	private const UNCANNY_NOT_ENROLLED_CLASS           = 'uncanny_learndash_toolkit\\RedirectNotEnrolled';
	private const UNCANNY_NEXT_STEP_CLASS              = 'uncanny_learndash_toolkit\\QuizCompletionRedirect';
	private const UNCANNY_PROFILE_GROUPS_CLASS         = 'uncanny_learndash_toolkit\\LearndashGroupUserProfile';
	private const UNCANNY_MENU_VISIBILITY_CLASS        = 'uncanny_learndash_toolkit\\MenuItemVisibility';
	private const UNCANNY_LOGIN_LOGOUT_MENU_CLASS      = 'uncanny_learndash_toolkit\\LoginLogoutMenu';
	private const UNCANNY_DISABLE_EMAILS_CLASS         = 'uncanny_learndash_toolkit\\DisableEmails';
	private const UNCANNY_AUTOCOMPLETE_VISIT_CLASS     = 'uncanny_pro_toolkit\\LessonTopicAutoComplete';
	private const UNCANNY_AUTOCOMPLETE_GRADED_CLASS    = 'uncanny_pro_toolkit\\LessonTopicAutoCompleteOnQuizGraded';
	private const UNCANNY_AUTOCOMPLETE_FORM_GF_CLASS   = 'uncanny_pro_toolkit\\GfLessonTopicAutoComplete';
	private const UNCANNY_AUTOCOMPLETE_QUIZ_END_CLASS  = 'uncanny_pro_toolkit\\LessonTopicAutoCompleteOnQuizEnd';
	private const POWERPACK_AUTOCOMPLETE_VISIT_CLASS   = 'LearnDash_PowerPack_Auto_Complete_Course_Lessons_And_Topics';
	private const POWERPACK_HIDE_COURSE_PRICE_CLASS    = 'LearnDash_PowerPack_Removing_Price_Section';
	private const POWERPACK_ADMIN_QUIZ_TESTING_CLASS   = 'LearnDash_PowerPack_Allow_Admin_Unlimited_Quiz_Attempts';
	private const POWERPACK_FOCUS_MODE_CLASSES         = array(
		'LearnDash_PowerPack_Change_Welcome_Message_In_Focus_Mode_To_Use_First_Name',
		'LearnDash_PowerPack_Expand_All_Lesson_Section_On_Focus_Mode',
		'LearnDash_PowerPack_Enable_Comments_On_Focus_Mode',
		'LearnDash_PowerPack_Change_Focus_Mode_Comment_Reply_Title',
	);
	private const POWERPACK_NEXT_STEP_CLASSES          = array(
		'LearnDash_PowerPack_Show_Course_Progression_Next_Step_Link',
		'LearnDash_PowerPack_Show_Course_Progression_Next_Step_Link_All_User',
		'LearnDash_PowerPack_Redirect_The_Student_To_A_Lesson_Quiz',
		'LearnDash_PowerPack_Disable_Course_Progression',
	);
	private const POWERPACK_FAILED_QUIZ_CONTINUE_CLASS = 'LearnDash_PowerPack_Quiz_Continue_Button_On_Student_Fail';
	private const POWERPACK_ASSIGNMENT_COMMENT_CLASSES = array(
		'LearnDash_PowerPack_Filter_To_Disable_Comments_On_Learndash_Assignment',
		'LearnDash_PowerPack_Hide_Comments_From_Assignments_Essay_On_Dashboard',
	);
	private const POWERPACK_PROFILE_CONTROL_CLASSES    = array(
		'LearnDash_PowerPack_Hide_Coures_Points_From_The_User_Profile',
		'LearnDash_PowerPack_Remove_All_Elements_From_Wp_Profile',
	);
	private const WORDPRESS_MINIMUM                    = '6.7';
	private const WORDPRESS_TESTED_LINE                = '7.1';
	private const PHP_MINIMUM                          = '7.4';
	private const PHP_TESTED_LINES                     = array( '8.1', '8.2', '8.5' );
	private const PHP_TESTED_MAXIMUM                   = '8.5';
	private const PHP_IMPLICIT_NULLABLE_DEPRECATION    = '8.4';
	private const LEARNDASH_TESTED_VERSION             = '5.1.9';

	/** @var array<string,mixed> */
	private $environment;

	/**
	 * Environment overrides exist only to make the evaluator deterministic in
	 * dependency-free tests. Production callers should use the empty default.
	 *
	 * @param array<string,mixed> $environment Optional detected-value overrides.
	 */
	public function __construct( array $environment = array() ) {
		$this->environment = $environment;
	}

	/**
	 * Whether LearnDash is active and initialized enough for module hooks.
	 *
	 * @return bool
	 */
	public function has_learndash() {
		if ( array_key_exists( 'learndash_present', $this->environment ) ) {
			return (bool) $this->environment['learndash_present'];
		}

		return defined( 'LEARNDASH_VERSION' ) || defined( 'LEARNDASH_LMS_PLUGIN_KEY' ) || $this->runtime_class_exists( 'SFWD_LMS' );
	}

	/**
	 * Current LearnDash version label.
	 *
	 * @return string
	 */
	public function learndash_version() {
		if ( array_key_exists( 'learndash_version', $this->environment ) ) {
			return $this->safe_version( $this->environment['learndash_version'] );
		}

		return defined( 'LEARNDASH_VERSION' ) ? $this->safe_version( LEARNDASH_VERSION ) : '';
	}

	/**
	 * Whether Gravity Forms is detected, without claiming adapter readiness.
	 *
	 * @return bool
	 */
	public function is_gravity_forms_detected() {
		if ( array_key_exists( 'gravity_forms_present', $this->environment ) ) {
			return (bool) $this->environment['gravity_forms_present'];
		}

		return defined( 'GF_VERSION' ) || $this->runtime_class_exists( 'GFForms' ) || $this->runtime_class_exists( 'GFCommon' );
	}

	/**
	 * Whether Gravity Forms exposes the 2.5+ per-form settings contract.
	 *
	 * @return bool
	 */
	public function has_gravity_forms() {
		if ( ! $this->is_gravity_forms_detected() ) {
			return false;
		}

		$version = $this->gravity_forms_version();
		return '' !== $version && version_compare( $version, '2.5', '>=' );
	}

	/**
	 * Whether Vital Addons may own the Gravity Forms completion adapter.
	 *
	 * Uncanny Toolkit Pro registers its own per-form controls, render context, Mark
	 * Complete filter, and accepted-submission writer. Vital Addons can keep its
	 * Elementor and Contact Form 7 adapters active, but must not register a second
	 * Gravity Forms owner beside that exact enabled Pro module.
	 *
	 * @return bool
	 */
	public function has_available_gravity_forms_adapter() {
		return $this->has_gravity_forms() && ! $this->has_uncanny_gravity_forms_autocomplete();
	}

	/**
	 * Current Gravity Forms version when its runtime exposes one.
	 *
	 * @return string
	 */
	public function gravity_forms_version() {
		if ( array_key_exists( 'gravity_forms_version', $this->environment ) ) {
			return $this->safe_version( $this->environment['gravity_forms_version'] );
		}

		if ( defined( 'GF_VERSION' ) ) {
			return $this->safe_version( GF_VERSION );
		}

		foreach ( array( 'GFForms', 'GFCommon' ) as $class_name ) {
			if ( ! $this->runtime_class_exists( $class_name ) || ! property_exists( $class_name, 'version' ) ) {
				continue;
			}

			try {
				return $this->safe_version( $class_name::$version );
			} catch ( \Throwable $error ) {
				unset( $error );
			}
		}

		return '';
	}

	/**
	 * Whether any Elementor Pro Forms runtime marker is detected.
	 *
	 * @return bool
	 */
	public function is_elementor_forms_detected() {
		if ( array_key_exists( 'elementor_forms_present', $this->environment ) ) {
			return (bool) $this->environment['elementor_forms_present'];
		}

		return defined( 'ELEMENTOR_PRO_VERSION' )
			|| $this->runtime_class_exists( '\\ElementorPro\\Modules\\Forms\\Module' )
			|| $this->runtime_class_exists( '\\ElementorPro\\Modules\\Forms\\Classes\\Action_Base' );
	}

	/**
	 * Whether Elementor Pro's classic Forms module is initialized for this adapter.
	 *
	 * Free Elementor alone does not include the Form widget and must not satisfy
	 * this dependency.
	 *
	 * @return bool
	 */
	public function has_elementor_forms() {
		if ( array_key_exists( 'elementor_forms_ready', $this->environment ) ) {
			return $this->is_elementor_forms_detected() && (bool) $this->environment['elementor_forms_ready'];
		}

		if ( array_key_exists( 'elementor_forms_present', $this->environment ) ) {
			return (bool) $this->environment['elementor_forms_present'];
		}

		return $this->runtime_class_exists( '\\ElementorPro\\Modules\\Forms\\Module' )
			&& $this->runtime_class_exists( '\\ElementorPro\\Modules\\Forms\\Classes\\Action_Base' );
	}

	/**
	 * Current Elementor Pro version when available.
	 *
	 * @return string
	 */
	public function elementor_forms_version() {
		if ( array_key_exists( 'elementor_forms_version', $this->environment ) ) {
			return $this->safe_version( $this->environment['elementor_forms_version'] );
		}

		return defined( 'ELEMENTOR_PRO_VERSION' ) ? $this->safe_version( ELEMENTOR_PRO_VERSION ) : '';
	}

	/**
	 * Whether Contact Form 7 is detected, without claiming adapter readiness.
	 *
	 * @return bool
	 */
	public function is_contact_form_7_detected() {
		if ( array_key_exists( 'contact_form_7_present', $this->environment ) ) {
			return (bool) $this->environment['contact_form_7_present'];
		}

		return defined( 'WPCF7_VERSION' ) || $this->runtime_class_exists( '\\WPCF7_ContactForm' );
	}

	/**
	 * Whether Contact Form 7 exposes every runtime API used by this adapter.
	 *
	 * @return bool
	 */
	public function has_contact_form_7() {
		if ( array_key_exists( 'contact_form_7_ready', $this->environment ) ) {
			return $this->is_contact_form_7_detected() && (bool) $this->environment['contact_form_7_ready'];
		}

		if ( array_key_exists( 'contact_form_7_present', $this->environment ) ) {
			return (bool) $this->environment['contact_form_7_present'];
		}

		return $this->runtime_class_exists( '\\WPCF7_ContactForm' )
			&& $this->runtime_class_exists( '\\WPCF7_Submission' )
			&& function_exists( 'wpcf7_get_current_contact_form' )
			&& function_exists( 'wpcf7_create_nonce' )
			&& function_exists( 'wpcf7_verify_nonce' )
			&& $this->runtime_method_exists( '\\WPCF7_ContactForm', 'id' )
			&& $this->runtime_method_exists( '\\WPCF7_ContactForm', 'is_true' )
			&& $this->runtime_method_exists( '\\WPCF7_ContactForm', 'get_properties' )
			&& $this->runtime_method_exists( '\\WPCF7_ContactForm', 'set_properties' )
			&& $this->runtime_method_exists( '\\WPCF7_ContactForm', 'in_demo_mode' )
			&& $this->runtime_method_exists( '\\WPCF7_ContactForm', 'nonce_is_active' )
			&& $this->runtime_method_exists( '\\WPCF7_Submission', 'get_instance' )
			&& $this->runtime_method_exists( '\\WPCF7_Submission', 'get_meta' )
			&& $this->runtime_method_exists( '\\WPCF7_Submission', 'get_posted_string' );
	}

	/**
	 * Current Contact Form 7 version when available.
	 *
	 * @return string
	 */
	public function contact_form_7_version() {
		if ( array_key_exists( 'contact_form_7_version', $this->environment ) ) {
			return $this->safe_version( $this->environment['contact_form_7_version'] );
		}

		return defined( 'WPCF7_VERSION' ) ? $this->safe_version( WPCF7_VERSION ) : '';
	}

	/**
	 * Whether at least one implemented form-completion provider is available.
	 *
	 * @return bool
	 */
	public function has_form_submission_provider() {
		return $this->has_available_gravity_forms_adapter() || $this->has_elementor_forms() || $this->has_contact_form_7();
	}

	/**
	 * Whether WP 2FA appears to be installed and active.
	 *
	 * @return bool
	 */
	public function has_wp_2fa() {
		if ( array_key_exists( 'wp_2fa_present', $this->environment ) ) {
			return (bool) $this->environment['wp_2fa_present'];
		}

		return defined( 'WP_2FA_VERSION' ) || $this->wp_2fa_login_ready();
	}

	/**
	 * Whether the specific login owner used by Vital Addons is available.
	 *
	 * @return bool
	 */
	public function wp_2fa_login_ready() {
		if ( array_key_exists( 'wp_2fa_login_ready', $this->environment ) ) {
			return (bool) $this->environment['wp_2fa_login_ready'];
		}

		return $this->runtime_class_exists( '\\WP2FA\\Authenticator\\Login' );
	}

	/**
	 * Current WP 2FA version label.
	 *
	 * @return string
	 */
	public function wp_2fa_version() {
		if ( array_key_exists( 'wp_2fa_version', $this->environment ) ) {
			return $this->safe_version( $this->environment['wp_2fa_version'] );
		}

		return defined( 'WP_2FA_VERSION' ) ? $this->safe_version( WP_2FA_VERSION ) : '';
	}

	/**
	 * Whether Uncanny Toolkit currently owns its Front End Login runtime.
	 *
	 * The saved active-class list is authoritative. Merely autoloading the class
	 * is not enough because Uncanny can keep its code available while the module
	 * card is disabled.
	 *
	 * @return bool
	 */
	public function has_uncanny_frontend_login() {
		if ( array_key_exists( 'uncanny_frontend_login_active', $this->environment ) ) {
			return (bool) $this->environment['uncanny_frontend_login_active'];
		}

		$active_classes = get_option( 'uncanny_toolkit_active_classes', array() );
		if ( ! is_array( $active_classes ) ) {
			return false;
		}

		return isset( $active_classes[ self::UNCANNY_FRONTEND_LOGIN_CLASS ] )
			|| in_array( self::UNCANNY_FRONTEND_LOGIN_CLASS, $active_classes, true );
	}

	/**
	 * Whether Uncanny Toolkit currently owns login/logout redirect behavior.
	 *
	 * @return bool
	 */
	public function has_uncanny_login_redirect() {
		if ( array_key_exists( 'uncanny_login_redirect_active', $this->environment ) ) {
			return (bool) $this->environment['uncanny_login_redirect_active'];
		}

		$active_classes = get_option( 'uncanny_toolkit_active_classes', array() );
		if ( ! is_array( $active_classes ) ) {
			return false;
		}

		return isset( $active_classes[ self::UNCANNY_LOGIN_REDIRECT_CLASS ] )
			|| in_array( self::UNCANNY_LOGIN_REDIRECT_CLASS, $active_classes, true );
	}

	/**
	 * Whether Uncanny Toolkit already owns classic menu audience filtering.
	 *
	 * Both modules filter `wp_get_nav_menu_items` and descendants. Running them
	 * together can remove a BuddyBoss/header-menu branch twice or make two saved
	 * metadata systems disagree about the same item.
	 *
	 * @return bool
	 */
	public function has_uncanny_menu_item_visibility() {
		if ( array_key_exists( 'uncanny_menu_visibility_active', $this->environment ) ) {
			return (bool) $this->environment['uncanny_menu_visibility_active'];
		}

		$active_classes = get_option( 'uncanny_toolkit_active_classes', array() );
		if ( ! is_array( $active_classes ) ) {
			return false;
		}

		return isset( $active_classes[ self::UNCANNY_MENU_VISIBILITY_CLASS ] )
			|| in_array( self::UNCANNY_MENU_VISIBILITY_CLASS, $active_classes, true );
	}

	/**
	 * Whether Uncanny Toolkit already owns dynamic login/logout menu links.
	 *
	 * @return bool
	 */
	public function has_uncanny_login_logout_menu_links() {
		if ( array_key_exists( 'uncanny_login_logout_menu_active', $this->environment ) ) {
			return (bool) $this->environment['uncanny_login_logout_menu_active'];
		}

		$active_classes = get_option( 'uncanny_toolkit_active_classes', array() );
		if ( ! is_array( $active_classes ) ) {
			return false;
		}

		return isset( $active_classes[ self::UNCANNY_LOGIN_LOGOUT_MENU_CLASS ] )
			|| in_array( self::UNCANNY_LOGIN_LOGOUT_MENU_CLASS, $active_classes, true );
	}

	/**
	 * Whether Uncanny Toolkit currently owns per-course not-enrolled redirects.
	 *
	 * Uncanny runs this owner on `wp` and exits after redirecting, before
	 * Vital Addons's canonical `template_redirect` boundary can run. Two active
	 * owners would therefore make field precedence and loop safety unpredictable.
	 *
	 * @return bool
	 */
	public function has_uncanny_not_enrolled_redirect() {
		if ( array_key_exists( 'uncanny_not_enrolled_redirect_active', $this->environment ) ) {
			return (bool) $this->environment['uncanny_not_enrolled_redirect_active'];
		}

		$active_classes = get_option( 'uncanny_toolkit_active_classes', array() );
		if ( ! is_array( $active_classes ) ) {
			return false;
		}

		return isset( $active_classes[ self::UNCANNY_NOT_ENROLLED_CLASS ] )
			|| in_array( self::UNCANNY_NOT_ENROLLED_CLASS, $active_classes, true );
	}

	/**
	 * Whether Uncanny Toolkit owns the pluggable WordPress mail function.
	 *
	 * Uncanny's active module can replace `wp_mail()` before WordPress loads its
	 * native implementation. Its mock runs the later `wp_mail` filter but not the
	 * supported `pre_wp_mail` short-circuit used by Vital Addons, so both owners
	 * cannot truthfully advertise the effective delivery and recovery state.
	 *
	 * @return bool
	 */
	public function has_uncanny_disable_emails() {
		if ( array_key_exists( 'uncanny_disable_emails_active', $this->environment ) ) {
			return (bool) $this->environment['uncanny_disable_emails_active'];
		}

		return $this->has_uncanny_active_class( self::UNCANNY_DISABLE_EMAILS_CLASS );
	}

	/**
	 * Whether Uncanny Toolkit Pro owns lesson/topic completion on visit.
	 *
	 * @return bool
	 */
	public function has_uncanny_autocomplete_on_visit() {
		if ( array_key_exists( 'uncanny_autocomplete_visit_active', $this->environment ) ) {
			return (bool) $this->environment['uncanny_autocomplete_visit_active'];
		}

		return $this->has_uncanny_active_class( self::UNCANNY_AUTOCOMPLETE_VISIT_CLASS );
	}

	/**
	 * Whether Uncanny Toolkit Pro owns post-essay-grading completion.
	 *
	 * @return bool
	 */
	public function has_uncanny_autocomplete_after_quiz_grading() {
		if ( array_key_exists( 'uncanny_autocomplete_graded_active', $this->environment ) ) {
			return (bool) $this->environment['uncanny_autocomplete_graded_active'];
		}

		return $this->has_uncanny_active_class( self::UNCANNY_AUTOCOMPLETE_GRADED_CLASS );
	}

	/**
	 * Whether Uncanny Toolkit Pro owns Gravity Forms lesson/topic completion.
	 *
	 * @return bool
	 */
	public function has_uncanny_gravity_forms_autocomplete() {
		if ( array_key_exists( 'uncanny_autocomplete_gravity_forms_active', $this->environment ) ) {
			return (bool) $this->environment['uncanny_autocomplete_gravity_forms_active'];
		}

		return $this->has_uncanny_active_class( self::UNCANNY_AUTOCOMPLETE_FORM_GF_CLASS );
	}

	/**
	 * Whether Uncanny Toolkit Pro owns quiz-result parent completion.
	 *
	 * @return bool
	 */
	public function has_uncanny_autocomplete_after_quiz_pass() {
		if ( array_key_exists( 'uncanny_autocomplete_quiz_pass_active', $this->environment ) ) {
			return (bool) $this->environment['uncanny_autocomplete_quiz_pass_active'];
		}

		return $this->has_uncanny_active_class( self::UNCANNY_AUTOCOMPLETE_QUIZ_END_CLASS );
	}

	/**
	 * Whether PowerPack already owns automatic lesson/topic completion on visit.
	 *
	 * Both modules can reach LearnDash's progress-writing API during the same
	 * front-end request. Only the exact saved PowerPack active state is treated as
	 * a conflict; a loaded class or an inactive/malformed option cannot block the
	 * Vital Addons card.
	 *
	 * @return bool
	 */
	public function has_powerpack_autocomplete_on_visit() {
		if ( array_key_exists( 'powerpack_autocomplete_visit_active', $this->environment ) ) {
			return (bool) $this->environment['powerpack_autocomplete_visit_active'];
		}

		$active_classes = get_option( 'learndash_powerpack_active_classes', array() );
		if ( ! is_array( $active_classes ) ) {
			return false;
		}

		return isset( $active_classes[ self::POWERPACK_AUTOCOMPLETE_VISIT_CLASS ] )
			&& 'active' === $active_classes[ self::POWERPACK_AUTOCOMPLETE_VISIT_CLASS ];
	}

	/**
	 * Whether PowerPack owns course-price presentation with its broad CSS rule.
	 *
	 * PowerPack prints `.ld-course-status-seg-price { display: none; }` in both
	 * front-end and administrator footers. Allowing that owner to remain active
	 * would defeat Vital Addons's queried-course, front-end-only isolation even if
	 * Vital Addons itself registered no broad selector.
	 *
	 * @return bool
	 */
	public function has_powerpack_hide_course_price() {
		if ( array_key_exists( 'powerpack_hide_course_price_active', $this->environment ) ) {
			return (bool) $this->environment['powerpack_hide_course_price_active'];
		}

		$active_classes = get_option( 'learndash_powerpack_active_classes', array() );
		if ( ! is_array( $active_classes ) ) {
			return false;
		}

		return isset( $active_classes[ self::POWERPACK_HIDE_COURSE_PRICE_CLASS ] )
			&& 'active' === $active_classes[ self::POWERPACK_HIDE_COURSE_PRICE_CLASS ];
	}

	/**
	 * Whether PowerPack owns the administrator quiz-attempt decision.
	 *
	 * PowerPack authorizes the current viewer instead of LearnDash's explicit
	 * evaluated user. Its earlier allow decision therefore cannot safely coexist
	 * with Vital Addons's evaluated-user isolation in learner-specific rendering,
	 * AJAX, or programmatic quiz checks.
	 *
	 * @return bool
	 */
	public function has_powerpack_admin_quiz_testing() {
		if ( array_key_exists( 'powerpack_admin_quiz_testing_active', $this->environment ) ) {
			return (bool) $this->environment['powerpack_admin_quiz_testing_active'];
		}

		$active_classes = get_option( 'learndash_powerpack_active_classes', array() );
		if ( ! is_array( $active_classes ) ) {
			return false;
		}

		return isset( $active_classes[ self::POWERPACK_ADMIN_QUIZ_TESTING_CLASS ] )
			&& 'active' === $active_classes[ self::POWERPACK_ADMIN_QUIZ_TESTING_CLASS ];
	}

	/**
	 * Whether PowerPack owns any behavior consolidated by Focus Mode Controls.
	 *
	 * PowerPack stores exact global class names with the literal value `active`.
	 * Checking the stored state rather than loaded classes avoids false conflicts
	 * when its module code is available but the corresponding card is disabled.
	 *
	 * @return bool
	 */
	public function has_powerpack_focus_mode_controls() {
		if ( array_key_exists( 'powerpack_focus_mode_active', $this->environment ) ) {
			return (bool) $this->environment['powerpack_focus_mode_active'];
		}

		$active_classes = get_option( 'learndash_powerpack_active_classes', array() );
		if ( ! is_array( $active_classes ) ) {
			return false;
		}

		foreach ( self::POWERPACK_FOCUS_MODE_CLASSES as $class_name ) {
			if ( isset( $active_classes[ $class_name ] ) && 'active' === $active_classes[ $class_name ] ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether PowerPack owns any navigation behavior consolidated by Next-Step Controls.
	 *
	 * @return bool
	 */
	public function has_powerpack_next_step_controls() {
		if ( array_key_exists( 'powerpack_next_step_active', $this->environment ) ) {
			return (bool) $this->environment['powerpack_next_step_active'];
		}

		$active_classes = get_option( 'learndash_powerpack_active_classes', array() );
		if ( ! is_array( $active_classes ) ) {
			return false;
		}

		foreach ( self::POWERPACK_NEXT_STEP_CLASSES as $class_name ) {
			if ( isset( $active_classes[ $class_name ] ) && 'active' === $active_classes[ $class_name ] ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether PowerPack owns the failed-quiz Continue presentation boundary.
	 *
	 * PowerPack's module enables LearnDash's legacy failed-result switch. On the
	 * current baseline that switch also emits passed styling and browser events,
	 * so Vital Addons cannot safely run its truthful failed-result adapter beside it.
	 *
	 * @return bool
	 */
	public function has_powerpack_failed_quiz_continue() {
		if ( array_key_exists( 'powerpack_failed_quiz_continue_active', $this->environment ) ) {
			return (bool) $this->environment['powerpack_failed_quiz_continue_active'];
		}

		$active_classes = get_option( 'learndash_powerpack_active_classes', array() );
		if ( ! is_array( $active_classes ) ) {
			return false;
		}

		return isset( $active_classes[ self::POWERPACK_FAILED_QUIZ_CONTINUE_CLASS ] )
			&& 'active' === $active_classes[ self::POWERPACK_FAILED_QUIZ_CONTINUE_CLASS ];
	}

	/**
	 * Whether PowerPack owns either behavior consolidated by comment controls.
	 *
	 * The Dashboard owner performs an unbounded post-ID scan, so allowing it to
	 * remain active would defeat Vital Addons's bounded SQL implementation even if
	 * the final visible comment list happened to match.
	 *
	 * @return bool
	 */
	public function has_powerpack_assignment_comment_controls() {
		if ( array_key_exists( 'powerpack_assignment_comments_active', $this->environment ) ) {
			return (bool) $this->environment['powerpack_assignment_comments_active'];
		}

		$active_classes = get_option( 'learndash_powerpack_active_classes', array() );
		if ( ! is_array( $active_classes ) ) {
			return false;
		}

		foreach ( self::POWERPACK_ASSIGNMENT_COMMENT_CLASSES as $class_name ) {
			if ( isset( $active_classes[ $class_name ] ) && 'active' === $active_classes[ $class_name ] ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether Uncanny Toolkit owns the WordPress-profile group list.
	 *
	 * Running both owners prints two group-membership sections on the same profile.
	 * The stored active-class list is therefore the authoritative conflict signal.
	 *
	 * @return bool
	 */
	public function has_uncanny_profile_controls() {
		if ( array_key_exists( 'uncanny_profile_controls_active', $this->environment ) ) {
			return (bool) $this->environment['uncanny_profile_controls_active'];
		}

		$active_classes = get_option( 'uncanny_toolkit_active_classes', array() );
		if ( ! is_array( $active_classes ) ) {
			return false;
		}

		return isset( $active_classes[ self::UNCANNY_PROFILE_GROUPS_CLASS ] )
			|| in_array( self::UNCANNY_PROFILE_GROUPS_CLASS, $active_classes, true );
	}

	/**
	 * Whether PowerPack owns course-point or WordPress-profile presentation.
	 *
	 * Its points module can override Vital Addons's saved visibility choice with
	 * positional CSS, while its Elements module removes the native callback before
	 * Vital Addons can apply independent section controls.
	 *
	 * @return bool
	 */
	public function has_powerpack_profile_controls() {
		if ( array_key_exists( 'powerpack_profile_controls_active', $this->environment ) ) {
			return (bool) $this->environment['powerpack_profile_controls_active'];
		}

		$active_classes = get_option( 'learndash_powerpack_active_classes', array() );
		if ( ! is_array( $active_classes ) ) {
			return false;
		}

		foreach ( self::POWERPACK_PROFILE_CONTROL_CLASSES as $class_name ) {
			if ( isset( $active_classes[ $class_name ] ) && 'active' === $active_classes[ $class_name ] ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether Uncanny Toolkit owns quiz-completion navigation.
	 *
	 * @return bool
	 */
	public function has_uncanny_next_step_controls() {
		if ( array_key_exists( 'uncanny_next_step_active', $this->environment ) ) {
			return (bool) $this->environment['uncanny_next_step_active'];
		}

		$active_classes = get_option( 'uncanny_toolkit_active_classes', array() );
		if ( ! is_array( $active_classes ) ) {
			return false;
		}

		return isset( $active_classes[ self::UNCANNY_NEXT_STEP_CLASS ] )
			|| in_array( self::UNCANNY_NEXT_STEP_CLASS, $active_classes, true );
	}

	/**
	 * Whether LMS Crafter's dedicated redirect product is active in this request.
	 * Its primary runtime always owns login/logout destinations, so Vital Addons
	 * must not register a second competing owner even when no custom rule exists.
	 *
	 * @return bool
	 */
	public function has_lmscrafter_login_logout_redirects() {
		if ( array_key_exists( 'lmscrafter_login_logout_redirects_active', $this->environment ) ) {
			return (bool) $this->environment['lmscrafter_login_logout_redirects_active'];
		}

		return defined( 'LMSC_RSUM_VERSION' );
	}

	/**
	 * Build a stable, plain-text compatibility report for admin UI consumers.
	 *
	 * Every row has the same keys and contains no HTML. A rendering layer must
	 * still escape values for its output context. Optional integrations appear
	 * only when detected unless the caller explicitly requests missing rows.
	 * Unverified versions remain advisory; they never disable unrelated modules.
	 *
	 * @param bool $include_missing_optional Include absent form-provider and WP 2FA rows.
	 * @return array<string,array{id:string,label:string,installed:bool,version:string,minimum:string,tested:string,status:string,severity:string,message:string,action:string,dependency:string}>
	 */
	public function environment_report( $include_missing_optional = false ) {
		$report = array(
			'wordpress' => $this->wordpress_report(),
			'php'       => $this->php_report(),
			'learndash' => $this->learndash_report(),
		);

		if ( $include_missing_optional || $this->is_gravity_forms_detected() ) {
			$report['gravityforms'] = $this->gravity_forms_report();
		}
		if ( $include_missing_optional || $this->is_elementor_forms_detected() ) {
			$report['elementor-forms'] = $this->elementor_forms_report();
		}
		if ( $include_missing_optional || $this->is_contact_form_7_detected() ) {
			$report['contact-form-7'] = $this->contact_form_7_report();
		}
		if ( $include_missing_optional || $this->has_wp_2fa() ) {
			$report['wp-2fa'] = $this->wp_2fa_report();
		}

		return $report;
	}

	/**
	 * Evaluate one module without allowing an unrelated integration to block it.
	 *
	 * @param ModuleDefinition $definition Module definition.
	 * @return array{available:bool,status:string,reason:string}
	 */
	public function evaluate( ModuleDefinition $definition ) {
		$new_owners = array(
			'completed-step-access'    => array( 'LearnDash_PowerPack_Allow_Access_To_Previously_Completed_Course' ),
			'bulk-course-access'       => array( 'LearnDash_PowerPack_Change_The_Price_Type_For_Open_Courses', 'LearnDash_PowerPack_Change_The_Price_Type_For_All_Courses' ),
			'access-mode-restrictions' => array( 'LearnDash_PowerPack_Hide_The_Open_Option_From_Course_Access_Settings' ),
			'propanel-email-sender'    => array( 'LearnDash_PowerPack_Outgoing_Email_Address_Of_Propanel_Emails' ),
		);
		if ( isset( $new_owners[ $definition->id() ] ) ) {
			$active = get_option( 'learndash_powerpack_active_classes', array() );
			foreach ( $new_owners[ $definition->id() ] as $owner ) {
				if ( is_array( $active ) && isset( $active[ $owner ] ) && 'active' === $active[ $owner ] ) {
					return array(
						'available' => false,
						'status'    => 'conflict',
						'reason'    => __( 'PowerPack’s overlapping module is active. Disable that PowerPack module before enabling this Vital Addons control; other modules remain available.', 'vital-addons-for-learndash' ),
					);
				}
			}
		}
		if ( ! $definition->is_implemented() ) {
			return array(
				'available' => false,
				'status'    => 'unavailable',
				'reason'    => __( 'This module is unavailable in this installation.', 'vital-addons-for-learndash' ),
			);
		}

		if ( 'autocomplete-on-visit' === $definition->id() && $this->has_powerpack_autocomplete_on_visit() ) {
			return array(
				'available' => false,
				'status'    => 'conflict',
				'reason'    => __( 'PowerPack’s Auto Complete Course Lessons and Topics module is active. Disable that module before enabling Vital Addons Autocomplete on Visit so only one plugin can write lesson or topic completion during a visit. Other Vital Addons modules remain available.', 'vital-addons-for-learndash' ),
			);
		}

		if ( 'autocomplete-on-visit' === $definition->id() && $this->has_uncanny_autocomplete_on_visit() ) {
			return array(
				'available' => false,
				'status'    => 'conflict',
				'reason'    => __( 'Uncanny Toolkit Pro’s Autocomplete Lessons & Topics module is active. Disable that module before enabling Vital Addons Autocomplete on Visit so only one plugin owns visit-time progress and Mark Complete output. Other Vital Addons modules remain available.', 'vital-addons-for-learndash' ),
			);
		}

		if ( 'autocomplete-after-quiz-grading' === $definition->id() && $this->has_uncanny_autocomplete_after_quiz_grading() ) {
			return array(
				'available' => false,
				'status'    => 'conflict',
				'reason'    => __( 'Uncanny Toolkit Pro’s quiz-grading autocomplete module is active. Disable that module before enabling Vital Addons Autocomplete After Quiz Grading so only one plugin owns post-grading progress. Other Vital Addons modules remain available.', 'vital-addons-for-learndash' ),
			);
		}

		if ( 'autocomplete-after-quiz-pass' === $definition->id() && $this->has_uncanny_autocomplete_after_quiz_pass() ) {
			return array(
				'available' => false,
				'status'    => 'conflict',
				'reason'    => __( 'Uncanny Toolkit Pro’s quiz-results autocomplete module is active. Disable that module before enabling Vital Addons Autocomplete After Quiz Pass so only one plugin owns finalized quiz-result progression. Other Vital Addons modules remain available.', 'vital-addons-for-learndash' ),
			);
		}

		if ( 'email-sandbox-mode' === $definition->id() && $this->has_uncanny_disable_emails() ) {
			return array(
				'available' => false,
				'status'    => 'conflict',
				'reason'    => __( 'Uncanny Toolkit’s Disable Emails module is active. Disable that module before enabling Vital Addons Email Sandbox so one product owns mail suppression, recovery exceptions, timers, and administrator delivery status. Other Vital Addons modules remain available.', 'vital-addons-for-learndash' ),
			);
		}

		if (
			'autocomplete-on-gravity-form-submission' === $definition->id()
			&& $this->has_gravity_forms()
			&& $this->has_uncanny_gravity_forms_autocomplete()
			&& ! $this->has_elementor_forms()
			&& ! $this->has_contact_form_7()
		) {
			return array(
				'available' => false,
				'status'    => 'conflict',
				'reason'    => __( 'Uncanny Toolkit Pro’s Gravity Forms autocomplete module is already active, and no other supported Vital Addons form provider is ready. Disable that Uncanny module to use Vital Addons’s Gravity Forms adapter, or activate Elementor Pro Forms or Contact Form 7. Other Vital Addons modules remain available.', 'vital-addons-for-learndash' ),
			);
		}

		if ( 'hide-course-price-info-bar' === $definition->id() && $this->has_powerpack_hide_course_price() ) {
			return array(
				'available' => false,
				'status'    => 'conflict',
				'reason'    => __( 'PowerPack’s Remove Price Section module is active. Disable that module before enabling Vital Addons Hide Course Price because PowerPack’s global front-end and wp-admin CSS would bypass Vital Addons’s queried-course isolation. Other Vital Addons modules remain available.', 'vital-addons-for-learndash' ),
			);
		}

		if ( 'unlimited-admin-quiz-attempts' === $definition->id() && $this->has_powerpack_admin_quiz_testing() ) {
			return array(
				'available' => false,
				'status'    => 'conflict',
				'reason'    => __( 'PowerPack’s Unlimited Quiz Attempts module is active. Disable that module before enabling Vital Addons Admin Quiz Testing because PowerPack authorizes the current viewer instead of LearnDash’s evaluated user, defeating learner-attempt isolation. Other Vital Addons modules remain available.', 'vital-addons-for-learndash' ),
			);
		}

		if ( 'front-end-login' === $definition->id() && $this->has_uncanny_frontend_login() ) {
			return array(
				'available' => false,
				'status'    => 'conflict',
				'reason'    => __( 'Uncanny Toolkit’s Front End Login module is active. Disable that module before enabling Vital Addons Front End Login so only one plugin owns login, password-reset, and wp-login.php redirects. Other Vital Addons modules remain available.', 'vital-addons-for-learndash' ),
			);
		}

		if ( 'menu-item-visibility' === $definition->id() && $this->has_uncanny_menu_item_visibility() ) {
			return array(
				'available' => false,
				'status'    => 'conflict',
				'reason'    => __( 'Uncanny Toolkit’s Menu Item Visibility module is active. Disable that module before enabling Vital Addons Menu Item Visibility so only one plugin filters the site header and navigation tree. Other Vital Addons modules remain available.', 'vital-addons-for-learndash' ),
			);
		}

		if ( 'login-logout-menu-links' === $definition->id() && $this->has_uncanny_login_logout_menu_links() ) {
			return array(
				'available' => false,
				'status'    => 'conflict',
				'reason'    => __( 'Uncanny Toolkit’s Log In/Log Out Links module is active. Disable that module before enabling Vital Addons Log In/Log Out Menu Links so only one plugin resolves authentication placeholders in the site header and navigation. Other Vital Addons modules remain available.', 'vital-addons-for-learndash' ),
			);
		}

		if ( 'login-logout-redirects' === $definition->id() && $this->has_lmscrafter_login_logout_redirects() ) {
			return array(
				'available' => false,
				'status'    => 'conflict',
				'reason'    => __( 'Login Logout Menu & Redirect is active. Disable that dedicated LMS Crafter plugin before enabling Vital Addons Login/Logout Redirects so only one product owns authentication destinations. Other Vital Addons modules remain available.', 'vital-addons-for-learndash' ),
			);
		}

		if ( 'login-logout-redirects' === $definition->id() && $this->has_uncanny_login_redirect() ) {
			return array(
				'available' => false,
				'status'    => 'conflict',
				'reason'    => __( 'Uncanny Toolkit’s Log In/Log Out Redirects module is active. Disable that module before enabling Vital Addons Login/Logout Redirects so only one plugin owns authentication destinations. Other Vital Addons modules remain available.', 'vital-addons-for-learndash' ),
			);
		}

		if ( 'redirect-non-enrolled-visitors' === $definition->id() && $this->has_uncanny_not_enrolled_redirect() ) {
			return array(
				'available' => false,
				'status'    => 'conflict',
				'reason'    => __( 'Uncanny Toolkit’s Not Enrolled Redirect module is active. Disable that module before enabling Vital Addons Not-Enrolled Redirect so only one plugin owns course-entry redirects and per-course destinations. Other Vital Addons modules remain available.', 'vital-addons-for-learndash' ),
			);
		}

		if ( 'focus-mode-controls' === $definition->id() && $this->has_powerpack_focus_mode_controls() ) {
			return array(
				'available' => false,
				'status'    => 'conflict',
				'reason'    => __( 'PowerPack has one or more overlapping Focus Mode modules active. Disable its Welcome Message, Lesson Section, Comments on Quiz, and Focus Mode Reply Title modules before enabling Vital Addons Focus Mode so only one plugin owns these hooks. Other Vital Addons modules remain available.', 'vital-addons-for-learndash' ),
			);
		}

		if ( 'progression-next-step-controls' === $definition->id() && $this->has_powerpack_next_step_controls() ) {
			return array(
				'available' => false,
				'status'    => 'conflict',
				'reason'    => __( 'PowerPack has one or more overlapping course-progression modules active. Disable its two Next Step Link modules, Lesson Quiz redirect, and Course Progression module before enabling Vital Addons Next-Step Controls so only one plugin owns navigation and progression. Other Vital Addons modules remain available.', 'vital-addons-for-learndash' ),
			);
		}

		if ( 'progression-next-step-controls' === $definition->id() && $this->has_uncanny_next_step_controls() ) {
			return array(
				'available' => false,
				'status'    => 'conflict',
				'reason'    => __( 'Uncanny Toolkit’s Quiz Completion Advances to Next Step module is active. Disable that module before enabling Vital Addons Next-Step Controls so only one plugin owns quiz-completion navigation. Other Vital Addons modules remain available.', 'vital-addons-for-learndash' ),
			);
		}

		if ( 'continue-after-failed-quiz' === $definition->id() && $this->has_powerpack_failed_quiz_continue() ) {
			return array(
				'available' => false,
				'status'    => 'conflict',
				'reason'    => __( 'PowerPack’s Quiz Continue Button module is active. Disable that module before enabling Vital Addons Continue After Failed Quiz so failed results keep truthful styling and browser events. Other Vital Addons modules remain available.', 'vital-addons-for-learndash' ),
			);
		}

		if ( 'assignment-essay-comment-controls' === $definition->id() && $this->has_powerpack_assignment_comment_controls() ) {
			return array(
				'available' => false,
				'status'    => 'conflict',
				'reason'    => __( 'PowerPack has an overlapping Assignment Comments or Assignment/Essay Dashboard module active. Disable both PowerPack comment modules before enabling Vital Addons Assignment & Essay Comments so only one plugin owns comment availability and Dashboard filtering. Other Vital Addons modules remain available.', 'vital-addons-for-learndash' ),
			);
		}

		if ( 'learndash-profile-controls' === $definition->id() && ( $this->has_uncanny_profile_controls() || $this->has_powerpack_profile_controls() ) ) {
			return array(
				'available' => false,
				'status'    => 'conflict',
				'reason'    => __( 'Uncanny Toolkit or PowerPack has an overlapping profile module active. Disable Uncanny’s Groups in User Profiles and PowerPack’s Hide Course Points and Elements modules before enabling FeaturePack Profile Controls so each profile section has one owner. Other Vital Addons modules remain available.', 'vital-addons-for-learndash' ),
			);
		}

		foreach ( $definition->dependencies() as $dependency ) {
			$dependency = sanitize_key( (string) $dependency );
			if ( 'propanel-email' === $dependency && ! ( $this->runtime_method_exists( '\\LearnDash_ProPanel_Reporting', 'email_users' ) || $this->runtime_method_exists( '\\LearnDash_ProPanel_Filtering', 'email_users' ) ) ) {
				return array(
					'available' => false,
					'status'    => 'unavailable',
					'reason'    => __( 'The supported LearnDash ProPanel reporting email API is not loaded. Other modules remain available. A different ProPanel email transport needs a separate adapter.', 'vital-addons-for-learndash' ),
				);
			}
			if ( 'learndash' === $dependency && ! $this->has_learndash() ) {
				return array(
					'available' => false,
					'status'    => 'unavailable',
					'reason'    => __( 'LearnDash is required for this module. Install and activate LearnDash; WordPress-only modules remain available.', 'vital-addons-for-learndash' ),
				);
			}

			if ( 'form-submissions' === $dependency && ! $this->has_form_submission_provider() ) {
				return array(
					'available' => false,
					'status'    => 'unavailable',
					'reason'    => __( 'This module requires Gravity Forms, Elementor Pro Forms, or Contact Form 7. Install and activate at least one supported form builder; other Vital Addons modules remain available.', 'vital-addons-for-learndash' ),
				);
			}

			if ( ! in_array( $dependency, array( 'learndash', 'form-submissions', 'propanel-email' ), true ) ) {
				return array(
					'available' => false,
					'status'    => 'unavailable',
					'reason'    => sprintf(
						/* translators: %s: unknown dependency identifier. */
						__( 'This module declares an unknown dependency (%s) and remains unavailable until that integration is registered.', 'vital-addons-for-learndash' ),
						$dependency
					),
				);
			}
		}

		return array(
			'available' => true,
			'status'    => 'available',
			'reason'    => '',
		);
	}

	/** @return array<string,mixed> */
	private function wordpress_report() {
		$version = $this->wordpress_version();
		if ( '' === $version ) {
			return $this->report_row(
				'WordPress',
				__( 'WordPress', 'vital-addons-for-learndash' ),
				true,
				'',
				self::WORDPRESS_MINIMUM,
				self::WORDPRESS_TESTED_LINE,
				'unknown',
				'warning',
				__( 'The active WordPress version could not be determined.', 'vital-addons-for-learndash' ),
				__( 'Check the WordPress version in Tools → Site Health before enabling modules.', 'vital-addons-for-learndash' ),
				'WordPress'
			);
		}

		if ( version_compare( $version, self::WORDPRESS_MINIMUM, '<' ) ) {
			return $this->report_row(
				'WordPress',
				__( 'WordPress', 'vital-addons-for-learndash' ),
				true,
				$version,
				self::WORDPRESS_MINIMUM,
				self::WORDPRESS_TESTED_LINE,
				'unsupported',
				'error',
				sprintf(
					/* translators: 1: Detected WordPress version, 2: Minimum supported WordPress version. */
					__( 'WordPress %1$s is below Vital Addons’s declared minimum of %2$s.', 'vital-addons-for-learndash' ),
					$version,
					self::WORDPRESS_MINIMUM
				),
				sprintf(
					/* translators: %s: Minimum supported WordPress version. */
					__( 'Update WordPress to %s or later before enabling Vital Addons.', 'vital-addons-for-learndash' ),
					self::WORDPRESS_MINIMUM
				),
				'WordPress'
			);
		}

		if ( $this->version_line( $version ) === self::WORDPRESS_TESTED_LINE ) {
			return $this->report_row(
				'WordPress',
				__( 'WordPress', 'vital-addons-for-learndash' ),
				true,
				$version,
				self::WORDPRESS_MINIMUM,
				self::WORDPRESS_TESTED_LINE,
				'tested',
				'ok',
				sprintf(
					/* translators: %s: Detected WordPress version. */
					__( 'WordPress %s matches the verified compatibility version.', 'vital-addons-for-learndash' ),
					$version
				),
				'',
				'WordPress'
			);
		}

		$newer = version_compare( $version, self::WORDPRESS_TESTED_LINE, '>' );
		return $this->report_row(
			'WordPress',
			__( 'WordPress', 'vital-addons-for-learndash' ),
			true,
			$version,
			self::WORDPRESS_MINIMUM,
			self::WORDPRESS_TESTED_LINE,
			$newer ? 'newer-untested' : 'supported-unverified',
			'warning',
			sprintf(
				/* translators: 1: Detected WordPress version, 2: Locally tested WordPress version line. */
				__( 'WordPress %1$s meets the minimum requirement. Compatibility was verified with WordPress %2$s.', 'vital-addons-for-learndash' ),
				$version,
				self::WORDPRESS_TESTED_LINE
			),
			__( 'Check your enabled modules on staging when using a different WordPress version.', 'vital-addons-for-learndash' ),
			'WordPress'
		);
	}

	/** @return array<string,mixed> */
	private function php_report() {
		$version = $this->php_version();
		$tested  = implode( ', ', self::PHP_TESTED_LINES );
		if ( '' === $version ) {
			return $this->report_row(
				'php',
				'PHP',
				true,
				'',
				self::PHP_MINIMUM,
				$tested,
				'unknown',
				'warning',
				__( 'The active PHP version could not be determined.', 'vital-addons-for-learndash' ),
				__( 'Check the PHP version in Tools → Site Health or ask your hosting provider.', 'vital-addons-for-learndash' ),
				'php'
			);
		}

		if ( version_compare( $version, self::PHP_MINIMUM, '<' ) ) {
			return $this->report_row(
				'php',
				'PHP',
				true,
				$version,
				self::PHP_MINIMUM,
				$tested,
				'unsupported',
				'error',
				sprintf(
					/* translators: 1: Detected PHP version, 2: Minimum supported PHP version. */
					__( 'PHP %1$s is below Vital Addons’s declared minimum of %2$s.', 'vital-addons-for-learndash' ),
					$version,
					self::PHP_MINIMUM
				),
				sprintf(
					/* translators: %s: Minimum supported PHP version. */
					__( 'Update PHP to %s or later before enabling Vital Addons.', 'vital-addons-for-learndash' ),
					self::PHP_MINIMUM
				),
				'php'
			);
		}

		$learndash_version = $this->has_learndash() ? $this->learndash_version() : '';
		if (
			self::LEARNDASH_TESTED_VERSION === $learndash_version
			&& version_compare( $version, self::PHP_IMPLICIT_NULLABLE_DEPRECATION, '>=' )
			&& version_compare( $this->version_line( $version ), self::PHP_TESTED_MAXIMUM, '<=' )
		) {
			return $this->report_row(
				'php',
				'PHP',
				true,
				$version,
				self::PHP_MINIMUM,
				$tested,
				'supported-unverified',
				'warning',
				sprintf(
					/* translators: 1: Detected PHP version, 2: Detected LearnDash version. */
					__( 'LearnDash %2$s can show deprecation notices when WordPress loads on PHP %1$s.', 'vital-addons-for-learndash' ),
					$version,
					$learndash_version
				),
				__( 'Use PHP 8.1 or 8.2 with this LearnDash release, or update LearnDash to a version compatible with your PHP version.', 'vital-addons-for-learndash' ),
				'php'
			);
		}

		if ( in_array( $this->version_line( $version ), self::PHP_TESTED_LINES, true ) ) {
			return $this->report_row(
				'php',
				'PHP',
				true,
				$version,
				self::PHP_MINIMUM,
				$tested,
				'tested',
				'ok',
				sprintf(
					/* translators: %s: Detected PHP version. */
					__( 'PHP %s has passed Vital Addons’s core compatibility checks.', 'vital-addons-for-learndash' ),
					$version
				),
				__( 'Also confirm that your LearnDash, theme and other plugins support this PHP version.', 'vital-addons-for-learndash' ),
				'php'
			);
		}

		$newer = version_compare( $version, self::PHP_TESTED_MAXIMUM, '>' );
		return $this->report_row(
			'php',
			'PHP',
			true,
			$version,
			self::PHP_MINIMUM,
			$tested,
			$newer ? 'newer-untested' : 'supported-unverified',
			'warning',
			sprintf(
				/* translators: %s: Detected PHP version. */
				__( 'PHP %s meets the minimum requirement; compatibility with this version has not been verified.', 'vital-addons-for-learndash' ),
				$version
			),
			__( 'Check your enabled modules on staging before using this PHP version for learners.', 'vital-addons-for-learndash' ),
			'php'
		);
	}

	/** @return array<string,mixed> */
	private function learndash_report() {
		if ( ! $this->has_learndash() ) {
			return $this->report_row(
				'learndash',
				'LearnDash',
				false,
				'',
				'',
				self::LEARNDASH_TESTED_VERSION,
				'missing',
				'warning',
				__( 'LearnDash is not active. LearnDash-dependent modules are unavailable; WordPress utilities remain usable.', 'vital-addons-for-learndash' ),
				__( 'Install and activate LearnDash to use course, navigation, quiz, profile, and certificate modules.', 'vital-addons-for-learndash' ),
				'learndash'
			);
		}

		$version = $this->learndash_version();
		if ( self::LEARNDASH_TESTED_VERSION === $version ) {
			return $this->report_row(
				'learndash',
				'LearnDash',
				true,
				$version,
				'',
				self::LEARNDASH_TESTED_VERSION,
				'tested',
				'ok',
				sprintf(
					/* translators: %s: Detected LearnDash version. */
					__( 'LearnDash %s matches the verified compatibility version.', 'vital-addons-for-learndash' ),
					$version
				),
				'',
				'learndash'
			);
		}

		return $this->report_row(
			'learndash',
			'LearnDash',
			true,
			$version,
			'',
			self::LEARNDASH_TESTED_VERSION,
			'' === $version ? 'unknown' : 'unverified',
			'warning',
			'' === $version
				? __( 'LearnDash is active, but its version could not be determined.', 'vital-addons-for-learndash' )
				: sprintf(
					/* translators: 1: Detected LearnDash version, 2: Locally tested LearnDash version. */
					__( 'LearnDash %1$s is active. Compatibility was verified with LearnDash %2$s.', 'vital-addons-for-learndash' ),
					$version,
					self::LEARNDASH_TESTED_VERSION
				),
			__( 'Check your enabled modules on staging when using a different LearnDash version.', 'vital-addons-for-learndash' ),
			'learndash'
		);
	}

	/** @return array<string,mixed> */
	private function gravity_forms_report() {
		if ( ! $this->is_gravity_forms_detected() ) {
			return $this->report_row(
				'gravityforms',
				'Gravity Forms',
				false,
				'',
				'2.5',
				'',
				'missing',
				'info',
				__( 'Gravity Forms is not active. Its Autocomplete After Form Submission adapter is unavailable.', 'vital-addons-for-learndash' ),
				__( 'Install Gravity Forms only if that adapter is required; Elementor Pro Forms or Contact Form 7 can satisfy the module dependency instead.', 'vital-addons-for-learndash' ),
				'gravityforms'
			);
		}

		$version = $this->gravity_forms_version();
		if ( ! $this->has_gravity_forms() ) {
			$unsupported = '' !== $version && version_compare( $version, '2.5', '<' );
			return $this->report_row(
				'gravityforms',
				'Gravity Forms',
				true,
				$version,
				'2.5',
				'',
				$unsupported ? 'unsupported' : 'partial',
				$unsupported ? 'error' : 'warning',
				$unsupported
					? sprintf(
						/* translators: %s: Detected Gravity Forms version. */
						__( 'Gravity Forms %s is detected, but Vital Addons requires 2.5 or newer for its native per-form settings.', 'vital-addons-for-learndash' ),
						$version
					)
					: __( 'Gravity Forms is detected, but its version could not be verified. The form-completion adapter remains unavailable.', 'vital-addons-for-learndash' ),
				__( 'Update Gravity Forms or verify that version 2.5 or newer is fully loaded.', 'vital-addons-for-learndash' ),
				'gravityforms'
			);
		}

		if ( $this->has_uncanny_gravity_forms_autocomplete() ) {
			return $this->report_row(
				'gravityforms',
				'Gravity Forms',
				true,
				$version,
				'2.5',
				'',
				'conflict',
				'warning',
				__( 'Uncanny Toolkit Pro’s Gravity Forms autocomplete module already owns per-form completion and the accepted-submission progress hook.', 'vital-addons-for-learndash' ),
				__( 'Disable Uncanny’s Gravity Forms autocomplete module to use Vital Addons’s Gravity Forms adapter. Elementor Pro Forms and Contact Form 7 remain independently available.', 'vital-addons-for-learndash' ),
				'gravityforms'
			);
		}

		return $this->report_row(
			'gravityforms',
			'Gravity Forms',
			true,
			$version,
			'2.5',
			'',
			'' === $version ? 'unknown' : 'unverified',
			'warning',
			'' === $version
				? __( 'Gravity Forms is available, but its version could not be determined. Live form compatibility is unverified.', 'vital-addons-for-learndash' )
				: sprintf(
					/* translators: %s: Detected Gravity Forms version. */
					__( 'Gravity Forms %s is available. Live form compatibility is unverified.', 'vital-addons-for-learndash' ),
					$version
				),
			__( 'Confirm that a successful submission completes the intended lesson or topic on staging before enabling this for learners.', 'vital-addons-for-learndash' ),
			'gravityforms'
		);
	}

	/** @return array<string,mixed> */
	private function elementor_forms_report() {
		if ( ! $this->is_elementor_forms_detected() ) {
			return $this->report_row(
				'elementor-forms',
				'Elementor Pro Forms',
				false,
				'',
				'',
				'',
				'missing',
				'info',
				__( 'Elementor Pro Forms is not active. Its Autocomplete After Form Submission adapter is unavailable.', 'vital-addons-for-learndash' ),
				__( 'The free Elementor plugin does not include Forms. Install Elementor Pro only if this adapter is required.', 'vital-addons-for-learndash' ),
				'elementor-forms'
			);
		}

		$version = $this->elementor_forms_version();
		if ( ! $this->has_elementor_forms() ) {
			return $this->report_row(
				'elementor-forms',
				'Elementor Pro Forms',
				true,
				$version,
				'',
				'',
				'partial',
				'warning',
				__( 'Elementor Pro is detected, but the classic Forms action APIs required by Vital Addons are not fully loaded.', 'vital-addons-for-learndash' ),
				__( 'Confirm the classic Pro Form widget is available. Elementor Atomic Forms are not supported.', 'vital-addons-for-learndash' ),
				'elementor-forms'
			);
		}

		return $this->report_row(
			'elementor-forms',
			'Elementor Pro Forms',
			true,
			$version,
			'',
			'',
			'' === $version ? 'unknown' : 'unverified',
			'warning',
			'' === $version
				? __( 'Elementor Pro classic Forms is available, but its version could not be determined. Compatibility with this installation is unverified.', 'vital-addons-for-learndash' )
				: sprintf(
					/* translators: %s: Detected Elementor Pro version. */
					__( 'Elementor Pro %s classic Forms is available. Compatibility with this exact version and form configuration is unverified.', 'vital-addons-for-learndash' ),
					$version
				),
			__( 'Check your selected forms and their submission actions on staging, including validation failures and forms in popups or templates.', 'vital-addons-for-learndash' ),
			'elementor-forms'
		);
	}

	/** @return array<string,mixed> */
	private function contact_form_7_report() {
		if ( ! $this->is_contact_form_7_detected() ) {
			return $this->report_row(
				'contact-form-7',
				'Contact Form 7',
				false,
				'',
				'',
				'',
				'missing',
				'info',
				__( 'Contact Form 7 is not active. Its Autocomplete After Form Submission adapter is unavailable.', 'vital-addons-for-learndash' ),
				__( 'Install Contact Form 7 only if that adapter is required; another supported form builder can satisfy the module dependency.', 'vital-addons-for-learndash' ),
				'contact-form-7'
			);
		}

		$version = $this->contact_form_7_version();
		if ( ! $this->has_contact_form_7() ) {
			return $this->report_row(
				'contact-form-7',
				'Contact Form 7',
				true,
				$version,
				'',
				'',
				'partial',
				'warning',
				__( 'Contact Form 7 is detected, but one or more submission, form-setting, or REST identity APIs required by Vital Addons are unavailable.', 'vital-addons-for-learndash' ),
				__( 'Update Contact Form 7 and confirm its form and submission APIs load before enabling this adapter.', 'vital-addons-for-learndash' ),
				'contact-form-7'
			);
		}

		return $this->report_row(
			'contact-form-7',
			'Contact Form 7',
			true,
			$version,
			'',
			'',
			'' === $version ? 'unknown' : 'unverified',
			'warning',
			'' === $version
				? __( 'Contact Form 7 is available, but its version could not be determined. Compatibility with this installation is unverified.', 'vital-addons-for-learndash' )
				: sprintf(
					/* translators: %s: Detected Contact Form 7 version. */
					__( 'Contact Form 7 %s is available. Compatibility with this exact version and form configuration is unverified.', 'vital-addons-for-learndash' ),
					$version
				),
			__( 'Check successful submissions, validation failures and email delivery on your selected forms before enabling completion for learners.', 'vital-addons-for-learndash' ),
			'contact-form-7'
		);
	}

	/** @return array<string,mixed> */
	private function wp_2fa_report() {
		if ( ! $this->has_wp_2fa() ) {
			return $this->report_row(
				'wp-2fa',
				'WP 2FA',
				false,
				'',
				'',
				'',
				'missing',
				'info',
				__( 'WP 2FA is not active. Front End Login continues without a second-factor integration.', 'vital-addons-for-learndash' ),
				__( 'Install and configure WP 2FA if you need its supported Native two-factor login flow.', 'vital-addons-for-learndash' ),
				'wp-2fa'
			);
		}

		$version = $this->wp_2fa_version();
		if ( ! $this->wp_2fa_login_ready() ) {
			return $this->report_row(
				'wp-2fa',
				'WP 2FA',
				true,
				$version,
				'',
				'',
				'partial',
				'warning',
				__( 'WP 2FA is detected, but its login integration class is unavailable.', 'vital-addons-for-learndash' ),
				__( 'Confirm WP 2FA loads correctly before using it with Front End Login.', 'vital-addons-for-learndash' ),
				'wp-2fa'
			);
		}

		return $this->report_row(
			'wp-2fa',
			'WP 2FA',
			true,
			$version,
			'',
			'',
			'' === $version ? 'unknown' : 'unverified',
			'warning',
			'' === $version
				? __( 'WP 2FA’s login integration is available, but its version could not be determined. Compatibility with this installation is unverified.', 'vital-addons-for-learndash' )
				: sprintf(
					/* translators: %s: Detected WP 2FA version. */
					__( 'WP 2FA %s is active. Compatibility with this exact version and security policy is unverified.', 'vital-addons-for-learndash' ),
					$version
				),
			__( 'Check login, recovery codes and login destinations with your WP 2FA policy before enabling this for learners.', 'vital-addons-for-learndash' ),
			'wp-2fa'
		);
	}

	/**
	 * Test Uncanny's authoritative active-class option for one exact owner.
	 *
	 * Older installations can store Pro classes without the namespace separator;
	 * Uncanny's own bootloader restores that separator before instantiation. Both
	 * persisted shapes therefore represent the same active runtime owner.
	 *
	 * @param string $class_name Exact namespaced Uncanny class.
	 * @return bool
	 */
	private function has_uncanny_active_class( $class_name ) {
		$active_classes = get_option( 'uncanny_toolkit_active_classes', array() );
		if ( ! is_array( $active_classes ) ) {
			return false;
		}

		$aliases = array_unique(
			array(
				(string) $class_name,
				str_replace( '\\', '', (string) $class_name ),
			)
		);
		foreach ( $aliases as $alias ) {
			if ( isset( $active_classes[ $alias ] ) || in_array( $alias, $active_classes, true ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @param string $id Stable row ID.
	 * @param string $label Human label.
	 * @param bool   $installed Whether the dependency is present.
	 * @param string $version Detected version.
	 * @param string $minimum Declared minimum.
	 * @param string $tested Recorded tested version or lines.
	 * @param string $status Stable status identifier.
	 * @param string $severity Stable severity identifier.
	 * @param string $message Plain-text finding.
	 * @param string $action Plain-text next action.
	 * @param string $dependency Dependency identifier.
	 * @return array<string,mixed>
	 */
	private function report_row( $id, $label, $installed, $version, $minimum, $tested, $status, $severity, $message, $action, $dependency ) {
		return array(
			'id'         => sanitize_key( $id ),
			'label'      => $this->plain_text( $label ),
			'installed'  => (bool) $installed,
			'version'    => $this->safe_version( $version ),
			'minimum'    => $this->safe_version( $minimum ),
			'tested'     => $this->plain_text( $tested ),
			'status'     => sanitize_key( $status ),
			'severity'   => sanitize_key( $severity ),
			'message'    => $this->plain_text( $message ),
			'action'     => $this->plain_text( $action ),
			'dependency' => sanitize_key( $dependency ),
		);
	}

	/** @return string */
	private function wordpress_version() {
		if ( array_key_exists( 'wordpress_version', $this->environment ) ) {
			return $this->safe_version( $this->environment['wordpress_version'] );
		}

		global $wp_version;
		if ( isset( $wp_version ) ) {
			return $this->safe_version( $wp_version );
		}

		return function_exists( 'get_bloginfo' ) ? $this->safe_version( get_bloginfo( 'version' ) ) : '';
	}

	/** @return string */
	private function php_version() {
		return array_key_exists( 'php_version', $this->environment )
			? $this->safe_version( $this->environment['php_version'] )
			: $this->safe_version( PHP_VERSION );
	}

	/** @param mixed $version Version-like value. @return string */
	private function safe_version( $version ) {
		$version = trim( wp_strip_all_tags( (string) $version ) );
		return preg_match( '/\A\d+(?:\.\d+){0,3}(?:[-+][0-9A-Za-z.-]+)?\z/', $version ) ? $version : '';
	}

	/** @param string $version Normalized version. @return string */
	private function version_line( $version ) {
		$parts = explode( '.', $this->safe_version( $version ) );
		return count( $parts ) >= 2 ? $parts[0] . '.' . $parts[1] : '';
	}

	/** @param string $class_name Runtime dependency class. @return bool */
	private function runtime_class_exists( $class_name ) {
		return class_exists( $class_name );
	}

	/**
	 * @param object|string $class_or_object Runtime dependency class or object.
	 * @param string        $method Runtime method name.
	 * @return bool
	 */
	private function runtime_method_exists( $class_or_object, $method ) {
		return method_exists( $class_or_object, $method );
	}

	/** @param mixed $text Text value. @return string */
	private function plain_text( $text ) {
		$text = trim( wp_strip_all_tags( (string) $text ) );
		$text = preg_replace( '/[\x00-\x1F\x7F]+/', ' ', $text );
		return is_string( $text ) ? trim( preg_replace( '/\s+/', ' ', $text ) ) : '';
	}
}
