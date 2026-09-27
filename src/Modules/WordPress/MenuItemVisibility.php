<?php
/**
 * Classic navigation visibility by authentication state.
 *
 * @package LMSCrafter\FeaturePack
 */

namespace LMSCrafter\FeaturePack\Modules\WordPress;

use LMSCrafter\FeaturePack\Modules\ModuleInterface;
use LMSCrafter\FeaturePack\Support\AssetVersion;

defined( 'ABSPATH' ) || exit;

final class MenuItemVisibility implements ModuleInterface {
	const META_KEY            = '_lmscfp_nav_visibility';
	const NONCE_ACTION        = 'lmscfp_nav_visibility';
	const NONCE_NAME          = 'lmscfp_nav_visibility_nonce';
	const CUSTOMIZER_PROPERTY = 'lmscfp_visibility';

	/** @var bool */
	private $registered = false;

	/** @var array<string,bool> */
	private $customizer_settings = array();

	/** @var array<string,array{setting:object,mode:string}> */
	private $pending_customizer_saves = array();

	public function __construct( array $settings ) {
		unset( $settings );
	}

	/**
	 * Register the current WordPress menu-item field hook rather than replacing
	 * the entire editor walker used by older Uncanny releases.
	 *
	 * @return void
	 */
	public function register() {
		if ( $this->registered ) {
			return;
		}
		$this->registered = true;

		add_action( 'wp_nav_menu_item_custom_fields', array( $this, 'render_item_fields' ), 10, 4 );
		add_action( 'wp_nav_menu_item_custom_fields_customize_template', array( $this, 'render_customizer_item_field_template' ) );
		add_action( 'wp_update_nav_menu_item', array( $this, 'save_item_fields' ), 10, 2 );
		add_action( 'customize_register', array( $this, 'register_customizer_settings' ), 20 );
		add_action( 'customize_controls_enqueue_scripts', array( $this, 'enqueue_customizer_asset' ) );
		add_action( 'customize_save_nav_menu_item', array( $this, 'prepare_customizer_save' ) );
		add_action( 'customize_save_after', array( $this, 'persist_customizer_saves' ) );
		add_action( 'enqueue_block_editor_assets', array( $this, 'enqueue_block_editor_asset' ) );
		add_filter( 'register_block_type_args', array( $this, 'add_navigation_block_attribute' ), 10, 2 );
		add_filter( 'wp_setup_nav_menu_item', array( $this, 'setup_menu_item' ) );
		add_filter( 'wp_get_nav_menu_items', array( $this, 'filter_menu_items' ), 10, 3 );
		add_filter( 'render_block_core/navigation-link', array( $this, 'filter_navigation_block' ), 10, 2 );
		add_filter( 'render_block_core/navigation-submenu', array( $this, 'filter_navigation_block' ), 10, 2 );
	}

	/**
	 * Add a compact field to WordPress's own Customizer menu-item template.
	 * The core template is shared by existing and newly inserted menu items, so
	 * JavaScript binds this field to each native nav_menu_item setting.
	 *
	 * @return void
	 */
	public function render_customizer_item_field_template() {
		?>
		<p class="field-lmscfp-nav-visibility description description-wide">
			<label>
				<?php esc_html_e( 'Display mode', 'vital-addons-for-learndash' ); ?><br>
				<select class="widefat lmscfp-customizer-nav-visibility" data-lmscfp-property="<?php echo esc_attr( self::CUSTOMIZER_PROPERTY ); ?>">
					<option value=""><?php esc_html_e( 'Everyone', 'vital-addons-for-learndash' ); ?></option>
					<option value="in"><?php esc_html_e( 'Logged-in users', 'vital-addons-for-learndash' ); ?></option>
					<option value="out"><?php esc_html_e( 'Logged-out users', 'vital-addons-for-learndash' ); ?></option>
				</select>
			</label>
		</p>
		<?php
	}

	/**
	 * Attach validation and sanitization to every native Customizer menu-item
	 * setting. Dynamic placeholder settings are registered by core at priority
	 * 11 during both controls and save requests, before this priority-20 pass.
	 *
	 * @param object $manager WordPress Customizer manager.
	 * @return void
	 */
	public function register_customizer_settings( $manager ) {
		if ( ! is_object( $manager ) || ! method_exists( $manager, 'settings' ) ) {
			return;
		}

		foreach ( $manager->settings() as $setting ) {
			if ( ! $this->is_customizer_menu_item_setting( $setting ) || isset( $this->customizer_settings[ $setting->id ] ) ) {
				continue;
			}

			$this->customizer_settings[ $setting->id ] = true;
			add_filter( 'customize_validate_' . $setting->id, array( $this, 'validate_customizer_item_setting' ), 10, 3 );
			add_filter( 'customize_sanitize_' . $setting->id, array( $this, 'sanitize_customizer_item_setting' ), 10, 2 );
		}
	}

	/**
	 * Reject a forged Customizer audience before WordPress saves the changeset.
	 * Missing values remain a no-op for compatibility with sessions opened before
	 * the module was enabled.
	 *
	 * @param mixed  $validity Existing validity result.
	 * @param mixed  $value Unsanitized menu-item setting value.
	 * @param object $setting Customizer setting.
	 * @return mixed
	 */
	public function validate_customizer_item_setting( $validity, $value, $setting ) {
		if ( false === $value || ! is_array( $value ) || ! array_key_exists( self::CUSTOMIZER_PROPERTY, $value ) ) {
			return $validity;
		}

		$mode = $value[ self::CUSTOMIZER_PROPERTY ];
		if ( ! is_string( $mode ) || ! in_array( $mode, array( '', 'in', 'out' ), true ) ) {
			if ( is_object( $validity ) && method_exists( $validity, 'add' ) ) {
				$validity->add( 'lmscfp_invalid_nav_visibility', __( 'Choose Everyone, Logged-in users, or Logged-out users.', 'vital-addons-for-learndash' ) );
			}
		}

		return $validity;
	}

	/**
	 * Core intentionally slices third-party keys from nav-menu settings. Restore
	 * only our validated property from the manager's unsanitized value so it stays
	 * in preview state and in draft or scheduled Customizer changesets.
	 *
	 * @param mixed  $value Core-sanitized menu-item value.
	 * @param object $setting Customizer setting.
	 * @return mixed
	 */
	public function sanitize_customizer_item_setting( $value, $setting ) {
		if ( ! is_array( $value ) || ! $this->is_customizer_menu_item_setting( $setting ) || ! isset( $setting->manager ) || ! method_exists( $setting->manager, 'unsanitized_post_values' ) ) {
			return $value;
		}

		$post_values = $setting->manager->unsanitized_post_values();
		if ( ! is_array( $post_values ) || ! isset( $post_values[ $setting->id ] ) || ! is_array( $post_values[ $setting->id ] ) || ! array_key_exists( self::CUSTOMIZER_PROPERTY, $post_values[ $setting->id ] ) ) {
			return $value;
		}

		$mode = $post_values[ $setting->id ][ self::CUSTOMIZER_PROPERTY ];
		if ( is_string( $mode ) && in_array( $mode, array( '', 'in', 'out' ), true ) ) {
			$value[ self::CUSTOMIZER_PROPERTY ] = $mode;
		}

		return $value;
	}

	/**
	 * Remember a published native setting until WordPress finishes assigning a
	 * real positive post ID to any newly created placeholder menu item.
	 *
	 * @param object $setting Customizer menu-item setting.
	 * @return void
	 */
	public function prepare_customizer_save( $setting ) {
		if ( ! $this->is_customizer_menu_item_setting( $setting ) || ! method_exists( $setting, 'post_value' ) ) {
			return;
		}

		$value = $setting->post_value( null );
		if ( ! is_array( $value ) || ! array_key_exists( self::CUSTOMIZER_PROPERTY, $value ) || ! is_string( $value[ self::CUSTOMIZER_PROPERTY ] ) || ! in_array( $value[ self::CUSTOMIZER_PROPERTY ], array( '', 'in', 'out' ), true ) ) {
			return;
		}

		$this->pending_customizer_saves[ $setting->id ] = array(
			'setting' => $setting,
			'mode'    => $value[ self::CUSTOMIZER_PROPERTY ],
		);
	}

	/**
	 * Persist only after core successfully publishes every Customizer setting.
	 * Drafts and scheduled changes remain in the changeset until WordPress itself
	 * publishes them, and placeholder items now expose their assigned post IDs.
	 *
	 * @param object $manager WordPress Customizer manager.
	 * @return void
	 */
	public function persist_customizer_saves( $manager ) {
		unset( $manager );

		foreach ( $this->pending_customizer_saves as $pending ) {
			$setting = $pending['setting'];
			$item_id = isset( $setting->post_id ) && is_scalar( $setting->post_id ) ? absint( $setting->post_id ) : 0;
			if ( $item_id <= 0 ) {
				continue;
			}

			if ( in_array( $pending['mode'], array( 'in', 'out' ), true ) ) {
				update_post_meta( $item_id, self::META_KEY, $pending['mode'] );
			} else {
				delete_post_meta( $item_id, self::META_KEY );
			}
		}

		$this->pending_customizer_saves = array();
	}

	/** @return void */
	public function enqueue_customizer_asset() {
		wp_enqueue_script(
			'lmscfp-menu-item-visibility-customizer',
			LMSCFP_URL . 'assets/menu-item-visibility-customizer.js',
			array( 'jquery', 'customize-controls', 'customize-nav-menus' ),
			AssetVersion::for_file( 'assets/menu-item-visibility-customizer.js' ),
			true
		);
		if ( function_exists( 'wp_set_script_translations' ) ) {
			wp_set_script_translations( 'lmscfp-menu-item-visibility-customizer', 'vital-addons-for-learndash', LMSCFP_PATH . 'languages' );
		}
	}

	/** @return void */
	public function enqueue_block_editor_asset() {
		wp_enqueue_script(
			'lmscfp-menu-item-visibility-editor',
			LMSCFP_URL . 'assets/menu-item-visibility-editor.js',
			array( 'wp-block-editor', 'wp-blocks', 'wp-components', 'wp-compose', 'wp-element', 'wp-hooks', 'wp-i18n' ),
			AssetVersion::for_file( 'assets/menu-item-visibility-editor.js' ),
			true
		);
		if ( function_exists( 'wp_set_script_translations' ) ) {
			wp_set_script_translations( 'lmscfp-menu-item-visibility-editor', 'vital-addons-for-learndash', LMSCFP_PATH . 'languages' );
		}
	}

	/**
	 * Declare the audience attribute server-side before core Navigation blocks
	 * are registered, so it survives editor save and REST block-type discovery.
	 *
	 * @param array  $arguments Block-type arguments.
	 * @param string $block_name Registered block name.
	 * @return array
	 */
	public function add_navigation_block_attribute( $arguments, $block_name ) {
		if ( ! is_array( $arguments ) || ! is_string( $block_name ) || ! in_array( $block_name, array( 'core/navigation-link', 'core/navigation-submenu' ), true ) ) {
			return $arguments;
		}

		$arguments['attributes']                     = isset( $arguments['attributes'] ) && is_array( $arguments['attributes'] )
			? $arguments['attributes']
			: array();
		$arguments['attributes']['lmscfpVisibility'] = array(
			'type'    => 'string',
			'default' => 'everyone',
			'enum'    => array( 'everyone', 'logged-in', 'logged-out' ),
		);

		return $arguments;
	}

	/**
	 * @param int      $item_id Menu item ID.
	 * @param \WP_Post $item Menu item object.
	 * @param int      $depth Menu item depth.
	 * @param mixed    $args Menu editor arguments.
	 * @return void
	 */
	public function render_item_fields( $item_id, $item, $depth, $args ) {
		unset( $item, $depth, $args );
		$item_id = is_scalar( $item_id ) ? absint( $item_id ) : 0;
		if ( $item_id <= 0 ) {
			return;
		}

		$mode = $this->stored_mode( $item_id );
		wp_nonce_field( $this->nonce_action( $item_id ), $this->nonce_name( $item_id ), false );
		?>
		<fieldset class="field-lmscfp-nav-visibility description-wide">
			<legend class="description"><?php esc_html_e( 'Display mode', 'vital-addons-for-learndash' ); ?></legend>
			<p>
				<label>
					<input type="radio" name="lmscfp-nav-visibility[<?php echo esc_attr( (string) $item_id ); ?>]" value="in" <?php checked( 'in', $mode ); ?>>
					<?php esc_html_e( 'Logged-in users', 'vital-addons-for-learndash' ); ?>
				</label>
				<label>
					<input type="radio" name="lmscfp-nav-visibility[<?php echo esc_attr( (string) $item_id ); ?>]" value="out" <?php checked( 'out', $mode ); ?>>
					<?php esc_html_e( 'Logged-out users', 'vital-addons-for-learndash' ); ?>
				</label>
				<label>
					<input type="radio" name="lmscfp-nav-visibility[<?php echo esc_attr( (string) $item_id ); ?>]" value="" <?php checked( '', $mode ); ?>>
					<?php esc_html_e( 'Everyone', 'vital-addons-for-learndash' ); ?>
				</label>
			</p>
		</fieldset>
		<?php
	}

	/**
	 * @param int $menu_id Menu ID.
	 * @param int $menu_item_id Menu item ID.
	 * @return void
	 */
	public function save_item_fields( $menu_id, $menu_item_id ) {
		unset( $menu_id );
		$menu_item_id = is_scalar( $menu_item_id ) ? absint( $menu_item_id ) : 0;
		if ( $menu_item_id <= 0 || ! current_user_can( 'edit_theme_options' ) ) {
			return;
		}

		$nonce_name = $this->nonce_name( $menu_item_id );
		if ( ! isset( $_POST[ $nonce_name ] ) || ! is_scalar( $_POST[ $nonce_name ] ) ) {
			return;
		}

		$nonce = sanitize_text_field( wp_unslash( $_POST[ $nonce_name ] ) );
		if ( ! wp_verify_nonce( $nonce, $this->nonce_action( $menu_item_id ) ) ) {
			return;
		}

		if (
			! isset( $_POST['lmscfp-nav-visibility'] )
			|| ! is_array( $_POST['lmscfp-nav-visibility'] )
			|| ! array_key_exists( $menu_item_id, $_POST['lmscfp-nav-visibility'] )
			|| ! is_scalar( $_POST['lmscfp-nav-visibility'][ $menu_item_id ] )
		) {
			return;
		}
		$submitted = sanitize_key( wp_unslash( $_POST['lmscfp-nav-visibility'][ $menu_item_id ] ) );

		if ( in_array( $submitted, array( 'in', 'out' ), true ) ) {
			update_post_meta( $menu_item_id, self::META_KEY, $submitted );
			return;
		}

		delete_post_meta( $menu_item_id, self::META_KEY );
	}

	/**
	 * @param object $menu_item Menu item object.
	 * @return object
	 */
	public function setup_menu_item( $menu_item ) {
		if ( ! is_object( $menu_item ) || ! isset( $menu_item->ID ) || ! is_scalar( $menu_item->ID ) ) {
			return $menu_item;
		}

		$preview_mode                 = isset( $menu_item->{self::CUSTOMIZER_PROPERTY} ) && is_string( $menu_item->{self::CUSTOMIZER_PROPERTY} )
			? $menu_item->{self::CUSTOMIZER_PROPERTY}
			: null;
		$menu_item->lmscfp_visibility = $this->is_customizer_preview_request() && in_array( $preview_mode, array( '', 'in', 'out' ), true )
			? $preview_mode
			: $this->stored_mode( $menu_item->ID );

		return $menu_item;
	}

	/**
	 * Hide restricted items and every descendant of a hidden parent, matching the
	 * established Uncanny output behavior.
	 *
	 * @param array $items Menu item objects.
	 * @param mixed $menu Menu object.
	 * @param mixed $args Menu arguments.
	 * @return array
	 */
	public function filter_menu_items( $items, $menu = null, $args = null ) {
		if ( ! is_array( $items ) || $this->is_classic_editor_request() ) {
			return $items;
		}

		$records    = array();
		$hidden_ids = array();
		foreach ( $items as $key => $item ) {
			if ( ! is_object( $item ) || ! isset( $item->ID ) || ! is_scalar( $item->ID ) ) {
				continue;
			}

			$item_id   = absint( $item->ID );
			$parent_id = isset( $item->menu_item_parent ) && is_scalar( $item->menu_item_parent ) ? absint( $item->menu_item_parent ) : 0;
			$visible   = true;
			$mode      = $this->menu_item_mode( $item );

			if ( 'in' === $mode ) {
				$visible = is_user_logged_in();
			} elseif ( 'out' === $mode ) {
				$visible = ! is_user_logged_in();
			}

			// Preserve Uncanny/Nav Menu Roles ecosystem integrations, then expose a
			// namespaced filter with the complete menu context.
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Deliberate compatibility with Nav Menu Roles and Uncanny Toolkit integrations.
			$visible = (bool) apply_filters( 'nav_menu_roles_item_visibility', $visible, $item );
			$visible = (bool) apply_filters( 'lmscfp_nav_menu_item_visibility', $visible, $item, $menu, $args );

			$records[ $key ] = array(
				'id'        => $item_id,
				'parent_id' => $parent_id,
				'visible'   => $visible,
			);
			if ( ! $visible && $item_id > 0 ) {
				$hidden_ids[ $item_id ] = true;
			}
		}

		// WordPress normally sorts parents before children, but imported menus and
		// third-party filters are not required to. Resolve the full graph until no
		// newly hidden descendant can affect a later generation.
		do {
			$changed = false;
			foreach ( $records as $key => $record ) {
				if ( ! $record['visible'] || $record['parent_id'] <= 0 || ! isset( $hidden_ids[ $record['parent_id'] ] ) ) {
					continue;
				}

				$records[ $key ]['visible'] = false;
				if ( $record['id'] > 0 && ! isset( $hidden_ids[ $record['id'] ] ) ) {
					$hidden_ids[ $record['id'] ] = true;
					$changed                     = true;
				}
			}
		} while ( $changed );

		foreach ( $records as $key => $record ) {
			if ( ! $record['visible'] ) {
				unset( $items[ $key ] );
			}
		}

		return $items;
	}

	/**
	 * Enforce the audience stored directly on core Navigation Link and Submenu
	 * blocks. Returning an empty submenu also removes all of its descendants.
	 *
	 * @param string $content Rendered block HTML.
	 * @param array  $block Parsed block.
	 * @return string
	 */
	public function filter_navigation_block( $content, $block ) {
		if ( ! is_string( $content ) || ! is_array( $block ) ) {
			return $content;
		}

		$mode = 'everyone';
		if ( isset( $block['attrs'] ) && is_array( $block['attrs'] ) && array_key_exists( 'lmscfpVisibility', $block['attrs'] ) ) {
			if ( ! is_string( $block['attrs']['lmscfpVisibility'] ) ) {
				return '';
			}
			$mode = sanitize_key( $block['attrs']['lmscfpVisibility'] );
		}
		if ( ! in_array( $mode, array( 'everyone', 'logged-in', 'logged-out' ), true ) ) {
			return '';
		}

		$visible = ( 'logged-in' !== $mode || is_user_logged_in() )
			&& ( 'logged-out' !== $mode || ! is_user_logged_in() );
		$visible = (bool) apply_filters( 'lmscfp_navigation_block_visibility', $visible, $block, $content );

		return $visible ? $content : '';
	}

	/**
	 * @param int $item_id Menu item ID.
	 * @return string
	 */
	private function stored_mode( $item_id ) {
		$item_id = is_scalar( $item_id ) ? absint( $item_id ) : 0;
		if ( $item_id <= 0 ) {
			return '';
		}
		$mode = get_post_meta( $item_id, self::META_KEY, true );
		return in_array( $mode, array( 'in', 'out' ), true ) ? $mode : '';
	}

	/**
	 * Use staged Customizer state only inside its authenticated preview. Every
	 * normal request continues to trust the stored namespaced metadata.
	 *
	 * @param object $menu_item Menu item object.
	 * @return string
	 */
	private function menu_item_mode( $menu_item ) {
		if ( $this->is_customizer_preview_request() && isset( $menu_item->{self::CUSTOMIZER_PROPERTY} ) && is_string( $menu_item->{self::CUSTOMIZER_PROPERTY} ) && in_array( $menu_item->{self::CUSTOMIZER_PROPERTY}, array( '', 'in', 'out' ), true ) ) {
			return $menu_item->{self::CUSTOMIZER_PROPERTY};
		}

		return isset( $menu_item->ID ) ? $this->stored_mode( $menu_item->ID ) : '';
	}

	/** @return bool */
	private function is_customizer_preview_request() {
		return function_exists( 'is_customize_preview' ) && is_customize_preview();
	}

	/**
	 * @param mixed $setting Potential Customizer setting.
	 * @return bool
	 */
	private function is_customizer_menu_item_setting( $setting ) {
		return is_object( $setting )
			&& isset( $setting->id )
			&& is_string( $setting->id )
			&& 1 === preg_match( '/^nav_menu_item\[-?\d+\]$/', $setting->id )
			&& ( ! class_exists( 'WP_Customize_Nav_Menu_Item_Setting' ) || $setting instanceof \WP_Customize_Nav_Menu_Item_Setting );
	}

	/**
	 * Keep Classic Menu editor, REST, and non-browser data requests complete.
	 * Public or learner AJAX menu fragments remain audience-aware, while an
	 * editor-capable AJAX request keeps every item available for editing.
	 *
	 * @return bool
	 */
	private function is_classic_editor_request() {
		if (
			wp_doing_cron()
			|| ( defined( 'REST_REQUEST' ) && REST_REQUEST )
			|| ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST )
			|| ( defined( 'WP_CLI' ) && WP_CLI )
		) {
			return true;
		}

		return is_admin() && ( ! wp_doing_ajax() || current_user_can( 'edit_theme_options' ) );
	}

	/** @param int $item_id Menu item ID. @return string */
	private function nonce_name( $item_id ) {
		return self::NONCE_NAME . '_' . absint( $item_id );
	}

	/** @param int $item_id Menu item ID. @return string */
	private function nonce_action( $item_id ) {
		return self::NONCE_ACTION . '_' . absint( $item_id );
	}
}
