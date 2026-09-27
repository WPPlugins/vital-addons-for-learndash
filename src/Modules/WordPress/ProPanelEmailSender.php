<?php
/**
 * Sender identity for LearnDash ProPanel's email-arguments extension point.
 *
 * @package LMSCrafter\FeaturePack
 */

namespace LMSCrafter\FeaturePack\Modules\WordPress;

use LMSCrafter\FeaturePack\Modules\ModuleInterface;

defined( 'ABSPATH' ) || exit;

final class ProPanelEmailSender implements ModuleInterface {
	/** @var array */
	private $settings;

	public function __construct( array $settings = array() ) {
		$this->settings = $settings;
	}

	/** @return array */
	public static function settings_schema() {
		return array(
			'from_email' => array(
				'type'        => 'email',
				'label'       => __( 'From email', 'vital-addons-for-learndash' ),
				'description' => __( 'Use an address authorized by your sending domain. Blank preserves ProPanel’s sender.', 'vital-addons-for-learndash' ),
				'default'     => '',
			),
			'from_name'  => array(
				'type'           => 'text',
				'label'          => __( 'From name', 'vital-addons-for-learndash' ),
				'description'    => __( 'Optional display name; used only with a valid From email.', 'vital-addons-for-learndash' ),
				'maximum_length' => 150,
				'default'        => '',
			),
			'reply_to'   => array(
				'type'        => 'email',
				'label'       => __( 'Reply-To email', 'vital-addons-for-learndash' ),
				'description' => __( 'Blank preserves ProPanel’s reply address. SMTP plugins may override the sender; this does not configure email delivery.', 'vital-addons-for-learndash' ),
				'default'     => '',
			),
		);
	}

	public function register() {
		add_filter( 'ld_propanel_email_users_args', array( $this, 'filter_mail' ), 100 );
	}

	/** @param mixed $value Email candidate. @return string */
	public static function email( $value ) {
		return is_string( $value ) && ! preg_match( '/[\r\n\x00]/', $value ) && is_email( trim( $value ) ) ? trim( $value ) : '';
	}

	/** @param mixed $args Native mail arguments. @return mixed */
	public function filter_mail( $args ) {
		if ( ! is_array( $args ) ) {
			return $args;
		}
		$from  = self::email( isset( $this->settings['from_email'] ) ? $this->settings['from_email'] : '' );
		$reply = self::email( isset( $this->settings['reply_to'] ) ? $this->settings['reply_to'] : '' );
		if ( '' === $from && '' === $reply ) {
			return $args;
		}
		$headers = isset( $args['headers'] ) ? $args['headers'] : array();
		if ( ! is_array( $headers ) && ! is_string( $headers ) ) {
			return $args;
		}
		$lines = is_string( $headers ) ? preg_split( '/\r\n|\r|\n/', $headers ) : $headers;
		$kept  = array();
		foreach ( $lines as $line ) {
			if ( ! is_string( $line ) ) {
				return $args;
			}
			// Expand array elements as well: WordPress accepts multi-line headers.
			foreach ( preg_split( '/\r\n|\r|\n/', $line ) as $part ) {
				if ( ( '' !== $from && preg_match( '/^\s*from\s*:/i', $part ) ) || ( '' !== $reply && preg_match( '/^\s*reply-to\s*:/i', $part ) ) ) {
					continue;
				}
				$kept[] = $part;
			}
		}
		if ( '' !== $from ) {
			$name   = isset( $this->settings['from_name'] ) && is_string( $this->settings['from_name'] ) ? $this->settings['from_name'] : '';
			$name   = preg_match( '/[\r\n\x00]/', $name ) ? '' : trim( str_replace( array( '<', '>', '"', '\\' ), '', sanitize_text_field( $name ) ) );
			$kept[] = 'From: ' . ( '' !== $name ? '"' . $name . '" <' . $from . '>' : $from );
		}
		if ( '' !== $reply ) {
			$kept[] = 'Reply-To: ' . $reply;
		}
		$args['headers'] = is_string( $headers ) ? implode( "\r\n", $kept ) : $kept;
		return $args;
	}
}
