<?php
/**
 * Missed lead emails for the free plugin (7.22.1).
 *
 * When people type their email or phone number into a form and leave without
 * sending it, they are saved on the site as missed leads (see CCF_Leads). This
 * class tells the site owner about them:
 *
 * - The very first missed lead gets a one-time "Your first missed lead was
 *   saved" email.
 * - After that, new missed leads are sent as one email at most once a day,
 *   with "hot" leads (email and phone, or most of the form filled in) marked.
 *
 * The emails show which fields each person filled in, never what they typed.
 * Custom Contact Forms Pro shows who they are and sends its own alerts, so on
 * sites running Pro this class stays quiet. It can be turned off from the
 * email or under Forms > Settings.
 *
 * @package Custom_Contact_Forms
 * @since   7.22.1
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CCF_Lead_Mail {

	const HOOK = 'ccf_lead_mail';

	/**
	 * Option: last_sent (timestamp), last_id (newest lead already sent),
	 * first_sent (bool).
	 */
	const STATE = 'ccf_lead_mail_state';

	/**
	 * Least hours between two emails. A little under a day, so the email does
	 * not drift later every day.
	 */
	const GAP_HOURS = 22;

	/**
	 * Leads shown in one email.
	 */
	const SHOW = 5;

	/**
	 * How often to check for new leads (7.23.0; hourly before).
	 */
	const SCHEDULE = 'ccf_fifteen_minutes';

	public function setup() {
		add_filter( 'cron_schedules', array( $this, 'cron_schedules' ) ); // phpcs:ignore WordPress.WP.CronInterval.CronSchedulesInterval -- leads are checked every 15 minutes.
		add_action( 'init', array( $this, 'schedule' ) );
		add_action( self::HOOK, array( $this, 'maybe_send' ) );
		add_action( 'admin_post_ccf_lead_mail_off', array( $this, 'handle_off' ) );
		add_action( 'admin_post_nopriv_ccf_lead_mail_off', array( $this, 'handle_off' ) );
	}

	/**
	 * A 15-minute cron schedule.
	 *
	 * @param array $schedules Schedules.
	 * @return array
	 */
	public function cron_schedules( $schedules ) {
		if ( ! isset( $schedules[ self::SCHEDULE ] ) ) {
			$schedules[ self::SCHEDULE ] = array(
				'interval' => 15 * MINUTE_IN_SECONDS,
				'display'  => __( 'Every 15 minutes', 'custom-contact-forms' ),
			);
		}

		return $schedules;
	}

	/**
	 * Check every 15 minutes, so a new lead is reported soon after the
	 * visitor leaves (7.23.0). Sites that scheduled the hourly check before
	 * are moved to the new schedule. Emails still go out at most once a day.
	 */
	public function schedule() {
		// Start the state early, so a brand-new site's first lead is not
		// mistaken for one saved before this version.
		$this->state();

		// Any check left on another schedule (the hourly one before 7.23.0)
		// is cleared, so each site runs exactly one 15-minute check.
		foreach ( (array) _get_cron_array() as $events ) {
			if ( empty( $events[ self::HOOK ] ) ) {
				continue;
			}

			foreach ( $events[ self::HOOK ] as $event ) {
				if ( empty( $event['schedule'] ) || self::SCHEDULE !== $event['schedule'] ) {
					wp_clear_scheduled_hook( self::HOOK );
					break 2;
				}
			}
		}

		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + 5 * MINUTE_IN_SECONDS, self::SCHEDULE, self::HOOK );
		}
	}

	/**
	 * Whether the emails are turned on.
	 *
	 * @return bool
	 */
	public function enabled() {
		$settings = CCF_Email_Summary::factory()->settings();
		return ! empty( $settings['lead_mail'] );
	}

	/**
	 * Sending state. The first time this runs, leads saved before 7.22.1 are
	 * counted as already known, so updating does not send an old batch.
	 *
	 * @return array
	 */
	public function state() {
		$state = get_option( self::STATE, null );

		if ( ! is_array( $state ) ) {
			$state = array(
				'last_sent'  => 0,
				'last_id'    => self::newest_id(),
				'first_sent' => CCF_Leads::ready() && CCF_Leads::open_count() > 0,
			);
			update_option( self::STATE, $state, false );
		}

		return wp_parse_args( $state, array( 'last_sent' => 0, 'last_id' => 0, 'first_sent' => false ) );
	}

	/**
	 * ID of the newest saved lead.
	 *
	 * @return int
	 */
	private static function newest_id() {
		global $wpdb;

		if ( ! CCF_Leads::ready() ) {
			return 0;
		}

		$table = CCF_Leads::table();

		return (int) $wpdb->get_var( "SELECT MAX(id) FROM {$table}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Send the email when there are new missed leads and it is time.
	 *
	 * @param bool $force Skip the once-a-day limit (for tests).
	 * @return bool Whether an email was sent.
	 */
	public function maybe_send( $force = false ) {
		// Pro's Missed Leads sends its own alerts with the details.
		if ( ! $this->enabled() || class_exists( 'CCFP_Leads' ) || ! CCF_Leads::ready() ) {
			return false;
		}

		$state = $this->state();

		if ( ! $force && time() - (int) $state['last_sent'] < self::GAP_HOURS * HOUR_IN_SECONDS ) {
			return false;
		}

		$new = CCF_Leads::query(
			array(
				'status'   => 'open',
				'min_id'   => (int) $state['last_id'],
				'per_page' => 200,
			)
		);

		if ( empty( $new['rows'] ) ) {
			return false;
		}

		$newest = 0;
		$hot    = 0;

		foreach ( $new['rows'] as $lead ) {
			$newest = max( $newest, (int) $lead->id );
			$hot   += CCF_Leads::is_hot( $lead ) ? 1 : 0;
		}

		$first   = empty( $state['first_sent'] );
		$total   = (int) $new['total'];
		$teasers = CCF_Leads::teasers( self::SHOW, array( 'min_id' => (int) $state['last_id'] ) );
		$site    = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );

		$who = self::who( $teasers, $total );

		if ( '' !== $who ) {
			// 7.23.0: lead with a name, like "Ryan and 2 others tried to reach out".
			$subject = $first
				/* translators: 1: site name, 2: like "Ryan tried to reach out" */
				? sprintf( __( '[%1$s] Your first missed lead: %2$s', 'custom-contact-forms' ), $site, $who )
				/* translators: 1: site name, 2: like "Ryan tried to reach out" */
				: sprintf( __( '[%1$s] %2$s', 'custom-contact-forms' ), $site, $who );

			if ( ! $first && $hot > 0 ) {
				/* translators: %s: number of hot leads */
				$subject .= ' ' . sprintf( __( '(%s hot)', 'custom-contact-forms' ), number_format_i18n( $hot ) );
			}
		} elseif ( $first ) {
			/* translators: %s: site name */
			$subject = sprintf( _n( '[%s] Your first missed lead was saved', '[%s] Your first missed leads were saved', $total, 'custom-contact-forms' ), $site );
		} elseif ( $hot > 0 ) {
			/* translators: 1: site name, 2: number of leads, 3: number of hot leads */
			$subject = sprintf( _n( '[%1$s] %2$s new missed lead (%3$s hot)', '[%1$s] %2$s new missed leads (%3$s hot)', $total, 'custom-contact-forms' ), $site, number_format_i18n( $total ), number_format_i18n( $hot ) );
		} else {
			/* translators: 1: site name, 2: number of leads */
			$subject = sprintf( _n( '[%1$s] %2$s new missed lead', '[%1$s] %2$s new missed leads', $total, 'custom-contact-forms' ), $site, number_format_i18n( $total ) );
		}

		$sent = wp_mail(
			CCF_Email_Summary::factory()->recipient(),
			$subject,
			$this->html( $teasers, $total, $hot, $first ),
			array( 'Content-Type: text/html; charset=UTF-8' )
		);

		if ( $sent ) {
			update_option(
				self::STATE,
				array(
					'last_sent'  => time(),
					'last_id'    => max( $newest, (int) $state['last_id'] ),
					'first_sent' => true,
				),
				false
			);
		}

		return (bool) $sent;
	}

	/**
	 * "Ryan tried to reach out" or "Ryan and 2 others tried to reach out",
	 * from the first named lead (7.23.0). Empty when no lead left a usable
	 * first name.
	 *
	 * @param array $teasers From CCF_Leads::teasers().
	 * @param int   $total   New leads.
	 * @return string
	 */
	public static function who( $teasers, $total ) {
		foreach ( (array) $teasers as $teaser ) {
			if ( ! empty( $teaser['name'] ) ) {
				$others = max( 0, (int) $total - 1 );

				if ( 0 === $others && ! empty( $teaser['headline'] ) ) {
					return $teaser['headline'];
				}

				return 0 === $others
					/* translators: %s: first name */
					? sprintf( __( '%s tried to reach out', 'custom-contact-forms' ), $teaser['name'] )
					/* translators: 1: first name, 2: number of other people */
					: sprintf( _n( '%1$s and %2$s other tried to reach out', '%1$s and %2$s others tried to reach out', $others, 'custom-contact-forms' ), $teaser['name'], number_format_i18n( $others ) );
			}
		}

		return '';
	}

	/**
	 * The email.
	 *
	 * @param array $teasers From CCF_Leads::teasers().
	 * @param int   $total   New leads.
	 * @param int   $hot     Hot leads among them.
	 * @param bool  $first   The one-time first lead email.
	 * @return string
	 */
	public function html( $teasers, $total, $hot, $first ) {
		$accent   = '#2271b1';
		$muted    = '#646970';
		$promo    = function_exists( 'ccf_pro_promo' ) ? ccf_pro_promo() : array();
		$settings = CCF_Leads::settings();
		$expiring = CCF_Leads::expiring_text();
		$campaign = $first ? 'first-lead-email' : 'lead-email';

		if ( $first ) {
			$title = _n( 'Your first missed lead was saved', 'Your first missed leads were saved', $total, 'custom-contact-forms' );
			$intro = _n( 'Someone typed their email or phone number into a form on your site and left without sending it. Custom Contact Forms saved what they typed, so you can still follow up.', 'These people typed their email or phone number into a form on your site and left without sending it. Custom Contact Forms saved what they typed, so you can still follow up.', $total, 'custom-contact-forms' );
		} else {
			$who   = self::who( $teasers, $total );
			$title = '' !== $who
				? $who
				/* translators: %s: number of leads */
				: sprintf( _n( '%s person left a form without sending it', '%s people left a form without sending it', $total, 'custom-contact-forms' ), number_format_i18n( $total ) );
			$intro = $hot > 0
				/* translators: %s: number of hot leads */
				? sprintf( _n( 'They typed an email or phone number first, so they are saved on your site as missed leads. %s is hot: they left both an email and a phone number, or filled in most of the form.', 'They typed an email or phone number first, so they are saved on your site as missed leads. %s are hot: they left both an email and a phone number, or filled in most of the form.', $hot, 'custom-contact-forms' ), number_format_i18n( $hot ) )
				: __( 'They typed an email or phone number first, so they are saved on your site as missed leads.', 'custom-contact-forms' );
		}

		ob_start();
		?>
<!DOCTYPE html>
<html><body style="margin:0;padding:0;background:#f0f0f1;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;color:#1d2327;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f0f0f1;"><tr><td align="center" style="padding:24px 12px;">
<table role="presentation" width="600" cellpadding="0" cellspacing="0" style="width:100%;max-width:600px;background:#ffffff;border-radius:8px;">
	<tr><td style="padding:20px 24px 4px;">
		<div style="font-size:13px;color:<?php echo esc_attr( $muted ); ?>;"><?php echo esc_html( wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) ); ?></div>
		<h1 style="font-size:20px;margin:6px 0 8px;"><?php echo esc_html( $title ); ?></h1>
		<p style="margin:0;font-size:14px;line-height:1.55;color:<?php echo esc_attr( $muted ); ?>;"><?php echo esc_html( $intro ); ?></p>
	</td></tr>

	<tr><td style="padding:8px 24px;">
		<?php foreach ( $teasers as $teaser ) : ?>
			<div style="margin:10px 0;padding:12px 14px;background:#ffffff;border:1px solid <?php echo $teaser['hot'] ? '#f5b971' : '#dcdcde'; ?>;border-radius:6px;">
				<?php if ( $teaser['hot'] ) : ?>
					<span style="display:inline-block;padding:1px 8px;border-radius:999px;background:#fcf0e1;color:#9a3412;font-size:11px;font-weight:600;"><?php esc_html_e( 'Hot', 'custom-contact-forms' ); ?></span>
				<?php endif; ?>
				<strong style="font-size:14px;"><?php echo esc_html( $teaser['headline'] ); ?></strong><br>
				<span style="font-size:12px;color:<?php echo esc_attr( $muted ); ?>;"><?php echo esc_html( $teaser['form'] . ' · ' . $teaser['contact'] ); ?></span><br>
				<?php foreach ( $teaser['chips'] as $chip ) : ?>
					<span style="display:inline-block;margin:4px 4px 0 0;padding:2px 8px;border-radius:999px;background:#f0f0f1;font-size:12px;color:#1d2327;"><?php echo esc_html( $chip['label'] ); ?> <?php if ( '' !== $chip['note'] ) : ?><span style="color:#8a4d00;font-weight:600;"><?php echo esc_html( $chip['note'] ); ?></span><?php else : ?><span style="color:#a7aaad;">&#8226;&#8226;&#8226;&#8226;&#8226;</span><?php endif; ?></span>
				<?php endforeach; ?>
				<?php if ( $teaser['more'] > 0 ) : ?>
					<span style="display:inline-block;margin:4px 4px 0 0;padding:2px 8px;border-radius:999px;background:#f0f0f1;font-size:12px;color:<?php echo esc_attr( $muted ); ?>;">+<?php echo esc_html( number_format_i18n( $teaser['more'] ) ); ?></span>
				<?php endif; ?>
				<br><span style="font-size:12px;color:<?php echo esc_attr( $muted ); ?>;"><?php echo esc_html( $teaser['meta'] ); ?></span>
			</div>
		<?php endforeach; ?>
		<?php if ( $total > count( $teasers ) ) : ?>
			<p style="margin:4px 0 0;font-size:13px;color:<?php echo esc_attr( $muted ); ?>;">
				<?php
				/* translators: %s: number of leads */
				echo esc_html( sprintf( _n( 'And %s more.', 'And %s more.', $total - count( $teasers ), 'custom-contact-forms' ), number_format_i18n( $total - count( $teasers ) ) ) );
				?>
			</p>
		<?php endif; ?>
	</td></tr>

	<tr><td style="padding:8px 24px 4px;">
		<div style="border-left:4px solid <?php echo esc_attr( $accent ); ?>;background:#f0f6fc;border-radius:6px;padding:14px 16px;font-size:14px;line-height:1.55;">
			<?php if ( '' !== $expiring ) : ?>
				<p style="margin:0 0 10px;font-weight:600;color:#7a4b00;"><?php echo esc_html( $expiring ); ?></p>
			<?php endif; ?>
			<strong><?php esc_html_e( 'See who they are with Pro', 'custom-contact-forms' ); ?></strong><br>
			<?php
			/* translators: %d: number of days */
			echo esc_html( sprintf( __( 'Their answers are saved on your site and unlock with Custom Contact Forms Pro: name, email, phone and everything they typed, with a one-click Email button. Pro can also email each person a link to finish their form. Missed leads are kept for %d days.', 'custom-contact-forms' ), (int) $settings['keep_days'] ) );
			?>
			<?php if ( ! empty( $promo['text'] ) ) : ?>
				<p style="margin:10px 0 0;font-weight:600;color:#7a4b00;"><?php echo esc_html( $promo['text'] ); ?></p>
			<?php endif; ?>
			<p style="margin:12px 0 0;">
				<a href="<?php echo esc_url( ccf_pro_url( $campaign, '/pricing/' ) ); ?>" style="display:inline-block;background:<?php echo esc_attr( $accent ); ?>;color:#ffffff;text-decoration:none;padding:10px 16px;border-radius:6px;font-weight:600;"><?php esc_html_e( 'Unlock your missed leads', 'custom-contact-forms' ); ?></a>
			</p>
		</div>
	</td></tr>

	<tr><td style="padding:16px 24px;">
		<a href="<?php echo esc_url( CCF_Leads_Page::url() ); ?>" style="color:<?php echo esc_attr( $accent ); ?>;font-size:14px;"><?php esc_html_e( 'Open Missed Leads in your dashboard', 'custom-contact-forms' ); ?></a>
	</td></tr>

	<tr><td style="padding:0 24px 24px;font-size:12px;color:<?php echo esc_attr( $muted ); ?>;line-height:1.5;">
		<?php esc_html_e( 'Sent by Custom Contact Forms on your site, at most once a day and only when there are new missed leads.', 'custom-contact-forms' ); ?>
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
				'action' => 'ccf_lead_mail_off',
				'token'  => $this->token(),
			),
			admin_url( 'admin-post.php' )
		);
	}

	/**
	 * @return string
	 */
	private function token() {
		return hash_hmac( 'sha256', 'ccf_lead_mail_off|' . CCF_Email_Summary::factory()->recipient(), wp_salt( 'auth' ) );
	}

	/**
	 * Turn the emails off from the link.
	 */
	public function handle_off() {
		$token = isset( $_GET['token'] ) ? sanitize_text_field( wp_unslash( $_GET['token'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		if ( ! hash_equals( $this->token(), $token ) ) {
			wp_die( esc_html__( 'This link is not valid any more. You can turn these emails off under Forms > Settings.', 'custom-contact-forms' ), '', array( 'response' => 403 ) );
		}

		$settings              = CCF_Email_Summary::factory()->settings();
		$settings['lead_mail'] = false;
		update_option( CCF_Email_Summary::OPTION, $settings );

		wp_die(
			esc_html__( 'You will not get missed lead emails any more. You can turn them back on under Forms > Settings.', 'custom-contact-forms' ),
			esc_html__( 'Emails turned off', 'custom-contact-forms' ),
			array( 'response' => 200 )
		);
	}

	/**
	 * @return CCF_Lead_Mail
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
