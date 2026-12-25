<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CCF_Form_Handler {

	/**
	 * Contains sanitizer and validator callbacks for each field type
	 *
	 * @var array
	 * @since 6.0
	 */
	public $field_callbacks;

	/**
	 * Cache errors for each form based on field
	 *
	 * @var array
	 * @since 6.0
	 */
	public $errors_by_form = array();

	/**
	 * Setup callbacks
	 *
	 * @since 6.0
	 */
	public function __construct() {
		$this->field_callbacks = apply_filters( 'ccf_field_callbacks', array(
			'single-line-text' => array(
				'sanitizer' => 'sanitize_text_field',
				'validator' => array( $this, 'not_empty' ),
			),
			'recaptcha' => array(
				'validator' => array( $this, 'valid_recaptcha' ),
			),
			'simple-captcha' => array(
				'validator' => array( $this, 'valid_simple_captcha' ),
			),
			'paragraph-text' => array(
				'sanitizer' => 'sanitize_text_field',
				'validator' => array( $this, 'not_empty' ),
			),
			'hidden' => array(
				'sanitizer' => 'sanitize_text_field',
			),
			'email' => array(
				'sanitizer' => 'sanitize_email',
				'validator' => array( $this, 'is_email' ),
			),
			'phone' => array(
				'sanitizer' => 'sanitize_text_field',
				'validator' => array( $this, 'is_phone' ),
			),
			'website' => array(
				'sanitizer' => 'esc_url_raw',
				'validator' => array( $this, 'is_website' ),
			),
			'name' => array(
				'sanitizer' => 'sanitize_text_field',
				'validator' => array( $this, 'is_name' ),
			),
			'address' => array(
				'sanitizer' => 'sanitize_text_field',
				'validator' => array( $this, 'is_address' ),
			),
			'file' => array(
				'sanitizer' => array( $this, 'handle_file' ),
				'validator' => array( $this, 'is_file' ),
			),
			'date' => array(
				'sanitizer' => 'sanitize_text_field',
				'validator' => array( $this, 'is_date' ),
			),
			'dropdown' => array(
				'sanitizer' => 'sanitize_text_field',
				'validator' => array( $this, 'not_empty_choiceable' ),
			),
			'checkboxes' => array(
				'sanitizer' => 'sanitize_text_field',
				'validator' => array( $this, 'not_empty_choiceable' ),
			),
			'radio' => array(
				'sanitizer' => 'sanitize_text_field',
				'validator' => array( $this, 'not_empty_choiceable' ),
			),
			'signature' => array(
				'sanitizer' => array( 'CCF_Signature_Field', 'sanitize' ),
				'validator' => array( 'CCF_Signature_Field', 'validate' ),
			),
		) );
	}

	/**
	 * Upload file and return relevant attachment info
	 *
	 * @param string $value
	 * @param int    $field_id
	 * @since 6.4
	 * @return array|int
	 */
	public function handle_file( $value, $field_id ) {
		require_once( trailingslashit( ABSPATH ) . 'wp-admin/includes/file.php' );
		require_once( trailingslashit( ABSPATH ) . 'wp-admin/includes/image.php' );
		require_once( trailingslashit( ABSPATH ) . 'wp-admin/includes/media.php' );

		$slug = get_post_meta( $field_id, 'ccf_field_slug', true );

		// Kept out of the public media library (7.23.1).
		CCF_Private_Files::factory()->begin( $field_id );
		$file_id = media_handle_upload( 'ccf_field_' . sanitize_key( $slug ), 0 );
		CCF_Private_Files::factory()->end();

		if ( is_wp_error( $file_id ) ) {
			return 0;
		}

		$url = wp_get_attachment_url( $file_id );

		return array(
			'id' => $file_id,
			'url' => $url,
			'file_name' => wp_basename( (string) get_attached_file( $file_id ) ),
		);
	}

	/**
	 * Validate a file upload.
	 *
	 * @param mixed $value
	 * @param int   $field_id
	 * @param bool  $required
	 * @since 6.4
	 * @return array|bool
	 */
	public function is_file( $value, $field_id, $required ) {
		$slug = get_post_meta( $field_id, 'ccf_field_slug', true );
		$file_key = 'ccf_field_' . $slug;
		$errors = array();

		if ( $required ) {
			if ( empty( $_FILES[ $file_key ] ) || 4 === (int) $_FILES[ $file_key ]['error'] ) {
				return array( 'required' => esc_html__( 'This field is required.', 'custom-contact-forms' ) );
			}
		} else {
			if ( ! empty( $_FILES[ $file_key ] ) && 4 === (int) $_FILES[ $file_key ]['error'] ) {
				return true;
			}
		}

		if ( empty( $_FILES[ $file_key ] ) ) {
			return true;
		}

		$max_file_size = get_post_meta( $field_id, 'ccf_field_maxFileSize', true );

		if ( ! empty( $max_file_size ) && isset( $_FILES[ $file_key ]['size'] ) ) {
			if ( $_FILES[ $file_key ]['size'] > ( (int) $max_file_size * 1000 * 1000 ) || 1 === (int) $_FILES[ $file_key ]['error'] ) {
				/* translators: %d: maximum file size in MB */
				$errors['file_size'] = sprintf( esc_html__( 'This file is too big (%d MB max)', 'custom-contact-forms' ), (int) $max_file_size );
			}
		}

		if ( ! empty( $_FILES[ $file_key ]['error'] ) || empty( $_FILES[ $file_key ]['size'] ) ) {
			return array( 'file_upload' => esc_html__( 'An upload error occurred.', 'custom-contact-forms' ) );
		}

		$extension = strtolower( pathinfo( sanitize_file_name( $_FILES[ $file_key ]['name'] ), PATHINFO_EXTENSION ) );

		$valid_extensions = get_post_meta( $field_id, 'ccf_field_fileExtensions', true );

		if ( ! empty( $valid_extensions ) ) {
			$valid_extensions = strtolower( str_replace( ';', ',', $valid_extensions ) );
			$valid_extensions = explode( ',', $valid_extensions );

			foreach ( $valid_extensions as $key => $ext ) {
				$ext = trim( $ext );

				if ( empty( $ext ) ) {
					unset( $valid_extensions[ $key ] );
				} else {
					$valid_extensions[ $key ] = $ext;
				}
			}

			if ( ! empty( $valid_extensions ) && ! in_array( $extension, $valid_extensions, true ) ) {
				$errors['file_extension'] = esc_html__( 'File contains an invalid extension.', 'custom-contact-forms' );
			}
		}

		if ( ! empty( $errors ) ) {
			return $errors;
		}

		return true;
	}

	/**
	 * Get errors for a form. Optional slug allows you to get errors from a specific field within a form
	 *
	 * @param int    $form_id
	 * @param string $slug
	 * @since 6.0
	 * @return array|bool
	 */
	public function get_errors( $form_id, $slug = null ) {
		if ( ! empty( $this->errors_by_form[ $form_id ] ) && is_array( $this->errors_by_form[ $form_id ] ) ) {
			if ( ! empty( $slug ) ) {
				if ( ! empty( $this->errors_by_form[ $form_id ][ $slug ] ) ) {
					return $this->errors_by_form[ $form_id ][ $slug ];
				}
			} else {
				return $this->errors_by_form[ $form_id ];
			}
		}

		return false;
	}

	/**
	 * Simple callback to determine if a field is empty.
	 *
	 * @param mixed $value
	 * @param int   $field_id
	 * @param bool  $required
	 * @since 6.0
	 * @return array|bool
	 */
	public function not_empty( $value, $field_id, $required ) {
		if ( $required && empty( $value ) ) {
			return array( 'required' => esc_html__( 'This field is required.', 'custom-contact-forms' ) );
		}

		return true;
	}

	/**
	 * Simple callback to determine if a choiceable is "empty"
	 *
	 * @param mixed $value
	 * @param int   $field_id
	 * @param bool  $required
	 * @since 6.4
	 * @return array|bool
	 */
	public function not_empty_choiceable( $value, $field_id, $required ) {
		$error = false;

		if ( $required ) {
			if ( ! is_array( $value ) ) {
				if ( empty( $value ) && $value !== '0' ) {
					$error = true;
				}
			} else {
				$error = true;

				if ( ! empty( $value ) ) {
					foreach ( $value as $something ) {
						if ( ! empty( $something ) ) {
							$error = false;
						}
					}
				}
			}
		}

		if ( $error ) {
			return array( 'required' => esc_html__( 'This field is required.', 'custom-contact-forms' ) );
		}

		return true;
	}

	/**
	 * Check if reCAPTCHA response is valid
	 *
	 * @param string  $value
	 * @param int     $field_id
	 * @param boolean $required
	 * @since 6.0
	 * @return array|bool
	 */
	public function valid_recaptcha( $value, $field_id, $required ) {
		$secret = get_post_meta( $field_id, 'ccf_field_secretKey', true );

		$response = wp_remote_post( 'https://www.google.com/recaptcha/api/siteverify', array(
			'body' => array(
				'secret'   => $secret,
				'response' => $value,
			),
		) );

		$data = wp_remote_retrieve_body( $response );

		$data = json_decode( $data );

		if ( empty( $data->success ) ) {
			return array( 'recaptcha' => esc_html__( 'Your reCAPTCHA response was incorrect.', 'custom-contact-forms' ) );
		}

		return true;
	}

	/**
	 * Check if simple captcha response is valid
	 *
	 * @since  7.7
	 * @param  string  $value
	 * @param  int     $field_id
	 * @param  boolean $required
	 * @return boolean|array
	 */
	public function valid_simple_captcha( $value, $field_id, $required ) {
		$slug = get_post_meta( $field_id, 'ccf_field_slug', true );

		self::maybe_start_session();

		$session_key = 'ccf_simple_captcha_' . $slug;
		$session_code = '';
		if ( PHP_SESSION_ACTIVE === session_status() && isset( $_SESSION[ $session_key ]['code'] ) ) {
			$session_code = sanitize_text_field( $_SESSION[ $session_key ]['code'] );
		}

		if ( empty( $value ) || empty( $session_code ) || strtolower( $session_code ) !== strtolower( trim( $value ) ) ) {
			return array( 'simple-captcha' => esc_html__( 'Your CAPTCHA response was incorrect.', 'custom-contact-forms' ) );
		}

		return true;
	}

	/**
	 * Simple callback to determine if a phone number is valid
	 *
	 * @param mixed $value
	 * @param int   $field_id
	 * @param bool  $required
	 * @since 6.0
	 * @return array|bool
	 */
	public function is_phone( $value, $field_id, $required ) {
		$errors = array();

		if ( $required && empty( $value ) ) {
			$errors['required'] = esc_html__( 'This field is required', 'custom-contact-forms' );
			return $errors;
		}

		if ( ! empty( $value ) && strlen( $value ) < 7 ) {
			$errors['digits'] = esc_html__( 'This phone number is too short', 'custom-contact-forms' );
		}

		// FIX: was wrapping meta key in esc_html__() translation call
		$format = get_post_meta( $field_id, 'ccf_field_phoneFormat', true );

		if ( ! empty( $value ) && preg_match( '#[^0-9+.)(\- ]#', $value ) ) {
			$errors['chars'] = esc_html__( 'This phone number contains invalid characters.', 'custom-contact-forms' );
		}

		if ( ! empty( $value ) && $format === 'us' ) {
			$stripped_number = preg_replace( '#[^0-9]#', '', $value );
			if ( strlen( $stripped_number ) !== 10 ) {
				$errors['digits'] = esc_html__( 'This phone number is not 10 digits.', 'custom-contact-forms' );
			}
		}

		if ( ! empty( $errors ) ) {
			return $errors;
		}

		return true;
	}

	/**
	 * Simple callback to determine if an address is valid
	 *
	 * @param mixed $value
	 * @param int   $field_id
	 * @param bool  $required
	 * @since 6.0
	 * @return array|bool
	 */
	public function is_address( $value, $field_id, $required ) {
		$errors = array();

		if ( ! is_array( $value ) ) {
			if ( $required ) {
				return array( 'required' => esc_html__( 'This field is required.', 'custom-contact-forms' ) );
			}
			return true;
		}

		$address_type = get_post_meta( $field_id, 'ccf_field_addressType', true );

		if ( $required && empty( $value['street'] ) ) {
			$errors['street_required'] = esc_html__( 'This field is required.', 'custom-contact-forms' );
		}

		if ( $required && empty( $value['city'] ) ) {
			$errors['city_required'] = esc_html__( 'This field is required.', 'custom-contact-forms' );
		}

		if ( $required && empty( $value['state'] ) ) {
			$errors['state_required'] = esc_html__( 'This field is required.', 'custom-contact-forms' );
		}

		if ( $required && empty( $value['zipcode'] ) ) {
			$errors['zipcode_required'] = esc_html__( 'This field is required.', 'custom-contact-forms' );
		}

		if ( 'international' === $address_type ) {
			if ( $required && empty( $value['country'] ) ) {
				$errors['country_required'] = esc_html__( 'This field is required.', 'custom-contact-forms' );
			}
		}

		if ( ! empty( $errors ) ) {
			return $errors;
		}

		return true;
	}

	/**
	 * Simple callback to determine if an email is valid
	 *
	 * @param mixed $value
	 * @param int   $field_id
	 * @param bool  $required
	 * @since 6.0
	 * @return array|bool
	 */
	public function is_email( $value, $field_id, $required ) {
		$errors = array();

		if ( is_array( $value ) ) {
			if ( $required && empty( $value['email'] ) ) {
				$errors['email_required'] = esc_html__( 'This field is required.', 'custom-contact-forms' );
			} else {
				if ( ! empty( $value['email'] ) && ! is_email( $value['email'] ) ) {
					$errors['email'] = esc_html__( 'This is not a valid email', 'custom-contact-forms' );
				}
			}

			if ( $required && empty( $value['confirm'] ) ) {
				$errors['confirm_required'] = esc_html__( 'This field is required.', 'custom-contact-forms' );
			} else {
				$confirm = isset( $value['confirm'] ) ? $value['confirm'] : '';
				$email_val = isset( $value['email'] ) ? $value['email'] : '';
				if ( $email_val !== $confirm ) {
					$errors['match'] = esc_html__( 'Emails do not match.', 'custom-contact-forms' );
				}
			}
		} else {
			if ( $required && empty( $value ) ) {
				$errors['email_required'] = esc_html__( 'This field is required.', 'custom-contact-forms' );
			} else {
				if ( ! empty( $value ) && ! is_email( $value ) ) {
					$errors['email'] = esc_html__( 'This is not a valid email', 'custom-contact-forms' );
				}
			}
		}

		if ( ! empty( $errors ) ) {
			return $errors;
		}

		return true;
	}

	/**
	 * Simple callback to determine if a name is valid
	 *
	 * @param mixed $value
	 * @param int   $field_id
	 * @param bool  $required
	 * @since 6.0
	 * @return array|bool
	 */
	public function is_name( $value, $field_id, $required ) {
		$errors = array();

		if ( ! is_array( $value ) ) {
			if ( $required ) {
				return array( 'required' => esc_html__( 'This field is required.', 'custom-contact-forms' ) );
			}
			return true;
		}

		if ( $required && empty( $value['first'] ) ) {
			$errors['first_required'] = esc_html__( 'First name is required.', 'custom-contact-forms' );
		}

		if ( $required && empty( $value['last'] ) ) {
			$errors['last_required'] = esc_html__( 'Last name is required.', 'custom-contact-forms' );
		}

		if ( ! empty( $errors ) ) {
			return $errors;
		}

		return true;
	}

	/**
	 * Simple callback to determine if a website is valid
	 *
	 * @param mixed $value
	 * @param int   $field_id
	 * @param bool  $required
	 * @since 6.0
	 * @return array|bool
	 */
	public function is_website( $value, $field_id, $required ) {
		$errors = array();
		if ( $required && empty( $value ) ) {
			$errors['website_required'] = esc_html__( 'This field is required.', 'custom-contact-forms' );
		} else {
			if ( ! empty( $value ) && ! preg_match( '/^http(s?)\:\/\/(([a-zA-Z0-9\-\._]+(\.[a-zA-Z0-9\-\._]+)+)|localhost)(\/?)([a-zA-Z0-9\-\.\?\,\'\/\\\+&amp;%\$#_]*)?([\d\w\.\/\%\+\-\=\&amp;\?\:\\\&quot;\'\,\|\~\;]*)$/i', $value ) ) {
				$errors['website'] = esc_html__( "This is not a valid URL. URL's must start with http(s)://", 'custom-contact-forms' );
			}
		}

		if ( ! empty( $errors ) ) {
			return $errors;
		}

		return true;
	}

	/**
	 * Simple callback to determine if a date is valid
	 *
	 * @param mixed $value
	 * @param int   $field_id
	 * @param bool  $required
	 * @since 6.0
	 * @return array|bool
	 */
	public function is_date( $value, $field_id, $required ) {
		$errors = array();

		if ( ! is_array( $value ) ) {
			if ( $required ) {
				return array( 'required' => esc_html__( 'This field is required.', 'custom-contact-forms' ) );
			}
			return true;
		}

		$show_date = get_post_meta( $field_id, 'ccf_field_showDate', true );
		$show_time = get_post_meta( $field_id, 'ccf_field_showTime', true );

		if ( ! empty( $show_date ) && empty( $show_time ) ) {
			if ( $required && empty( $value['date'] ) ) {
				$errors['date_required'] = esc_html__( 'Date is required.', 'custom-contact-forms' );
			} else {
				if ( ! empty( $value['date'] ) && ! preg_match( '#^([0-9]|/)+$#', $value['date'] ) ) {
					$errors['date'] = esc_html__( 'This date is not valid.', 'custom-contact-forms' );
				}
			}
		} elseif ( empty( $show_date ) && ! empty( $show_time ) ) {
			if ( $required && empty( $value['hour'] ) ) {
				$errors['hour_required'] = esc_html__( 'Hour is required.', 'custom-contact-forms' );
			} else {
				if ( ! empty( $value['hour'] ) && ! preg_match( '#^([0-9]|/)+$#', $value['hour'] ) ) {
					$errors['hour'] = esc_html__( 'This is not a valid hour.', 'custom-contact-forms' );
				}
			}

			if ( $required && empty( $value['minute'] ) ) {
				$errors['minutes_required'] = esc_html__( 'Minute is required.', 'custom-contact-forms' );
			} else {
				if ( ! empty( $value['minute'] ) && ! preg_match( '#^[0-9]+$#', $value['minute'] ) ) {
					$errors['minute'] = esc_html__( 'This is not a valid minute.', 'custom-contact-forms' );
				}
			}

			if ( $required && empty( $value['am-pm'] ) ) {
				$errors['am-pm_required'] = esc_html__( 'AM/PM is required.', 'custom-contact-forms' );
			}

			if ( ! empty( $errors ) ) {
				return $errors;
			}
		} else {
			if ( $required && empty( $value['date'] ) ) {
				$errors['date_required'] = esc_html__( 'Date is required.', 'custom-contact-forms' );
			} else {
				if ( ! empty( $value['date'] ) && ! preg_match( '#^([0-9]|/)+$#', $value['date'] ) ) {
					$errors['date'] = esc_html__( 'This date is not valid.', 'custom-contact-forms' );
				}
			}

			if ( $required && empty( $value['hour'] ) ) {
				$errors['hour_required'] = esc_html__( 'Hour is required.', 'custom-contact-forms' );
			} else {
				if ( ! empty( $value['hour'] ) && ! preg_match( '#^[0-9]+$#', $value['hour'] ) ) {
					$errors['hour'] = esc_html__( 'This is not a valid hour.', 'custom-contact-forms' );
				}
			}

			if ( $required && empty( $value['minute'] ) ) {
				$errors['minutes_required'] = esc_html__( 'Minute is required.', 'custom-contact-forms' );
			} else {
				if ( ! empty( $value['minute'] ) && ! preg_match( '#^[0-9]+$#', $value['minute'] ) ) {
					$errors['minute'] = esc_html__( 'This is not a valid minute.', 'custom-contact-forms' );
				}
			}

			if ( $required && empty( $value['am-pm'] ) ) {
				$errors['am-pm_required'] = esc_html__( 'AM/PM is required.', 'custom-contact-forms' );
			}
		}

		if ( ! empty( $errors ) ) {
			return $errors;
		}

		return true;
	}

	/**
	 * Simple callback to sanitize a phone number
	 *
	 * @param mixed $value
	 * @param int   $field_id
	 * @since 6.0
	 * @return string
	 */
	public function sanitize_phone( $value, $field_id ) {
		return preg_replace( '#[^0-9+]#', '', $value );
	}

	/**
	 * Register form submission listener
	 *
	 * @since 6.0
	 */
	public function setup() {
		add_action( 'init', array( $this, 'submit_listen' ), 11 );
		add_action( 'rest_api_init', array( $this, 'register_submit_route' ) );
	}

	/**
	 * Start a PHP session if not already active.
	 * Called only when simple captcha needs it (rendering or validating).
	 *
	 * @since  7.9.0
	 */
	public static function maybe_start_session() {
		if ( PHP_SESSION_ACTIVE !== session_status() && ! headers_sent() ) {
			if ( ! defined( 'WP_CLI' ) && ! defined( 'REST_REQUEST' ) && ! wp_doing_ajax() && ! wp_doing_cron() ) {
				session_start();
			}
		}
	}

	/**
	 * Parse form requests
	 *
	 * @since 6.0
	 */
	/**
	 * REST submission endpoint for headless / custom-markup frontends.
	 *
	 * POST /wp-json/ccf/v1/submit with form_id, form_nonce (action
	 * "ccf_form") and ccf_field_{slug} values. Runs the exact same
	 * pipeline as the standard flow - sanitization, validation,
	 * anti-spam, storage, notifications - and returns the same
	 * response shape as JSON.
	 *
	 * @since 7.12.5
	 */
	public function register_submit_route() {
		register_rest_route( 'ccf/v1', '/submit', array(
			'methods'             => 'POST',
			'callback'            => array( $this, 'rest_submit' ),
			'permission_callback' => '__return_true', // Public forms; the form_nonce inside process_submission() gates the request.
		) );
	}

	/**
	 * Handle a REST submission by feeding the shared pipeline.
	 *
	 * @since 7.12.5
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function rest_submit( $request ) {
		// process_submission() reads from $_POST. Form-encoded and multipart
		// bodies populate it already; merge JSON/other params so all body
		// styles behave identically.
		foreach ( $request->get_params() as $key => $value ) {
			if ( is_scalar( $value ) || is_array( $value ) ) {
				$_POST[ $key ] = $value;
			}
		}

		$response = $this->process_submission();
		$response = apply_filters( 'ccf_submission_response', $response, isset( $_POST['form_id'] ) ? (int) $_POST['form_id'] : 0 );

		$status = ( is_array( $response ) && ! empty( $response['success'] ) ) ? 200 : 400;
		return new WP_REST_Response( $response, $status );
	}

	public function submit_listen() {
		if ( empty( $_POST['ccf_form'] ) || empty( $_POST['form_id'] ) ) {
			return;
		}

		$submission_response = $this->process_submission();

		/**
		 * Filter the submission response before it is returned to the browser.
		 *
		 * Lets add-ons (e.g. payment) alter the response - for example, turning
		 * a successful submission into a redirect to a hosted checkout page.
		 * With no add-on attached the response is returned unchanged.
		 *
		 * @param array $submission_response The response array.
		 * @param int   $form_id             The submitted form ID.
		 */
		$submission_response = apply_filters( 'ccf_submission_response', $submission_response, isset( $_POST['form_id'] ) ? (int) $_POST['form_id'] : 0 );

		// SECURITY FIX: Use wp_send_json() instead of echo + exit
		wp_send_json( $submission_response );
	}

	/**
	 * Keep a submission in the spam folder.
	 *
	 * @since 7.18.0
	 * @param int    $form_id          Form ID.
	 * @param array  $submission       Sanitized data.
	 * @param array  $field_slug_to_id Field map.
	 * @param array  $all_form_fields  Field settings at the time of submission.
	 * @param array  $file_ids         Uploaded file attachment IDs.
	 * @param string $reason           Why it was flagged.
	 * @return array Response for the visitor.
	 */
	private function save_spam( $form_id, $submission, $field_slug_to_id, $all_form_fields, $file_ids, $reason ) {
		$submission_id = wp_insert_post( array(
			'post_status' => 'ccf_spam',
			'post_type'   => 'ccf_submission',
			'post_parent' => $form_id,
			'post_title'  => 'Form Submission ' . $form_id,
		) );

		CCF_Stats::record_spam();

		if ( is_wp_error( $submission_id ) || ! $submission_id ) {
			return $this->completion_output( $form_id );
		}

		update_post_meta( $submission_id, 'ccf_submission_data', $submission );
		update_post_meta( $submission_id, 'ccf_submission_data_map', $field_slug_to_id );
		update_post_meta( $submission_id, 'ccf_submission_form_fields', $all_form_fields );
		update_post_meta( $submission_id, 'ccf_submission_ip', $this->get_client_ip() );
		update_post_meta( $submission_id, 'ccf_spam_reason', sanitize_key( $reason ) );

		if ( ! empty( $_POST['form_page'] ) ) {
			update_post_meta( $submission_id, 'ccf_submission_form_page', esc_url_raw( wp_unslash( $_POST['form_page'] ) ) );
		}

		foreach ( $file_ids as $file_id ) {
			wp_update_post( array(
				'ID'          => (int) $file_id,
				'post_parent' => $submission_id,
			) );
		}

		/**
		 * Fires when a submission is kept as spam.
		 *
		 * @since 7.18.0
		 * @param int    $submission_id Entry ID.
		 * @param int    $form_id       Form ID.
		 * @param string $reason        Why it was flagged.
		 */
		do_action( 'ccf_spam_submission', $submission_id, $form_id, $reason );

		return $this->completion_output( $form_id );
	}

	/**
	 * The normal success response for a form, without sending anything.
	 *
	 * @since 7.18.0
	 * @param int $form_id Form ID.
	 * @return array
	 */
	private function completion_output( $form_id ) {
		$output = array(
			'success'     => true,
			'action_type' => get_post_meta( $form_id, 'ccf_form_completion_action_type', true ),
		);

		if ( 'redirect' === $output['action_type'] ) {
			$output['completion_redirect_url'] = apply_filters( 'ccf_form_completion_redirect_url', get_post_meta( $form_id, 'ccf_form_completion_redirect_url', true ), $form_id );
		} else {
			$output['completion_message'] = get_post_meta( $form_id, 'ccf_form_completion_message', true );

			if ( empty( $output['completion_message'] ) ) {
				$output['completion_message'] = esc_html__( 'Thank you for your submission.', 'custom-contact-forms' );
			}
		}

		return $output;
	}

	/**
	 * Get client IP address safely
	 *
	 * @since 7.9.0
	 * @return string
	 */
	private function get_client_ip() {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '0.0.0.0';
		return sanitize_text_field( $ip );
	}

	/**
	 * Process a form submission
	 *
	 * @return array
	 */
	public function process_submission() {
		// Anti-spam checks (honeypot, time trap, rate limiting) - runs first, fails fast
		$spam_check = CCF_Anti_Spam::factory()->check( 0 );
		if ( true !== $spam_check ) {
			CCF_Stats::record_spam();
			return $spam_check;
		}

		if ( empty( $_POST['form_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['form_nonce'] ) ), 'ccf_form' ) ) {
			return array( 'error' => 'nonce', 'success' => false );
		}

		$form_id = (int) $_POST['form_id'];

		$form = get_post( $form_id );

		if ( empty( $form ) || 'ccf_form' !== $form->post_type ) {
			return array( 'error' => 'missing_form', 'success' => false );
		}

		/**
		 * Paused, scheduled or full forms turn submissions away here too,
		 * so a page served from a cache cannot get past them.
		 *
		 * @since 7.21.0
		 */
		if ( get_post_meta( $form_id, 'ccf_form_pause', true ) ) {
			$pause_message = get_post_meta( $form_id, 'ccf_form_pause_message', true );

			return array(
				'error'   => 'form_closed',
				'message' => $pause_message ? $pause_message : __( 'This form is paused right now. Check back later!', 'custom-contact-forms' ),
				'success' => false,
			);
		}

		$closed_message = CCF_Form_Availability::factory()->closed_message( $form_id );

		if ( '' !== $closed_message ) {
			return array( 'error' => 'form_closed', 'message' => $closed_message, 'success' => false );
		}

		// Cloudflare Turnstile verification
		if ( class_exists( 'CCF_Turnstile' ) && CCF_Turnstile::factory()->is_active() ) {
			$turnstile_token = isset( $_POST['cf-turnstile-response'] ) ? sanitize_text_field( wp_unslash( $_POST['cf-turnstile-response'] ) ) : '';
			if ( ! CCF_Turnstile::factory()->verify( $turnstile_token ) ) {
				CCF_Stats::record_spam();
				return array( 'error' => 'turnstile_failed', 'success' => false );
			}
		}

		// hCaptcha verification
		if ( class_exists( 'CCF_Hcaptcha' ) && CCF_Hcaptcha::factory()->is_active() ) {
			$hcaptcha_token = isset( $_POST['h-captcha-response'] ) ? sanitize_text_field( wp_unslash( $_POST['h-captcha-response'] ) ) : '';
			if ( ! CCF_Hcaptcha::factory()->verify( $hcaptcha_token ) ) {
				CCF_Stats::record_spam();
				return array( 'error' => 'hcaptcha_failed', 'success' => false );
			}
		}

		$fields = get_post_meta( $form->ID, 'ccf_attached_fields', true );
		if ( ! is_array( $fields ) ) {
			$fields = array();
		}

		$field_slug_to_id = array();

		$errors = array();

		$submission = array();

		$skip_fields = apply_filters( 'ccf_skip_fields', array( 'html', 'section-header' ), $form->ID );
		$save_skip_fields = apply_filters( 'ccf_save_skip_fields', array( 'recaptcha', 'simple-captcha' ), $form->ID );
		$file_ids = array();
		$all_form_fields = array();

		// Fields the visitor couldn't see, because conditional logic hid them
		// (or the section they're in), are not validated or saved.
		$hidden_fields = $this->get_conditionally_hidden_fields( $fields );

		foreach ( $fields as $field_id ) {
			$field_id = (int) $field_id;

			$type = get_post_meta( $field_id, 'ccf_field_type', true );

			if ( in_array( $type, $skip_fields, true ) ) {
				continue;
			}

			$slug = null;

			$field_metas = get_post_meta( $field_id );
			$new_field = array();

			if ( is_array( $field_metas ) ) {
				foreach ( $field_metas as $meta_key => $meta_value ) {
					if ( 0 === stripos( $meta_key, 'ccf_field_' ) ) {
						if ( 'ccf_field_slug' === $meta_key ) {
							$slug = isset( $meta_value[0] ) ? $meta_value[0] : '';
						}

						$new_field[ $meta_key ] = wp_kses_post( isset( $meta_value[0] ) ? $meta_value[0] : '' );
					}
				}
			}

			$all_form_fields[ $slug ] = $new_field;

			// We save this to reference later
			$field_slug_to_id[ $slug ] = array( 'id' => $field_id, 'type' => sanitize_text_field( $type ) );

			if ( isset( $hidden_fields[ $field_id ] ) ) {
				continue;
			}

			$custom_value_mapping = array( 'recaptcha' => 'g-recaptcha-response' );

			if ( in_array( $type, array_keys( $custom_value_mapping ), true ) ) {
				$value = ( isset( $_POST[ $custom_value_mapping[ $type ] ] ) ) ? sanitize_text_field( wp_unslash( $_POST[ $custom_value_mapping[ $type ] ] ) ) : '';
			} else {
				$raw_value = ( isset( $_POST[ 'ccf_field_' . $slug ] ) ) ? wp_unslash( $_POST[ 'ccf_field_' . $slug ] ) : '';
				$value = is_array( $raw_value ) ? array_map( 'sanitize_text_field', $raw_value ) : sanitize_text_field( $raw_value );
			}

			$validation = $this->process_field( $field_id, $value );

			if ( $validation['error'] !== null ) {
				$errors[ $slug ] = $validation['error'];
			} else {
				if ( ! in_array( $type, $save_skip_fields, true ) ) {
					$submission[ $slug ] = $validation['sanitized_value'];

					if ( 'file' === $type && is_array( $submission[ $slug ] ) && isset( $submission[ $slug ]['id'] ) ) {
						$file_ids[] = $submission[ $slug ]['id'];
					}
				}
			}
		}

		if ( ! empty( $errors ) ) {
			$this->errors_by_form[ $form_id ] = $errors;
			return array( 'error' => 'invalid_fields', 'field_errors' => $errors, 'success' => false );
		}

		// Content-level spam checks (disposable email, keyword blacklist)
		$content_check = CCF_Anti_Spam::factory()->check_content( $submission, $field_slug_to_id );
		if ( true !== $content_check ) {
			return $content_check;
		}

		/**
		 * Final pre-save gate for extensions (e.g. payment add-ons).
		 *
		 * Fires after all field validation and spam checks have passed, but
		 * before the submission is saved. Add-ons can use this to perform
		 * authoritative server-side work that must gate the submission -
		 * for example, recomputing an order total from the stored field
		 * configuration and charging a payment - and halt the submission by
		 * returning a non-empty array of errors. With no add-on attached the
		 * array passes through unchanged, so core behavior is unaffected.
		 *
		 * @param array $errors            Field-keyed errors (empty at this point).
		 * @param array $submission        Sanitized slug => value submission data.
		 * @param array $field_slug_to_id  Map of field slug => field ID.
		 * @param int   $form_id           The form ID being submitted.
		 */
		$errors = apply_filters( 'ccf_pre_submission_errors', $errors, $submission, $field_slug_to_id, $form_id );

		if ( ! empty( $errors ) ) {
			$this->errors_by_form[ $form_id ] = $errors;
			return array( 'error' => 'invalid_fields', 'field_errors' => $errors, 'success' => false );
		}

		/**
		 * Decide whether a valid submission is spam, for example with Akismet.
		 *
		 * Return a short reason (such as "akismet") to keep the entry in the
		 * spam folder instead of the entries list. Spam entries send no
		 * emails and run no integrations, and the visitor sees the normal
		 * completion message.
		 *
		 * @since 7.18.0
		 * @param false|string $spam             False, or the reason.
		 * @param array        $submission       Sanitized slug => value data.
		 * @param array        $field_slug_to_id Map of field slug => field ID and type.
		 * @param int          $form_id          The form ID.
		 */
		$spam_reason = apply_filters( 'ccf_submission_spam_check', false, $submission, $field_slug_to_id, $form_id );

		if ( $spam_reason ) {
			return $this->save_spam( $form_id, $submission, $field_slug_to_id, $all_form_fields, $file_ids, (string) $spam_reason );
		}

		{
			$submission_id = wp_insert_post( array(
				'post_status' => 'publish',
				'post_type' => 'ccf_submission',
				'post_parent' => $form_id,
				'post_title' => 'Form Submission ' . $form_id,
			));

			if ( ! is_wp_error( $submission_id ) ) {
				update_post_meta( $submission_id, 'ccf_submission_data', $submission );

				/** @since 6.6 */
				update_post_meta( $submission_id, 'ccf_submission_data_map', $field_slug_to_id );

				/** @since 7.4.4 */
				update_post_meta( $submission_id, 'ccf_submission_form_fields', $all_form_fields );

				// SECURITY FIX: sanitize IP
				update_post_meta( $submission_id, 'ccf_submission_ip', $this->get_client_ip() );

				/** @since  7.7 */
				$form_page = null;
				if ( ! empty( $_POST['form_page'] ) ) {
					$form_page = esc_url_raw( wp_unslash( $_POST['form_page'] ) );
					update_post_meta( $submission_id, 'ccf_submission_form_page', $form_page );
				}

				$uploads = array();

				foreach ( $file_ids as $file_id ) {
					wp_update_post( array(
						'ID' => (int) $file_id,
						'post_parent' => $submission_id,
					) );

					$uploads[] = get_attached_file( $file_id );
				}

				do_action( 'ccf_successful_submission', $submission_id, $form_id );
			} else {
				do_action( 'ccf_unsuccessful_submission', $form_id );

				return array( 'error' => 'could_not_create_submission', 'success' => false );
			}

			// Post creation
			$post_creation = get_post_meta( $form_id, 'ccf_form_post_creation', true );

			if ( ! empty( $post_creation ) ) {
				$post_creation_type = get_post_meta( $form_id, 'ccf_form_post_creation_type', true );
				$post_creation_status = get_post_meta( $form_id, 'ccf_form_post_creation_status', true );

				$mappings = get_post_meta( $form_id, 'ccf_form_post_field_mappings', true );

				$post_creation_type   = ( ! empty( $post_creation_type ) ) ? sanitize_key( $post_creation_type ) : 'post';
				$post_creation_status = ( ! empty( $post_creation_status ) ) ? sanitize_key( $post_creation_status ) : 'draft';

				// Never create more than the form's author could create themselves.
				$form_author = (int) $form->post_author;

				if ( $form_author && get_userdata( $form_author ) ) {
					$post_creation_status = self::allowed_post_creation_status( $form_author, $post_creation_type, $post_creation_status );
				} else {
					// Author account gone: allowed types only, and held for review.
					$post_creation_status = isset( self::post_creation_types()[ $post_creation_type ] ) ? 'pending' : '';
				}

				if ( '' !== $post_creation_status && ! empty( $mappings ) && is_array( $mappings ) ) {

					$args = array(
						'post_status' => $post_creation_status,
						'post_type' => $post_creation_type,
					);

					$tags = array();
					$custom_fields = array();

					foreach ( $mappings as $mapping ) {
						if ( ! empty( $mapping['formField'] ) && isset( $submission[ $mapping['formField'] ] ) ) {
							$mapped_field_id = isset( $field_slug_to_id[ $mapping['formField'] ]['id'] ) ? $field_slug_to_id[ $mapping['formField'] ]['id'] : 0;
							$field_type = get_post_meta( $mapped_field_id, 'ccf_field_type', true );

							$submission_value = $submission[ $mapping['formField'] ];
							if ( is_array( $submission_value ) && isset( $submission_value['email'] ) ) {
								$submission_value = $submission_value['email'];
							}

							if ( 'post_title' === $mapping['postField'] ) {
								$args['post_title'] = $this->_flatten_and_concat( $submission_value );
							} elseif ( 'post_content' === $mapping['postField'] ) {
								$args['post_content'] = $this->_flatten_and_concat( $submission_value );
							} elseif ( 'post_date' === $mapping['postField'] ) {
								$args['post_date'] = $this->_flatten_and_concat( $submission_value );
							} elseif ( 'post_excerpt' === $mapping['postField'] ) {
								$args['post_excerpt'] = $this->_flatten_and_concat( $submission_value );
							} elseif ( 'post_tag' === $mapping['postField'] ) {
								if ( 'checkboxes' === $field_type && is_array( $submission_value ) ) {
									$tags = array_merge( $tags, $submission_value );
								} elseif ( 'dropdown' === $field_type && is_array( $submission_value ) ) {
									$tags = array_merge( $tags, $submission_value );
								} else {
									$tags[] = $this->_flatten_and_concat( $submission[ $mapping['formField'] ] );
								}
							} elseif ( 'custom_field' === $mapping['postField'] && ! empty( $mapping['customFieldKey'] ) ) {
								$custom_fields[] = array(
									'key' => sanitize_key( $mapping['customFieldKey'] ),
									'value' => $this->_flatten_and_concat( $submission_value ),
								);
							}
						}
					}

					if ( empty( $args['post_title'] ) ) {
						$args['post_title'] = apply_filters( 'ccf_default_post_creation_title', esc_html__( 'Post created by form', 'custom-contact-forms' ), $args, $form_id, $submission_id, $submission );
					}

					$post_creation_id = wp_insert_post( apply_filters( 'ccf_post_creation_args', $args, $form_id, $submission_id, $submission ) );

					if ( ! is_wp_error( $post_creation_id ) ) {
						update_post_meta( $post_creation_id, 'ccf_created_by_form', (int) $form_id );

						if ( ! empty( $tags ) ) {
							wp_set_object_terms( $post_creation_id, array_map( 'sanitize_text_field', $tags ), 'post_tag', true );
						}

						if ( ! empty( $custom_fields ) ) {
							foreach ( $custom_fields as $custom_field ) {
								$meta_key = sanitize_key( $custom_field['key'] );

								// Skip protected keys (starting with "_"), which WordPress itself uses.
								if ( '' === $meta_key || is_protected_meta( $meta_key, 'post' ) ) {
									continue;
								}

								add_post_meta( $post_creation_id, $meta_key, sanitize_text_field( $custom_field['value'] ) );
							}
						}
					}

					do_action( 'ccf_post_creation', $post_creation_id, $form_id, $submission_id, $submission );
				}
			}

			$output = array(
				'success' => true,
				'action_type' => get_post_meta( $form_id, 'ccf_form_completion_action_type', true ),
			);

			$notifications = get_post_meta( $form_id, 'ccf_form_notifications', true );

			/**
			 * Allow add-ons to defer notifications (e.g. hold until a payment
			 * is confirmed). Returning false skips notifications for now; the
			 * add-on is then responsible for sending them later.
			 *
			 * @param bool $send          Whether to send now.
			 * @param int  $form_id       The form ID.
			 * @param int  $submission_id The submission ID.
			 */
			$ccf_send_notifications = apply_filters( 'ccf_send_submission_notifications', true, $form_id, $submission_id );

			if ( ! empty( $notifications ) && is_array( $notifications ) && $ccf_send_notifications ) {
				foreach ( $notifications as $notification ) {
					if ( ! empty( $notification['active'] ) && ! empty( $notification['addresses'] ) ) {

						$message = isset( $notification['content'] ) ? $notification['content'] : '';
						$notification_content = $message;

						// Variables
						if ( false !== stripos( $message, '[all_fields]' ) ) {
							$all_fields = '';

							ob_start();

							foreach ( $submission as $slug => $field ) {
								$s2i_field_id = isset( $field_slug_to_id[ $slug ]['id'] ) ? $field_slug_to_id[ $slug ]['id'] : 0;
								$label = get_post_meta( $s2i_field_id, 'ccf_field_label', true );
								$type = get_post_meta( $s2i_field_id, 'ccf_field_type', true );

								if ( 'hidden' === $type ) {
									$label = esc_html__( '*Hidden Field*', 'custom-contact-forms' );
								}
								?>

								<div>
									<?php if ( ! empty( $label ) ) : ?>
										<b><?php echo esc_html( $label ); ?> <?php if ( apply_filters( 'ccf_show_slug_in_submission_email', false, $submission_id, $form_id ) ) : ?>(<?php echo esc_html( $slug ); ?>)<?php endif; ?>:</b>
									<?php else : ?>
										<b><?php echo esc_html( $slug ); ?>:</b>
									<?php endif; ?>
								</div>
								<div style="margin-bottom: 10px;">
									<?php if ( ! empty( $field ) || $field === '0') : ?>

										<?php if ( 'date' === $type ) : ?>

											<?php echo esc_html( stripslashes( CCF_Submission_CPT::factory()->get_pretty_field_date( $field ) ) ); ?>

										<?php elseif ( 'name' === $type ) : ?>

											<?php echo esc_html( stripslashes( CCF_Submission_CPT::factory()->get_pretty_field_name( $field ) ) ); ?>

										<?php elseif ( 'signature' === $type ) : ?>

											<?php
											// The signature has been saved as an image by now; read the
											// stored URL instead of the posted drawing data.
											$ccf_saved_data    = get_post_meta( $submission_id, 'ccf_submission_data', true );
											$ccf_signature_url = ( is_array( $ccf_saved_data ) && ! empty( $ccf_saved_data[ $slug ] ) && is_string( $ccf_saved_data[ $slug ] ) && 0 === strpos( $ccf_saved_data[ $slug ], 'http' ) ) ? $ccf_saved_data[ $slug ] : '';
											?>
											<?php if ( $ccf_signature_url ) : ?>
												<a href="<?php echo esc_url( $ccf_signature_url ); ?>"><img src="<?php echo esc_url( $ccf_signature_url ); ?>" alt="<?php esc_attr_e( 'Signature', 'custom-contact-forms' ); ?>" style="max-width: 300px; height: auto; border: 1px solid #dddddd;"></a>
											<?php else : ?>
												<?php esc_html_e( 'Signed', 'custom-contact-forms' ); ?>
											<?php endif; ?>

										<?php elseif ( 'file' === $type && is_array( $field ) ) : ?>

											<a href="<?php echo esc_url( isset( $field['url'] ) ? $field['url'] : '' ); ?>"><?php echo esc_html( stripslashes( isset( $field['file_name'] ) ? $field['file_name'] : '' ) ); ?></a>

										<?php elseif ( 'address' === $type ) : ?>

											<?php echo esc_html( stripslashes( CCF_Submission_CPT::factory()->get_pretty_field_address( $field ) ) ); ?>

										<?php elseif ( 'email' === $type ) : ?>

											<?php if ( is_array( $field ) ) : ?>
												<?php echo esc_html( stripslashes( isset( $field['email'] ) ? $field['email'] : '' ) ); ?>
											<?php else : ?>
												<?php echo esc_html( stripslashes( $field ) ); ?>
											<?php endif; ?>

										<?php elseif ( 'dropdown' === $type || 'radio' === $type || 'checkboxes' === $type ) : ?>

											<?php if ( is_array( $field ) ) : ?>

												<?php $i = 0; foreach ( $field as $value ) : ?>
													<?php if ( ! empty( $value ) ) : ?>
														<?php if ( $i !== 0 ) : ?><br><?php endif; ?>
														<?php echo esc_html( stripslashes( $value ) ); ?>
														<?php $i++; ?>
													<?php endif; ?>
												<?php endforeach; ?>

												<?php if ( 0 === $i ) : ?>
													<span>-</span>
												<?php endif; ?>

											<?php else : ?>
												<?php echo esc_html( stripslashes( $field ) ); ?>
											<?php endif; ?>

										<?php else : ?>
											<?php echo esc_html( stripslashes( is_string( $field ) ? $field : '' ) ); ?>
										<?php endif; ?>
									<?php else : ?>
										<span>-</span>
									<?php endif; ?>
								</div>

							<?php
							}

							if ( ! empty( $form_page ) ) {
								?>
								<div>
									<?php esc_html_e( 'Form submitted from', 'custom-contact-forms' ); ?>:
									<?php echo esc_url( $form_page ); ?>
								</div>
							<?php
							}

							if ( apply_filters( 'ccf_show_ip_in_submission_email', true, $submission_id, $form_id ) ) {
								?>
								<div>
									<?php esc_html_e( 'Form submitter IP', 'custom-contact-forms' ); ?>:
									<?php echo esc_html( $this->get_client_ip() ); ?>
								</div>
								<?php
							}

							$all_fields .= ob_get_clean();

							$message = str_ireplace( '[all_fields]', $all_fields, $message );
						}

						if ( false !== stripos( $message, '[ip_address]' ) ) {
							$message = str_ireplace( '[ip_address]', esc_html( $this->get_client_ip() ), $message );
						}

						if ( false !== stripos( $message, '[current_date_time]' ) ) {
							$message = str_ireplace( '[current_date_time]', wp_date( 'F j, Y, g:i a' ), $message );
						}

						if ( false !== stripos( $message, '[form_page_url]' ) ) {
							$message = str_ireplace( '[form_page_url]', esc_url( $form_page ? $form_page : '' ), $message );
						}

						foreach ( $fields as $field_id ) {
							$field_slug = get_post_meta( (int) $field_id, 'ccf_field_slug', true );

							if ( ! empty( $field_slug ) && isset( $submission[ $field_slug ] ) ) {
								$value = $submission[ $field_slug ];
								if ( is_array( $value ) && isset( $value['email'] ) ) {
									$value = $value['email'];
								}

								$message = str_ireplace( '[' . $field_slug . ']', wp_kses_post( $this->_flatten_and_concat( $value ) ), $message );
							}
						}

						$headers = array( 'MIME-Version: 1.0', 'Content-type: text/html; charset=utf-8' );
						$name = null;
						$email = null;

						$reply_to_name = null;
						$reply_to_email = null;

						$sitename = isset( $_SERVER['SERVER_NAME'] ) ? strtolower( sanitize_text_field( $_SERVER['SERVER_NAME'] ) ) : wp_parse_url( home_url(), PHP_URL_HOST );
						if ( substr( $sitename, 0, 4 ) === 'www.' ) {
							$sitename = substr( $sitename, 4 );
						}
						$default_from_email = 'wordpress@' . $sitename;

						if ( isset( $notification['fromNameType'] ) && 'custom' === $notification['fromNameType'] ) {
							$name = isset( $notification['fromName'] ) ? $notification['fromName'] : '';
						} else {
							$name_field = isset( $notification['fromNameField'] ) ? $notification['fromNameField'] : '';

							if ( ! empty( $name_field ) && ! empty( $submission[ $name_field ] ) ) {
								if ( is_array( $submission[ $name_field ] ) ) {
									$first = isset( $submission[ $name_field ]['first'] ) ? $submission[ $name_field ]['first'] : '';
									$last = isset( $submission[ $name_field ]['last'] ) ? $submission[ $name_field ]['last'] : '';
									if ( ! empty( $first ) || ! empty( $last ) ) {
										$name = $first . ' ' . $last;
									}
								} else {
									$name = $submission[ $name_field ];
								}
							}
						}

						if ( isset( $notification['fromType'] ) && 'custom' === $notification['fromType'] ) {
							$email = isset( $notification['fromAddress'] ) ? $notification['fromAddress'] : '';
						} elseif ( isset( $notification['fromType'] ) && 'field' === $notification['fromType'] ) {
							$email_field = isset( $notification['fromField'] ) ? $notification['fromField'] : '';

							if ( ! empty( $email_field ) && ! empty( $submission[ $email_field ] ) ) {
								if ( is_array( $submission[ $email_field ] ) && ! empty( $submission[ $email_field ]['confirm'] ) ) {
									$email = $submission[ $email_field ]['confirm'];
								} else {
									$email = $submission[ $email_field ];
								}
							}
						}

						if ( isset( $notification['replyToNameType'] ) && 'custom' === $notification['replyToNameType'] ) {
							$reply_to_name = isset( $notification['replyToName'] ) ? $notification['replyToName'] : '';
						} else {
							$name_field = isset( $notification['replyToNameField'] ) ? $notification['replyToNameField'] : '';

							if ( ! empty( $name_field ) && ! empty( $submission[ $name_field ] ) ) {
								if ( is_array( $submission[ $name_field ] ) ) {
									$first = isset( $submission[ $name_field ]['first'] ) ? $submission[ $name_field ]['first'] : '';
									$last = isset( $submission[ $name_field ]['last'] ) ? $submission[ $name_field ]['last'] : '';
									if ( ! empty( $first ) || ! empty( $last ) ) {
										$reply_to_name = $first . ' ' . $last;
									}
								} else {
									$reply_to_name = $submission[ $name_field ];
								}
							}
						}

						if ( isset( $notification['replyToType'] ) && 'custom' === $notification['replyToType'] ) {
							$reply_to_email = isset( $notification['replyToAddress'] ) ? $notification['replyToAddress'] : '';
						} elseif ( isset( $notification['replyToType'] ) && 'field' === $notification['replyToType'] ) {
							$email_field = isset( $notification['replyToField'] ) ? $notification['replyToField'] : '';

							if ( ! empty( $email_field ) && ! empty( $submission[ $email_field ] ) ) {
								if ( is_array( $submission[ $email_field ] ) && ! empty( $submission[ $email_field ]['confirm'] ) ) {
									$reply_to_email = $submission[ $email_field ]['confirm'];
								} else {
									$reply_to_email = $submission[ $email_field ];
								}
							}
						}

						$reply_to = '';

						if ( ! empty( $name ) && ! empty( $email ) ) {
							$headers[] = 'From: ' . sanitize_text_field( $name ) . ' <' . sanitize_email( $email ) . '>';
							$reply_to = 'Reply-To: ' . sanitize_email( $email );
						} elseif ( ! empty( $name ) && empty( $email ) ) {
							$headers[] = 'From: ' . sanitize_text_field( $name ) . ' <' . sanitize_email( $default_from_email ) . '>';
						} elseif ( empty( $name ) && ! empty( $email ) ) {
							$headers[] = 'From: ' . sanitize_email( $email );
							$reply_to = 'Reply-To: ' . sanitize_email( $email );
						}

						if ( ! empty( $reply_to_name ) && ! empty( $reply_to_email ) ) {
							$reply_to = 'Reply-To: ' . sanitize_text_field( $reply_to_name ) . ' <' . sanitize_email( $reply_to_email ) . '>';
						} elseif ( ! empty( $reply_to_name ) && empty( $reply_to_email ) ) {
							$reply_to = 'Reply-To: ' . sanitize_text_field( $reply_to_name ) . ' <' . sanitize_email( $default_from_email ) . '>';
						} elseif ( empty( $reply_to_name ) && ! empty( $reply_to_email ) ) {
							$reply_to = 'Reply-To: ' . sanitize_email( $reply_to_email );
						}

						if ( ! empty( $reply_to ) ) {
							$headers[] = $reply_to;
						}

						$email_notification_subject_type = isset( $notification['subjectType'] ) ? $notification['subjectType'] : '';

						/* translators: %s: site name */
						$subject = sprintf( __( '%s: Form Submission', 'custom-contact-forms' ), ccf_site_name() );
						if ( ! empty( $form->post_title ) ) {
							/* translators: %s: form title */
							$subject .= sprintf( __( ' to "%s"', 'custom-contact-forms' ), wp_specialchars_decode( $form->post_title ) );
						}

						if ( 'custom' === $email_notification_subject_type ) {
							$subject = isset( $notification['subject'] ) ? sanitize_text_field( $notification['subject'] ) : $subject;
						} elseif ( 'field' === $email_notification_subject_type ) {
							$subject_field = isset( $notification['subjectField'] ) ? $notification['subjectField'] : '';

							if ( ! empty( $subject_field ) && ! empty( $submission[ $subject_field ] ) ) {
								$subject = sanitize_text_field( $submission[ $subject_field ] );
							}
						}

						$include_uploads = ! empty( $notification['includeUploads'] );

						foreach ( $notification['addresses'] as $address ) {

							if ( ! empty( $address['email'] ) || ! empty( $address['field'] ) ) {

								$send_email = '';

								if ( 'custom' === ( isset( $address['type'] ) ? $address['type'] : '' ) ) {
									$send_email = $address['email'];
								} else {
									$email_field = isset( $address['field'] ) ? $address['field'] : '';

									if ( ! empty( $email_field ) && ! empty( $submission[ $email_field ] ) ) {
										if ( is_array( $submission[ $email_field ] ) && ! empty( $submission[ $email_field ]['confirm'] ) ) {
											$send_email = $submission[ $email_field ]['confirm'];
										} else {
											$send_email = $submission[ $email_field ];
										}
									}
								}

								if ( ! empty( $send_email ) && is_email( $send_email ) ) {
									if ( empty( $message ) ) {
										$notification_content = ' ';
									} else {
										$notification_content = $message;
									}

									$subject = apply_filters( 'ccf_email_subject', $subject, $form_id, $send_email, $form_page, $notification, $submission );
									$notification_content = apply_filters( 'ccf_email_content', $notification_content, $form_id, $send_email, $form_page, $notification );
									$notification_headers = apply_filters( 'ccf_email_headers', $headers, $form_id, $send_email, $form_page, $notification );

									$send_uploads = $uploads;
									if ( ! $include_uploads ) {
										$send_uploads = array();
									}

									$send_uploads = apply_filters( 'ccf_email_uploads', $send_uploads, $headers, $form_id, $send_email, $form_page, $file_ids, $notification );

									do_action( 'ccf_send_notification', $send_email, $subject, $notification_content, $notification_headers, $send_uploads, $notification );

									// Sent as the form's title rather than "WordPress" when no sender name is set (7.19.0).
									$sender_name = '' !== trim( (string) $form->post_title ) ? wp_specialchars_decode( $form->post_title, ENT_QUOTES ) : ccf_site_name();
									$sender_name = apply_filters( 'ccf_email_from_name', $sender_name, $form_id, $notification );

									ccf_mail( $sender_name, sanitize_email( $send_email ), $subject, $notification_content, $notification_headers, $send_uploads );
								}
							}
						}
					}
				}
			}

			if ( 'redirect' === $output['action_type'] ) {
				$output['completion_redirect_url'] = apply_filters( 'ccf_form_completion_redirect_url', get_post_meta( $form_id, 'ccf_form_completion_redirect_url', true ), $form_id );
			} else {
				$output['completion_message'] = get_post_meta( $form_id, 'ccf_form_completion_message', true );

				if ( empty( $output['completion_message'] ) ) {
					$output['completion_message'] = esc_html__( 'Thank you for your submission.', 'custom-contact-forms' );
				}
			}

			return $output;
		}
	}

	/**
	 * Process a field. Either return errors or sanitized form submission value.
	 *
	 * @param int    $field_id
	 * @param string $value
	 * @since 6.0
	 * @return array
	 */
	public function process_field( $field_id, $value ) {
		$return = array(
			'error' => null,
			'sanitized_value' => null,
		);

		$type = get_post_meta( $field_id, 'ccf_field_type', true );
		$required = get_post_meta( $field_id, 'ccf_field_required', true );

		$callback = ( ! empty( $this->field_callbacks[ $type ]['validator'] ) ) ? $this->field_callbacks[ $type ]['validator'] : null;
		$validator = apply_filters( 'ccf_field_validator', $callback, $value, $field_id, $type );

		$is_valid = true;
		if ( ! empty( $validator ) ) {
			$is_valid = call_user_func( $validator, $value, $field_id, (bool) $required );
		}

		if ( $is_valid !== true ) {
			$return['error'] = $is_valid;
		} else {
			if ( is_array( $value ) ) {
				$return['sanitized_value'] = array();

				foreach ( $value as $key => $single_value ) {
					if ( ! empty( $this->field_callbacks[ $type ]['sanitizer'] ) ) {
						$return['sanitized_value'][ $key ] = call_user_func( apply_filters( 'ccf_field_sanitizer', $this->field_callbacks[ $type ]['sanitizer'], $single_value, $field_id, $type ), $single_value, $field_id );
					}
				}
			} else {
				if ( ! empty( $this->field_callbacks[ $type ]['sanitizer'] ) ) {
					$return['sanitized_value'] = call_user_func( apply_filters( 'ccf_field_sanitizer', $this->field_callbacks[ $type ]['sanitizer'], $value, $field_id, $type ), $value, $field_id );
				}
			}
		}

		return $return;
	}

	/**
	 * Find the fields that conditional logic hid for the submitted values.
	 *
	 * Mirrors the conditional logic in assets/js/form.js: a field is hidden
	 * when its own rule hides it, or when it sits in a section whose Section
	 * Header is hidden. Sections run from one Section Header to the next.
	 *
	 * @since 7.19.1
	 * @param array $field_ids Field IDs in form order.
	 * @return array Field ID => true for each hidden field.
	 */
	public function get_conditionally_hidden_fields( $field_ids ) {
		$hidden         = array();
		$section_hidden = false;
		$slug_to_id     = array();

		foreach ( (array) $field_ids as $field_id ) {
			$field_id = (int) $field_id;
			$slug_to_id[ get_post_meta( $field_id, 'ccf_field_slug', true ) ] = $field_id;
		}

		foreach ( (array) $field_ids as $field_id ) {
			$field_id = (int) $field_id;
			$visible  = $this->is_field_conditionally_visible( $field_id, $slug_to_id );

			if ( 'section-header' === get_post_meta( $field_id, 'ccf_field_type', true ) ) {
				$section_hidden = ! $visible;
			}

			if ( $section_hidden || ! $visible ) {
				$hidden[ $field_id ] = true;
			}
		}

		return apply_filters( 'ccf_conditionally_hidden_fields', $hidden, $field_ids );
	}

	/**
	 * Whether a field's own conditional logic shows it for the submitted values.
	 *
	 * When a condition depends on a field whose value can't be read from the
	 * submission (for example a file upload, or a field added by another
	 * plugin), the field is treated as visible, so it's validated as before.
	 *
	 * @since 7.19.1
	 * @param int   $field_id   Field ID.
	 * @param array $slug_to_id Field slug => field ID for this form.
	 * @return bool
	 */
	public function is_field_conditionally_visible( $field_id, $slug_to_id ) {
		if ( ! get_post_meta( $field_id, 'ccf_field_conditionalsEnabled', true ) ) {
			return true;
		}

		$conditions = get_post_meta( $field_id, 'ccf_attached_conditionals', true );
		if ( empty( $conditions ) || ! is_array( $conditions ) ) {
			return true;
		}

		$readable_types = array( 'single-line-text', 'paragraph-text', 'dropdown', 'checkboxes', 'radio', 'email', 'name', 'date', 'website', 'phone', 'address', 'hidden', 'rating', 'slider' );

		$met_all = true;
		$met_any = false;

		foreach ( $conditions as $condition ) {
			if ( ! is_array( $condition ) || empty( $condition['field'] ) ) {
				continue;
			}

			$source_slug = $condition['field'];
			$source_id   = isset( $slug_to_id[ $source_slug ] ) ? $slug_to_id[ $source_slug ] : 0;
			$source_type = $source_id ? get_post_meta( $source_id, 'ccf_field_type', true ) : '';

			$values = apply_filters( 'ccf_conditional_source_values', null, $source_slug, $source_type, $source_id );

			if ( null === $values ) {
				if ( ! in_array( $source_type, $readable_types, true ) ) {
					return true;
				}

				$values = $this->get_posted_values( $source_slug );
			}

			$state = $this->condition_met(
				isset( $condition['compare'] ) ? $condition['compare'] : 'is',
				(array) $values,
				isset( $condition['value'] ) ? (string) $condition['value'] : ''
			);

			$met_all = $met_all && $state;
			$met_any = $met_any || $state;
		}

		$overall = ( 'any' === get_post_meta( $field_id, 'ccf_field_conditionalFieldsRequired', true ) ) ? $met_any : $met_all;

		if ( 'hide' === get_post_meta( $field_id, 'ccf_field_conditionalType', true ) ) {
			$overall = ! $overall;
		}

		return $overall;
	}

	/**
	 * All submitted values for a field, as a flat list of strings.
	 *
	 * @since 7.19.1
	 * @param string $slug Field slug.
	 * @return array
	 */
	private function get_posted_values( $slug ) {
		$key = 'ccf_field_' . $slug;

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce is checked in submit_listen() before processing.
		if ( ! isset( $_POST[ $key ] ) ) {
			return array();
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidationSanitization.InputNotSanitized -- Sanitized below.
		$raw = wp_unslash( $_POST[ $key ] );

		if ( ! is_array( $raw ) ) {
			return array( sanitize_text_field( (string) $raw ) );
		}

		$values = array();

		array_walk_recursive(
			$raw,
			function ( $value ) use ( &$values ) {
				$values[] = sanitize_text_field( (string) $value );
			}
		);

		return $values;
	}

	/**
	 * Check one condition against a field's values, the same way form.js does.
	 *
	 * @since 7.19.1
	 * @param string $compare  is, is-not, greater-than, less-than or contains.
	 * @param array  $values   The source field's values.
	 * @param string $expected The value set in the condition.
	 * @return bool
	 */
	private function condition_met( $compare, $values, $expected ) {
		switch ( $compare ) {
			case 'is-not':
				return ! in_array( $expected, $values, true );
			case 'greater-than':
				foreach ( $values as $value ) {
					if ( is_numeric( $value ) && (int) $value > (int) $expected ) {
						return true;
					}
				}
				return false;
			case 'less-than':
				foreach ( $values as $value ) {
					if ( is_numeric( $value ) && (int) $value < (int) $expected ) {
						return true;
					}
				}
				return false;
			case 'contains':
				if ( '' === $expected ) {
					return false;
				}
				foreach ( $values as $value ) {
					if ( false !== strpos( $value, $expected ) ) {
						return true;
					}
				}
				return false;
			case 'is':
			default:
				return in_array( $expected, $values, true );
		}
	}

	/**
	 * Flatten and concatenate potential array
	 *
	 * @since 7.3
	 * @param mixed  $value
	 * @param string $delim
	 * @return string
	 */
	public function _flatten_and_concat( $value, $delim = ' ' ) {
		if ( is_string( $value ) ) {
			return $value;
		}

		$output = '';

		if ( is_array( $value ) ) {
			foreach ( $value as $v ) {
				if ( '' !== $output ) {
					$output .= $delim;
				}

				if ( is_string( $v ) || is_numeric( $v ) ) {
					$output .= $v;
				}
			}
		}

		return $output;
	}

	/**
	 * Post types a form may create posts of ("Create a post from each
	 * submission"). Only types with an admin screen, and never the plugin's
	 * own types, media, or block editor internals.
	 *
	 * @since 7.22.2
	 * @return WP_Post_Type[] Keyed by post type name.
	 */
	public static function post_creation_types() {
		$skip  = array( 'attachment', 'revision', 'nav_menu_item', 'custom_css', 'customize_changeset', 'oembed_cache', 'user_request', 'wp_block', 'wp_template', 'wp_template_part', 'wp_global_styles', 'wp_navigation', 'wp_font_family', 'wp_font_face' );
		$types = array();

		foreach ( get_post_types( array( 'show_ui' => true ), 'objects' ) as $name => $object ) {
			if ( 0 === strpos( $name, 'ccf_' ) || in_array( $name, $skip, true ) ) {
				continue;
			}

			$types[ $name ] = $object;
		}

		/**
		 * Filters the post types a form may create posts of.
		 *
		 * @since 7.22.2
		 * @param WP_Post_Type[] $types Keyed by post type name.
		 */
		return apply_filters( 'ccf_post_creation_types', $types );
	}

	/**
	 * Post statuses a form may create posts with.
	 *
	 * @since 7.22.2
	 * @return string[]
	 */
	public static function post_creation_statuses() {
		return array( 'draft', 'pending', 'private', 'publish' );
	}

	/**
	 * The status a user may create a post of this type with, never more than
	 * the user could do themselves. Publishing needs the type's publish
	 * capability; without it the post is created as pending review.
	 *
	 * @since 7.22.2
	 * @param int    $user_id User the post is created for (the form's author).
	 * @param string $type    Post type.
	 * @param string $status  Requested status.
	 * @return string Allowed status, or empty if the user may not create this type at all.
	 */
	public static function allowed_post_creation_status( $user_id, $type, $status ) {
		$types = self::post_creation_types();

		if ( ! isset( $types[ $type ] ) || ! $user_id || ! user_can( $user_id, $types[ $type ]->cap->create_posts ) ) {
			return '';
		}

		if ( ! in_array( $status, self::post_creation_statuses(), true ) ) {
			$status = 'draft';
		}

		if ( in_array( $status, array( 'publish', 'private' ), true ) && ! user_can( $user_id, $types[ $type ]->cap->publish_posts ) ) {
			$status = 'pending';
		}

		return $status;
	}

	/**
	 * Return singleton instance of class
	 *
	 * @since 6.0
	 * @return object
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
