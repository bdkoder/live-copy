<?php
/**
 * Live Copy Feature
 *
 * @package ElementorLiveCopy
 * @since 1.0.0
 */

namespace ElementorLiveCopy;

use Elementor\Plugin;

class Live_Copy {

	public function __construct() {
		add_action( 'wp_ajax_nopriv_ellc_get_data', [ $this, 'handle_get_data' ] );
		add_action( 'wp_ajax_ellc_get_data',        [ $this, 'handle_get_data' ] );

		// Legacy action kept for backward compat (maps to copy type).
		add_action( 'wp_ajax_nopriv_ellc_copy_data', [ $this, 'handle_get_data' ] );
		add_action( 'wp_ajax_ellc_copy_data',        [ $this, 'handle_get_data' ] );

		// Per-element toggle in the Elementor editor (Advanced tab). These hooks
		// only ever fire while Elementor is active — harmless if it is not.
		add_action( 'elementor/element/section/section_advanced/after_section_end', [ $this, 'add_element_control' ], 10, 2 );
		add_action( 'elementor/element/column/section_advanced/after_section_end', [ $this, 'add_element_control' ], 10, 2 );
		add_action( 'elementor/element/container/section_layout/after_section_end', [ $this, 'add_element_control' ], 10, 2 );

		// Mark elements that opted in so the front-end can target them.
		add_action( 'elementor/frontend/before_render', [ $this, 'mark_enabled_element' ] );

		// Enqueue editor script for paste validation.
		add_action( 'elementor/editor/after_enqueue_scripts', [ $this, 'enqueue_editor_scripts' ] );
	}

	/**
	 * Add the "Show Live Copy Button" switcher to a section/column/container.
	 * Used only when Specific Section Mode is enabled in Settings → Live Copy.
	 *
	 * @param \Elementor\Controls_Stack $element The element being edited.
	 */
	public function add_element_control( $element ) {
		// Guard against double registration — the hook can fire more than once
		// per element stack, which would trigger a "Cannot redeclare control" notice.
		if ( method_exists( $element, 'get_controls' ) && $element->get_controls( 'ellc_enable' ) ) {
			return;
		}

		$element->start_controls_section(
			'ellc_section',
			[
				'label' => __( 'Live Copy', 'live-copy' ),
				'tab'   => \Elementor\Controls_Manager::TAB_ADVANCED,
			]
		);

		$element->add_control(
			'ellc_enable',
			[
				'label'        => __( 'Show Live Copy Button', 'live-copy' ),
				'type'         => \Elementor\Controls_Manager::SWITCHER,
				'label_on'     => __( 'Yes', 'live-copy' ),
				'label_off'    => __( 'No', 'live-copy' ),
				'return_value' => 'yes',
				'default'      => '',
				'description'  => __( 'Only used when "Specific Section Mode" is enabled in Settings → Live Copy.', 'live-copy' ),
			]
		);

		$element->end_controls_section();
	}

	/**
	 * Tag opted-in elements with the `ellc-enabled` class so the front-end
	 * script can find them when Specific Section Mode is on.
	 *
	 * @param \Elementor\Element_Base $element Rendered element.
	 */
	public function mark_enabled_element( $element ) {
		if ( 'yes' === $element->get_settings_for_display( 'ellc_enable' ) ) {
			$element->add_render_attribute( '_wrapper', 'class', 'ellc-enabled' );
		}
	}

	public function enqueue_editor_scripts() {
		wp_enqueue_script(
			'live-copy-editor',
			LIVE_COPY_ASSETS_URL . 'js/editor.js',
			[ 'jquery' ],
			LIVE_COPY_VER,
			true
		);
	}

	public static function enqueue_assets() {
		if ( is_admin() ) {
			return;
		}

		if ( ! Live_Copy_Settings::is_enabled_for_current_user() ) {
			return;
		}

		// NOTE: no wp_is_mobile() gate here on purpose. It varies the HTML by
		// User-Agent, which poisons full-page caches — the first visitor's device
		// would decide whether everyone gets buttons. The JS mobile guard runs on
		// the client, after the cache, so it stays correct either way.
		$obj = new self();
		add_action( 'wp_enqueue_scripts', [ $obj, 'enqueue_styles' ], 998 );
		add_action( 'wp_enqueue_scripts', [ $obj, 'enqueue_scripts' ], 998 );
	}

	public function enqueue_styles() {
		wp_register_style( 'live-copy-style', LIVE_COPY_ASSETS_URL . 'css/style.css', [], LIVE_COPY_VER, 'all' );
		wp_enqueue_style( 'live-copy-style' );
	}

	public function enqueue_scripts() {
		$settings = Live_Copy_Settings::get_all();

		// The help URL is sent verbatim on every request. It used to be withheld
		// when an `ellc_help_url` cookie said the client already had it, but reading
		// $_COOKIE here varies the HTML per visitor — on a full-page-cached site the
		// first visitor's cookie state got baked in for everyone, so the link could
		// go missing or stale. Dropping the cookie also removes a CDN cache-buster.
		$help_url = $settings['help_url'];

		wp_register_script( 'live-copy-script', LIVE_COPY_ASSETS_URL . 'js/script.js', [ 'jquery' ], LIVE_COPY_VER, true );
		wp_enqueue_script( 'live-copy-script' );
		wp_localize_script(
			'live-copy-script',
			'ElLiveCopyData',
			[
				'enable'         => true,
				'post_id'        => get_the_ID(),
				'post_slug'      => get_post_field( 'post_name', get_the_ID() ),
				'ajax_url'       => admin_url( 'admin-ajax.php' ),
				'nonce'          => wp_create_nonce( 'el-live-copy-nonce' ),
				'rest_nonce_url' => rest_url( Live_Copy_Rest::NS . '/nonce' ),
				'show_copy'      => (bool) $settings['show_copy_btn'],
				'show_download'  => (bool) $settings['show_download_btn'],
				'disable_mobile' => (bool) $settings['disable_on_mobile'],
				'specific_mode'  => (bool) $settings['specific_section_mode'],
				'help_url'       => $help_url,
				'i18n'           => [
					'live_copy'  => __( 'Live Copy', 'live-copy' ),
					'download'   => __( 'Download JSON', 'live-copy' ),
					'how'        => __( 'How it works', 'live-copy' ),
					'copied'     => __( 'Copied!', 'live-copy' ),
					'downloaded' => __( 'Downloaded!', 'live-copy' ),
					'failed'     => __( 'Failed', 'live-copy' ),
					'busy'       => __( 'Too many requests', 'live-copy' ),
				],
			]
		);
	}

	/**
	 * Unified AJAX handler for copy and download actions.
	 * Accepts action_type = 'copy' | 'download' (default: 'copy').
	 *
	 * The request is CSRF-protected by a nonce (action `el-live-copy-nonce`).
	 * On full-page-cached sites the embedded nonce can go stale; the front-end
	 * detects the `invalid_nonce` / 403 response, fetches a fresh nonce from the
	 * REST endpoint, and retries once. The endpoint only ever exposes the public
	 * Elementor JSON of published pages (private pages require login below), so
	 * the nonce is CSRF + anti-abuse, not the sole access gate.
	 */
	public function handle_get_data() {
		// Throttle before anything else, so a flood of bad-nonce requests is capped
		// too. Unauthenticated hits each write a history row, so an unbounded
		// endpoint means anyone can inflate the analytics table at will.
		if ( $this->is_rate_limited() ) {
			wp_send_json_error(
				[
					'code'    => 'rate_limited',
					'message' => __( 'Too many requests. Please wait a moment and try again.', 'live-copy' ),
				],
				429
			);
		}

		$nonce = isset( $_REQUEST['_wp_nonce'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['_wp_nonce'] ) ) : '';

		if ( ! wp_verify_nonce( $nonce, 'el-live-copy-nonce' ) ) {
			wp_send_json_error(
				[
					'code'    => 'invalid_nonce',
					'message' => __( 'Security check failed. Please retry.', 'live-copy' ),
				],
				403
			);
		}

		$post_id     = isset( $_REQUEST['post_id'] )     ? absint( wp_unslash( $_REQUEST['post_id'] ) )                    : 0;
		$widget_id   = isset( $_REQUEST['widget_id'] )   ? sanitize_text_field( wp_unslash( $_REQUEST['widget_id'] ) )     : '';
		$action_type = isset( $_REQUEST['action_type'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['action_type'] ) )   : 'copy';
		$action_type = in_array( $action_type, [ 'copy', 'download' ], true ) ? $action_type : 'copy';

		if ( ! $post_id || ! $widget_id ) {
			wp_send_json_error( [ 'message' => __( 'Missing required parameters.', 'live-copy' ) ] );
		}

		// Validate the post exists and is publicly accessible.
		$post = get_post( $post_id );
		if ( ! $post || ! in_array( $post->post_status, [ 'publish', 'private' ], true ) ) {
			wp_send_json_error( [ 'message' => __( 'Invalid Post or Page ID.', 'live-copy' ) ] );
		}

		// Password-protected pages: post_status is still 'publish', so a status check
		// alone would hand out the full JSON — text, images and all — to anyone,
		// bypassing the password form entirely. post_password_required() honours the
		// wp-postpass_ cookie, so a visitor who did enter the password still passes.
		if ( post_password_required( $post ) ) {
			wp_send_json_error( [ 'message' => __( 'Access denied.', 'live-copy' ) ], 403 );
		}

		// Private posts need the actual read capability. Merely being logged in is
		// not enough — on any site with open registration or WooCommerce accounts,
		// that would let a subscriber read every private page.
		if ( 'private' === $post->post_status && ! current_user_can( 'read_post', $post_id ) ) {
			wp_send_json_error( [ 'message' => __( 'Access denied.', 'live-copy' ) ], 403 );
		}

		$result = $this->get_live_copy_data_settings( $post_id, $widget_id, $action_type );

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( [ 'message' => $result->get_error_message() ] );
		}

		// Log after successful data retrieval.
		Live_Copy_DB::log( $post_id, $post->post_name, $widget_id, $action_type );

		wp_send_json_success( [ 'widget' => $result ] );
		wp_die();
	}

	/**
	 * Per-IP throttle for the public copy/download endpoint.
	 *
	 * The endpoint is `nopriv` and every successful hit inserts a history row, so
	 * without a cap anyone can bloat the analytics table (and scrape the whole site
	 * design) in a loop. The nonce does not help here: for logged-out visitors
	 * `wp_create_nonce()` returns the same value for every visitor for ~12 hours,
	 * and `/nonce` hands it out publicly — it is CSRF protection, not access control.
	 *
	 * Counts live in a transient, so they use the object cache (Redis/Memcached)
	 * when one is present and fall back to the options table otherwise.
	 *
	 * Caveat: the bucket is keyed on REMOTE_ADDR. Behind a reverse proxy that does
	 * not restore the visitor IP, all traffic shares one bucket — raise or disable
	 * the limit with the filters below if that applies.
	 *
	 * @return bool True when the caller has exceeded the window and must be refused.
	 */
	private function is_rate_limited() {
		/**
		 * Max copy/download requests allowed per IP per window. 0 disables throttling.
		 *
		 * @param int $max Default 60.
		 */
		$max = (int) apply_filters( 'live_copy_rate_limit', 60 );

		if ( $max <= 0 ) {
			return false;
		}

		// Editors are working, not scraping — never throttle them.
		if ( current_user_can( 'edit_posts' ) ) {
			return false;
		}

		/**
		 * Throttle window in seconds.
		 *
		 * @param int $window Default 600 (10 minutes).
		 */
		$window = max( 60, (int) apply_filters( 'live_copy_rate_window', 600 ) );

		$ip = isset( $_SERVER['REMOTE_ADDR'] )
			? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) )
			: '';

		$key  = 'ellc_rl_' . md5( $ip . '|' . wp_salt() );
		$hits = (int) get_transient( $key );

		if ( $hits >= $max ) {
			// Return before re-setting, so the window expires relative to the last
			// counted hit instead of being extended forever by a running flood.
			return true;
		}

		set_transient( $key, $hits + 1, $window );

		return false;
	}

	/**
	 * Depth-first search for an element by id at any nesting level.
	 * Buttons now attach to nested containers too, so the match must recurse
	 * into each element's child `elements` array — not just the top level.
	 *
	 * @param array  $elements  Elementor elements tree (or sub-tree).
	 * @param string $widget_id Target element id.
	 * @return array|false The matched element node, or false.
	 */
	private function find_element_recursive( $elements, $widget_id ) {
		if ( ! is_array( $elements ) ) {
			return false;
		}

		foreach ( $elements as $element ) {
			if ( isset( $element['id'] ) && (string) $widget_id === (string) $element['id'] ) {
				return $element;
			}

			if ( ! empty( $element['elements'] ) && is_array( $element['elements'] ) ) {
				$found = $this->find_element_recursive( $element['elements'], $widget_id );
				if ( false !== $found ) {
					return $found;
				}
			}
		}

		return false;
	}

	protected function get_live_copy_data_settings( $post_id, $widget_id, $action_type = 'copy' ) {
		$errors = new \WP_Error();

		if ( ! class_exists( '\Elementor\Plugin' ) ) {
			$errors->add( 'msg', __( 'Elementor is not active.', 'live-copy' ) );
			return $errors;
		}

		$elementor = Plugin::$instance;
		$page_meta = $elementor->documents->get( $post_id );

		if ( ! $page_meta ) {
			$errors->add( 'msg', __( 'Invalid Post or Page ID.', 'live-copy' ) );
			return $errors;
		}

		$meta_data = $page_meta->get_elements_data();

		if ( ! $meta_data ) {
			$errors->add( 'msg', __( 'Page is not built with Elementor.', 'live-copy' ) );
			return $errors;
		}

		$element = $this->find_element_recursive( $meta_data, $widget_id );

		if ( false === $element ) {
			$errors->add( 'msg', __( 'Section not found.', 'live-copy' ) );
			return $errors;
		}

		if ( 'download' === $action_type ) {
			$widget_data = [
				'version' => '0.4',
				'title'   => 'Live Copy Element',
				'type'    => isset( $element['elType'] ) ? $element['elType'] : 'section',
				'content' => [ $element ],
			];
		} else {
			// Wrap in Elementor's "paste from other site" envelope.
			$widget_data = [
				'type'     => 'elementor',
				'siteurl'  => get_rest_url(),
				'elements' => [ $element ],
			];
		}

		return $widget_data;
	}
}
