<?php
/**
 * Dynamic authentication links for classic and block navigation.
 *
 * @package LMSCrafter\FeaturePack
 */

namespace LMSCrafter\FeaturePack\Modules\WordPress;

use LMSCrafter\FeaturePack\Modules\ModuleInterface;
use LMSCrafter\FeaturePack\Support\RedirectPolicy;

defined( 'ABSPATH' ) || exit;

final class LoginLogoutMenuLinks implements ModuleInterface {
	const LOGIN_URL    = '#lmscfp_log_in_link';
	const LOGOUT_URL   = '#lmscfp_log_out_link';
	const TOGGLE_URL   = '#lmscfp_log_in_out_link';
	const REGISTER_URL = '#lmscfp_register_link';
	const REMOVE_URL   = '#lmscfp_remove_item';

	/** @var RedirectPolicy */
	private $redirect_policy;

	/** @var bool */
	private $registered = false;

	public function __construct( array $settings ) {
		unset( $settings );
		$this->redirect_policy = new RedirectPolicy();
	}

	/**
	 * @return void
	 */
	public function register() {
		if ( $this->registered ) {
			return;
		}
		$this->registered = true;

		add_action( 'enqueue_block_editor_assets', array( $this, 'enqueue_block_editor_asset' ) );

		if ( is_admin() && ! wp_doing_ajax() ) {
			add_action( 'admin_head-nav-menus.php', array( $this, 'add_menu_metabox' ) );
			add_filter( 'wp_setup_nav_menu_item', array( $this, 'label_admin_menu_item' ) );
		} else {
			add_filter( 'wp_setup_nav_menu_item', array( $this, 'resolve_classic_menu_item' ) );
			add_filter( 'wp_nav_menu_objects', array( $this, 'remove_hidden_menu_items' ) );
			add_filter( 'render_block_core/navigation-link', array( $this, 'render_navigation_link_block' ), 10, 3 );
		}

		add_shortcode( 'featurepack_login_link', array( $this, 'login_link_shortcode' ) );
		add_shortcode( 'vital_login_link', array( $this, 'login_link_shortcode' ) );
		add_shortcode( 'featurepack_loginout', array( $this, 'loginout_link_shortcode' ) );
		add_shortcode( 'vital_loginout', array( $this, 'loginout_link_shortcode' ) );
		add_shortcode( 'featurepack_logout', array( $this, 'logout_link_shortcode' ) );
		add_shortcode( 'vital_logout', array( $this, 'logout_link_shortcode' ) );
		add_shortcode( 'featurepack_register', array( $this, 'register_link_shortcode' ) );
		add_shortcode( 'vital_register', array( $this, 'register_link_shortcode' ) );
	}

	/** @return void */
	public function enqueue_block_editor_asset() {
		wp_enqueue_script(
			'lmscfp-login-logout-menu-links-editor',
			LMSCFP_URL . 'assets/login-logout-menu-links-editor.js',
			array( 'wp-blocks', 'wp-i18n' ),
			LMSCFP_VERSION,
			true
		);
		if ( function_exists( 'wp_set_script_translations' ) ) {
			wp_set_script_translations( 'lmscfp-login-logout-menu-links-editor', 'vital-addons-for-learndash', LMSCFP_PATH . 'languages' );
		}
	}

	/**
	 * @return void
	 */
	public function add_menu_metabox() {
		add_meta_box(
			'lmscfp_auth_menu_links',
			__( 'Vital Addons Menu Links', 'vital-addons-for-learndash' ),
			array( $this, 'render_menu_metabox' ),
			'nav-menus',
			'side',
			'default'
		);
	}

	/**
	 * @return void
	 */
	public function render_menu_metabox() {
		global $nav_menu_selected_id;

		$items = array();
		foreach ( $this->placeholder_labels() as $url => $label ) {
			$item                   = new \stdClass();
			$item->db_id            = 0;
			$item->object           = 'lmscfp-auth-menu-link';
			$item->object_id        = $url;
			$item->menu_item_parent = 0;
			$item->type             = 'custom';
			$item->title            = $label;
			$item->url              = $url;
			$item->target           = '';
			$item->attr_title       = '';
			$item->classes          = array( 'lmscfp-auth-menu-item' );
			$item->xfn              = '';
			$items[]                = $item;
		}

		$walker = new \Walker_Nav_Menu_Checklist( array() );
		?>
		<div id="lmscfp-auth-menu-links">
			<div class="tabs-panel tabs-panel-active">
				<ul class="categorychecklist form-no-clear">
					<?php
					// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Core Walker_Nav_Menu_Checklist owns this trusted admin markup.
					echo walk_nav_menu_tree( array_map( 'wp_setup_nav_menu_item', $items ), 0, (object) array( 'walker' => $walker ) );
					?>
				</ul>
			</div>
			<p class="button-controls">
				<span class="add-to-menu">
					<input type="submit" id="submit-lmscfp-auth-menu-links" class="button-secondary submit-add-to-menu right" value="<?php esc_attr_e( 'Add to Menu', 'vital-addons-for-learndash' ); ?>" name="add-lmscfp-auth-menu-item" <?php disabled( $nav_menu_selected_id, 0 ); ?>>
					<span class="spinner"></span>
				</span>
			</p>
		</div>
		<?php
	}

	/**
	 * @param object $item Menu item.
	 * @return object
	 */
	public function label_admin_menu_item( $item ) {
		if ( ! $this->is_placeholder_item( $item ) ) {
			return $item;
		}

		$labels           = $this->placeholder_labels();
		$item->type_label = sprintf(
			/* translators: %s: dynamic link type. */
			__( 'Vital Addons — %s', 'vital-addons-for-learndash' ),
			$labels[ $item->url ]
		);
		return $item;
	}

	/**
	 * @param object $item Menu item.
	 * @return object
	 */
	public function resolve_classic_menu_item( $item ) {
		if ( ! $this->is_placeholder_item( $item ) ) {
			return $item;
		}

		// WordPress builds newly selected Classic Menu items through its
		// add-menu-item admin-AJAX request. Preserve the placeholder during that
		// editor-only response so the saved item remains dynamic at render time.
		if ( $this->is_classic_menu_add_item_request() ) {
			return $this->label_admin_menu_item( $item );
		}

		// The REST menu-items endpoint (block editor, classic-to-block menu
		// import) both returns and re-saves items from wp_setup_nav_menu_item.
		// Resolving there would store the editor's own logout URL, nonce and
		// all, in place of the dynamic placeholder.
		if ( ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ( function_exists( 'wp_is_serving_rest_request' ) && wp_is_serving_rest_request() ) ) {
			return $this->label_admin_menu_item( $item );
		}

		$type                          = $this->type_from_placeholder( $item->url );
		list( $url, $title, $visible ) = $this->resolve_link( $type, isset( $item->title ) ? $item->title : '' );
		$item->url                     = $visible ? $url : self::REMOVE_URL;
		if ( 'toggle' === $type || '' !== $title ) {
			$item->title = $title;
		}
		return $item;
	}

	/**
	 * @param array $items Menu items.
	 * @return array
	 */
	public function remove_hidden_menu_items( $items ) {
		if ( ! is_array( $items ) ) {
			return $items;
		}

		$hidden_ids  = array();
		$hidden_keys = array();
		foreach ( $items as $key => $item ) {
			if ( ! is_object( $item ) || ! isset( $item->url ) || self::REMOVE_URL !== $item->url ) {
				continue;
			}

			$hidden_keys[ $key ] = true;
			$item_id             = $this->menu_item_id( $item );
			if ( $item_id > 0 ) {
				$hidden_ids[ $item_id ] = true;
			}
		}

		// Removing an unavailable authentication parent must remove its complete
		// subtree too. Otherwise themes can promote an orphaned child into an
		// unrelated top-level link or leave an empty submenu control behind.
		do {
			$found_descendant = false;
			foreach ( $items as $key => $item ) {
				if ( isset( $hidden_keys[ $key ] ) || ! is_object( $item ) ) {
					continue;
				}

				$parent_id = isset( $item->menu_item_parent ) && is_scalar( $item->menu_item_parent ) ? (int) $item->menu_item_parent : 0;
				if ( $parent_id <= 0 || ! isset( $hidden_ids[ $parent_id ] ) ) {
					continue;
				}

				$hidden_keys[ $key ] = true;
				$item_id             = $this->menu_item_id( $item );
				if ( $item_id > 0 && ! isset( $hidden_ids[ $item_id ] ) ) {
					$hidden_ids[ $item_id ] = true;
					$found_descendant       = true;
				}
			}
		} while ( $found_descendant );

		foreach ( array_keys( $hidden_keys ) as $key ) {
			unset( $items[ $key ] );
		}

		return $items;
	}

	/**
	 * Resolve the same URL placeholders when used as core Navigation Link blocks.
	 *
	 * @param string $block_content Rendered link block.
	 * @param array  $block Parsed block.
	 * @param mixed  $instance Block instance.
	 * @return string
	 */
	public function render_navigation_link_block( $block_content, $block, $instance = null ) {
		unset( $instance );
		if ( ! is_string( $block_content ) || ! is_array( $block ) || ! isset( $block['attrs'] ) || ! is_array( $block['attrs'] ) ) {
			return $block_content;
		}

		$url = isset( $block['attrs']['url'] ) && is_string( $block['attrs']['url'] ) ? $block['attrs']['url'] : '';
		if ( ! in_array( $url, array_keys( $this->placeholder_labels() ), true ) ) {
			return $block_content;
		}

		$type  = $this->type_from_placeholder( $url );
		$label = isset( $block['attrs']['label'] ) && is_scalar( $block['attrs']['label'] ) ? (string) $block['attrs']['label'] : '';
		list( $resolved_url, $resolved_title, $visible ) = $this->resolve_link( $type, $label );
		if ( ! $visible ) {
			return '';
		}

		if ( ! class_exists( 'WP_HTML_Tag_Processor' ) ) {
			return $block_content;
		}

		$processor  = new \WP_HTML_Tag_Processor( $block_content );
		$link_found = false;
		while ( $processor->next_tag( array( 'tag_name' => 'A' ) ) ) {
			$href = $processor->get_attribute( 'href' );
			if ( ! is_string( $href ) || html_entity_decode( $href, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) !== $url ) {
				continue;
			}

			$processor->set_attribute( 'href', esc_url( $resolved_url ) );
			if ( 'toggle' === $type && '' !== $resolved_title ) {
				$this->replace_navigation_label_in_current_anchor( $processor, $resolved_title );
			}
			$link_found = true;
			break;
		}
		if ( ! $link_found ) {
			return $block_content;
		}
		return $processor->get_updated_html();
	}

	/** @param array $attributes Shortcode attributes. @param string $content Link content. @return string */
	public function login_link_shortcode( $attributes = array(), $content = '' ) {
		return $this->shortcode_link( 'login', $attributes, $content, __( 'Log In', 'vital-addons-for-learndash' ) );
	}

	/** @param array $attributes Shortcode attributes. @param string $content Link content. @return string */
	public function logout_link_shortcode( $attributes = array(), $content = '' ) {
		return $this->shortcode_link( 'logout', $attributes, $content, __( 'Log Out', 'vital-addons-for-learndash' ) );
	}

	/** @param array $attributes Shortcode attributes. @param string $content Link content. @return string */
	public function loginout_link_shortcode( $attributes = array(), $content = '' ) {
		$attributes = shortcode_atts(
			array(
				'redirect'    => '',
				'login_text'  => __( 'Log In', 'vital-addons-for-learndash' ),
				'logout_text' => __( 'Log Out', 'vital-addons-for-learndash' ),
				'class'       => '',
				'id'          => '',
			),
			(array) $attributes,
			'featurepack_loginout'
		);
		$content    = is_scalar( $content ) ? (string) $content : '';
		if ( '' !== $content && false !== strpos( $content, '|' ) ) {
			$parts   = explode( '|', $content, 2 );
			$content = is_user_logged_in() ? $parts[1] : $parts[0];
		} elseif ( '' === $content ) {
			$fallback = is_user_logged_in() ? $attributes['logout_text'] : $attributes['login_text'];
			$content  = is_scalar( $fallback ) ? (string) $fallback : '';
		}

		$type = is_user_logged_in() ? 'logout' : 'login';
		return $this->shortcode_link( $type, $attributes, $content, '' );
	}

	/** @param array $attributes Shortcode attributes. @param string $content Link content. @return string */
	public function register_link_shortcode( $attributes = array(), $content = '' ) {
		if ( is_user_logged_in() || ! get_option( 'users_can_register' ) ) {
			return '';
		}
		return $this->shortcode_link( 'register', $attributes, $content, __( 'Register', 'vital-addons-for-learndash' ) );
	}

	/**
	 * @param string $type Link type.
	 * @param array  $attributes Shortcode attributes.
	 * @param string $content Link content.
	 * @param string $fallback Fallback label.
	 * @return string
	 */
	private function shortcode_link( $type, $attributes, $content, $fallback ) {
		$attributes = shortcode_atts(
			array(
				'redirect' => '',
				'class'    => '',
				'id'       => '',
			),
			(array) $attributes,
			'featurepack_' . $type
		);
		$redirect   = $this->redirect_policy->normalize( $attributes['redirect'] );
		$url        = $this->url_for_type( $type, $redirect );
		$content    = is_scalar( $content ) ? (string) $content : '';
		$fallback   = is_scalar( $fallback ) ? (string) $fallback : '';
		$label      = '' !== $content ? wp_kses_post( $content ) : esc_html( $fallback );
		$class_text = is_scalar( $attributes['class'] ) ? (string) $attributes['class'] : '';
		$class_list = preg_split( '/\s+/', trim( $class_text ) );
		$classes    = is_array( $class_list ) ? array_values( array_unique( array_filter( array_map( 'sanitize_html_class', $class_list ) ) ) ) : array();
		$id         = is_scalar( $attributes['id'] ) ? sanitize_html_class( (string) $attributes['id'] ) : '';
		return '<a href="' . esc_url( $url ) . '"' . ( $classes ? ' class="' . esc_attr( implode( ' ', $classes ) ) . '"' : '' ) . ( '' !== $id ? ' id="' . esc_attr( $id ) . '"' : '' ) . '>' . $label . '</a>';
	}

	/**
	 * @param string $type Link type.
	 * @param string $stored_title Stored classic/block label.
	 * @return array{0:string,1:string,2:bool}
	 */
	private function resolve_link( $type, $stored_title ) {
		if ( 'register' === $type && ( is_user_logged_in() || ! get_option( 'users_can_register' ) ) ) {
			return array( '', '', false );
		}
		$stored_title = is_scalar( $stored_title ) ? (string) $stored_title : '';

		if ( 'toggle' === $type ) {
			$parts        = array_map( 'trim', explode( '/', $stored_title, 2 ) );
			$login_title  = 2 === count( $parts ) ? $parts[0] : $stored_title;
			$logout_title = 2 === count( $parts ) ? $parts[1] : $stored_title;
			$type         = is_user_logged_in() ? 'logout' : 'login';
			$stored_title = is_user_logged_in() ? $logout_title : $login_title;
		}

		return array( $this->url_for_type( $type ), sanitize_text_field( $stored_title ), true );
	}

	/** @param string $type Link type. @param string $redirect Safe redirect. @return string */
	private function url_for_type( $type, $redirect = '' ) {
		if ( 'logout' === $type ) {
			return wp_logout_url( $redirect );
		}
		if ( 'register' === $type ) {
			return wp_registration_url();
		}
		return wp_login_url( $redirect );
	}

	/** @param object $item Menu item. @return bool */
	private function is_placeholder_item( $item ) {
		return is_object( $item ) && isset( $item->url ) && is_string( $item->url ) && in_array( $item->url, array_keys( $this->placeholder_labels() ), true );
	}

	/**
	 * Whether core is preparing selected items for the Classic Menu editor.
	 *
	 * Other admin-AJAX requests can legitimately render a front-end menu, so
	 * this guard intentionally matches only WordPress's add-menu-item action.
	 *
	 * @return bool
	 */
	private function is_classic_menu_add_item_request() {
		if ( ! is_admin() || ! wp_doing_ajax() ) {
			return false;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only request classification; core verifies the menu-editor action.
		$action = isset( $_REQUEST['action'] ) && is_scalar( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( (string) $_REQUEST['action'] ) ) : '';
		return 'add-menu-item' === $action;
	}

	/**
	 * Replace only the core Navigation label text inside the currently matched anchor.
	 *
	 * @param \WP_HTML_Tag_Processor $processor Processor positioned on the matching anchor.
	 * @param string                 $label Resolved visitor label.
	 * @return void
	 */
	private function replace_navigation_label_in_current_anchor( $processor, $label ) {
		while ( $processor->next_token() ) {
			if ( 'A' === $processor->get_tag() && $processor->is_tag_closer() ) {
				return;
			}

			if (
				'SPAN' !== $processor->get_tag()
				|| $processor->is_tag_closer()
				|| true !== $processor->has_class( 'wp-block-navigation-item__label' )
			) {
				continue;
			}

			$this->replace_current_navigation_label_text( $processor, $label );
			return;
		}
	}

	/**
	 * Replace the first text token within the currently matched label span.
	 *
	 * @param \WP_HTML_Tag_Processor $processor Processor positioned on the label span.
	 * @param string                 $label Resolved visitor label.
	 * @return void
	 */
	private function replace_current_navigation_label_text( $processor, $label ) {
		if ( ! $processor->next_token() || '#text' !== $processor->get_token_type() ) {
			return;
		}

		$processor->set_modifiable_text( $label );
	}

	/**
	 * @param object $item Menu item.
	 * @return int
	 */
	private function menu_item_id( $item ) {
		if ( isset( $item->ID ) && is_scalar( $item->ID ) ) {
			return absint( $item->ID );
		}
		if ( isset( $item->db_id ) && is_scalar( $item->db_id ) ) {
			return absint( $item->db_id );
		}
		return 0;
	}

	/** @param string $url Placeholder URL. @return string */
	private function type_from_placeholder( $url ) {
		$types = array(
			self::LOGIN_URL    => 'login',
			self::LOGOUT_URL   => 'logout',
			self::TOGGLE_URL   => 'toggle',
			self::REGISTER_URL => 'register',
		);
		return isset( $types[ $url ] ) ? $types[ $url ] : '';
	}

	/** @return array<string,string> */
	private function placeholder_labels() {
		return array(
			self::LOGIN_URL    => __( 'Log In', 'vital-addons-for-learndash' ),
			self::LOGOUT_URL   => __( 'Log Out', 'vital-addons-for-learndash' ),
			self::TOGGLE_URL   => __( 'Log In / Log Out', 'vital-addons-for-learndash' ),
			self::REGISTER_URL => __( 'Register', 'vital-addons-for-learndash' ),
		);
	}
}
