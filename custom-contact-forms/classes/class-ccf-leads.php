<?php
/**
 * Missed leads: people who type their email or phone number into a form and
 * leave without sending it.
 *
 * Once a visitor has typed a valid email address or phone number, what they
 * have typed so far is saved on this site (contact-style fields only, never
 * passwords, files, signatures or payment fields). If they send the form, the saved copy is
 * deleted because it became a real entry. Saved leads are deleted
 * automatically after a set number of days (30 by default), are included in
 * WordPress's Export and Erase Personal Data tools, and a notice under the
 * form tells visitors. Everything stays in this site's database.
 *
 * The free plugin shows how many are saved. Custom Contact Forms Pro lists
 * them, with an Email button, alerts and CSV export.
 *
 * @package Custom_Contact_Forms
 * @since   7.22.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CCF_Leads {

	const TABLE      = 'ccf_leads';
	const DB_VERSION = '2';
	const OPTION     = 'ccf_leads_settings';
	const CLEANUP    = 'ccf_leads_cleanup';

	/**
	 * Minutes without typing before a started form counts as abandoned.
	 */
	const QUIET_MINUTES = 20;

	/**
	 * Field types that may be saved. Everything else is left out.
	 */
	const SAVE_TYPES = array( 'single-line-text', 'paragraph-text', 'email', 'name', 'phone', 'address', 'website', 'dropdown', 'radio', 'checkboxes', 'date', 'datetime', 'rating', 'slider' );

	/**
	 * Labels that mark a plain text field as a phone number (7.22.1).
	 */
	const PHONE_LABEL = '/\b(phone|telephone|tel|mobile|cell|whatsapp|telefon|telefono|teléfono|téléphone|handy)\b/iu';

	/**
	 * Share of a form's fields filled in that makes a lead "hot" (7.22.1).
	 */
	const HOT_SHARE = 0.75;

	public function setup() {
		add_action( 'init', array( __CLASS__, 'maybe_create_table' ) );
		add_action( 'init', array( $this, 'schedule' ) );
		add_action( self::CLEANUP, array( __CLASS__, 'cleanup' ) );

		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue' ), 20 );
		add_action( 'wp_ajax_ccf_save_lead', array( $this, 'ajax_save' ) );
		add_action( 'wp_ajax_nopriv_ccf_save_lead', array( $this, 'ajax_save' ) );
		add_action( 'ccf_successful_submission', array( $this, 'on_submission' ), 1, 2 );

		add_action( 'admin_init', array( $this, 'register_settings' ), 31 );

		add_filter( 'wp_privacy_personal_data_exporters', array( $this, 'register_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( $this, 'register_eraser' ) );
		add_action( 'admin_init', array( $this, 'privacy_policy_text' ) );
	}

	/* --------------------------------------------------------------------- */
	/* Settings and storage                                                  */
	/* --------------------------------------------------------------------- */

	/**
	 * Settings with defaults. Custom Contact Forms Pro stores its alert and
	 * country settings in the same option.
	 *
	 * @return array
	 */
	public static function settings() {
		$saved = get_option( self::OPTION, array() );

		return wp_parse_args(
			is_array( $saved ) ? $saved : array(),
			array(
				'enabled'     => 1,
				'notice'      => 1,
				'notice_text' => __( 'We save what you type in this form as you go, so we can help if you do not finish.', 'custom-contact-forms' ),
				'keep_days'   => 30,
				'excluded'    => array(),
				'alerts'      => 'daily',
				'alert_email' => '',
				'country'     => 1,
			)
		);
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
	 * Whether the table exists in its current layout.
	 *
	 * @return bool
	 */
	public static function ready() {
		return self::DB_VERSION === get_option( 'ccf_leads_db' );
	}

	/**
	 * Create the table on new installs and after updating.
	 */
	public static function maybe_create_table() {
		if ( self::ready() ) {
			return;
		}

		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table   = self::table();
		$charset = $wpdb->get_charset_collate();

		dbDelta(
			"CREATE TABLE {$table} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				form_id bigint(20) unsigned NOT NULL,
				token char(32) NOT NULL,
				email varchar(190) NOT NULL DEFAULT '',
				name varchar(190) NOT NULL DEFAULT '',
				phone varchar(60) NOT NULL DEFAULT '',
				data longtext NOT NULL,
				raw longtext NULL,
				last_field varchar(190) NOT NULL DEFAULT '',
				page_url varchar(500) NOT NULL DEFAULT '',
				source varchar(80) NOT NULL DEFAULT '',
				device varchar(10) NOT NULL DEFAULT '',
				country char(2) NOT NULL DEFAULT '',
				status varchar(12) NOT NULL DEFAULT 'open',
				notified tinyint(1) NOT NULL DEFAULT 0,
				created datetime NOT NULL,
				updated datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY token (token),
				KEY form_id (form_id),
				KEY email (email),
				KEY status_updated (status,updated)
			) {$charset};"
		);

		// Some databases skip new columns in dbDelta(); add it directly.
		if ( ! self::has_raw( true ) ) {
			$wpdb->query( "ALTER TABLE {$table} ADD COLUMN raw longtext NULL" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange
			self::has_raw( true );
		}

		update_option( 'ccf_leads_db', self::DB_VERSION, true );
	}

	/**
	 * Whether the table has the "raw" column (added in 7.22.1).
	 *
	 * @param bool $refresh Check again.
	 * @return bool
	 */
	public static function has_raw( $refresh = false ) {
		global $wpdb;
		static $has = null;

		if ( null === $has || $refresh ) {
			$table = self::table();
			$cols  = (array) $wpdb->get_col( "SHOW COLUMNS FROM {$table}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$has   = in_array( 'raw', $cols, true );
		}

		return $has;
	}

	/**
	 * Daily cleanup of old leads.
	 */
	public function schedule() {
		if ( ! wp_next_scheduled( self::CLEANUP ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CLEANUP );
		}
	}

	/**
	 * Delete leads older than the keep setting.
	 */
	public static function cleanup() {
		global $wpdb;

		if ( ! self::ready() ) {
			return;
		}

		$settings = self::settings();
		$days     = max( 1, (int) $settings['keep_days'] );
		$table    = self::table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE created < %s", gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ) ) );
	}

	/**
	 * Fields of a form that may be saved, by slug.
	 *
	 * @param int $form_id Form ID.
	 * @return array slug => array( type, label )
	 */
	public static function form_fields( $form_id ) {
		$out    = array();
		$fields = get_post_meta( (int) $form_id, 'ccf_attached_fields', true );

		foreach ( (array) $fields as $field_id ) {
			$field_id = is_array( $field_id ) && isset( $field_id['ID'] ) ? (int) $field_id['ID'] : (int) $field_id;
			$type     = (string) get_post_meta( $field_id, 'ccf_field_type', true );
			$slug     = (string) get_post_meta( $field_id, 'ccf_field_slug', true );

			if ( '' === $slug || ! in_array( $type, self::SAVE_TYPES, true ) ) {
				continue;
			}

			$label        = (string) get_post_meta( $field_id, 'ccf_field_label', true );
			$out[ $slug ] = array(
				'type'  => $type,
				'label' => '' !== $label ? $label : $slug,
			);
		}

		return $out;
	}

	/**
	 * Whether missed leads are saved for a form.
	 *
	 * @param int $form_id Form ID.
	 * @return bool
	 */
	public static function enabled_for( $form_id ) {
		$settings = self::settings();

		if ( ! $settings['enabled'] || in_array( (int) $form_id, array_map( 'intval', (array) $settings['excluded'] ), true ) ) {
			return false;
		}

		return 'ccf_form' === get_post_type( $form_id ) && 'publish' === get_post_status( $form_id );
	}

	/* --------------------------------------------------------------------- */
	/* Saving                                                                */
	/* --------------------------------------------------------------------- */

	/**
	 * Load the saving script wherever forms load.
	 */
	public function enqueue() {
		$settings = self::settings();

		if ( ! $settings['enabled'] || ! wp_script_is( 'ccf-form', 'enqueued' ) ) {
			return;
		}

		wp_enqueue_script( 'ccf-leads', plugins_url( '/assets/js/ccf-leads.js', dirname( __FILE__ ) ), array( 'ccf-form' ), CCF_VERSION, true );

		/**
		 * Filters the missed leads script settings. Custom Contact Forms Pro
		 * adds a per-form line to the notice ("noticeExtra", by form ID) and,
		 * on a "finish your form" link, the saved answers ("resume").
		 *
		 * @since 7.22.1
		 */
		$data = apply_filters(
			'ccf_leads_script_data',
			array(
				'ajaxUrl'     => admin_url( 'admin-ajax.php' ),
				'excluded'    => array_map( 'intval', (array) $settings['excluded'] ),
				'notice'      => $settings['notice'] ? $settings['notice_text'] : '',
				'noticeExtra' => array(),
				'resume'      => null,
				'phoneLabel'  => 'phone|telephone|tel|mobile|cell|whatsapp|telefon|telefono|teléfono|téléphone|handy',
			)
		);

		wp_localize_script( 'ccf-leads', 'ccfLeads', $data );
		wp_add_inline_style( 'ccf-form', '.ccf-lead-notice{font-size:.85em;opacity:.75;margin:.5em 0}' );
	}

	/**
	 * The visitor's IP address, from the connection only. Used for rate
	 * limiting and the country lookup; never stored.
	 *
	 * @return string
	 */
	public static function visitor_ip() {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';

		/**
		 * Filters the visitor IP, for sites behind a proxy that sets a trusted header.
		 *
		 * @since 7.22.0
		 */
		$ip = (string) apply_filters( 'ccf_leads_visitor_ip', $ip );

		return filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : '';
	}

	/**
	 * Two-letter country of the visitor, or empty. Uses Cloudflare's header
	 * when present; Custom Contact Forms Pro adds a database lookup.
	 *
	 * @return string
	 */
	public static function visitor_country() {
		$code = '';

		if ( ! empty( $_SERVER['HTTP_CF_IPCOUNTRY'] ) ) {
			$code = strtoupper( sanitize_text_field( wp_unslash( $_SERVER['HTTP_CF_IPCOUNTRY'] ) ) );

			if ( ! preg_match( '/^[A-Z]{2}$/', $code ) || 'XX' === $code || 'T1' === $code ) {
				$code = '';
			}
		}

		/**
		 * Filters the visitor's two-letter country code.
		 *
		 * @since 7.22.0
		 * @param string $code Code from Cloudflare, or empty.
		 */
		$code = strtoupper( (string) apply_filters( 'ccf_leads_visitor_country', $code ) );

		return preg_match( '/^[A-Z]{2}$/', $code ) ? $code : '';
	}

	/**
	 * Requests from one visitor in the last ten minutes, capped.
	 *
	 * @return bool True when over the limit.
	 */
	private function rate_limited() {
		$key   = 'ccf_lr_' . md5( self::visitor_ip() . wp_salt( 'nonce' ) );
		$count = (int) get_transient( $key );

		if ( $count >= 60 ) {
			return true;
		}

		set_transient( $key, $count + 1, 10 * MINUTE_IN_SECONDS );

		return false;
	}

	/**
	 * Save or update a missed lead. No nonce: forms are often served from
	 * page caches. Only contact-style fields of a published form are kept,
	 * only with a valid email or phone number, and requests are rate limited.
	 */
	public function ajax_save() {
		// phpcs:disable WordPress.Security.NonceVerification.Missing
		$form_id = isset( $_POST['form_id'] ) ? absint( $_POST['form_id'] ) : 0;
		$token   = isset( $_POST['token'] ) ? sanitize_key( wp_unslash( $_POST['token'] ) ) : '';
		$raw     = isset( $_POST['fields'] ) ? (string) wp_unslash( $_POST['fields'] ) : '';
		$last    = isset( $_POST['last'] ) ? sanitize_text_field( wp_unslash( $_POST['last'] ) ) : '';
		$source  = isset( $_POST['source'] ) ? sanitize_text_field( wp_unslash( $_POST['source'] ) ) : '';
		$device  = isset( $_POST['device'] ) ? sanitize_key( wp_unslash( $_POST['device'] ) ) : '';
		$page    = isset( $_POST['page'] ) ? esc_url_raw( wp_unslash( $_POST['page'] ) ) : '';
		// phpcs:enable

		if ( ! preg_match( '/^[a-f0-9]{32}$/', $token ) || strlen( $raw ) > 20000 || ! self::enabled_for( $form_id ) ) {
			wp_send_json_error( null, 400 );
		}

		// People who edit forms are testing, not leads.
		if ( is_user_logged_in() && current_user_can( 'edit_posts' ) && ! apply_filters( 'ccf_leads_save_staff', false ) ) {
			wp_send_json_success( array( 'saved' => false ) );
		}

		if ( $this->rate_limited() ) {
			wp_send_json_error( null, 429 );
		}

		$values = json_decode( $raw, true );

		if ( ! is_array( $values ) ) {
			wp_send_json_error( null, 400 );
		}

		$lead = self::build( $form_id, $values, $last );

		if ( ! $lead ) {
			wp_send_json_success( array( 'saved' => false ) );
		}

		self::store( $form_id, $token, $lead, $source, $device, $page );

		wp_send_json_success( array( 'saved' => true ) );
	}

	/**
	 * Turn posted values into a lead: email, name, phone and labelled data.
	 *
	 * @param int    $form_id Form ID.
	 * @param array  $values  Posted values by input name (slug or slug[part]).
	 * @param string $last    Input name of the field the visitor was on.
	 * @return array|false False without a valid email or phone number.
	 */
	public static function build( $form_id, $values, $last ) {
		$fields = self::form_fields( $form_id );
		$data   = array();
		$email  = '';
		$name   = '';
		$phone  = '';

		$raw = array();

		foreach ( $fields as $slug => $field ) {
			$value = self::value_for( $slug, $values );

			if ( '' === $value ) {
				continue;
			}

			// The values as typed, by input name, so the form can be filled
			// in again from a "finish your form" link (7.22.1).
			foreach ( $values as $key => $typed ) {
				$key = (string) $key;

				if ( $key === $slug || 0 === strpos( $key, $slug . '[' ) ) {
					$raw[ substr( $key, 0, 120 ) ] = is_array( $typed )
						? array_slice( array_map( 'sanitize_textarea_field', array_filter( $typed, 'is_scalar' ) ), 0, 30 )
						: substr( sanitize_textarea_field( (string) $typed ), 0, 1000 );
				}
			}

			if ( 'email' === $field['type'] && '' === $email && is_email( $value ) ) {
				$email = sanitize_email( $value );
			}

			if ( 'name' === $field['type'] && '' === $name ) {
				$name = $value;
			}

			if ( '' === $phone && self::is_phone_field( $field ) && self::valid_phone( $value ) ) {
				$phone = substr( $value, 0, 60 );
			}

			$data[ $field['label'] ] = $value;

			if ( count( $data ) >= 40 ) {
				break;
			}
		}

		if ( '' === $email && '' === $phone ) {
			return false;
		}

		// A name typed into a plain text field labelled "Name".
		if ( '' === $name ) {
			foreach ( $fields as $slug => $field ) {
				if ( 'single-line-text' === $field['type'] && preg_match( '/\bname\b/i', $field['label'] ) && isset( $data[ $field['label'] ] ) ) {
					$name = $data[ $field['label'] ];
					break;
				}
			}
		}

		$last_slug  = preg_replace( '/\[.*$/', '', (string) $last );
		$last_label = isset( $fields[ $last_slug ] ) ? $fields[ $last_slug ]['label'] : '';

		return array(
			'email'      => $email,
			'name'       => substr( $name, 0, 190 ),
			'phone'      => $phone,
			'data'       => $data,
			'raw'        => $raw,
			'last_field' => substr( $last_label, 0, 190 ),
		);
	}

	/**
	 * Whether a field holds a phone number: a Phone field, or a plain text
	 * field labelled like one ("Phone", "Mobile", "Tel"...).
	 *
	 * @param array $field type and label.
	 * @return bool
	 */
	public static function is_phone_field( $field ) {
		if ( 'phone' === $field['type'] ) {
			return true;
		}

		return 'single-line-text' === $field['type'] && (bool) preg_match( self::PHONE_LABEL, (string) $field['label'] );
	}

	/**
	 * A phone number with 7 to 15 digits.
	 *
	 * @param string $value Typed value.
	 * @return bool
	 */
	public static function valid_phone( $value ) {
		$digits = strlen( preg_replace( '/\D+/', '', (string) $value ) );
		return $digits >= 7 && $digits <= 15 && ! preg_match( '/[a-z]{3,}/i', (string) $value );
	}

	/**
	 * Whether a saved lead is "hot": they left both an email and a phone
	 * number, or filled in most of the form (7.22.1).
	 *
	 * @param object $lead Row.
	 * @return bool
	 */
	public static function is_hot( $lead ) {
		if ( '' !== (string) $lead->email && '' !== (string) $lead->phone ) {
			return true;
		}

		$data   = json_decode( (string) $lead->data, true );
		$filled = is_array( $data ) ? count( $data ) : 0;
		$total  = max( $filled, count( self::form_fields( (int) $lead->form_id ) ) );

		return $total >= 3 && $filled / $total >= self::HOT_SHARE;
	}

	/**
	 * What contact details a lead left, in words (no values).
	 *
	 * @param object $lead Row.
	 * @return string
	 */
	public static function contact_text( $lead ) {
		$email = '' !== (string) $lead->email;
		$phone = '' !== (string) $lead->phone;

		if ( $email && $phone ) {
			return __( 'Left an email and phone number', 'custom-contact-forms' );
		}

		return $phone ? __( 'Left a phone number', 'custom-contact-forms' ) : __( 'Left an email address', 'custom-contact-forms' );
	}

	/**
	 * One field's value as plain text. Name parts and checkbox lists are
	 * joined; everything is sanitized and length-limited.
	 *
	 * @param string $slug   Field slug.
	 * @param array  $values Posted values.
	 * @return string
	 */
	private static function value_for( $slug, $values ) {
		$parts = array();

		foreach ( $values as $key => $value ) {
			$key = (string) $key;

			if ( $key !== $slug && 0 !== strpos( $key, $slug . '[' ) ) {
				continue;
			}

			foreach ( (array) $value as $piece ) {
				if ( is_scalar( $piece ) ) {
					$piece = trim( sanitize_textarea_field( (string) $piece ) );

					if ( '' !== $piece ) {
						$parts[] = $piece;
					}
				}
			}
		}

		return substr( implode( ' ', $parts ), 0, 1000 );
	}

	/**
	 * The page address without tracking tags (utm_*, gclid, fbclid...) or a
	 * #fragment, and only when it is on this site.
	 *
	 * @param string $url Address from the browser.
	 * @return string
	 */
	public static function clean_url( $url ) {
		$url  = preg_replace( '/#.*$/', '', (string) $url );
		$home = wp_parse_url( home_url(), PHP_URL_HOST );

		if ( '' === $url || wp_parse_url( $url, PHP_URL_HOST ) !== $home ) {
			return '';
		}

		$query = (string) wp_parse_url( $url, PHP_URL_QUERY );

		if ( '' !== $query ) {
			parse_str( $query, $args );
			$drop = array();

			foreach ( array_keys( $args ) as $key ) {
				if ( preg_match( '/^(utm_|gclid|gbraid|wbraid|fbclid|msclkid|mc_|_ga|_gl|ref$)/i', (string) $key ) ) {
					$drop[] = $key;
				}
			}

			$url = remove_query_arg( $drop, $url );
		}

		return esc_url_raw( $url );
	}

	/**
	 * Insert a new lead or update the one with this token.
	 *
	 * @param int    $form_id Form ID.
	 * @param string $token   Browser token.
	 * @param array  $lead    From build().
	 * @param string $source  Raw traffic source.
	 * @param string $device  mobile, tablet or desktop.
	 * @param string $page    Page address.
	 */
	public static function store( $form_id, $token, $lead, $source, $device, $page ) {
		global $wpdb;

		self::maybe_create_table();

		$table = self::table();
		$now   = current_time( 'mysql', true );

		$row = array(
			'email'      => $lead['email'],
			'name'       => $lead['name'],
			'phone'      => $lead['phone'],
			'data'       => wp_json_encode( $lead['data'] ),
			'last_field' => $lead['last_field'],
			'updated'    => $now,
		);

		if ( self::has_raw() ) {
			$row['raw'] = wp_json_encode( isset( $lead['raw'] ) ? $lead['raw'] : array() );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$existing = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE token = %s", $token ) );

		if ( $existing ) {
			$wpdb->update( $table, $row, array( 'id' => (int) $existing ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			return;
		}

		$settings = self::settings();

		$row['form_id']  = (int) $form_id;
		$row['token']    = $token;
		$row['page_url'] = substr( self::clean_url( $page ), 0, 500 );
		$row['source']   = CCF_Stats::source_label( $source );
		$row['device']   = in_array( $device, array( 'mobile', 'tablet', 'desktop' ), true ) ? $device : '';
		$row['country']  = $settings['country'] ? self::visitor_country() : '';
		$row['status']   = 'open';
		$row['notified'] = 0;
		$row['created']  = $now;

		$wpdb->insert( $table, $row ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * A sent form is a real entry, not a lost lead: delete the lead from this
	 * visit, and any open lead for the same form and email.
	 *
	 * @param int $submission_id Entry ID.
	 * @param int $form_id       Form ID.
	 */
	public function on_submission( $submission_id, $form_id ) {
		global $wpdb;

		if ( ! self::ready() ) {
			return;
		}

		$table = self::table();

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified by the form handler.
		$token = isset( $_POST['ccf_lead_token'] ) ? sanitize_key( wp_unslash( $_POST['ccf_lead_token'] ) ) : '';

		if ( preg_match( '/^[a-f0-9]{32}$/', $token ) ) {
			$wpdb->delete( $table, array( 'token' => $token ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}

		$data = get_post_meta( $submission_id, 'ccf_submission_data', true );

		foreach ( self::form_fields( $form_id ) as $slug => $field ) {
			if ( empty( $data[ $slug ] ) || ! is_string( $data[ $slug ] ) ) {
				continue;
			}

			if ( 'email' === $field['type'] && is_email( $data[ $slug ] ) ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE form_id = %d AND email = %s AND status = 'open'", (int) $form_id, $data[ $slug ] ) );
			} elseif ( self::is_phone_field( $field ) && self::valid_phone( $data[ $slug ] ) ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE form_id = %d AND phone = %s AND status = 'open'", (int) $form_id, substr( $data[ $slug ], 0, 60 ) ) );
			}
		}
	}

	/* --------------------------------------------------------------------- */
	/* Reading                                                               */
	/* --------------------------------------------------------------------- */

	/**
	 * Leads ready to show: open or contacted, and quiet for a while (someone
	 * still typing is not a lost lead yet).
	 *
	 * @param array $args status (open|contacted|all), form_id, page, per_page.
	 * @return array rows and total.
	 */
	public static function query( $args = array() ) {
		global $wpdb;

		$args = wp_parse_args( $args, array( 'status' => 'open', 'form_id' => 0, 'page' => 1, 'per_page' => 50, 'min_id' => 0 ) );

		if ( ! self::ready() ) {
			return array( 'rows' => array(), 'total' => 0 );
		}

		$table = self::table();
		$where = array( 'updated <= %s' );
		$vars  = array( gmdate( 'Y-m-d H:i:s', time() - self::QUIET_MINUTES * MINUTE_IN_SECONDS ) );

		if ( in_array( $args['status'], array( 'open', 'contacted' ), true ) ) {
			$where[] = 'status = %s';
			$vars[]  = $args['status'];
		} else {
			$where[] = "status IN ('open','contacted')";
		}

		if ( $args['form_id'] ) {
			$where[] = 'form_id = %d';
			$vars[]  = (int) $args['form_id'];
		}

		if ( $args['min_id'] ) {
			$where[] = 'id > %d';
			$vars[]  = (int) $args['min_id'];
		}

		$where_sql = implode( ' AND ', $where );
		$per_page  = max( 1, (int) $args['per_page'] );
		$offset    = ( max( 1, (int) $args['page'] ) - 1 ) * $per_page;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE {$where_sql}", $vars ) );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE {$where_sql} ORDER BY updated DESC LIMIT %d OFFSET %d", array_merge( $vars, array( $per_page, $offset ) ) ) );
		// phpcs:enable

		return array( 'rows' => (array) $rows, 'total' => $total );
	}

	/**
	 * Number of saved leads waiting for a follow-up.
	 *
	 * @return int
	 */
	public static function open_count() {
		$result = self::query( array( 'status' => 'open', 'per_page' => 1 ) );
		return (int) $result['total'];
	}

	/**
	 * Open leads that will be deleted within a few days (7.22.1).
	 *
	 * @param int $days Days ahead.
	 * @return int
	 */
	public static function expiring_count( $days = 3 ) {
		global $wpdb;

		if ( ! self::ready() ) {
			return 0;
		}

		$settings = self::settings();
		$keep     = max( 1, (int) $settings['keep_days'] );
		$cutoff   = gmdate( 'Y-m-d H:i:s', time() - max( 0, $keep - (int) $days ) * DAY_IN_SECONDS );
		$quiet    = gmdate( 'Y-m-d H:i:s', time() - self::QUIET_MINUTES * MINUTE_IN_SECONDS );
		$table    = self::table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE status = 'open' AND created <= %s AND updated <= %s", $cutoff, $quiet ) );
	}

	/**
	 * The "will be deleted soon" warning, or empty (7.22.1).
	 *
	 * @return string
	 */
	public static function expiring_text() {
		$count = self::expiring_count( 3 );

		if ( ! $count ) {
			return '';
		}

		/* translators: %s: number of leads */
		return sprintf( _n( '%s missed lead will be deleted in the next 3 days.', '%s missed leads will be deleted in the next 3 days.', $count, 'custom-contact-forms' ), number_format_i18n( $count ) );
	}

	/**
	 * The latest missed leads without anything the visitor typed: how many
	 * fields they filled, which ones (labels only), the form, when, where
	 * from and on what device. Used by the free dashboard and emails.
	 *
	 * @param int   $limit Number of leads.
	 * @param array $args  Extra query() arguments, like min_id.
	 * @return array Each: id, headline, form, fields (labels), more, meta, contact, hot.
	 */
	public static function teasers( $limit = 3, $args = array() ) {
		$result  = self::query( array_merge( (array) $args, array( 'status' => 'open', 'per_page' => max( 1, (int) $limit ) ) ) );
		$devices = array(
			'mobile'  => __( 'Phone', 'custom-contact-forms' ),
			'tablet'  => __( 'Tablet', 'custom-contact-forms' ),
			'desktop' => __( 'Computer', 'custom-contact-forms' ),
		);
		$out     = array();

		foreach ( $result['rows'] as $lead ) {
			$data   = json_decode( (string) $lead->data, true );
			$labels = is_array( $data ) ? array_map( 'strval', array_keys( $data ) ) : array();
			$filled = count( $labels );
			$total  = max( $filled, count( self::form_fields( (int) $lead->form_id ) ) );

			if ( $filled >= $total ) {
				/* translators: %s: number of fields */
				$headline = sprintf( _n( 'Someone filled in %s field and left', 'Someone filled in all %s fields and left', $total, 'custom-contact-forms' ), number_format_i18n( $total ) );
			} else {
				/* translators: 1: fields filled in, 2: fields on the form */
				$headline = sprintf( __( 'Someone filled in %1$s of %2$s fields and left', 'custom-contact-forms' ), number_format_i18n( $filled ), number_format_i18n( $total ) );
			}

			$meta = array();

			if ( '' !== (string) $lead->last_field ) {
				/* translators: %s: field label */
				$meta[] = sprintf( __( 'stopped at %s', 'custom-contact-forms' ), $lead->last_field );
			}

			if ( 'Direct' === (string) $lead->source ) {
				$meta[] = __( 'came straight to the page', 'custom-contact-forms' );
			} elseif ( '' !== (string) $lead->source ) {
				/* translators: %s: where the visitor came from, like Google */
				$meta[] = sprintf( __( 'from %s', 'custom-contact-forms' ), $lead->source );
			}

			if ( isset( $devices[ $lead->device ] ) ) {
				$meta[] = $devices[ $lead->device ];
			}

			/* translators: %s: time, like "2 hours" */
			$meta[] = sprintf( __( '%s ago', 'custom-contact-forms' ), human_time_diff( strtotime( $lead->updated . ' UTC' ) ) );

			$title = get_the_title( (int) $lead->form_id );

			$out[] = array(
				'id'       => (int) $lead->id,
				'hot'      => self::is_hot( $lead ),
				'contact'  => self::contact_text( $lead ),
				'headline' => $headline,
				'form'     => '' !== $title ? $title : __( '(no title)', 'custom-contact-forms' ),
				'fields'   => array_slice( $labels, 0, 6 ),
				'more'     => max( 0, $filled - 6 ),
				'meta'     => implode( ' · ', $meta ),
			);
		}

		return $out;
	}

	/* --------------------------------------------------------------------- */
	/* Settings (Forms > Settings)                                           */
	/* --------------------------------------------------------------------- */

	public function register_settings() {
		register_setting(
			'ccf-settings',
			self::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize_settings' ),
			)
		);

		add_settings_section(
			'ccf-leads',
			esc_html__( 'Missed Leads', 'custom-contact-forms' ),
			array( $this, 'section_description' ),
			'custom-contact-forms'
		);

		add_settings_field( 'ccf-leads-enabled', esc_html__( 'Save missed leads', 'custom-contact-forms' ), array( $this, 'field_enabled' ), 'custom-contact-forms', 'ccf-leads' );
		add_settings_field( 'ccf-leads-notice', esc_html__( 'Notice on forms', 'custom-contact-forms' ), array( $this, 'field_notice' ), 'custom-contact-forms', 'ccf-leads' );
		add_settings_field( 'ccf-leads-keep', esc_html__( 'Delete after', 'custom-contact-forms' ), array( $this, 'field_keep' ), 'custom-contact-forms', 'ccf-leads' );
	}

	/**
	 * Keep settings this screen does not show (Pro's) when saving.
	 *
	 * @param mixed $input Posted values.
	 * @return array
	 */
	public function sanitize_settings( $input ) {
		$current = self::settings();

		if ( ! is_array( $input ) ) {
			return $current;
		}

		$current['enabled']   = empty( $input['enabled'] ) ? 0 : 1;
		$current['notice']    = empty( $input['notice'] ) ? 0 : 1;
		$current['keep_days'] = isset( $input['keep_days'] ) ? max( 1, min( 365, absint( $input['keep_days'] ) ) ) : $current['keep_days'];

		$text = isset( $input['notice_text'] ) ? sanitize_text_field( $input['notice_text'] ) : '';
		if ( '' !== $text ) {
			$current['notice_text'] = $text;
		}

		// Settings Custom Contact Forms Pro saves into the same option.
		if ( isset( $input['alerts'] ) && in_array( $input['alerts'], array( 'instant', 'daily', 'off' ), true ) ) {
			$current['alerts'] = $input['alerts'];
		}

		if ( isset( $input['alert_email'] ) ) {
			$current['alert_email'] = is_email( $input['alert_email'] ) ? sanitize_email( $input['alert_email'] ) : '';
		}

		if ( isset( $input['country'] ) ) {
			$current['country'] = empty( $input['country'] ) ? 0 : 1;
		}

		if ( isset( $input['excluded'] ) ) {
			$current['excluded'] = array_values( array_filter( array_map( 'absint', (array) $input['excluded'] ) ) );
		}

		return $current;
	}

	public function section_description() {
		echo '<p>' . esc_html__( 'When a visitor types their email or phone number into a form and leaves without sending it, what they typed (contact-style fields, dates, ratings and sliders) is saved on your site so you do not lose them. If they send the form later, the saved copy is removed. Passwords, files, signatures and payment details are never saved.', 'custom-contact-forms' ) . '</p>';
	}

	public function field_enabled() {
		$s = self::settings();
		?>
		<input type="hidden" name="<?php echo esc_attr( self::OPTION ); ?>[present]" value="1">
		<label><input type="checkbox" name="<?php echo esc_attr( self::OPTION ); ?>[enabled]" value="1" <?php checked( $s['enabled'] ); ?>> <?php esc_html_e( 'Save people who type their email or phone number and leave without sending', 'custom-contact-forms' ); ?></label>
		<p class="description">
			<?php
			$count = self::open_count();
			if ( $count && ! class_exists( 'CCFP_Leads' ) ) {
				/* translators: %s: number of leads */
				echo esc_html( sprintf( _n( '%s missed lead is saved. Custom Contact Forms Pro shows who they are.', '%s missed leads are saved. Custom Contact Forms Pro shows who they are.', $count, 'custom-contact-forms' ), number_format_i18n( $count ) ) );
			}
			?>
		</p>
		<?php
	}

	public function field_notice() {
		$s = self::settings();
		?>
		<label><input type="checkbox" name="<?php echo esc_attr( self::OPTION ); ?>[notice]" value="1" <?php checked( $s['notice'] ); ?>> <?php esc_html_e( 'Show a short notice under the form', 'custom-contact-forms' ); ?></label>
		<p><input type="text" class="large-text" name="<?php echo esc_attr( self::OPTION ); ?>[notice_text]" value="<?php echo esc_attr( $s['notice_text'] ); ?>"></p>
		<p class="description"><?php esc_html_e( 'Privacy laws in many places, including the EU and UK, expect you to tell visitors before saving what they type. We recommend keeping this on and mentioning it in your privacy policy (Settings > Privacy has suggested text).', 'custom-contact-forms' ); ?></p>
		<?php
	}

	public function field_keep() {
		$s = self::settings();
		?>
		<input type="number" min="1" max="365" class="small-text" name="<?php echo esc_attr( self::OPTION ); ?>[keep_days]" value="<?php echo (int) $s['keep_days']; ?>"> <?php esc_html_e( 'days', 'custom-contact-forms' ); ?>
		<?php
	}

	/* --------------------------------------------------------------------- */
	/* Privacy                                                               */
	/* --------------------------------------------------------------------- */

	/**
	 * Suggested text for the site's privacy policy (Settings > Privacy).
	 */
	public function privacy_policy_text() {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}

		$s = self::settings();

		wp_add_privacy_policy_content(
			'Custom Contact Forms',
			'<p>' . esc_html(
				sprintf(
					/* translators: %d: number of days */
					__( 'When you start filling in a form on this site and type your email address or phone number, what you have typed so far is saved so we can follow up if you do not finish. If you send the form, this saved copy is deleted. Otherwise it is deleted automatically after %d days. We do not save passwords, files, signatures or payment details this way.', 'custom-contact-forms' ),
					(int) $s['keep_days']
				)
			) . '</p>'
		);
	}

	/**
	 * @param array $exporters Exporters.
	 * @return array
	 */
	public function register_exporter( $exporters ) {
		$exporters['ccf-possible-leads'] = array(
			'exporter_friendly_name' => __( 'Custom Contact Forms missed leads', 'custom-contact-forms' ),
			'callback'               => array( __CLASS__, 'export_personal_data' ),
		);
		return $exporters;
	}

	/**
	 * @param array $erasers Erasers.
	 * @return array
	 */
	public function register_eraser( $erasers ) {
		$erasers['ccf-possible-leads'] = array(
			'eraser_friendly_name' => __( 'Custom Contact Forms missed leads', 'custom-contact-forms' ),
			'callback'             => array( __CLASS__, 'erase_personal_data' ),
		);
		return $erasers;
	}

	/**
	 * @param string $email Email address.
	 * @return array
	 */
	public static function export_personal_data( $email ) {
		global $wpdb;

		$items = array();

		if ( self::ready() ) {
			$table = self::table();
			$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE email = %s", $email ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

			foreach ( (array) $rows as $lead ) {
				$data = array(
					array( 'name' => __( 'Form', 'custom-contact-forms' ), 'value' => get_the_title( (int) $lead->form_id ) ),
					array( 'name' => __( 'Started', 'custom-contact-forms' ), 'value' => $lead->created . ' UTC' ),
					array( 'name' => __( 'Country', 'custom-contact-forms' ), 'value' => $lead->country ),
				);

				foreach ( (array) json_decode( (string) $lead->data, true ) as $label => $value ) {
					$data[] = array( 'name' => $label, 'value' => $value );
				}

				$items[] = array(
					'group_id'    => 'ccf-possible-leads',
					'group_label' => __( 'Unsent form entries', 'custom-contact-forms' ),
					'item_id'     => 'ccf-lead-' . (int) $lead->id,
					'data'        => $data,
				);
			}
		}

		return array( 'data' => $items, 'done' => true );
	}

	/**
	 * @param string $email Email address.
	 * @return array
	 */
	public static function erase_personal_data( $email ) {
		global $wpdb;

		$removed = 0;

		if ( self::ready() ) {
			$removed = (int) $wpdb->delete( self::table(), array( 'email' => $email ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}

		return array(
			'items_removed'  => $removed > 0,
			'items_retained' => false,
			'messages'       => array(),
			'done'           => true,
		);
	}

	/**
	 * @return CCF_Leads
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
