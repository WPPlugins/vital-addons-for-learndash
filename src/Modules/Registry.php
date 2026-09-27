<?php
/**
 * Explicit registry for the approved Free modules.
 *
 * @package LMSCrafter\FeaturePack
 */

namespace LMSCrafter\FeaturePack\Modules;

use LMSCrafter\FeaturePack\Modules\Course\CourseCompletionMessage;
use LMSCrafter\FeaturePack\Modules\Course\CompletedStepAccess;
use LMSCrafter\FeaturePack\Modules\Course\BulkCourseAccess;
use LMSCrafter\FeaturePack\Modules\Course\AccessModeRestrictions;
use LMSCrafter\FeaturePack\Modules\WordPress\ProPanelEmailSender;
use LMSCrafter\FeaturePack\Modules\Course\CourseButtonLabels;
use LMSCrafter\FeaturePack\Modules\Course\CoursePointsDecimalPlaces;
use LMSCrafter\FeaturePack\Modules\Course\CourseStepsNavigationMenus;
use LMSCrafter\FeaturePack\Modules\Course\CourseTaxonomyArchives;
use LMSCrafter\FeaturePack\Modules\Course\DisableBlockEditor;
use LMSCrafter\FeaturePack\Modules\Course\DisableVideoAutoplayMobile;
use LMSCrafter\FeaturePack\Modules\Course\EmptyCourseListMessage;
use LMSCrafter\FeaturePack\Modules\Course\HideCoursePrice;
use LMSCrafter\FeaturePack\Modules\Course\NotEnrolledRedirect;
use LMSCrafter\FeaturePack\Modules\Course\PrerequisiteMessageCta;
use LMSCrafter\FeaturePack\Modules\Course\SampleLessonControls;
use LMSCrafter\FeaturePack\Modules\Navigation\AutocompleteAfterQuizGrading;
use LMSCrafter\FeaturePack\Modules\Navigation\AutocompleteAfterFormSubmission;
use LMSCrafter\FeaturePack\Modules\Navigation\AutocompleteAfterQuizPass;
use LMSCrafter\FeaturePack\Modules\Navigation\AutocompleteOnVisit;
use LMSCrafter\FeaturePack\Modules\Navigation\FocusModeControls;
use LMSCrafter\FeaturePack\Modules\Navigation\LearnDashBreadcrumbs;
use LMSCrafter\FeaturePack\Modules\Navigation\ProgressionNextStepControls;
use LMSCrafter\FeaturePack\Modules\Navigation\ResumeLearning;
use LMSCrafter\FeaturePack\Modules\Quiz\AdminQuizTesting;
use LMSCrafter\FeaturePack\Modules\Quiz\AssignmentEssayComments;
use LMSCrafter\FeaturePack\Modules\Quiz\CertificateControls;
use LMSCrafter\FeaturePack\Modules\Quiz\ContinueAfterFailedQuiz;
use LMSCrafter\FeaturePack\Modules\Quiz\ProfileControls;
use LMSCrafter\FeaturePack\Modules\WordPress\LoginLogoutRedirects;
use LMSCrafter\FeaturePack\Modules\WordPress\FrontEndLogin;
use LMSCrafter\FeaturePack\Modules\WordPress\HideAdminBar;
use LMSCrafter\FeaturePack\Modules\WordPress\MenuItemVisibility;
use LMSCrafter\FeaturePack\Modules\WordPress\LoginLogoutMenuLinks;
use LMSCrafter\FeaturePack\Modules\WordPress\LoginStateContent;
use LMSCrafter\FeaturePack\Modules\WordPress\EmailSandbox;

defined( 'ABSPATH' ) || exit;

final class Registry {
	/** @var ModuleDefinition[]|null */
	private $definitions;

	/**
	 * Get all module definitions in the approved product order.
	 *
	 * @return ModuleDefinition[]
	 */
	public function all() {
		if ( null !== $this->definitions ) {
			return $this->definitions;
		}

		$course_label     = __( 'Course appearance & administration', 'vital-addons-for-learndash' );
		$navigation_label = __( 'Learning automation & navigation', 'vital-addons-for-learndash' );
		$learner_label    = __( 'Quiz, certificates & profiles', 'vital-addons-for-learndash' );
		$wordpress_label  = __( 'Login & WordPress utilities', 'vital-addons-for-learndash' );

		$raw = array(
			array(
				'id'                => 'completed-step-access',
				'title'             => __( 'Completed-Step Access', 'vital-addons-for-learndash' ),
				'description'       => __( 'Let learners review completed lessons and topics after a witnessed course expiry.', 'vital-addons-for-learndash' ),
				'category'          => 'course',
				'category_label'    => $course_label,
				'class'             => CompletedStepAccess::class,
				'implemented'       => true,
				'dependencies'      => array( 'learndash' ),
				'risk'              => 'high',
				'setup_requirement' => 'any',
				'settings'          => CompletedStepAccess::settings_schema(),
				'docs'              => __( 'Select course IDs explicitly. Only native expiries observed while this module and the selected-course rule are enabled create review permission. Historical progress alone never grants access. A logged-in learner may revisit a published completed lesson or topic in its exact course on a normal GET page, but cannot open unfinished steps or quiz attempts. LearnDash prerequisites and release rules still apply. Manual course-access changes and group membership changes revoke retained review permissions. Changing this module’s settings or deactivating Vital Addons invalidates existing review grants. Do not enable LearnDash’s delete-progress-on-expiry option for review courses. Enabling this module does not reenroll anyone or modify completion records.', 'vital-addons-for-learndash' ),
			),
			array(
				'id'             => 'bulk-course-access',
				'title'          => __( 'Bulk Course Access', 'vital-addons-for-learndash' ),
				'description'    => __( 'Preview and convert selected Open courses to Closed, with safe rollback.', 'vital-addons-for-learndash' ),
				'category'       => 'course',
				'category_label' => $course_label,
				'class'          => BulkCourseAccess::class,
				'implemented'    => true,
				'dependencies'   => array( 'learndash' ),
				'risk'           => 'high',
				'settings'       => array(),
				'docs'           => __( 'Enable and save, then open Settings. Enter up to 100 published Open course IDs, inspect the preview, confirm, and apply batches of 10. No courses change on activation, preview, or ordinary page visits. Each administrator retains one site-specific operation journal until explicitly cleared. Rollback restores the original access-mode values only when they still match this operation’s result; changed or deleted courses are skipped. InnoDB metadata tables are required. Bulk actions take effect immediately, independently of the page Save/Undo controls. Clearing history permanently removes this operation’s rollback capability. Purge external page caches after changes. Third-party code that rewrites course settings independently is outside Vital Addons’s transaction coordination.', 'vital-addons-for-learndash' ),
			),
			array(
				'id'             => 'access-mode-restrictions',
				'title'          => __( 'Access Mode Restrictions', 'vital-addons-for-learndash' ),
				'description'    => __( 'Control which access modes non-administrator course editors may choose.', 'vital-addons-for-learndash' ),
				'category'       => 'course',
				'category_label' => $course_label,
				'class'          => AccessModeRestrictions::class,
				'implemented'    => true,
				'dependencies'   => array( 'learndash' ),
				'risk'           => 'high',
				'settings'       => AccessModeRestrictions::settings_schema(),
				'docs'           => __( 'By default, non-administrator editors cannot newly choose Open. Choose the allowed modes in Settings. Existing courses are never converted by enabling the module; an existing restricted value remains visible so unrelated edits can retain it. WordPress metadata add/update/delete guards prevent disallowed changes through classic editing, REST and integrations acting as those editors. Administrators, super administrators and trusted background processes without a logged-in user retain control. This is a course-editor policy, not a restriction on trusted PHP code or direct database access. Rejected native saves may show the original value after reloading; other submitted course settings in the same rejected metadata record are not saved.', 'vital-addons-for-learndash' ),
			),
			array(
				'id'                => 'propanel-email-sender',
				'title'             => __( 'ProPanel Email Sender', 'vital-addons-for-learndash' ),
				'description'       => __( 'Set the sender and reply address for supported ProPanel learner emails.', 'vital-addons-for-learndash' ),
				'category'          => 'wordpress',
				'category_label'    => $wordpress_label,
				'class'             => ProPanelEmailSender::class,
				'implemented'       => true,
				'dependencies'      => array( 'learndash', 'propanel-email' ),
				'risk'              => 'medium',
				'setup_requirement' => 'any',
				'settings'          => ProPanelEmailSender::settings_schema(),
				'docs'              => __( 'Supports the ld_propanel_email_users_args hook exposed by LearnDash’s included reporting/ProPanel email implementation. Configure a valid From email, optional From name and optional Reply-To. Blank or invalid addresses preserve their native headers. Recipients, Bcc, content type, attachments and message content remain unchanged; other WordPress mail is untouched. This is not an SMTP service and does not authenticate your sending domain. SMTP plugins may override From. ProPanel versions using a different email transport are not supported. Email Sandbox still blocks delivery when enabled.', 'vital-addons-for-learndash' ),
			),
			array(
				'id'             => 'autocomplete-on-visit',
				'title'          => __( 'Autocomplete on Visit', 'vital-addons-for-learndash' ),
				'description'    => __( 'Complete an eligible lesson or topic when an enrolled learner visits it.', 'vital-addons-for-learndash' ),
				'category'       => 'navigation',
				'category_label' => $navigation_label,
				'class'          => AutocompleteOnVisit::class,
				'implemented'    => true,
				'dependencies'   => array( 'learndash' ),
				'risk'           => 'high',
				'docs'           => __( 'On a real front-end lesson or topic visit, Vital Addons asks LearnDash to complete that exact published course step for the current logged-in learner. LearnDash access, progression, quiz, assignment, timer, video, and external-step rules still apply. If LearnDash refuses completion, its native controls remain available. Use the Vital Addons panel on an individual lesson or topic to inherit, force-enable, or disable this behavior for that step. When PowerPack or Uncanny Toolkit Pro’s overlapping visit-time autocomplete module is active, Vital Addons reports a conflict and registers no competing progress or Mark Complete hooks.', 'vital-addons-for-learndash' ),
				'settings'       => array(
					'autocomplete_lessons' => array(
						'type'        => 'boolean',
						'label'       => __( 'Autocomplete lessons', 'vital-addons-for-learndash' ),
						'description' => __( 'Use automatic completion by default on eligible lesson visits.', 'vital-addons-for-learndash' ),
						'default'     => true,
					),
					'autocomplete_topics'  => array(
						'type'        => 'boolean',
						'label'       => __( 'Autocomplete topics', 'vital-addons-for-learndash' ),
						'description' => __( 'Use automatic completion by default on eligible topic visits.', 'vital-addons-for-learndash' ),
						'default'     => true,
					),
				),
			),
			array(
				'id'             => 'autocomplete-after-quiz-grading',
				'title'          => __( 'Autocomplete After Quiz Grading', 'vital-addons-for-learndash' ),
				'description'    => __( 'Ensure a passing manually graded quiz leaves its parent lesson or topic complete.', 'vital-addons-for-learndash' ),
				'category'       => 'navigation',
				'category_label' => $navigation_label,
				'class'          => AutocompleteAfterQuizGrading::class,
				'implemented'    => true,
				'dependencies'   => array( 'learndash' ),
				'risk'           => 'high',
				'docs'           => __( 'LearnDash 5.1.9 already completes eligible parents in its standard essay-grading flow. Vital Addons adds a guarded consistency fallback for compatible grading paths that finish the stored attempt without completing its parent. It binds the exact learner, ProQuiz ID, attempt time, question and essay; requires every manual item to be graded and the recalculated result to pass; validates the published course graph, current access, and sibling quizzes; and exits without writing when LearnDash has already completed the parent. Repeat attempts and Shared Course Steps stay inside their own course context. If Uncanny Toolkit Pro’s overlapping quiz-grading module is active, Vital Addons reports a conflict and registers no second progress writer.', 'vital-addons-for-learndash' ),
				'settings'       => array(),
			),
			array(
				'id'             => 'autocomplete-on-gravity-form-submission',
				'title'          => __( 'Autocomplete After Form Submission', 'vital-addons-for-learndash' ),
				'description'    => __( 'Complete the current lesson or topic after a supported form submission is accepted.', 'vital-addons-for-learndash' ),
				'category'       => 'navigation',
				'category_label' => $navigation_label,
				'class'          => AutocompleteAfterFormSubmission::class,
				'implemented'    => true,
				'dependencies'   => array( 'learndash', 'form-submissions' ),
				'risk'           => 'high',
				'docs'           => __( 'Supports Gravity Forms 2.5+, Elementor Pro’s classic Form widget, and Contact Form 7 through each builder’s native per-form controls. Elementor Atomic Forms are not supported yet. When an enabled form renders on a published lesson or topic in its exact course, Vital Addons adds signed learner, step, course, provider, and form context and hides that step’s Mark Complete button. Progress changes only after an accepted, validated submission by a logged-in learner with current course access; validation failures, spam, forged context, and already-complete retries do nothing. Gravity Forms and Elementor acceptance is not proof of email delivery. Contact Form 7 waits for its mail-sent state: intentional skip-mail submissions may be accepted, while Demo Mode is always rejected. If Uncanny Toolkit Pro owns Gravity Forms autocomplete, Vital Addons disables only its Gravity Forms adapter; ready Elementor or Contact Form 7 adapters remain available.', 'vital-addons-for-learndash' ),
				'settings'       => array(),
			),
			array(
				'id'             => 'autocomplete-after-quiz-pass',
				'title'          => __( 'Autocomplete After Quiz Pass', 'vital-addons-for-learndash' ),
				'description'    => __( 'Ensure an eligible parent lesson or topic is complete when a learner passes its quiz.', 'vital-addons-for-learndash' ),
				'category'       => 'navigation',
				'category_label' => $navigation_label,
				'class'          => AutocompleteAfterQuizPass::class,
				'implemented'    => true,
				'dependencies'   => array( 'learndash' ),
				'risk'           => 'high',
				'docs'           => __( 'Vital Addons runs after LearnDash stores a finalized passing quiz result and attempts native progression. LearnDash 5.1.9 already completes eligible parents in its standard quiz-results flow, so Vital Addons exits without writing on that verified path. If a compatible grading or result path leaves the parent incomplete, Vital Addons requires a real learner, published quiz and published parent in the exact published course structure, current access, canonical quiz completion, manual-grade finality, and every sibling quiz before using LearnDash’s non-forced completion API. If Uncanny Toolkit Pro’s overlapping quiz-results module is active, Vital Addons reports a conflict and registers no second progress writer.', 'vital-addons-for-learndash' ),
				'settings'       => array(),
			),
			array(
				'id'             => 'course-completion-message',
				'title'          => __( 'Completion Message', 'vital-addons-for-learndash' ),
				'description'    => __( 'Show a safe, configurable message after a learner completes a course.', 'vital-addons-for-learndash' ),
				'category'       => 'course',
				'category_label' => $course_label,
				'class'          => CourseCompletionMessage::class,
				'implemented'    => true,
				'dependencies'   => array( 'learndash' ),
				'risk'           => 'low',
				'docs'           => __( 'The message appears once after LearnDash’s course-status area only for the current learner on a published course with stored completed progress. Vital Addons reads progress without changing it. Safe post HTML is supported; scripts, unsafe URLs, and unsafe attributes are removed.', 'vital-addons-for-learndash' ),
				'settings'       => array(
					'message' => array(
						'type'        => 'safe_html',
						'label'       => __( 'Completion message', 'vital-addons-for-learndash' ),
						'description' => __( 'Basic formatting and links are allowed. Leave empty to preserve native LearnDash output.', 'vital-addons-for-learndash' ),
						'default'     => '',
						'required'    => true,
					),
				),
			),
			array(
				'id'                => 'course-button-labels',
				'title'             => __( 'Button Labels', 'vital-addons-for-learndash' ),
				'description'       => __( 'Rename closed-course, Stripe, and Course Grid actions without changing their layout.', 'vital-addons-for-learndash' ),
				'category'          => 'course',
				'category_label'    => $course_label,
				'class'             => CourseButtonLabels::class,
				'implemented'       => true,
				'dependencies'      => array( 'learndash' ),
				'risk'              => 'medium',
				'setup_requirement' => 'any',
				'docs'              => __( 'This is a text-only utility. Each label is independent, while LearnDash, Course Grid, BuddyBoss, or the active theme continues to own the button and card design. Closed-course text changes only one unambiguous linked CTA for a course with a custom button URL while preserving its markup and destination. Stripe changes only the Stripe Connect gateway button; Course Grid changes only course-card CTAs. Blank fields and ambiguous third-party button markup preserve native output.', 'vital-addons-for-learndash' ),
				'settings'          => array(
					'closed_course_label'      => array(
						'type'        => 'text',
						'label'       => __( 'Closed-course CTA label', 'vital-addons-for-learndash' ),
						'description' => __( 'Replaces the linked CTA text for closed courses that have a custom button URL.', 'vital-addons-for-learndash' ),
						'default'     => '',
					),
					'stripe_button_label'      => array(
						'type'        => 'text',
						'label'       => __( 'Stripe button label', 'vital-addons-for-learndash' ),
						'description' => __( 'Changes only LearnDash’s Stripe payment-gateway button.', 'vital-addons-for-learndash' ),
						'default'     => '',
					),
					'course_grid_button_label' => array(
						'type'        => 'text',
						'label'       => __( 'Course Grid CTA label', 'vital-addons-for-learndash' ),
						'description' => __( 'Changes CTA text on LearnDash Course Grid course cards; group cards are untouched.', 'vital-addons-for-learndash' ),
						'default'     => '',
					),
				),
			),
			array(
				'id'             => 'course-points-decimal-places',
				'title'          => __( 'Course Points Precision', 'vital-addons-for-learndash' ),
				'description'    => __( 'Show zero to four decimal places in native LearnDash course-point displays.', 'vital-addons-for-learndash' ),
				'category'       => 'course',
				'category_label' => $course_label,
				'class'          => CoursePointsDecimalPlaces::class,
				'implemented'    => true,
				'dependencies'   => array( 'learndash' ),
				'risk'           => 'low',
				'docs'           => __( 'Select a visual precision from zero through four. Vital Addons formats supported native LearnDash displays without changing LearnDash calculations, access decisions, quiz results, or saved point values.', 'vital-addons-for-learndash' ),
				'settings'       => array(
					'decimal_places' => array(
						'type'        => 'bounded_integer',
						'label'       => __( 'Decimal places', 'vital-addons-for-learndash' ),
						'description' => __( 'Controls visible precision only; LearnDash data remains unchanged.', 'vital-addons-for-learndash' ),
						'default'     => 2,
						'minimum'     => 0,
						'maximum'     => 4,
						'required'    => true,
						'options'     => array(
							0 => __( '0 — whole numbers', 'vital-addons-for-learndash' ),
							1 => __( '1 decimal place', 'vital-addons-for-learndash' ),
							2 => __( '2 decimal places', 'vital-addons-for-learndash' ),
							3 => __( '3 decimal places', 'vital-addons-for-learndash' ),
							4 => __( '4 decimal places', 'vital-addons-for-learndash' ),
						),
					),
				),
			),
			array(
				'id'                => 'disable-block-editor',
				'title'             => __( 'Classic Editor', 'vital-addons-for-learndash' ),
				'description'       => __( 'Choose which block-capable LearnDash content types should use the Classic Editor.', 'vital-addons-for-learndash' ),
				'category'          => 'course',
				'category_label'    => $course_label,
				'class'             => DisableBlockEditor::class,
				'implemented'       => true,
				'dependencies'      => array( 'learndash' ),
				'risk'              => 'low',
				'setup_requirement' => 'any',
				'docs'              => __( 'Select only the LearnDash authoring screens where you want WordPress’s Classic Editor. Unselected and unrelated post types keep their existing editor. Questions and certificates are omitted because current LearnDash already uses classic editing for them.', 'vital-addons-for-learndash' ),
				'settings'          => array(
					'courses'         => $this->boolean_field( __( 'Courses', 'vital-addons-for-learndash' ) ),
					'lessons'         => $this->boolean_field( __( 'Lessons', 'vital-addons-for-learndash' ) ),
					'topics'          => $this->boolean_field( __( 'Topics', 'vital-addons-for-learndash' ) ),
					'quizzes'         => $this->boolean_field( __( 'Quizzes', 'vital-addons-for-learndash' ) ),
					'groups'          => $this->boolean_field( __( 'Groups', 'vital-addons-for-learndash' ) ),
					'challenge_exams' => $this->boolean_field( __( 'Challenge Exams', 'vital-addons-for-learndash' ) ),
				),
			),
			array(
				'id'             => 'disable-video-autoplay-mobile',
				'title'          => __( 'Disable Mobile Autoplay', 'vital-addons-for-learndash' ),
				'description'    => __( 'Prevent LearnDash video-progression media from autoplaying on phones and touch-first devices.', 'vital-addons-for-learndash' ),
				'category'       => 'course',
				'category_label' => $course_label,
				'class'          => DisableVideoAutoplayMobile::class,
				'implemented'    => true,
				'dependencies'   => array( 'learndash' ),
				'risk'           => 'medium',
				'docs'           => __( 'This cache-safe guard applies only on LearnDash lesson and topic screens. It prevents native media and supported provider embeds from autoplaying on narrow or touch-first devices while leaving controls, progress tracking, completion behavior, and desktop autoplay unchanged.', 'vital-addons-for-learndash' ),
				'settings'       => array(),
			),
			array(
				'id'             => 'empty-course-list-message',
				'title'          => __( 'Empty Course Message', 'vital-addons-for-learndash' ),
				'description'    => __( 'Show a useful message when a LearnDash course list returns no results.', 'vital-addons-for-learndash' ),
				'category'       => 'course',
				'category_label' => $course_label,
				'class'          => EmptyCourseListMessage::class,
				'implemented'    => true,
				'dependencies'   => array( 'learndash' ),
				'risk'           => 'medium',
				'docs'           => __( 'When a real LearnDash [ld_course_list] shortcode or Course List block returns an empty course container, Vital Addons adds this message inside that container. Non-empty lists, lesson/topic/quiz/group lists, category controls, wrappers, pagination markup, and unrelated WordPress loops are preserved. Safe basic formatting and links are supported.', 'vital-addons-for-learndash' ),
				'settings'       => array(
					'message' => array(
						'type'        => 'safe_html',
						'label'       => __( 'Empty course message', 'vital-addons-for-learndash' ),
						'description' => __( 'Shown only when this individual LearnDash course list has no items. Basic formatting and links are allowed.', 'vital-addons-for-learndash' ),
						'default'     => __( 'No courses found.', 'vital-addons-for-learndash' ),
						'required'    => true,
					),
				),
			),
			array(
				'id'                => 'prerequisite-message-cta',
				'title'             => __( 'Prerequisite Message', 'vital-addons-for-learndash' ),
				'description'       => __( 'Customize prerequisite guidance without bypassing course access rules.', 'vital-addons-for-learndash' ),
				'category'          => 'course',
				'category_label'    => $course_label,
				'class'             => PrerequisiteMessageCta::class,
				'implemented'       => true,
				'dependencies'      => array( 'learndash' ),
				'risk'              => 'medium',
				'setup_requirement' => 'any',
				'docs'              => __( 'Optionally replace LearnDash’s locked-course guidance and/or add a CTA in LD30 Classic, LD30 Modern, and Legacy templates. ANY and ALL prerequisite rules keep their real meaning, and the default CTA links to the first unmet prerequisite course. A per-course same-site sales/help URL can be selected instead. Vital Addons never reruns or bypasses LearnDash access checks, never renders protected course content, and leaves unrelated alerts and the ordinary Modern requirements list untouched.', 'vital-addons-for-learndash' ),
				'settings'          => array(
					'message'                => array(
						'type'        => 'safe_html',
						'label'       => __( 'Guidance message', 'vital-addons-for-learndash' ),
						'description' => __( 'Optional replacement for the locked-course explanation. Vital Addons keeps the incomplete prerequisite course links below it.', 'vital-addons-for-learndash' ),
						'default'     => '',
					),
					'cta_label'              => array(
						'type'        => 'text',
						'label'       => __( 'CTA label', 'vital-addons-for-learndash' ),
						'description' => __( 'Optional button text. By default it links to the first incomplete prerequisite course.', 'vital-addons-for-learndash' ),
						'default'     => '',
					),
					'use_custom_destination' => array(
						'type'        => 'boolean',
						'label'       => __( 'Use a course-specific CTA destination', 'vital-addons-for-learndash' ),
						'description' => __( 'After saving, set a same-site sales or help page in the Vital Addons Prerequisite CTA panel on each course.', 'vital-addons-for-learndash' ),
						'default'     => false,
					),
				),
			),
			array(
				'id'             => 'course-steps-navigation-menus',
				'title'          => __( 'Course Steps in Menus', 'vital-addons-for-learndash' ),
				'description'    => __( 'Choose which LearnDash step types WordPress menu builders expose.', 'vital-addons-for-learndash' ),
				'category'       => 'course',
				'category_label' => $course_label,
				'class'          => CourseStepsNavigationMenus::class,
				'implemented'    => true,
				'dependencies'   => array( 'learndash' ),
				'risk'           => 'medium',
				'docs'           => __( 'Checked step types appear in Classic Menus, Customizer navigation, and named Navigation Link choices; unchecked types are removed from those type-specific builders while the module is enabled. Existing saved menu items and front-end LearnDash access rules are unchanged. Generic block-editor link search is a separate REST surface and may still find an unchecked type when LearnDash exposes it through REST. When Shared Course Steps is enabled or cannot be verified, Vital Addons hides all three type-specific choices because a generic menu URL cannot retain the correct course context.', 'vital-addons-for-learndash' ),
				'settings'       => array(
					'lessons' => array(
						'type'        => 'boolean',
						'label'       => __( 'Lessons', 'vital-addons-for-learndash' ),
						'description' => __( 'Show published LearnDash lessons in WordPress menu builders.', 'vital-addons-for-learndash' ),
						'default'     => true,
					),
					'topics'  => array(
						'type'        => 'boolean',
						'label'       => __( 'Topics', 'vital-addons-for-learndash' ),
						'description' => __( 'Show published LearnDash topics in WordPress menu builders.', 'vital-addons-for-learndash' ),
						'default'     => true,
					),
					'quizzes' => array(
						'type'        => 'boolean',
						'label'       => __( 'Quizzes', 'vital-addons-for-learndash' ),
						'description' => __( 'Show published LearnDash quizzes in WordPress menu builders.', 'vital-addons-for-learndash' ),
						'default'     => true,
					),
				),
			),
			array(
				'id'             => 'learndash-taxonomy-archives',
				'title'          => __( 'Taxonomy Archives', 'vital-addons-for-learndash' ),
				'description'    => __( 'Control public course, lesson, topic, and quiz category and tag archives safely.', 'vital-addons-for-learndash' ),
				'category'       => 'course',
				'category_label' => $course_label,
				'class'          => CourseTaxonomyArchives::class,
				'implemented'    => true,
				'dependencies'   => array( 'learndash' ),
				'risk'           => 'high',
				'docs'           => __( 'Control eight LearnDash archives independently without removing their editing interfaces. Existing permalink bases are preserved and routing changes trigger one rewrite refresh. Course archives expose only published courses; lesson, topic, and quiz archives additionally remove steps the current visitor cannot access, hide unreleased drip content, and retain an access-approved course context for Shared Course Steps links.', 'vital-addons-for-learndash' ),
				'settings'       => array(
					'course_category_mode' => array(
						'type'        => 'select',
						'section'     => __( 'Courses', 'vital-addons-for-learndash' ),
						'label'       => __( 'Course category archives', 'vital-addons-for-learndash' ),
						'description' => __( 'Enable exposes the registered LearnDash category archive; Disable closes its public route; Native leaves LearnDash unchanged.', 'vital-addons-for-learndash' ),
						'default'     => 'enabled',
						'options'     => array(
							'enabled'  => __( 'Enable public archives', 'vital-addons-for-learndash' ),
							'native'   => __( 'Use LearnDash behavior', 'vital-addons-for-learndash' ),
							'disabled' => __( 'Disable public archives', 'vital-addons-for-learndash' ),
						),
					),
					'course_tag_mode'      => array(
						'type'        => 'select',
						'section'     => __( 'Courses', 'vital-addons-for-learndash' ),
						'label'       => __( 'Course tag archives', 'vital-addons-for-learndash' ),
						'description' => __( 'Control the public course-tag URL independently from course categories.', 'vital-addons-for-learndash' ),
						'default'     => 'enabled',
						'options'     => array(
							'enabled'  => __( 'Enable public archives', 'vital-addons-for-learndash' ),
							'native'   => __( 'Use LearnDash behavior', 'vital-addons-for-learndash' ),
							'disabled' => __( 'Disable public archives', 'vital-addons-for-learndash' ),
						),
					),
					'lesson_category_mode' => array(
						'type'        => 'select',
						'section'     => __( 'Lessons', 'vital-addons-for-learndash' ),
						'label'       => __( 'Lesson category archives', 'vital-addons-for-learndash' ),
						'description' => __( 'Public results are limited to published lessons the current visitor may access.', 'vital-addons-for-learndash' ),
						'default'     => 'enabled',
						'options'     => array(
							'enabled'  => __( 'Enable public archives', 'vital-addons-for-learndash' ),
							'native'   => __( 'Use LearnDash behavior', 'vital-addons-for-learndash' ),
							'disabled' => __( 'Disable public archives', 'vital-addons-for-learndash' ),
						),
					),
					'lesson_tag_mode'      => array(
						'type'        => 'select',
						'section'     => __( 'Lessons', 'vital-addons-for-learndash' ),
						'label'       => __( 'Lesson tag archives', 'vital-addons-for-learndash' ),
						'description' => __( 'Control the access-aware public lesson-tag URL independently.', 'vital-addons-for-learndash' ),
						'default'     => 'enabled',
						'options'     => array(
							'enabled'  => __( 'Enable public archives', 'vital-addons-for-learndash' ),
							'native'   => __( 'Use LearnDash behavior', 'vital-addons-for-learndash' ),
							'disabled' => __( 'Disable public archives', 'vital-addons-for-learndash' ),
						),
					),
					'topic_category_mode'  => array(
						'type'        => 'select',
						'section'     => __( 'Topics', 'vital-addons-for-learndash' ),
						'label'       => __( 'Topic category archives', 'vital-addons-for-learndash' ),
						'description' => __( 'Public results are limited to published topics the current visitor may access.', 'vital-addons-for-learndash' ),
						'default'     => 'enabled',
						'options'     => array(
							'enabled'  => __( 'Enable public archives', 'vital-addons-for-learndash' ),
							'native'   => __( 'Use LearnDash behavior', 'vital-addons-for-learndash' ),
							'disabled' => __( 'Disable public archives', 'vital-addons-for-learndash' ),
						),
					),
					'topic_tag_mode'       => array(
						'type'        => 'select',
						'section'     => __( 'Topics', 'vital-addons-for-learndash' ),
						'label'       => __( 'Topic tag archives', 'vital-addons-for-learndash' ),
						'description' => __( 'Control the access-aware public topic-tag URL independently.', 'vital-addons-for-learndash' ),
						'default'     => 'enabled',
						'options'     => array(
							'enabled'  => __( 'Enable public archives', 'vital-addons-for-learndash' ),
							'native'   => __( 'Use LearnDash behavior', 'vital-addons-for-learndash' ),
							'disabled' => __( 'Disable public archives', 'vital-addons-for-learndash' ),
						),
					),
					'quiz_category_mode'   => array(
						'type'        => 'select',
						'section'     => __( 'Quizzes', 'vital-addons-for-learndash' ),
						'label'       => __( 'Quiz category archives', 'vital-addons-for-learndash' ),
						'description' => __( 'Public results are limited to published quizzes the current visitor may access.', 'vital-addons-for-learndash' ),
						'default'     => 'enabled',
						'options'     => array(
							'enabled'  => __( 'Enable public archives', 'vital-addons-for-learndash' ),
							'native'   => __( 'Use LearnDash behavior', 'vital-addons-for-learndash' ),
							'disabled' => __( 'Disable public archives', 'vital-addons-for-learndash' ),
						),
					),
					'quiz_tag_mode'        => array(
						'type'        => 'select',
						'section'     => __( 'Quizzes', 'vital-addons-for-learndash' ),
						'label'       => __( 'Quiz tag archives', 'vital-addons-for-learndash' ),
						'description' => __( 'Control the access-aware public quiz-tag URL independently.', 'vital-addons-for-learndash' ),
						'default'     => 'enabled',
						'options'     => array(
							'enabled'  => __( 'Enable public archives', 'vital-addons-for-learndash' ),
							'native'   => __( 'Use LearnDash behavior', 'vital-addons-for-learndash' ),
							'disabled' => __( 'Disable public archives', 'vital-addons-for-learndash' ),
						),
					),
				),
			),
			array(
				'id'             => 'hide-course-price-info-bar',
				'title'          => __( 'Hide Course Price', 'vital-addons-for-learndash' ),
				'description'    => __( 'Hide only the native LearnDash course-price segment without affecting checkout.', 'vital-addons-for-learndash' ),
				'category'       => 'course',
				'category_label' => $course_label,
				'class'          => HideCoursePrice::class,
				'implemented'    => true,
				'dependencies'   => array( 'learndash' ),
				'risk'           => 'medium',
				'docs'           => __( 'On Classic LD30 course pages, Vital Addons marks and hides only the queried course’s native price cell. On Modern course pages, it prevents only that same course’s dedicated pricing template from rendering. Enrollment status, access details, login links, payment buttons, checkout, stored pricing, other embedded courses, Course Grid cards, group pricing, and theme sidebar prices remain unchanged. If PowerPack’s broad Remove Price Section module is active, Vital Addons stays unavailable until that competing owner is disabled.', 'vital-addons-for-learndash' ),
				'settings'       => array(),
			),
			array(
				'id'             => 'sample-lesson-controls',
				'title'          => __( 'Sample Lesson Controls', 'vital-addons-for-learndash' ),
				'description'    => __( 'Require login for sample content and customize its badge label.', 'vital-addons-for-learndash' ),
				'category'       => 'course',
				'category_label' => $course_label,
				'class'          => SampleLessonControls::class,
				'implemented'    => true,
				'dependencies'   => array( 'learndash' ),
				'risk'           => 'medium',
				'docs'           => __( 'Require logged-out visitors to sign in before opening sample lessons or inherited topics and quizzes on restricted courses. Vital Addons protects Classic and Modern output, content tabs, direct quiz shortcodes, and guest quiz requests without changing stored sample identity. Exact Shared Steps context remains authoritative; a truly context-free step stays public when any genuine sample-course membership is public. When protection first becomes active, purge any full-page cache or CDN as the save notice explains. A custom plain-text badge is optional.', 'vital-addons-for-learndash' ),
				'settings'       => array(
					'require_login' => array(
						'type'        => 'boolean',
						'label'       => __( 'Require login for sample content', 'vital-addons-for-learndash' ),
						'description' => __( 'Remove anonymous sample access on restricted courses. Open courses keep their normal public access.', 'vital-addons-for-learndash' ),
						'default'     => true,
					),
					'sample_label'  => array(
						'type'           => 'text',
						'label'          => __( 'Sample content label', 'vital-addons-for-learndash' ),
						'description'    => __( 'Optional short plain-text badge, such as Preview. Leave blank to keep LearnDash’s native label.', 'vital-addons-for-learndash' ),
						'default'        => '',
						'maximum_length' => 60,
					),
				),
			),
			array(
				'id'             => 'redirect-non-enrolled-visitors',
				'title'          => __( 'Not-Enrolled Redirect', 'vital-addons-for-learndash' ),
				'description'    => __( 'Send non-enrolled visitors to a safe, course-specific destination.', 'vital-addons-for-learndash' ),
				'category'       => 'course',
				'category_label' => $course_label,
				'class'          => NotEnrolledRedirect::class,
				'implemented'    => true,
				'dependencies'   => array( 'learndash' ),
				'risk'           => 'high',
				'docs'           => __( 'Enable the module here, then open a LearnDash course and set its destination under Settings → Display and Content Options. Vital Addons redirects only canonical course requests when LearnDash’s current product access decision denies access. Administrators, accessible courses, preview/system requests, external or malformed URLs, and direct or cross-course loops retain native output. If Uncanny Toolkit’s equivalent module is active, Vital Addons reports a conflict and registers no competing redirect. Purge cached course pages after enabling the module or changing a destination.', 'vital-addons-for-learndash' ),
				'settings'       => array(),
			),
			array(
				'id'                => 'focus-mode-controls',
				'title'             => __( 'Focus Mode', 'vital-addons-for-learndash' ),
				'description'       => __( 'Manage welcome names, lesson expansion, quiz comments, and comment-form titles.', 'vital-addons-for-learndash' ),
				'category'          => 'navigation',
				'category_label'    => $navigation_label,
				'class'             => FocusModeControls::class,
				'implemented'       => true,
				'dependencies'      => array( 'learndash' ),
				'risk'              => 'medium',
				'setup_requirement' => 'any',
				'docs'              => __( 'Four focused controls in one card: use a learner’s non-empty first name in LD30 and Breezy greetings; expand lesson rows only while the Focus Mode sidebar is rendering, without changing ordinary navigation widgets; remove LD30 Focus Mode’s extra comment restriction only for quizzes that already have LearnDash Comments support and an open comment status (Breezy follows that native state directly); and customize the Focus Mode reply title. Vital Addons reports missing native prerequisites, never rewrites post settings or comments, and reports a conflict instead of competing when any matching PowerPack Focus Mode owner is active.', 'vital-addons-for-learndash' ),
				'settings'          => array(
					'use_first_name'       => array(
						'type'        => 'boolean',
						'label'       => __( 'Use first name in welcome message', 'vital-addons-for-learndash' ),
						'description' => __( 'Use a non-empty first name in LD30 and Breezy Focus Mode; otherwise keep LearnDash’s native name.', 'vital-addons-for-learndash' ),
						'default'     => false,
					),
					'expand_lessons'       => array(
						'type'        => 'boolean',
						'label'       => __( 'Expand lesson sections', 'vital-addons-for-learndash' ),
						'description' => __( 'Start expandable lesson rows open in the Focus Mode sidebar.', 'vital-addons-for-learndash' ),
						'default'     => false,
					),
					'enable_quiz_comments' => array(
						'type'        => 'boolean',
						'label'       => __( 'Enable quiz comments', 'vital-addons-for-learndash' ),
						'description' => __( 'Allow native Quiz comments through LD30 Focus Mode when LearnDash Comments support and the quiz’s comment status are already enabled. Breezy follows the native state directly.', 'vital-addons-for-learndash' ),
						'default'     => false,
					),
					'comment_form_title'   => array(
						'type'           => 'text',
						'label'          => __( 'Comment form title', 'vital-addons-for-learndash' ),
						'description'    => __( 'Optional short plain-text replacement for Leave a Comment in Focus Mode.', 'vital-addons-for-learndash' ),
						'default'        => '',
						'maximum_length' => 120,
					),
				),
			),
			array(
				'id'             => 'progression-next-step-controls',
				'title'          => __( 'Next-Step Controls', 'vital-addons-for-learndash' ),
				'description'    => __( 'Control valid Next Step navigation without changing completion records.', 'vital-addons-for-learndash' ),
				'category'       => 'navigation',
				'category_label' => $navigation_label,
				'class'          => ProgressionNextStepControls::class,
				'implemented'    => true,
				'dependencies'   => array( 'learndash' ),
				'risk'           => 'high',
				'docs'           => __( 'Controls Classic and Modern next navigation. Native links remain authoritative unless Hide is selected. Vital Addons can add a missing link only when the destination is currently accessible, repairs only an empty final-topic or successful-quiz destination, and offers an administrator-only runtime progression override for testing. Read-only access and drip checks never mark content complete, remove expired access, or rewrite course settings. Vital Addons reports a conflict instead of competing when matching PowerPack or Uncanny Toolkit progression owners are active.', 'vital-addons-for-learndash' ),
				'settings'       => array(
					'next_link_visibility'       => array(
						'type'        => 'select',
						'label'       => __( 'Next Step link visibility', 'vital-addons-for-learndash' ),
						'description' => __( 'Native keeps LearnDash unchanged. Add-missing options restore only an accessible destination when LearnDash omitted the link; Hide removes forward navigation.', 'vital-addons-for-learndash' ),
						'default'     => 'native',
						'options'     => array(
							'native'         => __( 'Native LearnDash behavior', 'vital-addons-for-learndash' ),
							'hide'           => __( 'Hide Next Step links', 'vital-addons-for-learndash' ),
							'administrators' => __( 'Add missing accessible links for administrators', 'vital-addons-for-learndash' ),
							'enrolled'       => __( 'Add missing accessible links for enrolled learners', 'vital-addons-for-learndash' ),
						),
					),
					'final_topic_to_lesson_quiz' => array(
						'type'        => 'boolean',
						'label'       => __( 'Repair final topic to lesson quiz', 'vital-addons-for-learndash' ),
						'description' => __( 'If LearnDash supplies no completion URL, use the first incomplete, accessible quiz attached to the same lesson.', 'vital-addons-for-learndash' ),
						'default'     => true,
					),
					'quiz_to_next_step'          => array(
						'type'        => 'boolean',
						'label'       => __( 'Repair successful quiz to next step', 'vital-addons-for-learndash' ),
						'description' => __( 'If LearnDash supplies no URL after a completed quiz, use the next accessible course step.', 'vital-addons-for-learndash' ),
						'default'     => true,
					),
					'administrator_override'     => array(
						'type'        => 'boolean',
						'label'       => __( 'Let administrators browse out of order', 'vital-addons-for-learndash' ),
						'description' => __( 'Disable linear progression only during authorized administrator front-end requests. Learners and saved course settings are unchanged.', 'vital-addons-for-learndash' ),
						'default'     => false,
					),
				),
			),
			array(
				'id'             => 'learndash-breadcrumbs',
				'title'          => __( 'Breadcrumbs', 'vital-addons-for-learndash' ),
				'description'    => __( 'Add configurable course hierarchy breadcrumbs with a shortcode or block.', 'vital-addons-for-learndash' ),
				'category'       => 'navigation',
				'category_label' => $navigation_label,
				'class'          => LearnDashBreadcrumbs::class,
				'implemented'    => true,
				'dependencies'   => array( 'learndash' ),
				'risk'           => 'medium',
				'docs'           => __( 'Add the Vital Addons LearnDash Breadcrumbs block or [vital_breadcrumbs] shortcode to a LearnDash template or page. The trail uses the current course context, including Shared Steps, and can include Home, an optional dashboard page, course, lesson, topic, and quiz. Vital Addons does not replace theme or SEO-plugin breadcrumbs.', 'vital-addons-for-learndash' ),
				'settings'       => array(
					'separator'       => array(
						'type'           => 'text',
						'label'          => __( 'Separator', 'vital-addons-for-learndash' ),
						'description'    => __( 'Short text shown visually between breadcrumb items.', 'vital-addons-for-learndash' ),
						'default'        => '›',
						'maximum_length' => 8,
					),
					'show_current'    => array(
						'type'        => 'boolean',
						'label'       => __( 'Include current page', 'vital-addons-for-learndash' ),
						'description' => __( 'Show the current course or step as the final, non-linked item.', 'vital-addons-for-learndash' ),
						'default'     => true,
					),
					'dashboard_page'  => array(
						'type'        => 'page_id',
						'label'       => __( 'Dashboard page', 'vital-addons-for-learndash' ),
						'description' => __( 'Optional page shown after Home. Select None to omit it.', 'vital-addons-for-learndash' ),
						'default'     => 0,
					),
					'dashboard_label' => array(
						'type'           => 'text',
						'label'          => __( 'Dashboard label', 'vital-addons-for-learndash' ),
						'description'    => __( 'Short label used when a dashboard page is selected.', 'vital-addons-for-learndash' ),
						'default'        => __( 'Dashboard', 'vital-addons-for-learndash' ),
						'maximum_length' => 60,
					),
				),
			),
			array(
				'id'             => 'resume-learning-button',
				'title'          => __( 'Resume Learning', 'vital-addons-for-learndash' ),
				'description'    => __( 'Return learners to their last visited, still-accessible course step.', 'vital-addons-for-learndash' ),
				'category'       => 'navigation',
				'category_label' => $navigation_label,
				'class'          => ResumeLearning::class,
				'implemented'    => true,
				'dependencies'   => array( 'learndash' ),
				'risk'           => 'medium',
				'docs'           => __( 'Use the Vital Addons Resume Learning block or [vital_resume] shortcode for a global button. Add course_id for a course-specific destination. Vital Addons records canonical course, lesson, topic, and quiz visits, preserves Shared Course Steps context, revalidates access, expiry, release dates, and progression without render-time LearnDash writes, falls back from stale or completed steps, and isolates course resets.', 'vital-addons-for-learndash' ),
				'settings'       => array(
					'button_text'            => array(
						'type'           => 'text',
						'label'          => __( 'Button text', 'vital-addons-for-learndash' ),
						'description'    => __( 'Keep this short; the destination title can appear beside it.', 'vital-addons-for-learndash' ),
						'default'        => __( 'Resume learning', 'vital-addons-for-learndash' ),
						'maximum_length' => 60,
					),
					'show_step_title'        => array(
						'type'        => 'boolean',
						'label'       => __( 'Show destination title', 'vital-addons-for-learndash' ),
						'description' => __( 'Show the saved course or step title beside the button label.', 'vital-addons-for-learndash' ),
						'default'     => true,
					),
					'hide_completed_courses' => array(
						'type'        => 'boolean',
						'label'       => __( 'Hide for completed courses', 'vital-addons-for-learndash' ),
						'description' => __( 'Do not render a resume destination when LearnDash reports the course complete.', 'vital-addons-for-learndash' ),
						'default'     => true,
					),
				),
			),
			array(
				'id'             => 'unlimited-admin-quiz-attempts',
				'title'          => __( 'Admin Quiz Testing', 'vital-addons-for-learndash' ),
				'description'    => __( 'Let administrators retest quizzes without altering stored attempt limits.', 'vital-addons-for-learndash' ),
				'category'       => 'learner',
				'category_label' => $learner_label,
				'class'          => AdminQuizTesting::class,
				'implemented'    => true,
				'dependencies'   => array( 'learndash' ),
				'risk'           => 'medium',
				'docs'           => __( 'When LearnDash reports that the evaluated user has exhausted a quiz’s attempts, Vital Addons permits the render-time attempt and LearnDash’s completion-time attempt recheck only if that exact user can manage site options and the supplied content is a real LearnDash quiz. Learners and Group Leaders keep native limits. Attempt history, quiz settings, course progress, and LearnDash’s broader administrator bypass setting are unchanged. LearnDash routes its quiz-page prerequisite and step-progression checks through the same bypass filter, so an administrator taking a quiz also skips those checks on that quiz; learners are never affected. If PowerPack’s overlapping Unlimited Quiz Attempts owner is active, disable it first because it authorizes the current viewer rather than LearnDash’s evaluated user.', 'vital-addons-for-learndash' ),
				'settings'       => array(),
			),
			array(
				'id'             => 'continue-after-failed-quiz',
				'title'          => __( 'Continue After Failed Quiz', 'vital-addons-for-learndash' ),
				'description'    => __( 'Use LearnDash’s native Continue control after failure while preserving access rules.', 'vital-addons-for-learndash' ),
				'category'       => 'learner',
				'category_label' => $learner_label,
				'class'          => ContinueAfterFailedQuiz::class,
				'implemented'    => true,
				'dependencies'   => array( 'learndash' ),
				'risk'           => 'medium',
				'docs'           => __( 'Vital Addons reveals LearnDash’s own course-aware Click here to continue link after the truthful failed-result browser event. It deliberately avoids LearnDash’s older failed-button switch because that switch restyles failures as passed and fires passed events. The native quiz redirect remains authoritative: an incomplete quiz returns to the quiz, while only a canonically complete quiz can continue to the next valid step. Scores, pass state, progress, prerequisites, attempt limits, and stored quiz settings remain unchanged.', 'vital-addons-for-learndash' ),
				'settings'       => array(),
			),
			array(
				'id'                => 'assignment-essay-comment-controls',
				'title'             => __( 'Assignment & Essay Comments', 'vital-addons-for-learndash' ),
				'description'       => __( 'Close assignment comments and clean Dashboard Activity without deleting data.', 'vital-addons-for-learndash' ),
				'category'          => 'learner',
				'category_label'    => $learner_label,
				'class'             => AssignmentEssayComments::class,
				'implemented'       => true,
				'dependencies'      => array( 'learndash' ),
				'risk'              => 'medium',
				'setup_requirement' => 'any',
				'docs'              => __( 'Close comments on LearnDash assignments for learners while retaining administrator moderation and Group Leader feedback on their own learners’ assignments, and/or hide assignment and essay comments from WordPress Dashboard Activity for users who cannot moderate comments. Existing comments remain stored and ordinary post comments, essay comment availability, and the full Comments screen are unchanged.', 'vital-addons-for-learndash' ),
				'settings'          => array(
					'disable_assignment_comments' => array(
						'type'        => 'boolean',
						'label'       => __( 'Close assignment comments for learners', 'vital-addons-for-learndash' ),
						'description' => __( 'Prevent new learner comments on LearnDash assignments. Administrators, and Group Leaders on assignments from learners in their groups, can still comment. Existing comments remain stored.', 'vital-addons-for-learndash' ),
						'default'     => true,
					),
					'hide_dashboard_activity'     => array(
						'type'        => 'boolean',
						'label'       => __( 'Hide assignment and essay comments from Dashboard Activity', 'vital-addons-for-learndash' ),
						'description' => __( 'Clean the Recent Comments list for users who cannot moderate comments. Moderators still see the native list and no comments are deleted.', 'vital-addons-for-learndash' ),
						'default'     => true,
					),
				),
			),
			array(
				'id'                => 'learndash-profile-controls',
				'title'             => __( 'Profile Controls', 'vital-addons-for-learndash' ),
				'description'       => __( 'Control LearnDash groups, course points, and selected profile sections.', 'vital-addons-for-learndash' ),
				'category'          => 'learner',
				'category_label'    => $learner_label,
				'class'             => ProfileControls::class,
				'implemented'       => true,
				'dependencies'      => array( 'learndash' ),
				'risk'              => 'medium',
				'setup_requirement' => 'any',
				'docs'              => __( 'Show a read-only LearnDash group-membership list on WordPress user profiles, hide course points from the LearnDash profile shortcode, and independently retain or remove LearnDash’s enrolled courses, enrolled groups, Group Leader groups, course information, and permanent data-deletion sections. Native capabilities, saves, progress, memberships, and points data remain unchanged.', 'vital-addons-for-learndash' ),
				'settings'          => array(
					'show_group_memberships'           => array(
						'type'        => 'boolean',
						'label'       => __( 'Show group memberships in WordPress profiles', 'vital-addons-for-learndash' ),
						'description' => __( 'Add a read-only LearnDash group list. Group edit links appear only when the viewer can edit that group.', 'vital-addons-for-learndash' ),
						'default'     => true,
					),
					'show_course_points'               => array(
						'type'        => 'boolean',
						'label'       => __( 'Show course points in the LearnDash profile', 'vital-addons-for-learndash' ),
						'description' => __( 'Controls the native course-points statistic in [ld_profile] across current and legacy templates.', 'vital-addons-for-learndash' ),
						'default'     => true,
					),
					'show_enrolled_courses_section'    => array(
						'type'        => 'boolean',
						'label'       => __( 'Show enrolled courses control', 'vital-addons-for-learndash' ),
						'description' => __( 'Retain LearnDash’s native enrolled-courses control on WordPress user edit screens.', 'vital-addons-for-learndash' ),
						'default'     => true,
					),
					'show_enrolled_groups_section'     => array(
						'type'        => 'boolean',
						'label'       => __( 'Show enrolled groups control', 'vital-addons-for-learndash' ),
						'description' => __( 'Retain LearnDash’s native enrolled-groups control for authorized profile editors.', 'vital-addons-for-learndash' ),
						'default'     => true,
					),
					'show_group_leader_groups_section' => array(
						'type'        => 'boolean',
						'label'       => __( 'Show Group Leader groups control', 'vital-addons-for-learndash' ),
						'description' => __( 'Retain the native group-leadership selector when LearnDash and the current viewer allow it.', 'vital-addons-for-learndash' ),
						'default'     => true,
					),
					'show_course_info_section'         => array(
						'type'        => 'boolean',
						'label'       => __( 'Show course information', 'vital-addons-for-learndash' ),
						'description' => __( 'Retain LearnDash’s course progress, quiz history, and course-points information section.', 'vital-addons-for-learndash' ),
						'default'     => true,
					),
					'show_delete_data_section'         => array(
						'type'        => 'boolean',
						'label'       => __( 'Show permanent data-deletion control', 'vital-addons-for-learndash' ),
						'description' => __( 'Retain LearnDash’s destructive course-data deletion section for viewers who can edit users.', 'vital-addons-for-learndash' ),
						'default'     => true,
					),
				),
			),
			array(
				'id'                => 'certificate-display-link-controls',
				'title'             => __( 'Certificate Controls', 'vital-addons-for-learndash' ),
				'description'       => __( 'Display earned certificates with a shortcode, block, widget, and safe link controls.', 'vital-addons-for-learndash' ),
				'category'          => 'learner',
				'category_label'    => $learner_label,
				'class'             => CertificateControls::class,
				'implemented'       => true,
				'dependencies'      => array( 'learndash' ),
				'risk'              => 'medium',
				'setup_requirement' => 'any',
				'docs'              => __( 'Show the current learner’s earned course, quiz, and group certificates through [vital_certificates], the Earned Certificates block, or a classic widget. Choose source or certificate titles, default heading, empty state, ordering, and same-tab/new-tab behavior. Vital Addons also applies that tab preference to LearnDash’s native certificate shortcodes while preserving LearnDash completion checks and user-specific certificate nonces.', 'vital-addons-for-learndash' ),
				'settings'          => array(
					'show_course_certificates' => array(
						'type'        => 'boolean',
						'label'       => __( 'Show course certificates', 'vital-addons-for-learndash' ),
						'description' => __( 'Include certificates earned by completing LearnDash courses.', 'vital-addons-for-learndash' ),
						'default'     => true,
					),
					'show_quiz_certificates'   => array(
						'type'        => 'boolean',
						'label'       => __( 'Show quiz certificates', 'vital-addons-for-learndash' ),
						'description' => __( 'Include every quiz attempt that reached its certificate threshold.', 'vital-addons-for-learndash' ),
						'default'     => true,
					),
					'show_group_certificates'  => array(
						'type'        => 'boolean',
						'label'       => __( 'Show group certificates', 'vital-addons-for-learndash' ),
						'description' => __( 'Include completed certificates from the current learner’s LearnDash groups.', 'vital-addons-for-learndash' ),
						'default'     => true,
					),
					'title_source'             => array(
						'type'        => 'select',
						'label'       => __( 'Link title', 'vital-addons-for-learndash' ),
						'description' => __( 'Match Uncanny’s source-title default, or display the assigned certificate post title.', 'vital-addons-for-learndash' ),
						'default'     => 'source',
						'options'     => array(
							'source'      => __( 'Course, quiz, or group title', 'vital-addons-for-learndash' ),
							'certificate' => __( 'Certificate title', 'vital-addons-for-learndash' ),
						),
					),
					'default_heading'          => array(
						'type'        => 'text',
						'label'       => __( 'Default list heading', 'vital-addons-for-learndash' ),
						'description' => __( 'Optional heading for the shortcode. Blocks and widgets can set their own heading.', 'vital-addons-for-learndash' ),
						'default'     => '',
					),
					'empty_message'            => array(
						'type'        => 'safe_html',
						'label'       => __( 'No certificates message', 'vital-addons-for-learndash' ),
						'description' => __( 'Shown to logged-in learners when the selected certificate types have no earned results. Basic formatting and links are allowed.', 'vital-addons-for-learndash' ),
						'default'     => __( 'Complete courses to earn certificates.', 'vital-addons-for-learndash' ),
					),
					'sort_by'                  => array(
						'type'        => 'select',
						'label'       => __( 'Default order by', 'vital-addons-for-learndash' ),
						'description' => __( 'The shortcode and block can override this default.', 'vital-addons-for-learndash' ),
						'default'     => 'date_earned',
						'options'     => array(
							'date_earned' => __( 'Date earned', 'vital-addons-for-learndash' ),
							'title'       => __( 'Title', 'vital-addons-for-learndash' ),
						),
					),
					'sort_order'               => array(
						'type'        => 'select',
						'label'       => __( 'Default sort direction', 'vital-addons-for-learndash' ),
						'description' => __( 'Descending shows the newest certificate first when ordering by date.', 'vital-addons-for-learndash' ),
						'default'     => 'desc',
						'options'     => array(
							'desc' => __( 'Descending', 'vital-addons-for-learndash' ),
							'asc'  => __( 'Ascending', 'vital-addons-for-learndash' ),
						),
					),
					'open_links_new_tab'       => array(
						'type'        => 'boolean',
						'label'       => __( 'Open certificate links in a new tab', 'vital-addons-for-learndash' ),
						'description' => __( 'Applies to Vital Addons lists and LearnDash’s native certificate shortcodes. New-tab links receive secure rel attributes.', 'vital-addons-for-learndash' ),
						'default'     => true,
					),
				),
			),
			array(
				'id'             => 'email-sandbox-mode',
				'title'          => __( 'Email Sandbox', 'vital-addons-for-learndash' ),
				'description'    => __( 'Temporarily intercept outgoing email with prominent safety and recovery notices.', 'vital-addons-for-learndash' ),
				'category'       => 'wordpress',
				'category_label' => $wordpress_label,
				'class'          => EmailSandbox::class,
				'implemented'    => true,
				'dependencies'   => array(),
				'risk'           => 'high',
				'docs'           => __( 'Matches Uncanny Toolkit’s successful no-send behavior for WordPress mail and its BuddyPress and Events Manager routing coverage. Vital Addons uses WordPress’s supported pre_wp_mail boundary instead of replacing wp_mail(), never logs recipient or message content, and adds automatic expiry, a protected core recovery-email bypass, persistent toolbar, admin-notice, and Site Health warnings. If Uncanny Toolkit’s Disable Emails module is active, Vital Addons reports a conflict and registers no competing mail or status hooks. Mail sent outside wp_mail() cannot be intercepted.', 'vital-addons-for-learndash' ),
				'settings'       => EmailSandbox::settings_schema(),
			),
			array(
				'id'                => 'front-end-login',
				'title'             => __( 'Front End Login', 'vital-addons-for-learndash' ),
				'description'       => __( 'Provide secure front-end login, password reset, and supported 2FA flows, with CAPTCHA hooks for a separate provider integration.', 'vital-addons-for-learndash' ),
				'category'          => 'wordpress',
				'category_label'    => $wordpress_label,
				'class'             => FrontEndLogin::class,
				'implemented'       => true,
				'dependencies'      => array(),
				'risk'              => 'high',
				'setup_requirement' => 'any',
				'docs'              => __( 'Adds namespaced login, complete login UI, and modal-login shortcodes plus a dynamic block. It matches Uncanny’s form, reset, verification, template, and message controls while requiring nonces, generic public reset responses, same-site redirects, and WordPress-owned WP 2FA sessions.', 'vital-addons-for-learndash' ),
				'settings'          => FrontEndLogin::settings_schema(),
			),
			array(
				'id'                => 'hide-admin-bar-by-role',
				'title'             => __( 'Hide Admin Bar', 'vital-addons-for-learndash' ),
				'description'       => __( 'Choose which non-administrator roles can see the WordPress admin bar.', 'vital-addons-for-learndash' ),
				'category'          => 'wordpress',
				'category_label'    => $wordpress_label,
				'class'             => HideAdminBar::class,
				'implemented'       => true,
				'dependencies'      => array(),
				'risk'              => 'low',
				'setup_requirement' => 'any',
				'docs'              => __( 'Matches Uncanny Toolkit’s role-based behavior: select any installed non-administrator role to hide the front-end WordPress toolbar. Logged-out visitors have no toolbar, users with multiple roles are hidden when any selected role matches, and administrators or multisite super administrators preserve WordPress behavior.', 'vital-addons-for-learndash' ),
				'settings'          => HideAdminBar::settings_schema(),
			),
			array(
				'id'             => 'login-logout-menu-links',
				'title'          => __( 'Log In/Log Out Menu Links', 'vital-addons-for-learndash' ),
				'description'    => __( 'Add dynamic login, logout, and registration links to WordPress navigation.', 'vital-addons-for-learndash' ),
				'category'       => 'wordpress',
				'category_label' => $wordpress_label,
				'class'          => LoginLogoutMenuLinks::class,
				'implemented'    => true,
				'dependencies'   => array(),
				'risk'           => 'medium',
				'docs'           => __( 'Matches Uncanny Toolkit’s Log In, Log Out, Log In / Log Out, and Register menu placeholders and shortcode behavior. Classic menus receive a Vital Addons Menu Links box; the same placeholders work in core Navigation Link blocks. Registration is hidden when unavailable or already signed in, and optional shortcode redirects are restricted to this site. If Uncanny’s equivalent module is active, Vital Addons stays unavailable so only one plugin resolves header-menu placeholders.', 'vital-addons-for-learndash' ),
				'settings'       => array(),
			),
			array(
				'id'                => 'login-logout-redirects',
				'title'             => __( 'Login/Logout Redirects', 'vital-addons-for-learndash' ),
				'description'       => __( 'Send non-administrator users to safe destinations after login or logout.', 'vital-addons-for-learndash' ),
				'category'          => 'wordpress',
				'category_label'    => $wordpress_label,
				'class'             => LoginLogoutRedirects::class,
				'implemented'       => true,
				'dependencies'      => array(),
				'risk'              => 'high',
				'setup_requirement' => 'any',
				'docs'              => __( 'Set a same-site full URL or root-relative path for login, logout, or both. Administrators, super administrators, failed logins, REST/XML-RPC/cron requests, external URLs, malformed URLs, and wp-login.php loop targets preserve WordPress’s destination. Safe explicit redirect_to destinations are honored by default for checkout, membership, and supported 2FA flows.', 'vital-addons-for-learndash' ),
				'settings'          => array(
					'login_destination'           => array(
						'type'        => 'redirect_url',
						'label'       => __( 'After login', 'vital-addons-for-learndash' ),
						'description' => __( 'Same-site full URL or path, such as /my-courses/. Leave blank to keep WordPress behavior.', 'vital-addons-for-learndash' ),
						'default'     => '',
					),
					'logout_destination'          => array(
						'type'        => 'redirect_url',
						'label'       => __( 'After logout', 'vital-addons-for-learndash' ),
						'description' => __( 'Same-site full URL or path, such as /goodbye/. Leave blank to keep WordPress behavior.', 'vital-addons-for-learndash' ),
						'default'     => '',
					),
					'preserve_requested_redirect' => array(
						'type'        => 'boolean',
						'label'       => __( 'Honor safe requested destinations', 'vital-addons-for-learndash' ),
						'description' => __( 'Preserve explicit same-site redirect_to requests from checkout, membership, and authentication flows.', 'vital-addons-for-learndash' ),
						'default'     => true,
					),
				),
			),
			array(
				'id'             => 'menu-item-visibility',
				'title'          => __( 'Menu Item Visibility', 'vital-addons-for-learndash' ),
				'description'    => __( 'Show navigation items to logged-in users, visitors, or everyone.', 'vital-addons-for-learndash' ),
				'category'       => 'wordpress',
				'category_label' => $wordpress_label,
				'class'          => MenuItemVisibility::class,
				'implemented'    => true,
				'dependencies'   => array(),
				'risk'           => 'medium',
				'docs'           => __( 'Matches Uncanny Toolkit’s classic-menu behavior. Every menu item receives Logged-in users, Logged-out users, and Everyone choices in Appearance → Menus. Hidden parents also hide all descendants. Vital Addons uses WordPress’s current custom-fields hook, verifies saves, and preserves the established Nav Menu Roles compatibility filter. If Uncanny’s equivalent module is active, Vital Addons stays unavailable so only one plugin filters the site header and navigation tree.', 'vital-addons-for-learndash' ),
				'settings'       => array(),
			),
			array(
				'id'             => 'conditional-content-login-state',
				'title'          => __( 'Login-State Content', 'vital-addons-for-learndash' ),
				'description'    => __( 'Show server-rendered content to logged-in users or logged-out visitors.', 'vital-addons-for-learndash' ),
				'category'       => 'wordpress',
				'category_label' => $wordpress_label,
				'class'          => LoginStateContent::class,
				'implemented'    => true,
				'dependencies'   => array(),
				'risk'           => 'low',
				'docs'           => __( 'Matches Uncanny Toolkit’s conditional-content behavior with [vital_show for="loggedin"] and [vital_show for="loggedout"]. Visible nested shortcodes render normally; hidden content is never sent in the response. A server-rendered Login-State Content block provides the same behavior for block layouts.', 'vital-addons-for-learndash' ),
				'settings'       => array(),
			),
		);

		$priority_order = array(
			'autocomplete-on-visit',
			'autocomplete-after-quiz-grading',
			'autocomplete-on-gravity-form-submission',
			'autocomplete-after-quiz-pass',
			'front-end-login',
			'resume-learning-button',
			'certificate-display-link-controls',
			'focus-mode-controls',
			'completed-step-access',
			'progression-next-step-controls',
			'login-logout-redirects',
			'redirect-non-enrolled-visitors',
			'learndash-breadcrumbs',
			'sample-lesson-controls',
			'learndash-profile-controls',
			'course-completion-message',
			'course-button-labels',
			'bulk-course-access',
			'access-mode-restrictions',
			'hide-admin-bar-by-role',
			'menu-item-visibility',
			'login-logout-menu-links',
			'conditional-content-login-state',
			'empty-course-list-message',
			'disable-video-autoplay-mobile',
			'disable-block-editor',
			'prerequisite-message-cta',
			'course-steps-navigation-menus',
			'learndash-taxonomy-archives',
			'hide-course-price-info-bar',
			'course-points-decimal-places',
			'unlimited-admin-quiz-attempts',
			'continue-after-failed-quiz',
			'assignment-essay-comment-controls',
			'email-sandbox-mode',
			'propanel-email-sender',
		);
		$positions      = array_flip( $priority_order );

		usort(
			$raw,
			static function ( $first, $second ) use ( $positions ) {
				return $positions[ $first['id'] ] <=> $positions[ $second['id'] ];
			}
		);

		$this->definitions = array_map(
			static function ( $definition ) {
				return new ModuleDefinition( $definition );
			},
			$raw
		);

		return $this->definitions;
	}

	/**
	 * Find one approved definition.
	 *
	 * @param string $id Stable module ID.
	 * @return ModuleDefinition|null
	 */
	public function get( $id ) {
		foreach ( $this->all() as $definition ) {
			if ( $definition->id() === $id ) {
				return $definition;
			}
		}

		return null;
	}

	/**
	 * Build a consistent optional checkbox field.
	 *
	 * @param string $label Field label.
	 * @return array
	 */
	private function boolean_field( $label ) {
		return array(
			'type'        => 'boolean',
			'label'       => $label,
			'description' => __( 'Use the Classic Editor for this LearnDash content type.', 'vital-addons-for-learndash' ),
			'default'     => false,
		);
	}
}
