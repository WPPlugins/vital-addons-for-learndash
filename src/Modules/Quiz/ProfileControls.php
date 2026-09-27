<?php
/**
 * LearnDash user profile controls.
 *
 * @package LMSCrafter\FeaturePack
 */

namespace LMSCrafter\FeaturePack\Modules\Quiz;

use LMSCrafter\FeaturePack\Modules\ModuleInterface;
use LMSCrafter\FeaturePack\Support\AssetVersion;
use ReflectionMethod;
use Throwable;
use WP_Post;
use WP_User;

defined( 'ABSPATH' ) || exit;

final class ProfileControls implements ModuleInterface {
	public const STYLE_HANDLE = 'lmscfp-profile-controls-admin';

	/** @var bool */
	private $show_group_memberships;

	/** @var bool */
	private $show_course_points;

	/** @var array<string,bool> */
	private $native_sections;

	/** @var object|null */
	private $profile_editor;

	/** @var bool */
	private $native_sections_configured = false;

	/** @var bool */
	private $registered = false;

	public function __construct( array $settings ) {
		$this->show_group_memberships = $this->setting_enabled( $settings, 'show_group_memberships', false );
		$this->show_course_points     = $this->setting_enabled( $settings, 'show_course_points', true );
		$this->native_sections        = array(
			'show_user_courses'          => $this->setting_enabled( $settings, 'show_enrolled_courses_section', true ),
			'show_user_groups'           => $this->setting_enabled( $settings, 'show_enrolled_groups_section', true ),
			'show_leader_groups'         => $this->setting_enabled( $settings, 'show_group_leader_groups_section', true ),
			'show_user_course_info'      => $this->setting_enabled( $settings, 'show_course_info_section', true ),
			'show_user_delete_data_link' => $this->setting_enabled( $settings, 'show_delete_data_section', true ),
		);
	}

	/**
	 * Register only controls that differ from native LearnDash output.
	 *
	 * @return void
	 */
	public function register() {
		if ( $this->registered ) {
			return;
		}

		$this->registered = true;

		if ( ! $this->show_course_points ) {
			add_filter( 'learndash_profile_shortcode_atts', array( $this, 'hide_course_points' ), 100, 1 );
		}

		if ( $this->show_group_memberships ) {
			add_action( 'show_user_profile', array( $this, 'render_group_memberships' ), 50, 1 );
			add_action( 'edit_user_profile', array( $this, 'render_group_memberships' ), 50, 1 );
			add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_group_profile_style' ), 10, 1 );
		}

		if ( in_array( false, $this->native_sections, true ) ) {
			add_action( 'admin_init', array( $this, 'configure_native_sections' ), 50 );

			if ( did_action( 'admin_init' ) ) {
				$this->configure_native_sections();
			}
		}
	}

	/**
	 * Load the group-list layout fix only on WordPress user-profile screens.
	 *
	 * @param string|mixed $hook_suffix Current WordPress admin page hook.
	 * @return void
	 */
	public function enqueue_group_profile_style( $hook_suffix ) {
		if ( ! is_scalar( $hook_suffix ) || ! in_array( (string) $hook_suffix, array( 'profile.php', 'user-edit.php' ), true ) ) {
			return;
		}

		wp_enqueue_style(
			self::STYLE_HANDLE,
			LMSCFP_URL . 'assets/profile-controls-admin.css',
			array(),
			AssetVersion::for_file( 'assets/profile-controls-admin.css' )
		);
	}

	/**
	 * Hide course points through LearnDash's own profile attribute.
	 *
	 * This reaches Legacy, LD30, AJAX search, and AJAX pagination without brittle CSS.
	 *
	 * @param array $attributes Parsed profile shortcode attributes.
	 * @return array
	 */
	public function hide_course_points( $attributes ) {
		if ( ! is_array( $attributes ) ) {
			return $attributes;
		}

		$attributes['course_points_user'] = false;
		return $attributes;
	}

	/**
	 * Render Uncanny-compatible group memberships with capability-safe edit links.
	 *
	 * @param WP_User|mixed $user Profile owner.
	 * @return void
	 */
	public function render_group_memberships( $user ) {
		if ( ! $user instanceof WP_User || ! function_exists( 'learndash_get_users_group_ids' ) ) {
			return;
		}

		$user_id = $this->normalize_id( $user->ID );
		if ( $user_id <= 0 || ( get_current_user_id() !== $user_id && ! current_user_can( 'edit_user', $user_id ) ) ) {
			return;
		}

		$group_ids = learndash_get_users_group_ids( $user_id );
		if ( ! is_array( $group_ids ) ) {
			return;
		}

		$groups      = array();
		$seen_groups = array();
		foreach ( $group_ids as $group_id ) {
			$group_id = $this->normalize_id( $group_id );
			if ( $group_id <= 0 || isset( $seen_groups[ $group_id ] ) ) {
				continue;
			}

			$seen_groups[ $group_id ] = true;
			$post                     = get_post( $group_id );
			if ( ! $post instanceof WP_Post || 'groups' !== $post->post_type ) {
				continue;
			}
			if ( 'trash' === $post->post_status || ( 'publish' !== $post->post_status && ! current_user_can( 'edit_post', $group_id ) ) ) {
				continue;
			}

			$groups[] = $post;
		}

		if ( empty( $groups ) ) {
			return;
		}

		$default_title = __( 'LearnDash Groups', 'vital-addons-for-learndash' );
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LearnDash owns this public compatibility hook.
		$section_title = apply_filters( 'learndash_users_groups_profile_title', $default_title );
		$section_title = is_scalar( $section_title ) ? trim( (string) $section_title ) : '';
		if ( '' === $section_title ) {
			$section_title = $default_title;
		}
		?>
		<div class="lmscfp-user-groups">
			<h2><?php echo esc_html( $section_title ); ?></h2>
			<table class="form-table" role="presentation">
				<tbody>
					<tr>
						<th scope="row"><?php esc_html_e( 'Group memberships', 'vital-addons-for-learndash' ); ?></th>
						<td>
							<ul>
								<?php foreach ( $groups as $group ) : ?>
									<?php
									$group_title = get_the_title( $group->ID );
									$group_title = is_scalar( $group_title ) ? trim( (string) $group_title ) : '';
									if ( '' === $group_title ) {
										$group_title = __( '(no title)', 'vital-addons-for-learndash' );
									}
									$edit_link = current_user_can( 'edit_post', $group->ID ) ? get_edit_post_link( $group->ID, '' ) : '';
									$edit_link = is_string( $edit_link ) ? $edit_link : '';
									?>
									<li>
										<?php if ( '' !== $edit_link ) : ?>
											<a href="<?php echo esc_url( $edit_link ); ?>"><?php echo esc_html( $group_title ); ?></a>
										<?php else : ?>
											<?php echo esc_html( $group_title ); ?>
										<?php endif; ?>
									</li>
								<?php endforeach; ?>
							</ul>
						</td>
					</tr>
				</tbody>
			</table>
		</div>
		<?php
	}

	/**
	 * Replace only LearnDash's consolidated current profile callback.
	 *
	 * @return void
	 */
	public function configure_native_sections() {
		global $sfwd_lms;

		if ( $this->native_sections_configured ) {
			return;
		}

		$editor = is_object( $sfwd_lms ) && isset( $sfwd_lms->ld_admin_user_profile_edit )
			? $sfwd_lms->ld_admin_user_profile_edit
			: null;

		if ( ! is_object( $editor ) || ! method_exists( $editor, 'show_user_profile' ) ) {
			return;
		}

		foreach ( $this->native_sections as $method_name => $visible ) {
			if ( $visible && ! method_exists( $editor, $method_name ) ) {
				return;
			}
		}

		$show_priority = has_action( 'show_user_profile', array( $editor, 'show_user_profile' ) );
		$edit_priority = has_action( 'edit_user_profile', array( $editor, 'show_user_profile' ) );
		if ( false === $show_priority && false === $edit_priority ) {
			return;
		}

		$this->profile_editor = $editor;
		if ( false !== $show_priority ) {
			remove_action( 'show_user_profile', array( $editor, 'show_user_profile' ), $show_priority );
			add_action( 'show_user_profile', array( $this, 'render_selected_native_sections' ), $show_priority, 1 );
		}
		if ( false !== $edit_priority ) {
			remove_action( 'edit_user_profile', array( $editor, 'show_user_profile' ), $edit_priority );
			add_action( 'edit_user_profile', array( $this, 'render_selected_native_sections' ), $edit_priority, 1 );
		}

		if ( ! in_array( true, $this->native_sections, true ) && method_exists( $editor, 'on_load_user_profile' ) ) {
			$profile_load_priority   = has_action( 'load-profile.php', array( $editor, 'on_load_user_profile' ) );
			$user_edit_load_priority = has_action( 'load-user-edit.php', array( $editor, 'on_load_user_profile' ) );
			if ( false !== $profile_load_priority ) {
				remove_action( 'load-profile.php', array( $editor, 'on_load_user_profile' ), $profile_load_priority );
			}
			if ( false !== $user_edit_load_priority ) {
				remove_action( 'load-user-edit.php', array( $editor, 'on_load_user_profile' ), $user_edit_load_priority );
			}
		}

		$this->native_sections_configured = true;
	}

	/**
	 * Invoke LearnDash's own renderer for each selected current section.
	 *
	 * The private method adapter is preflighted before LearnDash's native callback
	 * is removed. The per-call check remains as a final no-fatal safeguard.
	 *
	 * @param WP_User|mixed $user Profile owner.
	 * @return void
	 */
	public function render_selected_native_sections( $user ) {
		if ( ! $user instanceof WP_User || ! is_object( $this->profile_editor ) ) {
			return;
		}

		$user_id = $this->normalize_id( $user->ID );
		if ( $user_id <= 0 || ( get_current_user_id() !== $user_id && ! current_user_can( 'edit_user', $user_id ) ) ) {
			return;
		}

		foreach ( $this->native_sections as $method_name => $visible ) {
			if ( ! $visible || ! method_exists( $this->profile_editor, $method_name ) ) {
				continue;
			}

			try {
				$method = new ReflectionMethod( $this->profile_editor, $method_name );
				// PHP 8.1+ permits invoking non-public reflection methods directly;
				// setAccessible() is deprecated in PHP 8.5 and is retained only for
				// the plugin's supported PHP 7.4/8.0 range.
				if ( PHP_VERSION_ID < 80100 && ! $method->isPublic() ) {
					$method->setAccessible( true );
				}
				$method->invoke( $this->profile_editor, $user );
			} catch ( Throwable $error ) {
				unset( $error );
				continue;
			}
		}
	}

	/**
	 * Read one boolean setting without treating malformed values as enabled.
	 *
	 * @param array  $settings Module settings.
	 * @param string $key Setting key.
	 * @param bool   $malformed_default Safe value for an invalid stored type.
	 * @return bool
	 */
	private function setting_enabled( array $settings, $key, $malformed_default ) {
		if ( ! array_key_exists( $key, $settings ) ) {
			return true;
		}

		if ( true === $settings[ $key ] || 1 === $settings[ $key ] || '1' === $settings[ $key ] ) {
			return true;
		}

		if ( false === $settings[ $key ] || 0 === $settings[ $key ] || '0' === $settings[ $key ] ) {
			return false;
		}

		return $malformed_default;
	}

	/**
	 * Normalize an integer or digit-only string without coercing malformed input.
	 *
	 * @param mixed $value Candidate ID.
	 * @return int
	 */
	private function normalize_id( $value ) {
		if ( is_int( $value ) ) {
			return $value > 0 ? $value : 0;
		}

		if ( ! is_string( $value ) ) {
			return 0;
		}

		$value = trim( $value );
		if ( '' === $value || 1 !== preg_match( '/^[0-9]+$/', $value ) ) {
			return 0;
		}

		return absint( $value );
	}
}
