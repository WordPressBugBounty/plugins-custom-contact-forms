<?php
/**
 * Forms > Missed Leads in the free plugin (7.22.1).
 *
 * Shows how many missed leads are saved on the site, the latest ones with the
 * fields each person filled in (never what they typed), and what unlocks with
 * Custom Contact Forms Pro. When Pro's Missed Leads is active, Pro registers
 * the same page with the real list, so the menu item and links never change.
 *
 * @package Custom_Contact_Forms
 * @since   7.22.1
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CCF_Leads_Page {

	/**
	 * Same slug as Pro's page, so links keep working after upgrading.
	 */
	const SLUG = 'ccfp-possible-leads';

	/**
	 * @var string
	 */
	private $hook = '';

	public function setup() {
		add_action( 'admin_menu', array( $this, 'menu' ), 30 );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	/**
	 * Address of the Missed Leads page (Pro's list when Pro is active).
	 *
	 * @return string
	 */
	public static function url() {
		return add_query_arg( array( 'post_type' => 'ccf_form', 'page' => self::SLUG ), admin_url( 'edit.php' ) );
	}

	/**
	 * Add the page unless Pro's Missed Leads provides it.
	 */
	public function menu() {
		if ( class_exists( 'CCFP_Leads' ) ) {
			return;
		}

		$this->hook = (string) add_submenu_page(
			'edit.php?post_type=ccf_form',
			__( 'Missed Leads', 'custom-contact-forms' ),
			__( 'Missed Leads', 'custom-contact-forms' ),
			'manage_options',
			self::SLUG,
			array( $this, 'render' )
		);
	}

	/**
	 * @param string $hook Current screen.
	 */
	public function enqueue( $hook ) {
		if ( '' === $this->hook || $hook !== $this->hook ) {
			return;
		}

		wp_enqueue_style( 'ccf-dashboard', plugins_url( '/build/css/ccf-dashboard.css', dirname( __FILE__ ) ), array(), CCF_VERSION );
	}

	/**
	 * Date the oldest saved lead was saved, or empty.
	 *
	 * @return string
	 */
	private static function oldest_date() {
		global $wpdb;

		if ( ! CCF_Leads::ready() ) {
			return '';
		}

		$table  = CCF_Leads::table();
		$oldest = $wpdb->get_var( "SELECT MIN(created) FROM {$table} WHERE status = 'open'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return $oldest ? wp_date( get_option( 'date_format' ), strtotime( $oldest . ' UTC' ) ) : '';
	}

	/**
	 * What Pro unlocks. Every item exists in Custom Contact Forms Pro.
	 *
	 * @return array
	 */
	private static function unlocks() {
		return array(
			__( 'Name, email and phone number', 'custom-contact-forms' ),
			__( 'Everything they typed', 'custom-contact-forms' ),
			__( 'The field they stopped at', 'custom-contact-forms' ),
			__( 'Where they came from, their device and country', 'custom-contact-forms' ),
			__( 'One-click Email button', 'custom-contact-forms' ),
			__( 'An automatic email with a link to finish their form', 'custom-contact-forms' ),
			__( 'Daily or instant alert emails', 'custom-contact-forms' ),
			__( 'Mark as contacted', 'custom-contact-forms' ),
			__( 'Download as CSV', 'custom-contact-forms' ),
		);
	}

	/**
	 * The page.
	 */
	public function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$settings = CCF_Leads::settings();
		$count    = CCF_Leads::ready() ? CCF_Leads::open_count() : 0;
		$teasers  = $count ? CCF_Leads::teasers( 5 ) : array();
		$expiring = $count ? CCF_Leads::expiring_text() : '';
		$promo    = function_exists( 'ccf_pro_promo' ) ? ccf_pro_promo() : array();
		$since    = $count ? self::oldest_date() : '';
		?>
		<div class="wrap ccf-leads-page">
			<h1 class="wp-heading-inline"><?php esc_html_e( 'Missed Leads', 'custom-contact-forms' ); ?></h1>
			<span class="ccf-dash-pro"><?php esc_html_e( 'Pro', 'custom-contact-forms' ); ?></span>
			<hr class="wp-header-end">

			<div class="ccf-leads-lock">
				<h2><?php esc_html_e( 'See who left your forms without sending', 'custom-contact-forms' ); ?></h2>

				<?php if ( ! $settings['enabled'] ) : ?>
					<p class="ccf-leads-lock-count">
						<?php esc_html_e( 'Saving missed leads is turned off.', 'custom-contact-forms' ); ?>
						<a href="<?php echo esc_url( admin_url( 'edit.php?post_type=ccf_form&page=ccf-settings' ) ); ?>"><?php esc_html_e( 'Turn it on under Forms > Settings', 'custom-contact-forms' ); ?></a>
					</p>
				<?php elseif ( $count ) : ?>
					<p class="ccf-leads-lock-count">
						<?php
						echo esc_html(
							'' !== $since
								/* translators: 1: number of leads, 2: date */
								? sprintf( _n( '%1$s missed lead saved since %2$s', '%1$s missed leads saved since %2$s', $count, 'custom-contact-forms' ), number_format_i18n( $count ), $since )
								/* translators: %s: number of leads */
								: sprintf( _n( '%s missed lead saved', '%s missed leads saved', $count, 'custom-contact-forms' ), number_format_i18n( $count ) )
						);
						?>
					</p>
					<p><?php esc_html_e( 'These people typed their email or phone number into a form on your site and left without sending it. What they typed is saved on your site and unlocks with Custom Contact Forms Pro.', 'custom-contact-forms' ); ?></p>
				<?php else : ?>
					<p class="ccf-leads-lock-count"><?php esc_html_e( 'No missed leads yet.', 'custom-contact-forms' ); ?></p>
					<p><?php esc_html_e( 'When someone types their email or phone number into one of your forms and leaves without sending it, they are saved here so you can follow up.', 'custom-contact-forms' ); ?></p>
				<?php endif; ?>

				<?php if ( '' !== $expiring ) : ?>
					<p class="ccf-leads-lock-expiring"><?php echo esc_html( $expiring ); ?></p>
				<?php endif; ?>

				<?php if ( $teasers ) : ?>
					<ul class="ccf-dash-leads-list">
						<?php foreach ( $teasers as $teaser ) : ?>
							<li>
								<strong class="ccf-dash-lead-head">
									<?php if ( $teaser['hot'] ) : ?>
										<span class="ccf-dash-lead-hot"><?php esc_html_e( 'Hot', 'custom-contact-forms' ); ?></span>
									<?php endif; ?>
									<?php echo esc_html( $teaser['headline'] ); ?>
								</strong>
								<span class="ccf-dash-lead-form"><?php echo esc_html( $teaser['form'] ); ?></span>
								<span class="ccf-dash-lead-fields">
									<?php foreach ( $teaser['chips'] as $chip ) : ?>
										<span class="ccf-dash-lead-field"><?php echo esc_html( $chip['label'] ); ?>
											<?php if ( '' !== $chip['note'] ) : ?>
												<span class="ccf-dash-lead-note"><?php echo esc_html( $chip['note'] ); ?></span>
											<?php else : ?>
												<span class="ccf-dash-lead-dots" aria-hidden="true">&#8226;&#8226;&#8226;&#8226;&#8226;</span>
											<?php endif; ?>
										</span>
									<?php endforeach; ?>
									<?php if ( $teaser['more'] > 0 ) : ?>
										<span class="ccf-dash-lead-field is-more">+<?php echo esc_html( number_format_i18n( $teaser['more'] ) ); ?></span>
									<?php endif; ?>
								</span>
								<span class="ccf-dash-lead-meta"><?php echo esc_html( $teaser['contact'] . ' · ' . $teaser['meta'] ); ?></span>
							</li>
						<?php endforeach; ?>
					</ul>
				<?php endif; ?>

				<h3><?php esc_html_e( 'Unlocks with Pro', 'custom-contact-forms' ); ?></h3>
				<ul class="ccf-leads-lock-list">
					<?php foreach ( self::unlocks() as $item ) : ?>
						<li><span class="dashicons dashicons-yes" aria-hidden="true"></span> <?php echo esc_html( $item ); ?></li>
					<?php endforeach; ?>
				</ul>

				<?php if ( ! empty( $promo['text'] ) ) : ?>
					<p class="ccf-leads-lock-promo"><?php echo esc_html( $promo['text'] ); ?></p>
				<?php endif; ?>

				<p>
					<a class="button button-primary button-hero" href="<?php echo esc_url( ccf_pro_url( 'leads-page', '/pricing/' ) ); ?>" target="_blank" rel="noopener">
						<?php echo esc_html( $count ? __( 'Upgrade to Pro and see your missed leads', 'custom-contact-forms' ) : __( 'Upgrade to Pro', 'custom-contact-forms' ) ); ?>
					</a>
				</p>
				<p class="description">
					<?php
					/* translators: %d: number of days */
					echo esc_html( sprintf( __( 'Missed leads are kept on your site for %d days, then deleted automatically.', 'custom-contact-forms' ), (int) $settings['keep_days'] ) );
					?>
					<a href="<?php echo esc_url( admin_url( 'edit.php?post_type=ccf_form&page=ccf-settings' ) ); ?>"><?php esc_html_e( 'Settings', 'custom-contact-forms' ); ?></a>
				</p>
			</div>
		</div>
		<?php
	}

	/**
	 * @return CCF_Leads_Page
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
