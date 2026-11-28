<?php
/**
 * Form statistics for the dashboard.
 *
 * Entries come from saved submissions, so they have full history. Views and
 * blocked spam are counted from 7.17.0 onward:
 *
 *  - Views: one count per form per page view, sent by the browser after the
 *    form loads, so page caching does not hide them. Stored as daily totals
 *    on the form. Nothing about the visitor is stored. Views by people who
 *    can edit forms, and by obvious bots, are not counted.
 *  - Spam: daily totals of submissions stopped by the anti-spam checks or
 *    Cloudflare Turnstile.
 *  - Starts (7.22.0): one count when a visitor first types in a form, with
 *    the traffic source (Google, Facebook, direct...) and device type.
 *  - Left without sending (7.22.0): counted when someone who started a form
 *    switches away or closes the page without sending it, with the field
 *    they were on, so the dashboard can show where people stop. Taken back
 *    if they return and carry on. Counts only: no cookies, IDs or anything
 *    the visitor typed. Stored in their own table so counts arriving at the
 *    same moment are never lost.
 *
 * All counts stay in this site's database.
 *
 * @package Custom_Contact_Forms
 * @since   7.17.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CCF_Stats {

	/**
	 * Days of daily totals kept for views and spam.
	 */
	const KEEP_DAYS = 400;

	/**
	 * Post meta key holding a form's daily view totals.
	 */
	const VIEWS_META = 'ccf_views_daily';

	/**
	 * Option holding daily spam totals.
	 */
	const SPAM_OPTION = 'ccf_spam_daily';

	/**
	 * Table (without prefix) holding daily start, source, device and drop-off
	 * counts per form (7.22.0). Each count is one atomic database update, so
	 * events that arrive at the same moment are never lost.
	 */
	const TABLE = 'ccf_form_stats';

	/**
	 * Version of the table layout.
	 */
	const DB_VERSION = '1';

	/**
	 * Most distinct traffic sources kept per form per day; the rest are
	 * grouped as "other".
	 */
	const MAX_SOURCES = 25;

	/**
	 * Register hooks.
	 */
	public function setup() {
		add_action( 'wp_ajax_ccf_form_view', array( $this, 'ajax_record_view' ) );
		add_action( 'wp_ajax_nopriv_ccf_form_view', array( $this, 'ajax_record_view' ) );
		add_action( 'init', array( __CLASS__, 'maybe_create_table' ) );
		add_action( 'wp_ajax_ccf_form_start', array( $this, 'ajax_record_start' ) );
		add_action( 'wp_ajax_nopriv_ccf_form_start', array( $this, 'ajax_record_start' ) );
		add_action( 'wp_ajax_ccf_form_quit', array( $this, 'ajax_record_quit' ) );
		add_action( 'wp_ajax_nopriv_ccf_form_quit', array( $this, 'ajax_record_quit' ) );
		add_action( 'wp_ajax_ccf_form_resume', array( $this, 'ajax_record_resume' ) );
		add_action( 'wp_ajax_nopriv_ccf_form_resume', array( $this, 'ajax_record_resume' ) );
	}

	/**
	 * Today's date in the site's time zone.
	 *
	 * @return string Y-m-d
	 */
	public static function today() {
		return wp_date( 'Y-m-d' );
	}

	/**
	 * Add one to a date-keyed total and drop days older than KEEP_DAYS.
	 *
	 * @param mixed $totals Stored totals.
	 * @return array
	 */
	private static function bump( $totals ) {
		$totals = is_array( $totals ) ? $totals : array();
		$today  = self::today();

		$totals[ $today ] = isset( $totals[ $today ] ) ? (int) $totals[ $today ] + 1 : 1;

		$cutoff = wp_date( 'Y-m-d', time() - self::KEEP_DAYS * DAY_IN_SECONDS );
		foreach ( array_keys( $totals ) as $day ) {
			if ( $day < $cutoff ) {
				unset( $totals[ $day ] );
			}
		}

		return $totals;
	}

	/**
	 * Record a blocked spam submission.
	 */
	public static function record_spam() {
		update_option( self::SPAM_OPTION, self::bump( get_option( self::SPAM_OPTION, array() ) ), false );
	}

	/**
	 * Record one view of a form.
	 *
	 * @param int $form_id Form ID.
	 * @return bool
	 */
	public static function record_view( $form_id ) {
		$form_id = (int) $form_id;

		if ( $form_id <= 0 || 'ccf_form' !== get_post_type( $form_id ) || 'publish' !== get_post_status( $form_id ) ) {
			return false;
		}

		update_post_meta( $form_id, self::VIEWS_META, self::bump( get_post_meta( $form_id, self::VIEWS_META, true ) ) );

		return true;
	}

	/**
	 * Browser request that records a view. Deliberately has no nonce: forms
	 * are often served from page caches, where a nonce would be stale. It
	 * only ever adds one to a counter for a published form.
	 */
	public function ajax_record_view() {
		$form_id = isset( $_POST['form_id'] ) ? absint( $_POST['form_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing

		if ( $this->skip_visitor() ) {
			wp_send_json_success( array( 'counted' => false ) );
		}

		wp_send_json_success( array( 'counted' => self::record_view( $form_id ) ) );
	}

	/**
	 * Requests that should not be counted: people who can edit forms, and
	 * obvious bots.
	 *
	 * @return bool
	 */
	private function skip_visitor() {
		if ( is_user_logged_in() && current_user_can( 'edit_posts' ) ) {
			return true;
		}

		$agent = isset( $_SERVER['HTTP_USER_AGENT'] ) ? strtolower( sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) ) : '';

		return '' === $agent || (bool) preg_match( '/bot|crawl|spider|slurp|preview|headless|lighthouse|pingdom|monitor/', $agent );
	}

	/**
	 * Whether a form exists and is published.
	 *
	 * @param int $form_id Form ID.
	 * @return bool
	 */
	private static function live_form( $form_id ) {
		return $form_id > 0 && 'ccf_form' === get_post_type( $form_id ) && 'publish' === get_post_status( $form_id );
	}

	/**
	 * A readable name for where a visit came from.
	 *
	 * @param string $raw Referring host, "utm:..." or "direct".
	 * @return string
	 */
	public static function source_label( $raw ) {
		$raw = strtolower( trim( (string) $raw ) );

		if ( '' === $raw || 'direct' === $raw ) {
			return 'Direct';
		}

		if ( 0 === strpos( $raw, 'utm:' ) ) {
			$utm = preg_replace( '/[^a-z0-9._ -]/', '', substr( $raw, 4 ) );
			return '' === $utm ? 'Direct' : substr( $utm, 0, 40 );
		}

		$host = preg_replace( '/^www\./', '', preg_replace( '/[^a-z0-9.-]/', '', $raw ) );

		$known = array(
			'/(^|\.)gemini\.google\./'                         => 'Gemini',
			'/(^|\.)google\./'                                  => 'Google',
			'/(^|\.)bing\.com$/'                                => 'Bing',
			'/(^|\.)copilot\.microsoft\.com$/'                 => 'Copilot',
			'/(^|\.)duckduckgo\.com$/'                          => 'DuckDuckGo',
			'/(^|\.)yahoo\./'                                   => 'Yahoo',
			'/(^|\.)(chatgpt\.com|openai\.com)$/'              => 'ChatGPT',
			'/(^|\.)perplexity\.ai$/'                           => 'Perplexity',
			'/(^|\.)claude\.ai$/'                               => 'Claude',
			'/(^|\.)(facebook\.com|fb\.com|fb\.me)$/'          => 'Facebook',
			'/(^|\.)instagram\.com$/'                           => 'Instagram',
			'/(^|\.)(t\.co|twitter\.com|x\.com)$/'             => 'X (Twitter)',
			'/(^|\.)(linkedin\.com|lnkd\.in)$/'                 => 'LinkedIn',
			'/(^|\.)(youtube\.com|youtu\.be)$/'                 => 'YouTube',
			'/(^|\.)reddit\.com$/'                              => 'Reddit',
			'/(^|\.)pinterest\./'                               => 'Pinterest',
			'/(^|\.)tiktok\.com$/'                              => 'TikTok',
		);

		foreach ( $known as $pattern => $label ) {
			if ( preg_match( $pattern, $host ) ) {
				return $label;
			}
		}

		return '' === $host ? 'Direct' : substr( $host, 0, 60 );
	}

	/**
	 * Full table name.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . self::TABLE;
	}

	/**
	 * Create the stats table on new installs and after updating.
	 */
	public static function maybe_create_table() {
		if ( self::DB_VERSION === get_option( 'ccf_stats_db' ) ) {
			return;
		}

		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table   = self::table();
		$charset = $wpdb->get_charset_collate();

		dbDelta(
			"CREATE TABLE {$table} (
				form_id bigint(20) unsigned NOT NULL,
				day date NOT NULL,
				metric varchar(12) NOT NULL,
				dim varchar(80) NOT NULL DEFAULT '',
				count int(10) unsigned NOT NULL DEFAULT 0,
				PRIMARY KEY  (form_id,day,metric,dim),
				KEY day (day)
			) {$charset};"
		);

		update_option( 'ccf_stats_db', self::DB_VERSION, true );
	}

	/**
	 * Add one to a count, atomically.
	 *
	 * @param int    $form_id Form ID.
	 * @param string $metric  start, src, dev, quit or quitf.
	 * @param string $dim     Source, device or field slug.
	 */
	private static function bump_count( $form_id, $metric, $dim = '' ) {
		global $wpdb;

		$table = self::table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$table} (form_id, day, metric, dim, count) VALUES (%d, %s, %s, %s, 1) ON DUPLICATE KEY UPDATE count = count + 1",
				$form_id,
				self::today(),
				$metric,
				$dim
			)
		);
	}

	/**
	 * Take one from a count, atomically, never below zero.
	 *
	 * @param int    $form_id Form ID.
	 * @param string $metric  Metric.
	 * @param string $dim     Dimension.
	 * @return bool Whether a count was taken off.
	 */
	private static function drop_count( $form_id, $metric, $dim = '' ) {
		global $wpdb;

		$table = self::table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return (bool) $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET count = count - 1 WHERE form_id = %d AND day = %s AND metric = %s AND dim = %s AND count > 0",
				$form_id,
				self::today(),
				$metric,
				$dim
			)
		);
	}

	/**
	 * Remove counts older than KEEP_DAYS. Runs now and then while counting.
	 */
	private static function maybe_prune() {
		if ( 1 !== wp_rand( 1, 200 ) ) {
			return;
		}

		global $wpdb;

		$table = self::table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE day < %s", wp_date( 'Y-m-d', time() - self::KEEP_DAYS * DAY_IN_SECONDS ) ) );
	}

	/**
	 * Record that someone started filling in a form.
	 *
	 * @param int    $form_id Form ID.
	 * @param string $source  Raw source from the browser.
	 * @param string $device  mobile, tablet or desktop.
	 * @return bool
	 */
	public static function record_start( $form_id, $source, $device ) {
		global $wpdb;

		$form_id = (int) $form_id;

		if ( ! self::live_form( $form_id ) ) {
			return false;
		}

		self::maybe_create_table();

		$label = self::source_label( $source );
		$table = self::table();

		// Keep the number of different sources per form and day small.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$known = $wpdb->get_col( $wpdb->prepare( "SELECT dim FROM {$table} WHERE form_id = %d AND day = %s AND metric = 'src'", $form_id, self::today() ) );

		if ( ! in_array( $label, $known, true ) && count( $known ) >= self::MAX_SOURCES ) {
			$label = 'other';
		}

		$device = in_array( $device, array( 'mobile', 'tablet', 'desktop' ), true ) ? $device : 'desktop';

		self::bump_count( $form_id, 'start' );
		self::bump_count( $form_id, 'src', $label );
		self::bump_count( $form_id, 'dev', $device );
		self::maybe_prune();

		return true;
	}

	/**
	 * Record that someone left a started form, and the field they were on.
	 *
	 * @param int    $form_id Form ID.
	 * @param string $slug    Field slug.
	 * @return bool
	 */
	public static function record_quit( $form_id, $slug ) {
		$form_id = (int) $form_id;

		if ( ! self::live_form( $form_id ) ) {
			return false;
		}

		self::maybe_create_table();

		$slug = sanitize_key( $slug );

		self::bump_count( $form_id, 'quit' );

		if ( '' !== $slug && isset( self::field_labels( $form_id )[ $slug ] ) ) {
			self::bump_count( $form_id, 'quitf', $slug );
		}

		return true;
	}

	/**
	 * Take back a "left" count when the visitor comes back to the form.
	 *
	 * @param int    $form_id Form ID.
	 * @param string $slug    Field slug sent with the "left" count.
	 * @return bool
	 */
	public static function record_resume( $form_id, $slug ) {
		$form_id = (int) $form_id;

		if ( ! self::live_form( $form_id ) ) {
			return false;
		}

		if ( ! self::drop_count( $form_id, 'quit' ) ) {
			return false;
		}

		$slug = sanitize_key( $slug );

		if ( '' !== $slug ) {
			self::drop_count( $form_id, 'quitf', $slug );
		}

		return true;
	}

	/**
	 * Counts per form for a date range, from the stats table.
	 *
	 * @param string $start Y-m-d.
	 * @param string $end   Y-m-d.
	 * @return array form_id => metric => dim => count, plus a starts-by-day map.
	 */
	private static function counts( $start, $end ) {
		global $wpdb;

		$out = array( 'forms' => array(), 'starts_by_day' => array() );

		if ( self::DB_VERSION !== get_option( 'ccf_stats_db' ) ) {
			return $out;
		}

		$table = self::table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT form_id, day, metric, dim, count FROM {$table} WHERE day >= %s AND day <= %s AND count > 0",
				$start,
				$end
			)
		);

		foreach ( (array) $rows as $row ) {
			$form_id = (int) $row->form_id;
			$count   = (int) $row->count;

			if ( ! isset( $out['forms'][ $form_id ][ $row->metric ][ $row->dim ] ) ) {
				$out['forms'][ $form_id ][ $row->metric ][ $row->dim ] = 0;
			}

			$out['forms'][ $form_id ][ $row->metric ][ $row->dim ] += $count;

			if ( 'start' === $row->metric ) {
				$out['starts_by_day'][ $row->day ] = ( isset( $out['starts_by_day'][ $row->day ] ) ? $out['starts_by_day'][ $row->day ] : 0 ) + $count;
			}
		}

		return $out;
	}

	/**
	 * Field labels of a form, by slug.
	 *
	 * @param int $form_id Form ID.
	 * @return array
	 */
	public static function field_labels( $form_id ) {
		$labels = array();
		$fields = get_post_meta( (int) $form_id, 'ccf_attached_fields', true );

		foreach ( (array) $fields as $field_id ) {
			$field_id = is_array( $field_id ) && isset( $field_id['ID'] ) ? $field_id['ID'] : $field_id;
			$slug     = (string) get_post_meta( (int) $field_id, 'ccf_field_slug', true );

			if ( '' === $slug ) {
				continue;
			}

			$label = (string) get_post_meta( (int) $field_id, 'ccf_field_label', true );
			$labels[ sanitize_key( $slug ) ] = '' !== $label ? $label : $slug;
		}

		return $labels;
	}

	/**
	 * Browser request when someone starts a form. No nonce, like views.
	 */
	public function ajax_record_start() {
		// phpcs:disable WordPress.Security.NonceVerification.Missing
		$form_id = isset( $_POST['form_id'] ) ? absint( $_POST['form_id'] ) : 0;
		$source  = isset( $_POST['source'] ) ? sanitize_text_field( wp_unslash( $_POST['source'] ) ) : '';
		$device  = isset( $_POST['device'] ) ? sanitize_key( wp_unslash( $_POST['device'] ) ) : '';
		// phpcs:enable

		if ( $this->skip_visitor() ) {
			wp_send_json_success( array( 'counted' => false ) );
		}

		wp_send_json_success( array( 'counted' => self::record_start( $form_id, substr( $source, 0, 120 ), $device ) ) );
	}

	/**
	 * Browser request when someone comes back to a form they had left.
	 */
	public function ajax_record_resume() {
		// phpcs:disable WordPress.Security.NonceVerification.Missing
		$form_id = isset( $_POST['form_id'] ) ? absint( $_POST['form_id'] ) : 0;
		$field   = isset( $_POST['field'] ) ? sanitize_key( wp_unslash( $_POST['field'] ) ) : '';
		// phpcs:enable

		if ( $this->skip_visitor() ) {
			wp_send_json_success( array( 'counted' => false ) );
		}

		wp_send_json_success( array( 'counted' => self::record_resume( $form_id, $field ) ) );
	}

	/**
	 * Browser request when someone leaves a started form.
	 */
	public function ajax_record_quit() {
		// phpcs:disable WordPress.Security.NonceVerification.Missing
		$form_id = isset( $_POST['form_id'] ) ? absint( $_POST['form_id'] ) : 0;
		$field   = isset( $_POST['field'] ) ? sanitize_key( wp_unslash( $_POST['field'] ) ) : '';
		// phpcs:enable

		if ( $this->skip_visitor() ) {
			wp_send_json_success( array( 'counted' => false ) );
		}

		wp_send_json_success( array( 'counted' => self::record_quit( $form_id, $field ) ) );
	}

	/**
	 * Every day in a range, inclusive.
	 *
	 * @param string $start Y-m-d.
	 * @param string $end   Y-m-d.
	 * @return array
	 */
	public static function days( $start, $end ) {
		$days    = array();
		$current = new DateTime( $start, wp_timezone() );
		$last    = new DateTime( $end, wp_timezone() );

		while ( $current <= $last && count( $days ) < 400 ) {
			$days[] = $current->format( 'Y-m-d' );
			$current->modify( '+1 day' );
		}

		return $days;
	}

	/**
	 * All published forms.
	 *
	 * @return WP_Post[]
	 */
	public static function forms() {
		return get_posts(
			array(
				'post_type'      => 'ccf_form',
				'post_status'    => 'publish',
				'posts_per_page' => 500,
				'orderby'        => 'title',
				'order'          => 'ASC',
				'no_found_rows'  => true,
			)
		);
	}

	/**
	 * Everything the dashboard shows for a date range.
	 *
	 * @param string $start Y-m-d, inclusive.
	 * @param string $end   Y-m-d, inclusive.
	 * @return array
	 */
	public static function report( $start, $end ) {
		global $wpdb;

		$days  = self::days( $start, $end );
		$zero  = array_fill_keys( $days, 0 );
		$forms = self::forms();

		// Entries per day and per form, in the site's time zone.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT DATE(post_date) AS day, post_parent AS form_id, COUNT(*) AS num
				FROM {$wpdb->posts}
				WHERE post_type = 'ccf_submission'
				AND post_status = 'publish'
				AND post_date >= %s
				AND post_date < %s
				GROUP BY day, form_id",
				$start . ' 00:00:00',
				wp_date( 'Y-m-d', strtotime( $end . ' 12:00:00' ) + DAY_IN_SECONDS ) . ' 00:00:00'
			)
		);

		$entries_by_day  = $zero;
		$entries_by_form = array();
		$counts          = self::counts( $start, $end );
		$starts_by_day   = $zero;
		$total_starts    = 0;
		$total_left      = 0;

		foreach ( $counts['starts_by_day'] as $day => $count ) {
			if ( isset( $starts_by_day[ $day ] ) ) {
				$starts_by_day[ $day ] += $count;
			}
		}

		foreach ( (array) $rows as $row ) {
			if ( isset( $entries_by_day[ $row->day ] ) ) {
				$entries_by_day[ $row->day ] += (int) $row->num;
			}

			$form_id                     = (int) $row->form_id;
			$entries_by_form[ $form_id ] = ( isset( $entries_by_form[ $form_id ] ) ? $entries_by_form[ $form_id ] : 0 ) + (int) $row->num;
		}

		// Latest entry per form, any date.
		$latest = array();
		$rows   = $wpdb->get_results(
			"SELECT post_parent AS form_id, MAX(post_date) AS latest
			FROM {$wpdb->posts}
			WHERE post_type = 'ccf_submission'
			AND post_status = 'publish'
			GROUP BY post_parent"
		);

		foreach ( (array) $rows as $row ) {
			$latest[ (int) $row->form_id ] = $row->latest;
		}

		// Views per day and per form.
		$views_by_day = $zero;
		$table        = array();

		foreach ( $forms as $form ) {
			$daily = get_post_meta( $form->ID, self::VIEWS_META, true );
			$views = 0;

			if ( is_array( $daily ) ) {
				foreach ( $daily as $day => $count ) {
					if ( isset( $views_by_day[ $day ] ) ) {
						$views_by_day[ $day ] += (int) $count;
						$views                += (int) $count;
					}
				}
			}

			$entries = isset( $entries_by_form[ $form->ID ] ) ? $entries_by_form[ $form->ID ] : 0;

			// Starts, sources, devices and drop-off fields (7.22.0).
			$c       = isset( $counts['forms'][ $form->ID ] ) ? $counts['forms'][ $form->ID ] : array();
			$starts  = isset( $c['start'][''] ) ? (int) $c['start'][''] : 0;
			$left    = isset( $c['quit'][''] ) ? (int) $c['quit'][''] : 0;
			$sources = isset( $c['src'] ) ? $c['src'] : array();
			$devices = isset( $c['dev'] ) ? $c['dev'] : array();
			$quits   = isset( $c['quitf'] ) ? $c['quitf'] : array();

			arsort( $sources );
			arsort( $devices );
			arsort( $quits );

			$total_starts += $starts;
			$total_left   += $left;

			$labels   = $quits ? self::field_labels( $form->ID ) : array();
			$quit_out = array();
			foreach ( array_slice( $quits, 0, 5, true ) as $slug => $count ) {
				$quit_out[] = array(
					'label' => isset( $labels[ $slug ] ) ? $labels[ $slug ] : $slug,
					'count' => (int) $count,
				);
			}

			$table[] = array(
				'starts'      => $starts,
				'left'        => $left,
				'sources'     => array_slice( $sources, 0, 8, true ),
				'devices'     => $devices,
				'quit_fields' => $quit_out,
				'id'          => (int) $form->ID,
				'title'       => '' !== $form->post_title ? $form->post_title : __( '(no title)', 'custom-contact-forms' ),
				'edit_url'    => get_edit_post_link( $form->ID, 'raw' ),
				'entries'     => $entries,
				'views'       => $views,
				'conversion'  => $views > 0 ? round( min( 100, $entries / $views * 100 ), 1 ) : null,
				'last_entry'  => isset( $latest[ $form->ID ] ) ? mysql2date( get_option( 'date_format' ), $latest[ $form->ID ] ) : '',
				'last_sort'   => isset( $latest[ $form->ID ] ) ? $latest[ $form->ID ] : '',
			);
		}

		usort(
			$table,
			function ( $a, $b ) {
				if ( $a['entries'] === $b['entries'] ) {
					return strcmp( $b['last_sort'], $a['last_sort'] );
				}
				return $b['entries'] - $a['entries'];
			}
		);

		// Spam per day.
		$spam_daily = get_option( self::SPAM_OPTION, array() );
		$spam       = 0;

		if ( is_array( $spam_daily ) ) {
			foreach ( $spam_daily as $day => $count ) {
				if ( isset( $zero[ $day ] ) ) {
					$spam += (int) $count;
				}
			}
		}

		$total_entries = array_sum( $entries_by_day );
		$total_views   = array_sum( $views_by_day );

		return array(
			'start'   => $start,
			'end'     => $end,
			'days'    => $days,
			'entries' => array_values( $entries_by_day ),
			'views'   => array_values( $views_by_day ),
			'starts'  => array_values( $starts_by_day ),
			'totals'  => array(
				'starts'     => $total_starts,
				'left'       => $total_left,
				'forms'      => count( $forms ),
				'entries'    => $total_entries,
				'views'      => $total_views,
				'conversion' => $total_views > 0 ? round( min( 100, $total_entries / $total_views * 100 ), 1 ) : null,
				'spam'       => $spam,
			),
			'forms'   => $table,
		);
	}

	/**
	 * Return the singleton instance.
	 *
	 * @return CCF_Stats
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
