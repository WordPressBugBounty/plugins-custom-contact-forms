<?php
/**
 * "People left your form" email for the free plugin.
 *
 * Once five people have started a form and left without sending it, and none
 * of them left contact details, the site owner gets one email with the count per form and the field people stopped
 * at, and what Custom Contact Forms Pro would save from then on. At most one
 * every 30 days, and it can be turned off from the email or under
 * Forms > Settings. Sites running Pro's Missed Leads get Pro's own alerts
 * instead, so this one stays quiet there.
 *
 * Counts come from the anonymous form stats. People who typed their email
 * are saved as missed leads on the site (see CCF_Leads).
 *
 * @package Custom_Contact_Forms
 * @since   7.22.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CCF_Left_Alert {

	const HOOK = 'ccf_left_alert';

	/**
	 * People who must have left before the email is sent.
	 */
	const THRESHOLD = 5;

	/**
	 * Least days between two emails.
	 */
	const GAP_DAYS = 30;

	/**
	 * Option: when the last email went out, and the day counting restarted.
	 */
	const STATE = 'ccf_left_alert_state';

	public function setup() {
		add_action( 'init', array( $this, 'schedule' ) );
		add_action( self::HOOK, array( $this, 'maybe_send' ) );
		add_action( 'admin_post_ccf_left_alert_off', array( $this, 'handle_off' ) );
		add_action( 'admin_post_nopriv_ccf_left_alert_off', array( $this, 'handle_off' ) );
	}

	/**
	 * Check once a day.
	 */
	public function schedule() {
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::HOOK );
		}
	}

	/**
	 * Whether the email is turned on.
	 *
	 * @return bool
	 */
	public function enabled() {
		$settings = CCF_Email_Summary::factory()->settings();
		return ! empty( $settings['left_alert'] );
	}

	/**
	 * Counting state.
	 *
	 * @return array last_sent (timestamp), since (Y-m-d)
	 */
	private function state() {
		$state = get_option( self::STATE, array() );
		$state = is_array( $state ) ? $state : array();

		if ( empty( $state['since'] ) ) {
			$state['since']     = CCF_Stats::today();
			$state['last_sent'] = 0;
			update_option( self::STATE, $state, false );
		}

		return $state;
	}

	/**
	 * People who left each form since a day, with the field most of them
	 * stopped at.
	 *
	 * @param string $since Y-m-d.
	 * @return array total and forms (title, left, field)
	 */
	public function counts( $since ) {
		global $wpdb;

		$out = array( 'total' => 0, 'forms' => array() );

		if ( CCF_Stats::DB_VERSION !== get_option( 'ccf_stats_db' ) ) {
			return $out;
		}

		$table = CCF_Stats::table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT form_id, metric, dim, SUM(count) AS num FROM {$table} WHERE day >= %s AND metric IN ('quit','quitf') GROUP BY form_id, metric, dim",
				$since
			)
		);

		$fields = array();

		foreach ( (array) $rows as $row ) {
			$form_id = (int) $row->form_id;

			if ( 'publish' !== get_post_status( $form_id ) ) {
				continue;
			}

			if ( 'quit' === $row->metric ) {
				$out['total']              += (int) $row->num;
				$out['forms'][ $form_id ]   = array(
					'title' => get_the_title( $form_id ),
					'left'  => (int) $row->num,
					'field' => '',
				);
			} elseif ( (int) $row->num > 0 ) {
				$fields[ $form_id ][ $row->dim ] = (int) $row->num;
			}
		}

		foreach ( $fields as $form_id => $counts ) {
			if ( isset( $out['forms'][ $form_id ] ) ) {
				arsort( $counts );
				$labels = CCF_Stats::field_labels( $form_id );
				$slug   = key( $counts );

				$out['forms'][ $form_id ]['field'] = isset( $labels[ $slug ] ) ? $labels[ $slug ] : '';
			}
		}

		uasort(
			$out['forms'],
			function ( $a, $b ) {
				return $b['left'] - $a['left'];
			}
		);

		return $out;
	}

	/**
	 * Send the email when enough people have left and it is time.
	 *
	 * @param bool $force Skip the 30-day gap (for tests).
	 * @return bool Whether it was sent.
	 */
	public function maybe_send( $force = false ) {
		// Pro's Missed Leads sends its own, more useful alerts.
		if ( ! $this->enabled() || class_exists( 'CCFP_Leads' ) ) {
			return false;
		}

		// Since 7.22.1, sites with saved missed leads get the daily missed
		// lead email instead (CCF_Lead_Mail), so nobody gets both.
		if ( class_exists( 'CCF_Leads' ) && CCF_Leads::open_count() > 0 ) {
			return false;
		}

		$state = $this->state();

		if ( ! $force && ! empty( $state['last_sent'] ) && time() - (int) $state['last_sent'] < self::GAP_DAYS * DAY_IN_SECONDS ) {
			return false;
		}

		$counts = $this->counts( $state['since'] );

		if ( $counts['total'] < self::THRESHOLD ) {
			return false;
		}

		$subject = sprintf(
			/* translators: 1: site name, 2: number of people */
			__( '[%1$s] %2$s people started a form and left without sending', 'custom-contact-forms' ),
			wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
			number_format_i18n( $counts['total'] )
		);

		$sent = wp_mail(
			CCF_Email_Summary::factory()->recipient(),
			$subject,
			$this->html( $counts, $state['since'] ),
			array( 'Content-Type: text/html; charset=UTF-8' )
		);

		if ( $sent ) {
			update_option(
				self::STATE,
				array(
					'last_sent' => time(),
					'since'     => CCF_Stats::today(),
				),
				false
			);
		}

		return (bool) $sent;
	}

	/**
	 * The email.
	 *
	 * @param array  $counts From counts().
	 * @param string $since  Y-m-d.
	 * @return string
	 */
	public function html( $counts, $since ) {
		$accent = '#2271b1';
		$muted  = '#646970';
		$line   = '#dcdcde';
		$promo  = function_exists( 'ccf_pro_promo' ) ? ccf_pro_promo() : array();

		ob_start();
		?>
<!DOCTYPE html>
<html><body style="margin:0;padding:0;background:#f0f0f1;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;color:#1d2327;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f0f0f1;"><tr><td align="center" style="padding:24px 12px;">
<table role="presentation" width="600" cellpadding="0" cellspacing="0" style="width:100%;max-width:600px;background:#ffffff;border-radius:8px;">
	<tr><td style="padding:20px 24px 4px;">
		<div style="font-size:13px;color:<?php echo esc_attr( $muted ); ?>;"><?php echo esc_html( wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) ); ?></div>
		<h1 style="font-size:20px;margin:6px 0 8px;">
			<?php
			/* translators: %s: number of people */
			echo esc_html( sprintf( __( '%s people started a form and left without sending it', 'custom-contact-forms' ), number_format_i18n( $counts['total'] ) ) );
			?>
		</h1>
		<p style="margin:0;font-size:14px;color:<?php echo esc_attr( $muted ); ?>;">
			<?php
			/* translators: %s: date */
			echo esc_html( sprintf( __( 'Since %s. They began filling in a form on your site, then closed the page or went elsewhere.', 'custom-contact-forms' ), wp_date( get_option( 'date_format' ), strtotime( $since . ' 12:00:00' ) ) ) );
			?>
		</p>
	</td></tr>

	<tr><td style="padding:12px 24px;">
		<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="font-size:14px;border-collapse:collapse;">
			<tr>
				<th align="left" style="text-align:left;padding:8px 6px;border-bottom:1px solid <?php echo esc_attr( $line ); ?>;font-size:12px;color:<?php echo esc_attr( $muted ); ?>;"><?php esc_html_e( 'Form', 'custom-contact-forms' ); ?></th>
				<th align="right" style="text-align:right;padding:8px 6px;border-bottom:1px solid <?php echo esc_attr( $line ); ?>;font-size:12px;color:<?php echo esc_attr( $muted ); ?>;"><?php esc_html_e( 'Left', 'custom-contact-forms' ); ?></th>
				<th align="left" style="text-align:left;padding:8px 6px;border-bottom:1px solid <?php echo esc_attr( $line ); ?>;font-size:12px;color:<?php echo esc_attr( $muted ); ?>;"><?php esc_html_e( 'Most stopped at', 'custom-contact-forms' ); ?></th>
			</tr>
			<?php foreach ( array_slice( $counts['forms'], 0, 8, true ) as $form ) : ?>
			<tr>
				<td style="padding:8px 6px;border-bottom:1px solid <?php echo esc_attr( $line ); ?>;"><?php echo esc_html( $form['title'] ); ?></td>
				<td align="right" style="text-align:right;padding:8px 6px;border-bottom:1px solid <?php echo esc_attr( $line ); ?>;"><?php echo esc_html( number_format_i18n( $form['left'] ) ); ?></td>
				<td style="padding:8px 6px;border-bottom:1px solid <?php echo esc_attr( $line ); ?>;color:<?php echo esc_attr( $muted ); ?>;"><?php echo esc_html( '' !== $form['field'] ? $form['field'] : '-' ); ?></td>
			</tr>
			<?php endforeach; ?>
		</table>
	</td></tr>

	<tr><td style="padding:8px 24px 4px;">
		<div style="border-left:4px solid <?php echo esc_attr( $accent ); ?>;background:#f0f6fc;border-radius:6px;padding:14px 16px;font-size:14px;line-height:1.55;">
			<?php $saved = class_exists( 'CCF_Leads' ) ? CCF_Leads::open_count() : 0; ?>
			<?php if ( $saved > 0 ) : ?>
				<strong>
				<?php
				/* translators: %s: number of people */
				echo esc_html( sprintf( _n( '%s missed lead with their contact details is saved on your site', '%s missed leads with their contact details are saved on your site', $saved, 'custom-contact-forms' ), number_format_i18n( $saved ) ) );
				?>
				</strong><br>
				<?php foreach ( CCF_Leads::teasers( 3 ) as $teaser ) : ?>
					<div style="margin:10px 0;padding:10px 12px;background:#ffffff;border:1px solid #dcdcde;border-radius:6px;">
						<strong style="font-size:14px;"><?php echo esc_html( $teaser['headline'] ); ?></strong><br>
						<span style="font-size:12px;color:<?php echo esc_attr( $muted ); ?>;"><?php echo esc_html( $teaser['form'] ); ?></span><br>
						<?php foreach ( $teaser['chips'] as $chip ) : ?>
							<span style="display:inline-block;margin:4px 4px 0 0;padding:2px 8px;border-radius:999px;background:#f0f0f1;font-size:12px;color:#1d2327;"><?php echo esc_html( $chip['label'] ); ?> <?php if ( '' !== $chip['note'] ) : ?><span style="color:#8a4d00;font-weight:600;"><?php echo esc_html( $chip['note'] ); ?></span><?php else : ?><span style="color:#a7aaad;">&#8226;&#8226;&#8226;&#8226;&#8226;</span><?php endif; ?></span>
						<?php endforeach; ?>
						<?php if ( $teaser['more'] > 0 ) : ?>
							<span style="display:inline-block;margin:4px 4px 0 0;padding:2px 8px;border-radius:999px;background:#f0f0f1;font-size:12px;color:<?php echo esc_attr( $muted ); ?>;">+<?php echo esc_html( number_format_i18n( $teaser['more'] ) ); ?></span>
						<?php endif; ?>
						<br><span style="font-size:12px;color:<?php echo esc_attr( $muted ); ?>;"><?php echo esc_html( $teaser['meta'] ); ?></span>
					</div>
				<?php endforeach; ?>
				<?php
				$keep = CCF_Leads::settings();
				/* translators: %d: number of days */
				echo esc_html( sprintf( __( 'Upgrade to Custom Contact Forms Pro to see who they are, with their email and everything they typed, and follow up while they are still interested. Missed leads are kept for %d days.', 'custom-contact-forms' ), (int) $keep['keep_days'] ) );
				?>
			<?php else : ?>
				<strong><?php esc_html_e( 'Find out who they are', 'custom-contact-forms' ); ?></strong><br>
				<?php esc_html_e( 'When people type their email or phone number before leaving, they are saved on your site. Custom Contact Forms Pro shows who they are and emails you so you can follow up.', 'custom-contact-forms' ); ?>
			<?php endif; ?>
			<?php if ( ! empty( $promo['text'] ) ) : ?>
				<p style="margin:10px 0 0;font-weight:600;color:#7a4b00;"><?php echo esc_html( $promo['text'] ); ?></p>
			<?php endif; ?>
			<p style="margin:12px 0 0;">
				<a href="<?php echo esc_url( ccf_pro_url( 'left-alert', '/pricing/' ) ); ?>" style="display:inline-block;background:<?php echo esc_attr( $accent ); ?>;color:#ffffff;text-decoration:none;padding:10px 16px;border-radius:6px;font-weight:600;"><?php esc_html_e( 'See who they are with Pro', 'custom-contact-forms' ); ?></a>
			</p>
		</div>
	</td></tr>

	<tr><td style="padding:16px 24px;">
		<a href="<?php echo esc_url( CCF_Dashboard::url() ); ?>" style="color:<?php echo esc_attr( $accent ); ?>;font-size:14px;"><?php esc_html_e( 'See where visitors come from and where they stop on your Forms dashboard', 'custom-contact-forms' ); ?></a>
	</td></tr>

	<tr><td style="padding:0 24px 24px;font-size:12px;color:<?php echo esc_attr( $muted ); ?>;line-height:1.5;">
		<?php esc_html_e( 'Sent by Custom Contact Forms on your site, at most once a month.', 'custom-contact-forms' ); ?>
		<a href="<?php echo esc_url( $this->off_url() ); ?>" style="color:<?php echo esc_attr( $muted ); ?>;"><?php esc_html_e( 'Stop these emails', 'custom-contact-forms' ); ?></a>
	</td></tr>
</table>
</td></tr></table>
</body></html>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * One-click off link.
	 *
	 * @return string
	 */
	public function off_url() {
		return add_query_arg(
			array(
				'action' => 'ccf_left_alert_off',
				'token'  => $this->token(),
			),
			admin_url( 'admin-post.php' )
		);
	}

	/**
	 * @return string
	 */
	private function token() {
		return hash_hmac( 'sha256', 'ccf_left_alert_off|' . CCF_Email_Summary::factory()->recipient(), wp_salt( 'auth' ) );
	}

	/**
	 * Turn the email off from the link.
	 */
	public function handle_off() {
		$token = isset( $_GET['token'] ) ? sanitize_text_field( wp_unslash( $_GET['token'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		if ( ! hash_equals( $this->token(), $token ) ) {
			wp_die( esc_html__( 'This link is not valid any more. You can turn these emails off under Forms > Settings.', 'custom-contact-forms' ), '', array( 'response' => 403 ) );
		}

		$settings               = CCF_Email_Summary::factory()->settings();
		$settings['left_alert'] = false;
		update_option( CCF_Email_Summary::OPTION, $settings );

		wp_die(
			esc_html__( 'You will not get these emails any more. You can turn them back on under Forms > Settings.', 'custom-contact-forms' ),
			esc_html__( 'Emails turned off', 'custom-contact-forms' ),
			array( 'response' => 200 )
		);
	}

	/**
	 * @return CCF_Left_Alert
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
