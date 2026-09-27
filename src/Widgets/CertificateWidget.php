<?php
/**
 * Classic earned-certificates widget.
 *
 * @package LMSCrafter\FeaturePack
 */

namespace LMSCrafter\FeaturePack\Widgets;

use LMSCrafter\FeaturePack\Modules\Quiz\CertificateControls;
use WP_Widget;

defined( 'ABSPATH' ) || exit;

final class CertificateWidget extends WP_Widget {
	/** @var CertificateControls */
	private $module;

	public function __construct( CertificateControls $module ) {
		$this->module = $module;
		parent::__construct(
			'lmscfp_earned_certificates',
			__( 'Earned Certificates — Vital Addons', 'vital-addons-for-learndash' ),
			array(
				'description' => __( 'Displays LearnDash certificates earned by the current user.', 'vital-addons-for-learndash' ),
			)
		);
	}

	/**
	 * @param array $args Widget wrapper arguments.
	 * @param array $instance Saved widget settings.
	 * @return void
	 */
	public function widget( $args, $instance ) {
		$args           = is_array( $args ) ? $args : array();
		$instance       = is_array( $instance ) ? $instance : array();
		$title          = isset( $instance['title'] ) && is_scalar( $instance['title'] ) ? sanitize_text_field( (string) $instance['title'] ) : __( 'Your certificates', 'vital-addons-for-learndash' );
		$empty_message  = isset( $instance['empty_message'] ) && is_scalar( $instance['empty_message'] ) ? wp_kses_post( (string) $instance['empty_message'] ) : __( 'Complete courses to earn certificates.', 'vital-addons-for-learndash' );
		$order_by_value = isset( $instance['order_by'] ) && is_scalar( $instance['order_by'] ) ? sanitize_key( (string) $instance['order_by'] ) : '';
		$order_value    = isset( $instance['order'] ) && is_scalar( $instance['order'] ) ? strtoupper( sanitize_key( (string) $instance['order'] ) ) : '';
		$order_by       = in_array( $order_by_value, array( 'title', 'date_earned' ), true ) ? $order_by_value : 'title';
		$order          = in_array( $order_value, array( 'ASC', 'DESC' ), true ) ? $order_value : 'ASC';
		$list_output    = $this->module->render_list(
			array(
				'class'           => 'lmscfp-certificate-list lmscfp-certificate-list--widget',
				'no-cert-message' => $empty_message,
				'orderby'         => $order_by,
				'order'           => $order,
			)
		);
		if ( '' === $list_output ) {
			return;
		}

		// Theme-supplied widget wrappers are the established WordPress widget API contract.
		echo wp_kses_post( isset( $args['before_widget'] ) && is_string( $args['before_widget'] ) ? $args['before_widget'] : '' );
		if ( '' !== $title ) {
			$filtered_title = apply_filters( 'widget_title', $title, $instance, $this->id_base );
			echo wp_kses_post( isset( $args['before_title'] ) && is_string( $args['before_title'] ) ? $args['before_title'] : '' );
			echo esc_html( is_scalar( $filtered_title ) ? (string) $filtered_title : $title );
			echo wp_kses_post( isset( $args['after_title'] ) && is_string( $args['after_title'] ) ? $args['after_title'] : '' );
		}

		echo wp_kses_post( $list_output );
		echo wp_kses_post( isset( $args['after_widget'] ) && is_string( $args['after_widget'] ) ? $args['after_widget'] : '' );
	}

	/**
	 * @param array $new_instance Submitted values.
	 * @param array $old_instance Existing values.
	 * @return array
	 */
	public function update( $new_instance, $old_instance ) {
		unset( $old_instance );
		$new_instance = is_array( $new_instance ) ? $new_instance : array();
		$order_by     = isset( $new_instance['order_by'] ) && is_scalar( $new_instance['order_by'] ) ? sanitize_key( (string) $new_instance['order_by'] ) : 'title';
		$order        = isset( $new_instance['order'] ) && is_scalar( $new_instance['order'] ) ? strtoupper( sanitize_key( (string) $new_instance['order'] ) ) : 'ASC';

		return array(
			'title'         => isset( $new_instance['title'] ) && is_scalar( $new_instance['title'] ) ? sanitize_text_field( (string) $new_instance['title'] ) : '',
			'empty_message' => isset( $new_instance['empty_message'] ) && is_scalar( $new_instance['empty_message'] ) ? wp_kses_post( (string) $new_instance['empty_message'] ) : '',
			'order_by'      => in_array( $order_by, array( 'title', 'date_earned' ), true ) ? $order_by : 'title',
			'order'         => in_array( $order, array( 'ASC', 'DESC' ), true ) ? $order : 'ASC',
		);
	}

	/**
	 * @param array $instance Saved values.
	 * @return string|null
	 */
	public function form( $instance ) {
		$instance = wp_parse_args(
			(array) $instance,
			array(
				'title'         => __( 'Your certificates', 'vital-addons-for-learndash' ),
				'empty_message' => __( 'Complete courses to earn certificates.', 'vital-addons-for-learndash' ),
				'order_by'      => 'title',
				'order'         => 'ASC',
			)
		);

		$instance['title'] = is_scalar( $instance['title'] ) ? sanitize_text_field( (string) $instance['title'] ) : __( 'Your certificates', 'vital-addons-for-learndash' );
		// Keep the same safe HTML that update() stores and widget() prints, so
		// re-saving the widget never silently strips a link from this message.
		$instance['empty_message'] = is_scalar( $instance['empty_message'] ) ? wp_kses_post( (string) $instance['empty_message'] ) : __( 'Complete courses to earn certificates.', 'vital-addons-for-learndash' );
		$instance['order_by']      = is_scalar( $instance['order_by'] ) && in_array( sanitize_key( (string) $instance['order_by'] ), array( 'title', 'date_earned' ), true ) ? sanitize_key( (string) $instance['order_by'] ) : 'title';
		$instance['order']         = is_scalar( $instance['order'] ) && in_array( strtoupper( sanitize_key( (string) $instance['order'] ) ), array( 'ASC', 'DESC' ), true ) ? strtoupper( sanitize_key( (string) $instance['order'] ) ) : 'ASC';
		?>
		<p>
			<label for="<?php echo esc_attr( $this->get_field_id( 'title' ) ); ?>"><?php esc_html_e( 'Title', 'vital-addons-for-learndash' ); ?></label>
			<input class="widefat" id="<?php echo esc_attr( $this->get_field_id( 'title' ) ); ?>" name="<?php echo esc_attr( $this->get_field_name( 'title' ) ); ?>" type="text" value="<?php echo esc_attr( $instance['title'] ); ?>">
		</p>
		<p>
			<label for="<?php echo esc_attr( $this->get_field_id( 'empty_message' ) ); ?>"><?php esc_html_e( 'No certificates message', 'vital-addons-for-learndash' ); ?></label>
			<input class="widefat" id="<?php echo esc_attr( $this->get_field_id( 'empty_message' ) ); ?>" name="<?php echo esc_attr( $this->get_field_name( 'empty_message' ) ); ?>" type="text" value="<?php echo esc_attr( $instance['empty_message'] ); ?>">
		</p>
		<p>
			<label for="<?php echo esc_attr( $this->get_field_id( 'order_by' ) ); ?>"><?php esc_html_e( 'Order by', 'vital-addons-for-learndash' ); ?></label>
			<select class="widefat" id="<?php echo esc_attr( $this->get_field_id( 'order_by' ) ); ?>" name="<?php echo esc_attr( $this->get_field_name( 'order_by' ) ); ?>">
				<option value="title" <?php selected( $instance['order_by'], 'title' ); ?>><?php esc_html_e( 'Title', 'vital-addons-for-learndash' ); ?></option>
				<option value="date_earned" <?php selected( $instance['order_by'], 'date_earned' ); ?>><?php esc_html_e( 'Date earned', 'vital-addons-for-learndash' ); ?></option>
			</select>
		</p>
		<p>
			<label for="<?php echo esc_attr( $this->get_field_id( 'order' ) ); ?>"><?php esc_html_e( 'Order', 'vital-addons-for-learndash' ); ?></label>
			<select class="widefat" id="<?php echo esc_attr( $this->get_field_id( 'order' ) ); ?>" name="<?php echo esc_attr( $this->get_field_name( 'order' ) ); ?>">
				<option value="ASC" <?php selected( $instance['order'], 'ASC' ); ?>><?php esc_html_e( 'Ascending', 'vital-addons-for-learndash' ); ?></option>
				<option value="DESC" <?php selected( $instance['order'], 'DESC' ); ?>><?php esc_html_e( 'Descending', 'vital-addons-for-learndash' ); ?></option>
			</select>
		</p>
		<?php
		return null;
	}
}
