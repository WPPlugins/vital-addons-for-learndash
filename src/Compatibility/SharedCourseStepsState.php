<?php
/**
 * Authoritative LearnDash Shared Course Steps compatibility state.
 *
 * @package LMSCrafter\FeaturePack
 */

namespace LMSCrafter\FeaturePack\Compatibility;

defined( 'ABSPATH' ) || exit;

final class SharedCourseStepsState {
	public const ENABLED  = 'enabled';
	public const DISABLED = 'disabled';
	public const UNKNOWN  = 'unknown';

	/** @var array<string,mixed> */
	private $environment;

	/**
	 * Environment overrides exist only for deterministic dependency-free tests.
	 * Production callers should use the empty default.
	 *
	 * @param array<string,mixed> $environment Optional state override.
	 */
	public function __construct( array $environment = array() ) {
		$this->environment = $environment;
	}

	/**
	 * Return enabled, disabled, or unknown without guessing.
	 *
	 * @return string
	 */
	public function get() {
		if ( array_key_exists( 'shared_steps_state', $this->environment ) ) {
			$state = is_scalar( $this->environment['shared_steps_state'] )
				? sanitize_key( (string) $this->environment['shared_steps_state'] )
				: self::UNKNOWN;

			return in_array( $state, array( self::ENABLED, self::DISABLED ), true ) ? $state : self::UNKNOWN;
		}

		if ( ! function_exists( 'learndash_is_course_shared_steps_enabled' ) ) {
			return self::UNKNOWN;
		}

		try {
			return learndash_is_course_shared_steps_enabled() ? self::ENABLED : self::DISABLED;
		} catch ( \Throwable $error ) {
			unset( $error );
			return self::UNKNOWN;
		}
	}

	/**
	 * Anything except a verified disabled state blocks context-free step links.
	 *
	 * @return bool
	 */
	public function blocks_context_free_links() {
		return self::DISABLED !== $this->get();
	}
}
