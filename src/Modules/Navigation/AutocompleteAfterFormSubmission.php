<?php
/**
 * Complete the current lesson or topic after an enabled supported form is submitted.
 *
 * @package LMSCrafter\FeaturePack
 */

namespace LMSCrafter\FeaturePack\Modules\Navigation;

use LMSCrafter\FeaturePack\Support\PrivateResponse;
use LMSCrafter\FeaturePack\Compatibility\CompatibilityEvaluator;
use LMSCrafter\FeaturePack\Modules\ModuleInterface;
use LMSCrafter\FeaturePack\Support\ProgressWriteGuard;
use LMSCrafter\FeaturePack\Support\ReadOnlyCourseAccess;

defined( 'ABSPATH' ) || exit;

final class AutocompleteAfterFormSubmission implements ModuleInterface {
	private const FORM_SETTING     = 'lmscfp_autocomplete_current_step';
	private const STEP_FIELD       = 'lmscfp_gf_step_id';
	private const COURSE_FIELD     = 'lmscfp_gf_course_id';
	private const NONCE_FIELD      = 'lmscfp_gf_context_nonce';
	private const ELEMENTOR_ACTION = 'lmscfp_complete_learndash_step';
	private const CF7_SETTING      = 'lmscfp_autocomplete_current_step';
	private const CF7_PANEL_MARKER = 'lmscfp_cf7_settings_present';

	/** @var array<int,bool> */
	private $managed_steps = array();
	/** @var CompatibilityEvaluator */
	private $compatibility;
	/** @var bool */
	private $early_registered = false;
	/** @var bool */
	private $runtime_registered = false;
	/** @var bool */
	private $private_response_marked = false;
	/** @var ReadOnlyCourseAccess|null */
	private $access;

	/**
	 * @param array<string,mixed>        $settings Module settings reserved for future provider controls.
	 * @param CompatibilityEvaluator|null $compatibility Shared runtime dependency evaluator.
	 * @param ReadOnlyCourseAccess|null   $access Read-only drip and prerequisite checks.
	 */
	public function __construct( array $settings = array(), ?CompatibilityEvaluator $compatibility = null, ?ReadOnlyCourseAccess $access = null ) {
		unset( $settings );
		$this->compatibility = null !== $compatibility ? $compatibility : new CompatibilityEvaluator();
		$this->access        = $access;
	}

	/**
	 * Register only Elementor's early action-discovery hook.
	 *
	 * This is safe when no provider is installed and prevents Elementor Pro from
	 * firing its registrar before Vital Addons's normal init-time dependency gate.
	 *
	 * @return void
	 */
	public function register_early() {
		if ( $this->early_registered || ! $this->compatibility->is_elementor_forms_detected() ) {
			return;
		}

		add_action( 'elementor_pro/forms/actions/register', array( $this, 'register_elementor_action' ), 20, 1 );
		$this->early_registered = true;
	}

	/**
	 * Register current provider and LearnDash hooks.
	 *
	 * @return void
	 */
	public function register() {
		if ( $this->runtime_registered ) {
			return;
		}

		$gravity_ready   = $this->compatibility->has_available_gravity_forms_adapter();
		$elementor_ready = $this->compatibility->has_elementor_forms();
		$cf7_ready       = $this->compatibility->has_contact_form_7();

		if ( $gravity_ready ) {
			// Gravity Forms keeps its native per-form setting for backward compatibility.
			add_filter( 'gform_form_settings_fields', array( $this, 'add_form_setting' ), 20, 2 );
			add_filter( 'gform_form_settings_initial_values', array( $this, 'add_form_setting_value' ), 20, 2 );
			add_filter( 'gform_form_tag', array( $this, 'add_signed_context' ), 20, 2 );
			add_action( 'gform_after_submission', array( $this, 'handle_submission_action' ), 20, 2 );
		}

		if ( $elementor_ready ) {
			// Elementor Pro exposes a native Actions After Submit registrar and final record event.
			$this->register_early();
			add_filter( 'elementor/widget/render_content', array( $this, 'add_elementor_context' ), 20, 2 );
			add_action( 'elementor_pro/forms/new_record', array( $this, 'handle_elementor_submission_action' ), 50, 2 );
		}

		if ( $cf7_ready ) {
			// Contact Form 7 stores a per-form switch in its own Additional Settings property.
			add_filter( 'wpcf7_editor_panels', array( $this, 'add_cf7_editor_panel' ), 20, 1 );
			add_action( 'wpcf7_save_contact_form', array( $this, 'save_cf7_setting' ), 20, 3 );
			add_filter( 'wpcf7_verify_nonce', array( $this, 'enable_cf7_user_nonce' ), 20, 2 );
			add_filter( 'wpcf7_form_hidden_fields', array( $this, 'add_cf7_context' ), 20, 1 );
			add_action( 'wpcf7_mail_sent', array( $this, 'handle_cf7_submission_action' ), 20, 1 );
		}

		if ( $gravity_ready || $elementor_ready || $cf7_ready ) {
			add_filter( 'learndash_mark_complete', array( $this, 'hide_mark_complete' ), 30, 2 );
		}
		$this->runtime_registered = true;
	}

	/**
	 * Gravity Forms action adapter for the testable completion decision.
	 *
	 * @param array $entry Accepted entry.
	 * @param array $form Form configuration.
	 * @return void
	 */
	public function handle_submission_action( $entry, $form ) {
		$this->handle_submission( $entry, $form );
	}

	/**
	 * Elementor Pro action adapter for the testable completion decision.
	 *
	 * @param object $record Accepted record.
	 * @param object $ajax_handler AJAX handler.
	 * @return void
	 */
	public function handle_elementor_submission_action( $record, $ajax_handler = null ) {
		$this->handle_elementor_submission( $record, $ajax_handler );
	}

	/**
	 * Contact Form 7 action adapter for the testable completion decision.
	 *
	 * @param object $contact_form Contact Form 7 form object.
	 * @return void
	 */
	public function handle_cf7_submission_action( $contact_form ) {
		$this->handle_cf7_submission( $contact_form );
	}

	/**
	 * Add a small, native setting to Gravity Forms' main form settings screen.
	 *
	 * @param array $fields Gravity Forms settings sections.
	 * @param array $form Form object.
	 * @return array
	 */
	public function add_form_setting( $fields, $form ) {
		unset( $form );

		if ( ! is_array( $fields ) ) {
			return $fields;
		}

		$fields['lmscfp_learndash_completion'] = array(
			'title'  => __( 'Vital Addons for LearnDash', 'vital-addons-for-learndash' ),
			'fields' => array(
				array(
					'label'       => __( 'Complete LearnDash step', 'vital-addons-for-learndash' ),
					'type'        => 'checkbox',
					'name'        => self::FORM_SETTING,
					'description' => __( 'Use a successful submission of this form to complete the lesson or topic where the form is displayed.', 'vital-addons-for-learndash' ),
					'choices'     => array(
						array(
							'label' => __( 'Complete the current lesson or topic after submission', 'vital-addons-for-learndash' ),
							'name'  => self::FORM_SETTING,
						),
					),
				),
			),
		);

		return $fields;
	}

	/**
	 * Populate the custom setting from the stored form object.
	 *
	 * @param array $values Initial settings values.
	 * @param array $form Form object.
	 * @return array
	 */
	public function add_form_setting_value( $values, $form ) {
		if ( ! is_array( $values ) || ! is_array( $form ) ) {
			return $values;
		}

		$values[ self::FORM_SETTING ] = $this->form_is_enabled( $form ) ? '1' : '0';
		return $values;
	}

	/**
	 * Append signed step/course context to an enabled form at render time.
	 *
	 * @param string $form_tag Opening form markup.
	 * @param array  $form Gravity Forms form object.
	 * @return string
	 */
	public function add_signed_context( $form_tag, $form ) {
		if ( '' === $form_tag || ! $this->form_is_enabled( $form ) || get_current_user_id() <= 0 ) {
			return $form_tag;
		}

		$context = $this->current_step_context();
		$form_id = isset( $form['id'] ) ? absint( $form['id'] ) : 0;
		if ( empty( $context ) || $form_id <= 0 ) {
			return $form_tag;
		}

		$step_id   = $context['step_id'];
		$course_id = $context['course_id'];
		if ( ! $this->current_user_can_complete_context( $context ) ) {
			return $form_tag;
		}

		$nonce = wp_create_nonce( $this->nonce_action( $form_id, $step_id, $course_id ) );
		$this->mark_step_managed( $step_id );
		$this->mark_private_response( 'gravity-forms' );

		return $form_tag . sprintf(
			'<input type="hidden" name="%1$s" value="%2$d"><input type="hidden" name="%3$s" value="%4$d"><input type="hidden" name="%5$s" value="%6$s">',
			esc_attr( self::STEP_FIELD ),
			$step_id,
			esc_attr( self::COURSE_FIELD ),
			$course_id,
			esc_attr( self::NONCE_FIELD ),
			esc_attr( $nonce )
		);
	}

	/**
	 * Process an accepted, active Gravity Forms submission.
	 *
	 * @param array $entry Gravity Forms entry object.
	 * @param array $form Gravity Forms form object.
	 * @return bool Whether this call completed the step.
	 */
	public function handle_submission( $entry, $form ) {
		if ( ! is_array( $entry ) || ! $this->form_is_enabled( $form ) ) {
			return false;
		}

		$status  = isset( $entry['status'] ) ? sanitize_key( (string) $entry['status'] ) : '';
		$user_id = isset( $entry['created_by'] ) ? absint( $entry['created_by'] ) : 0;
		$form_id = isset( $form['id'] ) ? absint( $form['id'] ) : 0;
		if ( 'active' !== $status || $user_id <= 0 || get_current_user_id() !== $user_id || $form_id <= 0 ) {
			return false;
		}

		// The three values are a single server-issued context. Verify them together before using them.
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Verification immediately follows after the nonce action is reconstructed.
		$step_id   = isset( $_POST[ self::STEP_FIELD ] ) ? absint( wp_unslash( $_POST[ self::STEP_FIELD ] ) ) : 0;
		$course_id = isset( $_POST[ self::COURSE_FIELD ] ) ? absint( wp_unslash( $_POST[ self::COURSE_FIELD ] ) ) : 0;
		$nonce     = isset( $_POST[ self::NONCE_FIELD ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::NONCE_FIELD ] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		if ( $step_id <= 0 || $course_id <= 0 || ! wp_verify_nonce( $nonce, $this->nonce_action( $form_id, $step_id, $course_id ) ) ) {
			return false;
		}

		return $this->complete_step( $user_id, $step_id, $course_id );
	}

	/**
	 * Register the native Vital Addons action in Elementor Pro Forms.
	 *
	 * Loading the action class is deliberately deferred until Elementor Pro has
	 * loaded its parent class. This keeps sites without Elementor Pro fatal-free.
	 *
	 * @param object $registrar Elementor Pro form-actions registrar.
	 * @return void
	 */
	public function register_elementor_action( $registrar ) {
		if (
			! $this->compatibility->has_elementor_forms()
			|| ! is_object( $registrar )
			|| ! method_exists( $registrar, 'register' )
			|| ! class_exists( '\\ElementorPro\\Modules\\Forms\\Classes\\Action_Base' )
		) {
			return;
		}

		$action_class = __NAMESPACE__ . '\\ElementorCompletionAction';
		if ( class_exists( $action_class ) ) {
			$registrar->register( new $action_class() );
		}
	}

	/**
	 * Add a signed lesson/topic context to an enabled Elementor Pro Form widget.
	 *
	 * @param string $content Rendered widget HTML.
	 * @param object $widget Elementor widget instance.
	 * @return string
	 */
	public function add_elementor_context( $content, $widget ) {
		if ( '' === (string) $content || ! $this->elementor_widget_is_enabled( $widget ) ) {
			return $content;
		}

		$context = $this->current_step_context();
		if ( empty( $context ) || ! $this->current_user_can_complete_context( $context ) ) {
			return $content;
		}

		$form_key = method_exists( $widget, 'get_id' ) ? sanitize_key( (string) $widget->get_id() ) : '';
		if ( '' === $form_key ) {
			return $content;
		}

		$closing_form = strripos( (string) $content, '</form>' );
		if ( false === $closing_form ) {
			return $content;
		}

		$fields = $this->signed_provider_fields( 'elementor', $form_key, $context );
		$markup = $this->hidden_fields_markup( $fields );
		if ( '' === $markup ) {
			return $content;
		}

		$this->mark_step_managed( $context['step_id'] );
		$this->mark_private_response( 'elementor-pro' );
		return substr_replace( (string) $content, $markup, $closing_form, 0 );
	}

	/**
	 * Complete the signed step after Elementor Pro has accepted a new record.
	 *
	 * @param object $record Elementor Pro form record.
	 * @param object $ajax_handler Elementor Pro AJAX handler.
	 * @return bool Whether this call completed the step.
	 */
	public function handle_elementor_submission( $record, $ajax_handler = null ) {
		// Elementor fires new_record even when an action reports an error.
		// Only a successful final handler state may authorize completion.
		if ( null !== $ajax_handler && (
			! is_object( $ajax_handler ) ||
			! isset( $ajax_handler->is_success ) ||
			true !== $ajax_handler->is_success ||
			! empty( $ajax_handler->errors ) ||
			! empty( $ajax_handler->messages['error'] ) ||
			! empty( $ajax_handler->messages['admin_error'] )
		) ) {
			return false;
		}

		if ( ! is_object( $record ) || ! method_exists( $record, 'get_form_settings' ) ) {
			return false;
		}

		try {
			$actions  = $record->get_form_settings( 'submit_actions' );
			$form_key = sanitize_key( (string) $record->get_form_settings( 'id' ) );
		} catch ( \Throwable $error ) {
			unset( $error );
			return false;
		}

		if ( '' === $form_key || ! in_array( self::ELEMENTOR_ACTION, $this->normalize_action_list( $actions ), true ) ) {
			return false;
		}

		return $this->complete_signed_provider_request( 'elementor', $form_key );
	}

	/**
	 * Add a native Vital Addons tab to the Contact Form 7 editor.
	 *
	 * @param array $panels Existing editor panels.
	 * @return array
	 */
	public function add_cf7_editor_panel( $panels ) {
		if ( ! is_array( $panels ) ) {
			return $panels;
		}

		$panels['lmscfp-learndash-panel'] = array(
			'title'    => __( 'Vital Addons for LearnDash', 'vital-addons-for-learndash' ),
			'callback' => array( $this, 'render_cf7_editor_panel' ),
		);

		return $panels;
	}

	/**
	 * Render Contact Form 7's per-form completion switch.
	 *
	 * @param object $contact_form Contact Form 7 form object.
	 * @return void
	 */
	public function render_cf7_editor_panel( $contact_form ) {
		$enabled = $this->cf7_form_is_enabled( $contact_form );
		?>
		<h2><?php esc_html_e( 'LearnDash completion', 'vital-addons-for-learndash' ); ?></h2>
		<input type="hidden" name="<?php echo esc_attr( self::CF7_PANEL_MARKER ); ?>" value="1">
		<label for="lmscfp-cf7-autocomplete-current-step">
			<input
				id="lmscfp-cf7-autocomplete-current-step"
				type="checkbox"
				name="<?php echo esc_attr( self::CF7_SETTING ); ?>"
				value="1"
				<?php checked( $enabled ); ?>
			>
			<?php esc_html_e( 'Complete the current LearnDash lesson or topic after this form is sent successfully', 'vital-addons-for-learndash' ); ?>
		</label>
		<p class="description"><?php esc_html_e( 'The learner must be logged in and have access to the current course. Validation errors, spam, and failed mail do not complete progress.', 'vital-addons-for-learndash' ); ?></p>
		<?php
	}

	/**
	 * Persist the Contact Form 7 switch in the form's Additional Settings property.
	 *
	 * @param object $contact_form Contact Form 7 form object.
	 * @param array  $data Submitted Contact Form 7 data.
	 * @param string $context Save context.
	 * @return void
	 */
	public function save_cf7_setting( $contact_form, $data = array(), $context = 'save' ) {
		unset( $data );

		if ( 'save' !== $context || ! is_object( $contact_form ) || ! method_exists( $contact_form, 'get_properties' ) || ! method_exists( $contact_form, 'set_properties' ) ) {
			return;
		}

		// Contact Form 7 verifies this nonce and capability before firing its save action.
		// Rechecking here also prevents programmatic or REST saves from consuming raw POST data.
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- The exact Contact Form 7 core nonce is verified below.
		$panel_present = isset( $_POST[ self::CF7_PANEL_MARKER ] ) && '1' === sanitize_text_field( wp_unslash( $_POST[ self::CF7_PANEL_MARKER ] ) );
		// Contact Form 7 signs a brand-new form's first save with post_ID=-1, so the
		// nonce action must use the signed integer; absint() would turn it into 1.
		$post_id = isset( $_POST['post_ID'] ) && is_scalar( $_POST['post_ID'] ) ? (int) sanitize_text_field( wp_unslash( $_POST['post_ID'] ) ) : 0;
		$nonce   = isset( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : '';
		$enabled = isset( $_POST[ self::CF7_SETTING ] ) && '1' === sanitize_text_field( wp_unslash( $_POST[ self::CF7_SETTING ] ) );
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		if (
			! $panel_present
			|| '' === $nonce
			|| ! wp_verify_nonce( $nonce, 'wpcf7-save-contact-form_' . $post_id )
			// phpcs:ignore WordPress.WP.Capabilities.Unknown -- Contact Form 7 registers and checks this form-specific capability.
			|| ! current_user_can( 'wpcf7_edit_contact_form', method_exists( $contact_form, 'id' ) ? absint( $contact_form->id() ) : absint( $post_id ) )
		) {
			return;
		}

		$properties = $contact_form->get_properties();
		if ( ! is_array( $properties ) ) {
			return;
		}

		$additional = isset( $properties['additional_settings'] ) && is_scalar( $properties['additional_settings'] )
			? (string) $properties['additional_settings']
			: '';
		$lines      = preg_split( '/\R/', $additional );
		$lines      = is_array( $lines ) ? $lines : array();
		$lines      = array_values(
			array_filter(
				$lines,
				static function ( $line ) {
					return 1 !== preg_match( '/^\s*lmscfp_autocomplete_current_step\s*:/i', (string) $line );
				}
			)
		);

		if ( $enabled ) {
			$lines[] = self::CF7_SETTING . ': on';
		}

		$properties['additional_settings'] = trim( implode( "\n", $lines ) );
		$contact_form->set_properties( $properties );
	}

	/**
	 * Preserve the logged-in learner through Contact Form 7's REST submission.
	 *
	 * Contact Form 7 deliberately omits its wp_rest nonce by default. Enabling its
	 * native nonce only for opted-in forms lets WordPress authenticate the cookie
	 * user on AJAX submissions without changing unrelated Contact Form 7 forms.
	 *
	 * @param bool   $active Existing Contact Form 7 nonce state.
	 * @param object $contact_form Contact Form 7 form object.
	 * @return bool
	 */
	public function enable_cf7_user_nonce( $active, $contact_form ) {
		return (bool) $active || ( $this->cf7_form_is_enabled( $contact_form ) && ! $this->cf7_form_is_demo( $contact_form ) );
	}

	/**
	 * Add signed LearnDash context to an enabled Contact Form 7 form.
	 *
	 * @param array $hidden_fields Existing hidden fields.
	 * @return array
	 */
	public function add_cf7_context( $hidden_fields ) {
		if ( ! is_array( $hidden_fields ) || ! function_exists( 'wpcf7_get_current_contact_form' ) ) {
			return $hidden_fields;
		}

		$contact_form = wpcf7_get_current_contact_form();
		if ( ! $this->cf7_form_is_enabled( $contact_form ) || $this->cf7_form_is_demo( $contact_form ) ) {
			return $hidden_fields;
		}

		$context  = $this->current_step_context();
		$form_key = $this->cf7_form_key( $contact_form );
		if ( empty( $context ) || '' === $form_key || ! $this->current_user_can_complete_context( $context ) ) {
			return $hidden_fields;
		}

		$signed_fields = $this->signed_provider_fields( 'cf7', $form_key, $context );
		if ( empty( $signed_fields ) ) {
			return $hidden_fields;
		}

		$this->mark_step_managed( $context['step_id'] );
		$this->mark_private_response( 'contact-form-7' );
		return array_merge( $hidden_fields, $signed_fields );
	}

	/**
	 * Complete the signed step only after Contact Form 7 reports successful mail.
	 *
	 * @param object $contact_form Contact Form 7 form object.
	 * @return bool Whether this call completed the step.
	 */
	public function handle_cf7_submission( $contact_form ) {
		if ( ! $this->cf7_form_is_enabled( $contact_form ) || $this->cf7_form_is_demo( $contact_form ) ) {
			return false;
		}

		$form_key = $this->cf7_form_key( $contact_form );
		if ( '' === $form_key ) {
			return false;
		}

		if ( ! $this->runtime_class_method_exists( '\\WPCF7_Submission', 'get_instance' ) ) {
			return false;
		}

		$submission = \WPCF7_Submission::get_instance();
		if ( ! is_object( $submission ) || ! method_exists( $submission, 'get_meta' ) || ! method_exists( $submission, 'get_posted_string' ) ) {
			return false;
		}

		$submitted_user = absint( $submission->get_meta( 'current_user_id' ) );
		if ( $submitted_user <= 0 || get_current_user_id() !== $submitted_user ) {
			return false;
		}

		$posted_context = array();
		foreach ( array( 'form_key', 'step_id', 'course_id', 'nonce' ) as $field ) {
			$key                    = 'lmscfp_cf7_' . $field;
			$posted_context[ $key ] = $submission->get_posted_string( $key );
		}

		return $this->complete_signed_provider_request( 'cf7', $form_key, $posted_context );
	}

	/**
	 * Feature-detect an optional provider class at runtime.
	 *
	 * @param string $class_name Fully qualified class name.
	 * @param string $method_name Method name.
	 * @return bool
	 */
	private function runtime_class_method_exists( $class_name, $method_name ) {
		return class_exists( $class_name ) && method_exists( $class_name, $method_name );
	}

	/**
	 * Complete one signed lesson/topic context through LearnDash's public API.
	 *
	 * Public for rollback-only integration coverage of the progress-writing boundary.
	 *
	 * @param int $user_id Learner ID.
	 * @param int $step_id Lesson/topic ID.
	 * @param int $course_id Course ID.
	 * @return bool Whether this call completed the step.
	 */
	public function complete_step( $user_id, $step_id, $course_id ) {
		$user_id   = absint( $user_id );
		$step_id   = absint( $step_id );
		$course_id = absint( $course_id );
		if ( $user_id <= 0 || $step_id <= 0 || $course_id <= 0 ) {
			return false;
		}

		return ProgressWriteGuard::run(
			$user_id,
			function () use ( $user_id, $step_id, $course_id ) {
				return $this->complete_locked_step( $user_id, $step_id, $course_id );
			}
		);
	}

	/**
	 * Recheck the exact step and access after acquiring the learner write lock.
	 *
	 * @param int $user_id Learner ID.
	 * @param int $step_id Lesson/topic ID.
	 * @param int $course_id Course ID.
	 * @return bool
	 */
	private function complete_locked_step( $user_id, $step_id, $course_id ) {
		$post_type = get_post_type( $step_id );

		if (
			$user_id <= 0
			|| $course_id <= 0
			|| ! in_array( $post_type, array( 'sfwd-lessons', 'sfwd-topic' ), true )
			|| 'publish' !== get_post_status( $step_id )
			|| ! $this->step_belongs_to_course( $step_id, $course_id, $post_type )
			|| ! function_exists( 'sfwd_lms_has_access' )
			|| ! sfwd_lms_has_access( $course_id, $user_id )
			// Enrollment alone is not enough: unreleased drip content and unmet
			// course prerequisites must not be completed by a form submission.
			|| ! $this->access()->is_step_released( $step_id, $course_id, $user_id )
			|| ! $this->access()->prerequisites_met( $course_id, $user_id )
			|| $this->step_is_complete( $user_id, $step_id, $course_id, $post_type )
			|| ! function_exists( 'learndash_process_mark_complete' )
		) {
			return false;
		}

		return (bool) learndash_process_mark_complete( $user_id, $step_id, false, $course_id );
	}

	/**
	 * Lazily build the read-only access helper so the early (pre-init) phase
	 * never constructs more than it needs.
	 *
	 * @return ReadOnlyCourseAccess
	 */
	private function access() {
		if ( ! $this->access instanceof ReadOnlyCourseAccess ) {
			$this->access = new ReadOnlyCourseAccess();
		}
		return $this->access;
	}

	/**
	 * Remove Mark Complete once an enabled form was rendered for this step.
	 *
	 * Buttons rendered after the form are removed here. Buttons rendered before
	 * it (for example the LD30 Focus Mode header, or a template that places Mark
	 * Complete above the content) are wrapped in a layout-neutral slot so the
	 * footer style queued by mark_step_managed() can hide them too.
	 *
	 * @param string   $html Existing LearnDash form HTML.
	 * @param \WP_Post $step Step being rendered.
	 * @return string
	 */
	public function hide_mark_complete( $html, $step ) {
		if ( ! is_a( $step, 'WP_Post' ) ) {
			return $html;
		}
		if ( ! empty( $this->managed_steps[ (int) $step->ID ] ) ) {
			return '';
		}
		if (
			! is_string( $html )
			|| '' === trim( $html )
			|| 'publish' !== $step->post_status
			|| ! in_array( $step->post_type, array( 'sfwd-lessons', 'sfwd-topic' ), true )
		) {
			return $html;
		}

		return '<div class="lmscfp-mark-complete-slot" data-lmscfp-mark-complete-step="' . absint( $step->ID ) . '" style="display:contents">' . $html . '</div>';
	}

	/**
	 * Record that an enabled form now owns this step's completion and hide any
	 * of its Mark Complete buttons that were already printed earlier in the page.
	 *
	 * @param int $step_id Lesson/topic ID.
	 * @return void
	 */
	private function mark_step_managed( $step_id ) {
		$step_id = absint( $step_id );
		if ( $step_id <= 0 || ! empty( $this->managed_steps[ $step_id ] ) ) {
			return;
		}
		$this->managed_steps[ $step_id ] = true;

		if ( ! function_exists( 'wp_register_style' ) || ! function_exists( 'wp_add_inline_style' ) ) {
			return;
		}
		// A handle without a file: WordPress prints its inline rules with the
		// footer's late styles, after earlier Mark Complete buttons exist.
		wp_register_style( 'lmscfp-form-managed-steps', false, array(), LMSCFP_VERSION );
		wp_enqueue_style( 'lmscfp-form-managed-steps' );
		wp_add_inline_style( 'lmscfp-form-managed-steps', '[data-lmscfp-mark-complete-step="' . $step_id . '"]{display:none!important}' );
	}

	/**
	 * @param array $form Gravity Forms form object.
	 * @return bool
	 */
	public function form_is_enabled( $form ) {
		if ( ! is_array( $form ) || ! array_key_exists( self::FORM_SETTING, $form ) ) {
			return false;
		}

		return in_array( $form[ self::FORM_SETTING ], array( true, 1, '1', 'on', 'yes' ), true );
	}

	/**
	 * Whether a Contact Form 7 object has its Vital Addons setting enabled.
	 *
	 * @param object $contact_form Contact Form 7 form object.
	 * @return bool
	 */
	public function cf7_form_is_enabled( $contact_form ) {
		if ( ! is_object( $contact_form ) ) {
			return false;
		}

		if ( method_exists( $contact_form, 'is_true' ) ) {
			try {
				return (bool) $contact_form->is_true( self::CF7_SETTING );
			} catch ( \Throwable $error ) {
				unset( $error );
				return false;
			}
		}

		return false;
	}

	/**
	 * Reject Contact Form 7's explicit Demo Mode even though CF7 reports that
	 * lifecycle through its mail-sent action. A demonstration must never write
	 * real learner progress.
	 *
	 * @param object $contact_form Contact Form 7 form object.
	 * @return bool
	 */
	public function cf7_form_is_demo( $contact_form ) {
		if ( ! is_object( $contact_form ) || ! method_exists( $contact_form, 'in_demo_mode' ) ) {
			return false;
		}

		try {
			return (bool) $contact_form->in_demo_mode();
		} catch ( \Throwable $error ) {
			unset( $error );
			return true;
		}
	}

	/**
	 * Resolve only a real lesson/topic request and its current course context.
	 *
	 * @return array{step_id:int,course_id:int}|array{}
	 */
	private function current_step_context() {
		if (
			is_admin()
			|| wp_doing_ajax()
			|| wp_doing_cron()
			|| ( defined( 'REST_REQUEST' ) && REST_REQUEST )
			|| is_feed()
			|| is_preview()
			|| ! is_singular( array( 'sfwd-lessons', 'sfwd-topic' ) )
		) {
			return array();
		}

		$step = get_queried_object();
		if ( ! is_a( $step, 'WP_Post' ) || ! function_exists( 'learndash_get_course_id' ) ) {
			return array();
		}

		$course_id = absint( learndash_get_course_id( $step->ID ) );
		return $course_id > 0
			? array(
				'step_id'   => absint( $step->ID ),
				'course_id' => $course_id,
			)
			: array();
	}

	/**
	 * Whether the current learner has authoritative access to a context.
	 *
	 * @param array{step_id:int,course_id:int} $context Step context.
	 * @return bool
	 */
	private function current_user_can_complete_context( array $context ) {
		$user_id   = get_current_user_id();
		$step_id   = absint( $context['step_id'] );
		$course_id = absint( $context['course_id'] );
		$post_type = get_post_type( $step_id );

		return $user_id > 0
			&& in_array( $post_type, array( 'sfwd-lessons', 'sfwd-topic' ), true )
			&& 'publish' === get_post_status( $step_id )
			&& $this->step_belongs_to_course( $step_id, $course_id, $post_type )
			&& function_exists( 'sfwd_lms_has_access' )
			&& sfwd_lms_has_access( $course_id, $user_id );
	}

	/**
	 * Prove that a lesson/topic belongs to the exact signed course context.
	 *
	 * This explicit relationship check is required for Shared Course Steps and
	 * prevents a valid token for one course being used to complete an unrelated
	 * step through LearnDash's otherwise permissive progress API.
	 *
	 * @param int    $step_id Step ID.
	 * @param int    $course_id Course ID.
	 * @param string $post_type Step post type.
	 * @return bool
	 */
	private function step_belongs_to_course( $step_id, $course_id, $post_type ) {
		if (
			'sfwd-courses' !== get_post_type( $course_id )
			|| 'publish' !== get_post_status( $course_id )
			|| ! function_exists( 'learndash_get_course_steps' )
		) {
			return false;
		}

		$steps = learndash_get_course_steps( absint( $course_id ), array( (string) $post_type ) );
		if ( ! is_array( $steps ) ) {
			return false;
		}

		return in_array( absint( $step_id ), array_map( 'absint', $steps ), true );
	}

	/**
	 * Whether an Elementor Form widget selected Vital Addons's completion action.
	 *
	 * @param object $widget Elementor widget instance.
	 * @return bool
	 */
	private function elementor_widget_is_enabled( $widget ) {
		if ( ! is_object( $widget ) || ! method_exists( $widget, 'get_name' ) || 'form' !== $widget->get_name() ) {
			return false;
		}

		try {
			$actions = method_exists( $widget, 'get_settings_for_display' )
				? $widget->get_settings_for_display( 'submit_actions' )
				: ( method_exists( $widget, 'get_settings' ) ? $widget->get_settings( 'submit_actions' ) : array() );
		} catch ( \Throwable $error ) {
			unset( $error );
			return false;
		}

		return in_array( self::ELEMENTOR_ACTION, $this->normalize_action_list( $actions ), true );
	}

	/**
	 * Normalize Elementor's list/select value across supported storage shapes.
	 *
	 * @param mixed $actions Raw actions.
	 * @return array<int,string>
	 */
	private function normalize_action_list( $actions ) {
		if ( is_string( $actions ) ) {
			$actions = preg_split( '/\s*,\s*/', $actions );
		}

		if ( ! is_array( $actions ) ) {
			return array();
		}

		return array_values(
			array_filter(
				array_map( 'sanitize_key', $actions )
			)
		);
	}

	/**
	 * Build provider-neutral signed context values.
	 *
	 * @param string $provider Provider key.
	 * @param string $form_key Provider form key.
	 * @param array{step_id:int,course_id:int} $context Step context.
	 * @return array<string,string|int>
	 */
	private function signed_provider_fields( $provider, $form_key, array $context ) {
		$provider = sanitize_key( (string) $provider );
		$form_key = sanitize_key( (string) $form_key );
		$user_id  = get_current_user_id();
		$prefix   = 'lmscfp_' . $provider . '_';

		if ( '' === $provider || '' === $form_key || $user_id <= 0 ) {
			return array();
		}

		return array(
			$prefix . 'form_key'  => $form_key,
			$prefix . 'step_id'   => absint( $context['step_id'] ),
			$prefix . 'course_id' => absint( $context['course_id'] ),
			$prefix . 'nonce'     => wp_create_nonce(
				$this->provider_nonce_action(
					$provider,
					$form_key,
					absint( $context['step_id'] ),
					absint( $context['course_id'] ),
					$user_id
				)
			),
		);
	}

	/**
	 * Convert signed fields to escaped hidden inputs.
	 *
	 * @param array<string,string|int> $fields Field values.
	 * @return string
	 */
	private function hidden_fields_markup( array $fields ) {
		$markup = '';
		foreach ( $fields as $name => $value ) {
			$markup .= sprintf(
				'<input type="hidden" name="%1$s" value="%2$s">',
				esc_attr( $name ),
				esc_attr( (string) $value )
			);
		}

		return $markup;
	}

	/**
	 * Verify a provider's server-issued context and complete through LearnDash.
	 *
	 * @param string $provider Provider key.
	 * @param string $expected_form_key Optional server-known form key.
	 * @param array|null $posted_values Provider-normalized posted values, when available.
	 * @return bool
	 */
	private function complete_signed_provider_request( $provider, $expected_form_key = '', $posted_values = null ) {
		$provider = sanitize_key( (string) $provider );
		$prefix   = 'lmscfp_' . $provider . '_';
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- The four values are verified together against the reconstructed nonce action below.
		$request = is_array( $posted_values ) ? $posted_values : $_POST;

		$form_key  = isset( $request[ $prefix . 'form_key' ] ) ? sanitize_key( wp_unslash( $request[ $prefix . 'form_key' ] ) ) : '';
		$step_id   = isset( $request[ $prefix . 'step_id' ] ) ? absint( wp_unslash( $request[ $prefix . 'step_id' ] ) ) : 0;
		$course_id = isset( $request[ $prefix . 'course_id' ] ) ? absint( wp_unslash( $request[ $prefix . 'course_id' ] ) ) : 0;
		$nonce     = isset( $request[ $prefix . 'nonce' ] ) ? sanitize_text_field( wp_unslash( $request[ $prefix . 'nonce' ] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		$user_id           = get_current_user_id();
		$expected_form_key = sanitize_key( (string) $expected_form_key );
		if (
			'' === $provider
			|| '' === $form_key
			|| ( '' !== $expected_form_key && $expected_form_key !== $form_key )
			|| $step_id <= 0
			|| $course_id <= 0
			|| $user_id <= 0
			|| ! wp_verify_nonce( $nonce, $this->provider_nonce_action( $provider, $form_key, $step_id, $course_id, $user_id ) )
		) {
			return false;
		}

		return $this->complete_step( $user_id, $step_id, $course_id );
	}

	/**
	 * Keep learner-bound signed form context out of shared page caches.
	 *
	 * The integration event intentionally exposes no learner, form, step, course,
	 * nonce, or URL value. Cache adapters only need the module, provider family,
	 * and personalized-response signal.
	 *
	 * @param string $provider Provider family that first emitted signed context.
	 * @return bool Whether this request has private-cache protection.
	 */
	private function mark_private_response( $provider ) {
		if ( $this->private_response_marked ) {
			return true;
		}

		$this->private_response_marked = true;
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Standard page-cache bypass constant consumed by supported cache products.
		}
		if ( function_exists( 'nocache_headers' ) && ( 'cli' === PHP_SAPI || ! headers_sent() ) ) {
			PrivateResponse::send_headers();
		}

		do_action(
			'lmscfp_form_completion_private_response',
			array(
				'module_id'    => 'autocomplete-on-gravity-form-submission',
				'personalized' => true,
				'provider'     => in_array( $provider, array( 'gravity-forms', 'elementor-pro', 'contact-form-7' ), true ) ? $provider : 'supported-form',
			)
		);

		return true;
	}

	/**
	 * @param object $contact_form Contact Form 7 form object.
	 * @return string
	 */
	private function cf7_form_key( $contact_form ) {
		if ( ! is_object( $contact_form ) || ! method_exists( $contact_form, 'id' ) ) {
			return '';
		}

		try {
			return sanitize_key( (string) $contact_form->id() );
		} catch ( \Throwable $error ) {
			unset( $error );
			return '';
		}
	}

	/**
	 * @param string $provider Provider key.
	 * @param string $form_key Provider form key.
	 * @param int    $step_id Step ID.
	 * @param int    $course_id Course ID.
	 * @param int    $user_id User ID.
	 * @return string
	 */
	private function provider_nonce_action( $provider, $form_key, $step_id, $course_id, $user_id ) {
		return implode(
			'_',
			array(
				'lmscfp_form_completion',
				sanitize_key( (string) $provider ),
				sanitize_key( (string) $form_key ),
				absint( $step_id ),
				absint( $course_id ),
				absint( $user_id ),
			)
		);
	}

	/**
	 * @param int $form_id Form ID.
	 * @param int $step_id Step ID.
	 * @param int $course_id Course ID.
	 * @return string
	 */
	private function nonce_action( $form_id, $step_id, $course_id ) {
		return 'lmscfp_gf_completion_' . absint( $form_id ) . '_' . absint( $step_id ) . '_' . absint( $course_id );
	}

	/**
	 * @param int    $user_id Learner ID.
	 * @param int    $step_id Step ID.
	 * @param int    $course_id Course ID.
	 * @param string $post_type Step post type.
	 * @return bool
	 */
	private function step_is_complete( $user_id, $step_id, $course_id, $post_type ) {
		if ( 'sfwd-lessons' === $post_type && function_exists( 'learndash_is_lesson_complete' ) ) {
			return (bool) learndash_is_lesson_complete( $user_id, $step_id, $course_id );
		}

		return 'sfwd-topic' === $post_type && function_exists( 'learndash_is_topic_complete' )
			? (bool) learndash_is_topic_complete( $user_id, $step_id, $course_id )
			: false;
	}
}
