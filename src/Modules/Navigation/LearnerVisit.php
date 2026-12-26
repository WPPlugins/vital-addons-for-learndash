<?php
/**
 * Request checks shared by the visit-based learning modules.
 *
 * @package LMSCrafter\FeaturePack
 */

namespace LMSCrafter\FeaturePack\Modules\Navigation;

defined( 'ABSPATH' ) || exit;

trait LearnerVisit {
	/**
	 * Only an ordinary page GET counts as a visit. WordPress fires the wp
	 * action before its HEAD response exits and also during form submissions.
	 *
	 * @return bool
	 */
	private function is_learner_visit() {
		return isset( $_SERVER['REQUEST_METHOD'] )
			&& 'GET' === $_SERVER['REQUEST_METHOD']
			&& ! $this->is_system_request()
			&& ! ( function_exists( 'wp_is_json_request' ) && wp_is_json_request() )
			&& ! $this->is_speculative_request();
	}

	/**
	 * @return bool
	 */
	private function is_system_request() {
		return is_admin()
			|| wp_doing_ajax()
			|| wp_doing_cron()
			|| ( function_exists( 'wp_is_serving_rest_request' ) && wp_is_serving_rest_request() )
			|| ( defined( 'REST_REQUEST' ) && REST_REQUEST )
			|| ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST )
			|| ( defined( 'WP_CLI' ) && WP_CLI )
			|| is_feed()
			|| is_embed()
			|| is_preview();
	}

	/**
	 * Browsers prefetch or prerender links a learner merely hovers (instant.page,
	 * Speculation Rules, link prefetch). Those requests carry the learner's
	 * cookies but are not visits, so they must never complete a step.
	 *
	 * @return bool
	 */
	private function is_speculative_request() {
		foreach ( array( 'HTTP_SEC_PURPOSE', 'HTTP_PURPOSE', 'HTTP_X_PURPOSE', 'HTTP_X_MOZ' ) as $header ) {
			if ( ! isset( $_SERVER[ $header ] ) || ! is_scalar( $_SERVER[ $header ] ) ) {
				continue;
			}
			$value = strtolower( sanitize_text_field( wp_unslash( (string) $_SERVER[ $header ] ) ) );
			if ( false !== strpos( $value, 'prefetch' ) || false !== strpos( $value, 'prerender' ) || false !== strpos( $value, 'preview' ) ) {
				return true;
			}
		}
		return false;
	}
}
