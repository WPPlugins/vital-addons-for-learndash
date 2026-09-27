<?php
/**
 * Prerequisite guidance and call-to-action controls.
 *
 * @package LMSCrafter\FeaturePack
 */

namespace LMSCrafter\FeaturePack\Modules\Course;

use LMSCrafter\FeaturePack\Modules\ModuleInterface;
use LMSCrafter\FeaturePack\Support\FrontendAppearance;
use LMSCrafter\FeaturePack\Support\RedirectPolicy;

defined( 'ABSPATH' ) || exit;

final class PrerequisiteMessageCta implements ModuleInterface {
	private const META_KEY     = '_lmscfp_prerequisite_cta_destination';
	private const NONCE_ACTION = 'lmscfp_prerequisite_cta_destination';
	private const NONCE_NAME   = 'lmscfp_prerequisite_cta_nonce';

	/** @var string */
	private $message;
	/** @var string */
	private $cta_label;
	/** @var bool */
	private $use_custom_destination;
	/** @var RedirectPolicy */
	private $policy;
	/** @var FrontendAppearance */
	private $appearance;
	/** @var array|false Exact prerequisite context captured from LearnDash's native template call. */
	private $pending_context = false;
	/** @var bool */
	private $registered = false;

	public function __construct( array $settings ) {
		$this->message                = isset( $settings['message'] ) && is_string( $settings['message'] )
			? trim( wp_kses_post( $settings['message'] ) )
			: '';
		$this->cta_label              = isset( $settings['cta_label'] ) && is_string( $settings['cta_label'] )
			? trim( sanitize_text_field( $settings['cta_label'] ) )
			: '';
		$this->use_custom_destination = isset( $settings['use_custom_destination'] )
			&& in_array( $settings['use_custom_destination'], array( true, 1, '1' ), true );
		$this->policy                 = new RedirectPolicy();
		$this->appearance             = new FrontendAppearance( $settings, 'prerequisite-message-cta' );
	}

	/**
	 * Register only the output and editor controls that can do useful work.
	 *
	 * @return void
	 */
	public function register() {
		if ( $this->registered ) {
			return;
		}

		$this->registered = true;
		if ( '' !== $this->message || '' !== $this->cta_label ) {
			add_filter( 'ld_template_args_learndash_course_prerequisites_message', array( $this, 'capture_prerequisite_template_args' ), 50, 3 );
			add_filter( 'learndash_alert_message', array( $this, 'filter_classic_alert_message' ), 50, 3 );
			add_filter( 'learndash_content', array( $this, 'filter_legacy_prerequisite_content' ), 50, 2 );
			add_action( 'wp_enqueue_scripts', array( $this, 'register_style' ) );
		}

		if ( $this->use_custom_destination ) {
			add_action( 'add_meta_boxes_sfwd-courses', array( $this, 'add_course_meta_box' ) );
			add_action( 'save_post_sfwd-courses', array( $this, 'save_custom_destination' ), 10, 2 );
		}
	}

	/**
	 * Register the presentation layer without sending it to unrelated pages.
	 *
	 * @return void
	 */
	public function register_style() {
		FrontendAppearance::register_style();
		wp_register_style(
			'lmscfp-prerequisite-message',
			LMSCFP_URL . 'assets/prerequisite-message.css',
			array( FrontendAppearance::STYLE_HANDLE ),
			$this->asset_version()
		);
	}

	/**
	 * Enqueue CSS only after Vital Addons has produced an owned component root.
	 *
	 * @return void
	 */
	public function enqueue_style() {
		$this->register_style();
		wp_enqueue_style( 'lmscfp-prerequisite-message' );
	}

	/**
	 * Capture LearnDash's exact prerequisite-template invocation without changing it.
	 *
	 * Core calls this dynamic filter immediately before including the locked-course
	 * template. Using that native snapshot avoids guessing whether a generic alert is
	 * a prerequisite message and avoids re-running third-party access/bypass filters.
	 *
	 * @param mixed  $args Template arguments.
	 * @param mixed  $filepath Resolved template path.
	 * @param mixed  $should_echo Whether LearnDash will echo the template.
	 * @return mixed
	 */
	public function capture_prerequisite_template_args( $args, $filepath = '', $should_echo = false ) {
		unset( $filepath, $should_echo );

		$this->pending_context = false;
		if ( ! is_array( $args ) ) {
			return $args;
		}

		$this->pending_context = $this->context_from_template_args( $args );

		return $args;
	}

	/**
	 * Replace only LearnDash's actual locked-prerequisite alert message.
	 *
	 * @param string $message Native alert message.
	 * @param string $type Native alert type.
	 * @param string $icon Native alert icon classes.
	 * @return mixed
	 */
	public function filter_classic_alert_message( $message, $type, $icon ) {
		$context               = $this->pending_context;
		$this->pending_context = false;

		if ( ! is_string( $message ) || ! is_string( $type ) || ! is_string( $icon ) ) {
			return $message;
		}

		if (
			'warning' !== $type
			|| false === strpos( $icon, 'alert' )
			|| false !== strpos( $message, 'lmscfp-prerequisite-guidance' )
		) {
			return $message;
		}

		if ( ! $context || ! $this->contains_course_links( $message, $context['unmet_ids'] ) ) {
			return $message;
		}

		$output  = '' !== $this->message
			? $this->render_guidance( $context, true )
			: $message;
		$output .= $this->render_cta( $context );

		return wp_kses_post( $output );
	}

	/**
	 * Customize LearnDash Legacy's exact prerequisite container.
	 *
	 * Legacy does not render the LD30 alert filter. LearnDash applies this public
	 * content filter to the completed template output, so the captured native context
	 * plus the exact legacy container keeps the fallback narrowly scoped.
	 *
	 * @param mixed $content LearnDash content.
	 * @param mixed $post Current LearnDash post.
	 * @return mixed
	 */
	public function filter_legacy_prerequisite_content( $content, $post ) {
		$context               = $this->pending_context;
		$this->pending_context = false;

		if (
			! $context
			|| ! is_string( $content )
			|| ! is_a( $post, 'WP_Post' )
			|| (int) $post->ID !== (int) $context['current_post']->ID
			|| false !== strpos( $content, 'lmscfp-prerequisite-guidance' )
			|| ! $this->is_native_legacy_container( $content )
			|| ! $this->contains_course_links( $content, $context['unmet_ids'] )
		) {
			return $content;
		}

		$cta = $this->render_cta( $context );
		if ( '' === $this->message ) {
			if ( '' === $cta ) {
				return $content;
			}

			$updated = preg_replace( '#</div>\s*$#i', wp_kses_post( $cta ) . '</div>', $content, 1 );

			return is_string( $updated ) ? $updated : $content;
		}

		return wp_kses_post(
			'<div id="learndash_complete_prerequisites">'
			. $this->render_guidance( $context, true )
			. $cta
			. '</div>'
		);
	}

	/**
	 * Add a compact per-course sales/help destination field.
	 *
	 * @param \WP_Post $post Current course.
	 * @return void
	 */
	public function add_course_meta_box( $post ) {
		if ( ! is_a( $post, 'WP_Post' ) || 'sfwd-courses' !== $post->post_type ) {
			return;
		}

		add_meta_box(
			'lmscfp-prerequisite-cta',
			__( 'Vital Addons Prerequisite CTA', 'vital-addons-for-learndash' ),
			array( $this, 'render_course_meta_box' ),
			'sfwd-courses',
			'side',
			'default',
			array( '__block_editor_compatible_meta_box' => true )
		);
	}

	/**
	 * Render the per-course same-site CTA destination.
	 *
	 * @param \WP_Post $post Current course.
	 * @return void
	 */
	public function render_course_meta_box( $post ) {
		if ( ! is_a( $post, 'WP_Post' ) || 'sfwd-courses' !== $post->post_type ) {
			return;
		}

		$value = $this->safe_custom_destination( get_post_meta( $post->ID, self::META_KEY, true ), $post->ID );

		wp_nonce_field( self::NONCE_ACTION, self::NONCE_NAME );
		?>
		<p>
			<label for="lmscfp-prerequisite-cta-destination"><strong><?php esc_html_e( 'CTA destination', 'vital-addons-for-learndash' ); ?></strong></label>
		</p>
		<input
			type="text"
			id="lmscfp-prerequisite-cta-destination"
			name="lmscfp_prerequisite_cta_destination"
			class="widefat"
			value="<?php echo esc_attr( $value ); ?>"
			placeholder="/course-sales/"
			inputmode="url"
			autocomplete="url"
			aria-describedby="lmscfp-prerequisite-cta-destination-help"
		>
		<p id="lmscfp-prerequisite-cta-destination-help" class="description"><?php esc_html_e( 'Same-site full URL or path. Leave blank to hide the custom CTA for this course.', 'vital-addons-for-learndash' ); ?></p>
		<?php
	}

	/**
	 * Save one validated per-course CTA destination.
	 *
	 * @param int      $post_id Course ID.
	 * @param \WP_Post $post Course post.
	 * @return void
	 */
	public function save_custom_destination( $post_id, $post ) {
		if (
			! is_a( $post, 'WP_Post' )
			|| 'sfwd-courses' !== $post->post_type
			|| absint( $post_id ) !== (int) $post->ID
			|| 'sfwd-courses' !== get_post_type( $post_id )
			|| ! isset( $_POST[ self::NONCE_NAME ] )
			|| ! is_string( $_POST[ self::NONCE_NAME ] )
			|| ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST[ self::NONCE_NAME ] ) ), self::NONCE_ACTION )
			|| ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE )
			|| wp_is_post_revision( $post_id )
			|| ! current_user_can( 'edit_post', $post_id )
		) {
			return;
		}

		if ( ! isset( $_POST['lmscfp_prerequisite_cta_destination'] ) || ! is_string( $_POST['lmscfp_prerequisite_cta_destination'] ) ) {
			return;
		}

		$value = sanitize_text_field( wp_unslash( $_POST['lmscfp_prerequisite_cta_destination'] ) );
		$value = $this->safe_custom_destination( $value, $post_id );

		if ( '' === $value ) {
			delete_post_meta( $post_id, self::META_KEY );
			return;
		}

		update_post_meta( $post_id, self::META_KEY, $value );
	}

	/**
	 * Validate LearnDash's exact locked-prerequisite template snapshot.
	 *
	 * @param array $args Native prerequisite-template arguments.
	 * @return array{course_id:int,current_post:\WP_Post,user_id:int,comparison:string,unmet_ids:array<int,int>}|false
	 */
	private function context_from_template_args( array $args ) {
		$user_id = get_current_user_id();
		if ( $user_id < 1 ) {
			return false;
		}

		$current_post = isset( $args['current_post'] ) ? $args['current_post'] : null;
		$queried_post = get_queried_object();
		if (
			! is_a( $current_post, 'WP_Post' )
			|| ! is_a( $queried_post, 'WP_Post' )
			|| (int) $current_post->ID !== (int) $queried_post->ID
		) {
			return false;
		}

		$course_post_type = function_exists( 'learndash_get_post_type_slug' ) ? learndash_get_post_type_slug( 'course' ) : 'sfwd-courses';
		$allowed_types    = function_exists( 'learndash_get_post_types' )
			? learndash_get_post_types( 'course' )
			: array( 'sfwd-courses', 'sfwd-lessons', 'sfwd-topic', 'sfwd-quiz' );
		if ( ! in_array( $current_post->post_type, (array) $allowed_types, true ) || 'publish' !== $current_post->post_status ) {
			return false;
		}

		$course_id = absint( learndash_get_course_id( $current_post->ID ) );
		if (
			$course_id < 1
			|| get_post_type( $course_id ) !== $course_post_type
			|| 'publish' !== get_post_status( $course_id )
			|| ! learndash_get_course_prerequisite_enabled( $course_id )
		) {
			return false;
		}

		if ( ! $this->is_exact_course_context( $current_post, $course_id, $course_post_type ) ) {
			return false;
		}

		$comparison = learndash_get_course_prerequisite_compare( $course_id );
		if ( ! in_array( $comparison, array( 'ANY', 'ALL' ), true ) ) {
			return false;
		}

		$statuses = isset( $args['prerequisite_posts_all'] ) ? $args['prerequisite_posts_all'] : null;
		if ( ! is_array( $statuses ) || empty( $statuses ) ) {
			return false;
		}
		if ( 'ANY' === $comparison && in_array( true, $statuses, true ) ) {
			return false;
		}
		if ( 'ALL' === $comparison && ! in_array( false, $statuses, true ) ) {
			return false;
		}

		if ( function_exists( 'learndash_get_course_prerequisite' ) ) {
			$configured_ids = array_values( array_unique( array_filter( array_map( 'absint', (array) learndash_get_course_prerequisite( $course_id ) ) ) ) );
			$status_ids     = array_values( array_unique( array_filter( array_map( 'absint', array_keys( $statuses ) ) ) ) );
			sort( $configured_ids, SORT_NUMERIC );
			sort( $status_ids, SORT_NUMERIC );
			if ( $configured_ids !== $status_ids ) {
				return false;
			}
		}

		$unmet_ids = array();
		foreach ( (array) $statuses as $prerequisite_id => $is_complete ) {
			$prerequisite_id = absint( $prerequisite_id );
			if ( true === $is_complete ) {
				continue;
			}

			if (
				false !== $is_complete
				|| $prerequisite_id < 1
				|| $prerequisite_id === $course_id
				|| get_post_type( $prerequisite_id ) !== $course_post_type
				|| 'publish' !== get_post_status( $prerequisite_id )
				|| ! is_string( get_permalink( $prerequisite_id ) )
			) {
				return false;
			}

			$unmet_ids[] = $prerequisite_id;
		}

		if ( empty( $unmet_ids ) ) {
			return false;
		}

		return array(
			'course_id'    => $course_id,
			'current_post' => $current_post,
			'user_id'      => $user_id,
			'comparison'   => $comparison,
			'unmet_ids'    => array_values( array_unique( $unmet_ids ) ),
		);
	}

	/**
	 * Prove that the displayed post is the exact course or one of its real steps.
	 *
	 * @param \WP_Post $current_post Displayed LearnDash post.
	 * @param int      $course_id Resolved course ID.
	 * @param string   $course_post_type LearnDash course post type.
	 * @return bool
	 */
	private function is_exact_course_context( $current_post, $course_id, $course_post_type ) {
		if ( $course_post_type === $current_post->post_type ) {
			return (int) $current_post->ID === (int) $course_id;
		}

		if ( ! function_exists( 'learndash_course_get_steps_by_type' ) ) {
			return false;
		}

		$step_ids = learndash_course_get_steps_by_type( $course_id, $current_post->post_type );
		if ( ! is_array( $step_ids ) ) {
			return false;
		}

		return in_array( (int) $current_post->ID, array_map( 'absint', $step_ids ), true );
	}

	/**
	 * Whether output is exactly LearnDash Legacy's prerequisite wrapper.
	 *
	 * @param string $content Candidate LearnDash content.
	 * @return bool
	 */
	private function is_native_legacy_container( $content ) {
		return 1 === preg_match(
			'#^\s*<div\b(?=[^>]*\bid=(?:"learndash_complete_prerequisites"|\'learndash_complete_prerequisites\'))[^>]*>.*</div>\s*$#is',
			$content
		);
	}

	/**
	 * Confirm that filtered HTML links to every expected unmet prerequisite course.
	 *
	 * @param string $html Native alert HTML.
	 * @param int[]  $unmet_ids Published unmet prerequisite IDs.
	 * @return bool
	 */
	private function contains_course_links( $html, array $unmet_ids ) {
		if ( ! class_exists( 'WP_HTML_Tag_Processor' ) ) {
			return false;
		}

		$linked_urls = array();
		$processor   = new \WP_HTML_Tag_Processor( $html );
		while ( $processor->next_tag( array( 'tag_name' => 'A' ) ) ) {
			$href = $processor->get_attribute( 'href' );
			if ( ! is_string( $href ) ) {
				continue;
			}

			$href = html_entity_decode( esc_url_raw( $href ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			if ( '' !== $href ) {
				$linked_urls[] = $href;
			}
		}

		foreach ( $unmet_ids as $prerequisite_id ) {
			$permalink = get_permalink( $prerequisite_id );
			if ( ! is_string( $permalink ) ) {
				return false;
			}

			$permalink = html_entity_decode( esc_url_raw( $permalink ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			if ( '' === $permalink || ! in_array( $permalink, $linked_urls, true ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Render configured guidance and, for Classic output, the unmet course list.
	 *
	 * @param array $context Validated prerequisite context.
	 * @param bool  $include_course_list Whether the native list is being replaced.
	 * @return string
	 */
	private function render_guidance( array $context, $include_course_list ) {
		$this->enqueue_style();
		$output = '<div ' . $this->appearance->attributes( 'lmscfp-prerequisite-guidance' ) . '>' . wpautop( wp_kses_post( $this->message ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- FrontendAppearance returns escaped attributes.
		if ( $include_course_list ) {
			$links = array();
			foreach ( $context['unmet_ids'] as $prerequisite_id ) {
				$links[] = sprintf(
					'<a href="%1$s">%2$s</a>',
					esc_url( get_permalink( $prerequisite_id ) ),
					esc_html( get_the_title( $prerequisite_id ) )
				);
			}

			if ( 'ANY' === $context['comparison'] && count( $links ) > 1 ) {
				$list_label = __( 'Complete any one:', 'vital-addons-for-learndash' );
			} elseif ( 1 === count( $links ) ) {
				$list_label = __( 'Required course:', 'vital-addons-for-learndash' );
			} else {
				$list_label = __( 'Required courses:', 'vital-addons-for-learndash' );
			}

			$output .= sprintf(
				'<p class="lmscfp-prerequisite-guidance__courses"><strong>%1$s</strong> %2$s</p>',
				esc_html( $list_label ),
				implode( ', ', $links ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Every link is escaped above.
			);
		}

		return $output . '</div>';
	}

	/**
	 * Render an optional safe CTA for the first unmet prerequisite or a course URL.
	 *
	 * @param array $context Validated prerequisite context.
	 * @return string
	 */
	private function render_cta( array $context ) {
		if ( '' === $this->cta_label ) {
			return '';
		}

		$destination = $this->use_custom_destination
			? $this->safe_custom_destination( get_post_meta( $context['course_id'], self::META_KEY, true ), $context['course_id'] )
			: esc_url_raw( get_permalink( reset( $context['unmet_ids'] ) ) );
		if ( '' === $destination ) {
			return '';
		}

		$this->enqueue_style();

		return sprintf(
			'<p %1$s><a class="ld-button lmscfp-prerequisite-cta" href="%2$s">%3$s</a></p>',
			$this->appearance->attributes( 'lmscfp-prerequisite-guidance lmscfp-prerequisite-guidance--cta' ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- FrontendAppearance returns escaped attributes.
			esc_url( $destination ),
			esc_html( $this->cta_label )
		);
	}

	/**
	 * Normalize a same-site destination and reject a direct loop to this course.
	 *
	 * @param string $destination Candidate URL or root-relative path.
	 * @param int    $course_id Course that owns the setting.
	 * @return string
	 */
	private function safe_custom_destination( $destination, $course_id ) {
		if ( ! is_string( $destination ) ) {
			return '';
		}

		$destination = $this->policy->normalize( $destination );
		if ( '' === $destination ) {
			return '';
		}

		$target_id = function_exists( 'url_to_postid' ) ? absint( url_to_postid( $destination ) ) : 0;
		if ( $target_id > 0 ) {
			$target_course_id = function_exists( 'learndash_get_course_id' ) ? absint( learndash_get_course_id( $target_id ) ) : 0;
			if ( absint( $course_id ) === $target_id || absint( $course_id ) === $target_course_id ) {
				return '';
			}
		}

		$course_url = $this->policy->normalize( get_permalink( $course_id ) );
		return $destination === $course_url ? '' : $destination;
	}

	/** @return string */
	private function asset_version() {
		$asset_path = dirname( __DIR__, 3 ) . '/assets/prerequisite-message.css';
		$modified   = is_readable( $asset_path ) ? filemtime( $asset_path ) : false;

		return false === $modified
			? LMSCFP_VERSION
			: LMSCFP_VERSION . '.' . (string) $modified;
	}
}
