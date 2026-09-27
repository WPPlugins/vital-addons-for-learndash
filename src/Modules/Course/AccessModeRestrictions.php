<?php
/**
 * Course-editor access-mode policy, enforced below classic and REST editors.
 *
 * @package LMSCrafter\FeaturePack
 */

namespace LMSCrafter\FeaturePack\Modules\Course;

use LMSCrafter\FeaturePack\Modules\ModuleInterface;

defined( 'ABSPATH' ) || exit;

final class AccessModeRestrictions implements ModuleInterface {

	/** @var array */
	private $settings;

	/** @var bool Whether this class is re-issuing a corrected write. */
	private static $coercing = false;

	public function __construct( array $settings = array() ) {
		$this->settings = $settings;
	}

	/** @return array */
	public static function settings_schema() {
		$fields = array();
		foreach ( self::modes() as $mode => $label ) {
			$fields[ 'allow_' . $mode ] = array(
				'type'        => 'boolean',
				'label'       => $label,
				'description' => __( 'Allow non-administrator course editors to select this access mode. Administrators and trusted background integrations retain control.', 'vital-addons-for-learndash' ),
				'default'     => 'open' !== $mode,
			);
		}
		return $fields;
	}

	/** @return array */
	public static function modes() {
		return array(
			'open'      => __( 'Open', 'vital-addons-for-learndash' ),
			'free'      => __( 'Free (registration required)', 'vital-addons-for-learndash' ),
			'paynow'    => __( 'Buy Now', 'vital-addons-for-learndash' ),
			'subscribe' => __( 'Recurring', 'vital-addons-for-learndash' ),
			'closed'    => __( 'Closed', 'vital-addons-for-learndash' ),
		);
	}

	public function register() {
		add_filter( 'learndash_settings_fields', array( $this, 'filter_fields' ), 100, 2 );
		add_filter( 'add_post_metadata', array( $this, 'guard_write' ), 100, 5 );
		add_filter( 'update_post_metadata', array( $this, 'guard_write' ), 100, 5 );
		add_filter( 'delete_post_metadata', array( $this, 'guard_delete' ), 100, 5 );
	}

	/** @return bool */
	private function restricted_editor() {
		return get_current_user_id() > 0 && ! current_user_can( 'manage_options' ) && ! is_super_admin();
	}

	/** @param mixed $mode Mode. @return bool */
	public function allows( $mode ) {
		return is_string( $mode ) && array_key_exists( $mode, self::modes() )
			&& ( isset( $this->settings[ 'allow_' . $mode ] ) ? true === $this->settings[ 'allow_' . $mode ] : 'open' !== $mode );
	}

	/** @param mixed $fields Fields. @param string $section Section. @return mixed */
	public function filter_fields( $fields, $section ) {
		if ( ! $this->restricted_editor() || ! is_array( $fields ) || ! isset( $fields['course_price_type']['options'] ) ) {
			return $fields;
		}
		unset( $section );
		// Only a mode that is actually stored on this course may be retained. On
		// a new course the field shows LearnDash's default (usually Open), which
		// the editor cannot save; preselect the safest allowed mode instead.
		$stored  = $this->stored_mode( $this->edited_course_id() );
		$current = null !== $stored ? $stored : '';
		foreach ( $fields['course_price_type']['options'] as $mode => $option ) {
			// Retain an existing restricted value so unrelated edits cannot silently
			// convert the course. The server still prohibits choosing it elsewhere.
			if ( $mode !== $current && ! $this->allows( $mode ) ) {
				unset( $fields['course_price_type']['options'][ $mode ] );
			}
		}
		$shown = isset( $fields['course_price_type']['value'] ) ? $fields['course_price_type']['value'] : '';
		if ( ! is_scalar( $shown ) || ! array_key_exists( (string) $shown, $fields['course_price_type']['options'] ) ) {
			$fallback = $this->fallback_mode();
			if ( '' !== $fallback && array_key_exists( $fallback, $fields['course_price_type']['options'] ) ) {
				$fields['course_price_type']['value'] = $fallback;
			}
		}
		$fields['course_price_type']['help_text'] = __( 'Vital Addons limits available access modes. An existing restricted mode can be retained, but cannot be newly selected. Ask an administrator to change the policy.', 'vital-addons-for-learndash' );
		return $fields;
	}

	/** @param mixed $check Previous decision. @param int $id Post. @param string $key Key. @param mixed $value Value. @param mixed $previous Previous/unique. @return mixed */
	public function guard_write( $check, $id, $key, $value, $previous = null ) {
		if ( null !== $check || ! $this->restricted_editor() || 'sfwd-courses' !== get_post_type( $id ) ) {
			return $check;
		}
		if ( ! in_array( $key, array( '_ld_price_type', '_sfwd-courses' ), true ) ) {
			return $check;
		}
		$raw_value = $value;
		$field     = 'sfwd-courses_course_price_type';
		$old       = get_post_meta( $id, $key, true );
		if ( '_sfwd-courses' === $key ) {
			$old   = is_array( $old ) && isset( $old[ $field ] ) ? $old[ $field ] : null;
			$value = is_array( $value ) && isset( $value[ $field ] ) ? $value[ $field ] : null;
		}
		if ( $old === $value || $this->allows( $value ) ) {
			return $check;
		}

		// A disallowed choice keeps the course's existing mode, or the safest
		// allowed mode for a course that has none yet. Every other course setting
		// is still saved; previously the whole settings record was discarded.
		$fallback = is_string( $old ) && '' !== $old ? $old : $this->fallback_mode();
		if ( '' === $fallback || self::$coercing || ! function_exists( 'add_metadata' ) || ! function_exists( 'update_metadata' ) ) {
			return false;
		}
		if ( '_sfwd-courses' === $key ) {
			if ( ! is_array( $raw_value ) ) {
				return false;
			}
			$raw_value[ $field ] = $fallback;
		} else {
			$raw_value = $fallback;
		}

		self::$coercing = true;
		try {
			// add_metadata()/update_metadata() unslash their input again.
			$result = 'add_post_metadata' === current_filter()
				? add_metadata( 'post', $id, $key, wp_slash( $raw_value ), (bool) $previous )
				: update_metadata( 'post', $id, $key, wp_slash( $raw_value ), null === $previous ? '' : $previous );
		} finally {
			self::$coercing = false;
		}
		return false === $result ? false : $result;
	}

	/**
	 * Safest allowed mode for a course that has no stored mode yet: Closed when
	 * permitted, otherwise the first allowed mode, or '' when none is allowed.
	 *
	 * @return string
	 */
	private function fallback_mode() {
		if ( $this->allows( 'closed' ) ) {
			return 'closed';
		}
		foreach ( array_keys( self::modes() ) as $mode ) {
			if ( $this->allows( $mode ) ) {
				return $mode;
			}
		}
		return '';
	}

	/**
	 * Stored access mode of a course, or null when none is saved yet.
	 *
	 * @param int $course_id Course ID.
	 * @return string|null
	 */
	private function stored_mode( $course_id ) {
		if ( $course_id <= 0 ) {
			return null;
		}
		$settings = get_post_meta( $course_id, '_sfwd-courses', true );
		return is_array( $settings ) && isset( $settings['sfwd-courses_course_price_type'] ) && is_string( $settings['sfwd-courses_course_price_type'] ) && '' !== $settings['sfwd-courses_course_price_type']
			? $settings['sfwd-courses_course_price_type']
			: null;
	}

	/**
	 * Course open in the editor while LearnDash builds its settings fields.
	 *
	 * @return int
	 */
	private function edited_course_id() {
		$post = isset( $GLOBALS['post'] ) ? $GLOBALS['post'] : null;
		return is_object( $post ) && isset( $post->ID, $post->post_type ) && 'sfwd-courses' === $post->post_type ? absint( $post->ID ) : 0;
	}

	/** @param mixed $check Decision. @param int $id Post. @param string $key Key. @param mixed $value Value. @param bool $all All rows. @return mixed */
	public function guard_delete( $check, $id, $key, $value, $all = false ) {
		unset( $value, $all );
		if ( null === $check && $this->restricted_editor() && 'sfwd-courses' === get_post_type( $id ) && in_array( $key, array( '_ld_price_type', '_sfwd-courses' ), true ) ) {
			return false;
		}
		return $check;
	}
}
