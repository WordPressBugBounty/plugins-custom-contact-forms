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
	/**
	 * Bit set in "notified" once a recovery email was sent (Pro, 7.22.1).
	 */
	const RECOVERY_SENT = 2;

	/**
	 * Option logging when leads were recovered (time, form), 7.23.0.
	 */
	const RECOVERED_OPTION = 'ccf_leads_recovered';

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

			// 7.23.0: the options of choice fields, value => label.
			if ( in_array( $type, array( 'dropdown', 'radio', 'checkboxes' ), true ) ) {
				$choices = array();

				foreach ( (array) get_post_meta( $field_id, 'ccf_attached_choices', true ) as $choice_id ) {
					$choice_label = trim( (string) get_post_meta( (int) $choice_id, 'ccf_choice_label', true ) );
					$choice_value = trim( (string) get_post_meta( (int) $choice_id, 'ccf_choice_value', true ) );

					if ( '' !== $choice_label || '' !== $choice_value ) {
						$choices[ '' !== $choice_value ? $choice_value : $choice_label ] = '' !== $choice_label ? $choice_label : $choice_value;
					}
				}

				$out[ $slug ]['choices'] = $choices;
			}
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
		$where = array();
		$vars  = array();

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified by the form handler.
		$token = isset( $_POST['ccf_lead_token'] ) ? sanitize_key( wp_unslash( $_POST['ccf_lead_token'] ) ) : '';

		if ( preg_match( '/^[a-f0-9]{32}$/', $token ) ) {
			$where[] = 'token = %s';
			$vars[]  = $token;
		}

		$data = get_post_meta( $submission_id, 'ccf_submission_data', true );

		foreach ( self::form_fields( $form_id ) as $slug => $field ) {
			if ( empty( $data[ $slug ] ) || ! is_string( $data[ $slug ] ) ) {
				continue;
			}

			if ( 'email' === $field['type'] && is_email( $data[ $slug ] ) ) {
				$where[] = '(form_id = %d AND email = %s)';
				array_push( $vars, (int) $form_id, $data[ $slug ] );
			} elseif ( self::is_phone_field( $field ) && self::valid_phone( $data[ $slug ] ) ) {
				$where[] = '(form_id = %d AND phone = %s)';
				array_push( $vars, (int) $form_id, substr( $data[ $slug ], 0, 60 ) );
			}
		}

		if ( ! $where ) {
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$leads = $wpdb->get_results( $wpdb->prepare( "SELECT id, form_id, status, notified FROM {$table} WHERE status IN ('open','contacted') AND (" . implode( ' OR ', $where ) . ')', $vars ) );

		foreach ( (array) $leads as $lead ) {
			// 7.23.0: a lead someone followed up on (a recovery email was
			// sent, or it was marked as contacted) and who then sent the
			// form is recovered. What they typed is cleared, since the entry
			// now holds it. Leads who came back on their own are deleted.
			if ( ( (int) $lead->notified & self::RECOVERY_SENT ) || 'contacted' === $lead->status ) {
				$wpdb->update( $table, array( 'status' => 'recovered', 'data' => '[]', 'raw' => null, 'updated' => gmdate( 'Y-m-d H:i:s' ) ), array( 'id' => (int) $lead->id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				self::log_recovered( (int) $lead->form_id );
			} else {
				$wpdb->delete( $table, array( 'id' => (int) $lead->id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			}
		}
	}

	/**
	 * Remember that a lead was recovered: just the time and form, nothing
	 * the visitor typed, kept for a year (7.23.0).
	 *
	 * @param int $form_id Form ID.
	 */
	private static function log_recovered( $form_id ) {
		$log    = (array) get_option( self::RECOVERED_OPTION, array() );
		$cutoff = time() - YEAR_IN_SECONDS;
		$log    = array_values(
			array_filter(
				$log,
				function ( $entry ) use ( $cutoff ) {
					return is_array( $entry ) && isset( $entry[0] ) && (int) $entry[0] >= $cutoff;
				}
			)
		);
		$log[]  = array( time(), (int) $form_id );

		update_option( self::RECOVERED_OPTION, array_slice( $log, -1000 ), false );
	}

	/**
	 * Leads recovered in the last few days (7.23.0).
	 *
	 * @param int $days Days to look back.
	 * @return int
	 */
	public static function recovered_count( $days = 30 ) {
		$since = time() - max( 1, (int) $days ) * DAY_IN_SECONDS;
		$count = 0;

		foreach ( (array) get_option( self::RECOVERED_OPTION, array() ) as $entry ) {
			if ( is_array( $entry ) && isset( $entry[0] ) && (int) $entry[0] >= $since ) {
				++$count;
			}
		}

		return $count;
	}

	/**
	 * "N recovered in the last 30 days", or empty when none (7.23.0).
	 *
	 * @return string
	 */
	public static function recovered_text() {
		$count = self::recovered_count( 30 );

		if ( ! $count ) {
			return '';
		}

		/* translators: %s: number of people */
		return sprintf( _n( '%s missed lead came back and sent the form in the last 30 days.', '%s missed leads came back and sent the form in the last 30 days.', $count, 'custom-contact-forms' ), number_format_i18n( $count ) );
	}

	/* --------------------------------------------------------------------- */
	/* Reading                                                               */
	/* --------------------------------------------------------------------- */

	/**
	 * Leads ready to show: open or contacted, and quiet for a while (someone
	 * still typing is not a lost lead yet).
	 *
	 * @param array $args status (open|contacted|recovered|all), form_id, page,
	 *                    per_page, min_id, search (name, email or phone).
	 * @return array rows and total.
	 */
	public static function query( $args = array() ) {
		global $wpdb;

		$args = wp_parse_args( $args, array( 'status' => 'open', 'form_id' => 0, 'page' => 1, 'per_page' => 50, 'min_id' => 0, 'search' => '' ) );

		if ( ! self::ready() ) {
			return array( 'rows' => array(), 'total' => 0 );
		}

		$table = self::table();
		// Someone still typing is not a lost lead yet; recovered ones show at once.
		$where = array( "(status = 'recovered' OR updated <= %s)" );
		$vars  = array( gmdate( 'Y-m-d H:i:s', time() - self::QUIET_MINUTES * MINUTE_IN_SECONDS ) );

		if ( in_array( $args['status'], array( 'open', 'contacted', 'recovered' ), true ) ) {
			$where[] = 'status = %s';
			$vars[]  = $args['status'];
		} else {
			$where[] = "status IN ('open','contacted','recovered')";
		}

		// 7.23.0: search by name, email or phone number.
		$search = trim( (string) $args['search'] );

		if ( '' !== $search ) {
			$like    = '%' . $wpdb->esc_like( substr( $search, 0, 100 ) ) . '%';
			$where[] = '(name LIKE %s OR email LIKE %s OR phone LIKE %s)';
			array_push( $vars, $like, $like, $like );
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
	 * One line about the newest missed lead for the dashboard cards (7.23.0),
	 * like "Latest: Ryan tried to reach out 12 mins ago".
	 *
	 * @return string
	 */
	public static function latest_line() {
		$latest = self::teasers( 1 );

		if ( empty( $latest ) ) {
			return '';
		}

		$lead = self::query( array( 'status' => 'open', 'per_page' => 1 ) );
		$when = ! empty( $lead['rows'] ) ? strtotime( $lead['rows'][0]->updated . ' UTC' ) : 0;

		return $when
			/* translators: 1: like "Ryan tried to reach out", 2: time, like "12 mins" */
			? sprintf( __( 'Latest: %1$s %2$s ago', 'custom-contact-forms' ), $latest[0]['headline'], human_time_diff( $when ) )
			/* translators: %s: like "Ryan tried to reach out" */
			: sprintf( __( 'Latest: %s', 'custom-contact-forms' ), $latest[0]['headline'] );
	}

	/**
	 * A visitor's first name, safe to show in the free plugin's teasers and
	 * emails (7.23.0): the first word of the name they typed, letters only,
	 * at most 24 characters. Anything that looks like a link, an email
	 * address, numbers or code returns empty, so it falls back to "Someone".
	 *
	 * @param string $name Name as typed.
	 * @return string
	 */
	public static function first_name( $name ) {
		$name = trim( wp_strip_all_tags( (string) $name ) );

		if ( '' === $name || preg_match( '#[@/:\\\\<>{}\[\]=_|~^$%*+\d]|www\.|https?#iu', $name ) ) {
			return '';
		}

		$parts = preg_split( '/[\s,]+/u', $name, -1, PREG_SPLIT_NO_EMPTY );

		// Skip a title like "Dr." or "Mrs" when a name follows it.
		if ( count( $parts ) > 1 && preg_match( '/^(mr|mrs|ms|miss|mx|dr|prof|sir|rev)\.?$/i', $parts[0] ) ) {
			array_shift( $parts );
		}

		$first = trim( (string) $parts[0], " .;'-" );

		if ( '' === $first || ! preg_match( "/^\\p{L}[\\p{L}'\\-]{0,23}$/u", $first ) ) {
			return '';
		}

		// Tidy ALL CAPS or all lower case; keep names like McKenzie as typed.
		if ( function_exists( 'mb_convert_case' ) && ( mb_strtolower( $first ) === $first || mb_strtoupper( $first ) === $first ) ) {
			$first = mb_convert_case( mb_strtolower( $first ), MB_CASE_TITLE );
		}

		return $first;
	}

	/**
	 * A fact about an answer without the answer itself (7.23.0): how many
	 * words were written, or that an option, date or rating was picked.
	 * Empty for short answers like a name or an email address.
	 *
	 * @param string $type  Field type.
	 * @param string $label Field label.
	 * @param mixed  $value Saved answer.
	 * @return string
	 */
	public static function answer_note( $type, $label, $value, $choices = array() ) {
		switch ( $type ) {
			case 'dropdown':
			case 'radio':
				$picked = self::picked_option( $value, $choices );

				return '' !== $picked
					/* translators: %s: the option the visitor picked */
					? sprintf( __( 'picked "%s"', 'custom-contact-forms' ), $picked )
					: __( 'picked an option', 'custom-contact-forms' );
			case 'checkboxes':
				return __( 'ticked options', 'custom-contact-forms' );
			case 'date':
			case 'datetime':
				return __( 'picked a date', 'custom-contact-forms' );
			case 'rating':
				return __( 'gave a rating', 'custom-contact-forms' );
			case 'slider':
				return __( 'set a value', 'custom-contact-forms' );
			case 'paragraph-text':
			case 'single-line-text':
				if ( 'single-line-text' === $type && ( preg_match( '/\bname\b/i', $label ) || preg_match( self::PHONE_LABEL, $label ) ) ) {
					return '';
				}

				$words = count( preg_split( '/\s+/u', trim( (string) $value ), -1, PREG_SPLIT_NO_EMPTY ) );

				if ( 'paragraph-text' === $type ? $words > 0 : $words >= 4 ) {
					/* translators: %s: number of words */
					return sprintf( _n( 'wrote %s word', 'wrote %s words', $words, 'custom-contact-forms' ), number_format_i18n( $words ) );
				}

				return '';
		}

		return '';
	}

	/**
	 * The label of the option a visitor picked, only when it is one of the
	 * field's own options (so it is never something they typed), 7.23.0.
	 *
	 * @param mixed $value   Saved answer.
	 * @param array $choices Field options, value => label.
	 * @return string Empty when unknown or too long.
	 */
	public static function picked_option( $value, $choices ) {
		$value = trim( (string) ( is_array( $value ) ? reset( $value ) : $value ) );

		if ( '' === $value || empty( $choices ) ) {
			return '';
		}

		if ( isset( $choices[ $value ] ) ) {
			$label = $choices[ $value ];
		} elseif ( in_array( $value, $choices, true ) ) {
			$label = $value;
		} else {
			return '';
		}

		$label = trim( wp_strip_all_tags( (string) $label ) );

		return mb_strlen( $label ) <= 40 ? $label : '';
	}

	/**
	 * What the visitor wanted to ask about (7.23.0): the option they picked in
	 * a dropdown or radio field whose label asks what they need, like
	 * "What can we help with?" or "Service". Fields such as "How did you hear
	 * about us?" are skipped.
	 *
	 * @param array $data   Saved answers, label => value.
	 * @param array $fields From form_fields().
	 * @return string Empty when there is none.
	 */
	public static function topic( $data, $fields ) {
		$asks = '/servic|help|interest|inquir|enquir|topic|reason|regarding|subject|need|looking|treatment|procedure|project|category|department|appointment|request|about|type of|what (do|can|would)/i';
		$skip = '/hear|found|find us|refer|source|how did|attend|budget|time|date|day|contact (method|by|me)|prefer|best way|country|state|gender|age|title|salutation|yes|agree|consent/i';

		/**
		 * Change which field labels count as "what they asked about".
		 *
		 * @param array $patterns asks and skip regular expressions.
		 */
		$patterns = apply_filters( 'ccf_leads_topic_patterns', array( 'asks' => $asks, 'skip' => $skip ) );

		foreach ( $fields as $field ) {
			if ( ! in_array( $field['type'], array( 'dropdown', 'radio' ), true ) || ! isset( $data[ $field['label'] ] ) ) {
				continue;
			}

			if ( ! preg_match( $patterns['asks'], $field['label'] ) || preg_match( $patterns['skip'], $field['label'] ) ) {
				continue;
			}

			$picked = self::picked_option( $data[ $field['label'] ], isset( $field['choices'] ) ? $field['choices'] : array() );

			if ( '' !== $picked ) {
				return $picked;
			}
		}

		return '';
	}

	/**
	 * The latest missed leads without anything the visitor typed: how many
	 * fields they filled, which ones (labels only), the form, when, where
	 * from and on what device. Used by the free dashboard and emails.
	 *
	 * @param int   $limit Number of leads.
	 * @param array $args  Extra query() arguments, like min_id.
	 * @return array Each: id, name (first name or empty), headline, form, fields
	 *               (labels), chips (label and note), more, meta, contact, hot.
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
			$data   = is_array( $data ) ? $data : array();
			$labels = array_map( 'strval', array_keys( $data ) );
			$fields = self::form_fields( (int) $lead->form_id );
			$filled = count( $labels );
			$total  = max( $filled, count( $fields ) );
			$first  = self::first_name( (string) $lead->name );

			// 7.23.0: the person's first name (or "Someone") as the headline,
			// with what they wanted to ask about when they picked it.
			$topic = self::topic( $data, $fields );

			if ( '' !== $topic ) {
				$headline = '' !== $first
					/* translators: 1: the visitor's first name, 2: the option they picked, like Teeth cleaning */
					? sprintf( __( '%1$s wanted to ask about %2$s', 'custom-contact-forms' ), $first, $topic )
					/* translators: %s: the option they picked, like Teeth cleaning */
					: sprintf( __( 'Someone wanted to ask about %s', 'custom-contact-forms' ), $topic );
			} else {
				$headline = '' !== $first
					/* translators: %s: the visitor's first name */
					? sprintf( __( '%s tried to reach out', 'custom-contact-forms' ), $first )
					: __( 'Someone tried to reach out', 'custom-contact-forms' );
			}

			if ( $filled >= $total ) {
				/* translators: %s: number of fields */
				$filled_text = sprintf( _n( 'Filled in %s field', 'Filled in all %s fields', $total, 'custom-contact-forms' ), number_format_i18n( $total ) );
			} else {
				/* translators: 1: fields filled in, 2: fields on the form */
				$filled_text = sprintf( __( 'Filled in %1$s of %2$s fields', 'custom-contact-forms' ), number_format_i18n( $filled ), number_format_i18n( $total ) );
			}

			// Facts about each answer, never the answer itself.
			$types   = array();
			$options = array();

			foreach ( $fields as $field ) {
				$types[ $field['label'] ]   = $field['type'];
				$options[ $field['label'] ] = isset( $field['choices'] ) ? $field['choices'] : array();
			}

			$chips = array();

			foreach ( array_slice( $labels, 0, 6 ) as $label ) {
				$chips[] = array(
					'label' => $label,
					'note'  => self::answer_note( isset( $types[ $label ] ) ? $types[ $label ] : '', $label, $data[ $label ], isset( $options[ $label ] ) ? $options[ $label ] : array() ),
				);
			}

			$meta = array( $filled_text );

			$started = strtotime( $lead->created . ' UTC' );
			$typed   = strtotime( $lead->updated . ' UTC' );

			if ( $started && $typed && $typed - $started >= MINUTE_IN_SECONDS ) {
				/* translators: %s: time, like "3 mins" */
				$meta[] = sprintf( __( 'on the form for %s', 'custom-contact-forms' ), human_time_diff( $started, $typed ) );
			}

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
			$meta[] = sprintf( __( '%s ago', 'custom-contact-forms' ), human_time_diff( $typed ? $typed : time() ) );

			$title = get_the_title( (int) $lead->form_id );

			$out[] = array(
				'id'       => (int) $lead->id,
				'hot'      => self::is_hot( $lead ),
				'name'     => $first,
				'topic'    => $topic,
				'contact'  => self::contact_text( $lead ),
				'headline' => $headline,
				'form'     => '' !== $title ? $title : __( '(no title)', 'custom-contact-forms' ),
				'fields'   => array_slice( $labels, 0, 6 ),
				'chips'    => $chips,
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
			$emails = array();
			foreach ( preg_split( '/[\s,;]+/', (string) $input['alert_email'], -1, PREG_SPLIT_NO_EMPTY ) as $email ) {
				if ( is_email( $email ) ) {
					$emails[] = sanitize_email( $email );
				}
			}
			$current['alert_email'] = implode( ', ', array_slice( array_unique( $emails ), 0, 5 ) );
		}

		if ( isset( $input['country'] ) ) {
			$current['country'] = empty( $input['country'] ) ? 0 : 1;
		}

		if ( isset( $input['recovery_subject'] ) ) {
			$current['recovery_subject'] = sanitize_text_field( $input['recovery_subject'] );
		}

		if ( isset( $input['recovery_message'] ) ) {
			$current['recovery_message'] = sanitize_textarea_field( $input['recovery_message'] );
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
