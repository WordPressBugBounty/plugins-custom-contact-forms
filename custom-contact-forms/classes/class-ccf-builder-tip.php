<?php
/**
 * Missed leads tip on the form edit screen (7.23.0).
 *
 * A short, dismissible line telling site owners that missed leads are saved
 * for the form they are building, and what Custom Contact Forms Pro adds.
 * Shown to users who manage the site, only while missed leads are switched
 * on for the form and Pro is not active. Closing it hides it for good.
 *
 * @package Custom_Contact_Forms
 * @since   7.23.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CCF_Builder_Tip {

	/**
	 * Option set once the tip is closed.
	 */
	const DISMISSED_OPTION = 'ccf_builder_leads_tip_dismissed';

	public function setup() {
		add_action( 'admin_notices', array( $this, 'render' ) );
		add_action( 'wp_ajax_ccf_dismiss_builder_tip', array( $this, 'ajax_dismiss' ) );
	}

	/**
	 * Whether to show the tip on this screen.
	 *
	 * @return bool
	 */
	private function should_show() {
		if ( defined( 'CCFP_VERSION' ) || ! current_user_can( 'manage_options' ) || get_option( self::DISMISSED_OPTION ) ) {
			return false;
		}

		// The Missed Leads banner says the same thing, so wait until it is closed.
		if ( class_exists( 'CCF_Pro_Notice' ) && ! get_option( CCF_Pro_Notice::DISMISSED_OPTION ) ) {
			return false;
		}

		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

		if ( ! $screen || 'post' !== $screen->base || 'ccf_form' !== $screen->post_type || ! class_exists( 'CCF_Leads' ) ) {
			return false;
		}

		$settings = CCF_Leads::settings();
		$form_id  = isset( $_GET['post'] ) ? absint( $_GET['post'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read only.

		if ( empty( $settings['enabled'] ) ) {
			return false;
		}

		return ! $form_id || ! in_array( $form_id, array_map( 'intval', (array) $settings['excluded'] ), true );
	}

	/**
	 * The tip.
	 */
	public function render() {
		if ( ! $this->should_show() ) {
			return;
		}

		$nonce = wp_create_nonce( 'ccf_dismiss_builder_tip' );
		?>
		<div class="notice notice-info ccf-builder-tip" id="ccf-builder-tip">
			<style>
				.ccf-builder-tip{position:relative;padding:10px 40px 10px 14px;border-left-color:#2271b1}
				.ccf-builder-tip p{margin:0;font-size:13.5px}
				.ccf-builder-tip .ccf-bt-pro{display:inline-block;margin-left:4px;padding:1px 6px;border-radius:999px;background:#fcf0e3;color:#8a4d00;font-size:11px;font-weight:600;vertical-align:1px}
				.ccf-builder-tip .ccf-bt-close{position:absolute;top:8px;right:8px;background:none;border:0;cursor:pointer;color:#787c82;font-size:16px;line-height:1;padding:4px}
				.ccf-builder-tip .ccf-bt-close:hover{color:#1d2327}
			</style>
			<p>
				<strong><?php esc_html_e( 'Missed leads are on for this form.', 'custom-contact-forms' ); ?></strong>
				<?php esc_html_e( 'When someone types their email or phone number and leaves without sending, they are saved on your site.', 'custom-contact-forms' ); ?>
				<a href="<?php echo esc_url( ccf_pro_url( 'builder-tip', '/pricing/' ) ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Pro shows you who they are and emails them a link to finish.', 'custom-contact-forms' ); ?></a><span class="ccf-bt-pro"><?php esc_html_e( 'Pro', 'custom-contact-forms' ); ?></span>
			</p>
			<button type="button" class="ccf-bt-close" aria-label="<?php esc_attr_e( 'Dismiss this tip', 'custom-contact-forms' ); ?>">&#10005;</button>
			<script>
			( function() {
				var tip = document.getElementById( 'ccf-builder-tip' );
				if ( ! tip ) { return; }
				tip.querySelector( '.ccf-bt-close' ).addEventListener( 'click', function() {
					tip.style.display = 'none';
					var data = new FormData();
					data.append( 'action', 'ccf_dismiss_builder_tip' );
					data.append( 'nonce', '<?php echo esc_js( $nonce ); ?>' );
					fetch( ajaxurl, { method: 'POST', credentials: 'same-origin', body: data } );
				} );
			} )();
			</script>
		</div>
		<?php
	}

	/**
	 * Close the tip for good.
	 */
	public function ajax_dismiss() {
		check_ajax_referer( 'ccf_dismiss_builder_tip', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( null, 403 );
		}

		update_option( self::DISMISSED_OPTION, 1, false );
		wp_send_json_success();
	}

	/**
	 * @return CCF_Builder_Tip
	 */
	public static function factory() {
		static $instance;

		if ( ! $instance ) {
			$instance = new self();
			$instance->setup();
		}

		return $instance;
	}
}
