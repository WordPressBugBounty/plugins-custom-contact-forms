<?php
/**
 * Private form uploads.
 *
 * Files visitors send through a form are kept in their own folder with an
 * unguessable path, are left out of the public media list, and open only for
 * people who can view the form's entries. Files uploaded before 7.23.1 are
 * moved into the same folder in small batches.
 *
 * @package Custom_Contact_Forms
 * @since   7.23.1
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CCF_Private_Files {

	/**
	 * Set on attachments stored in the private folder.
	 */
	const META = '_ccf_private_file';

	/**
	 * Set on older uploads that were looked at and left where they are.
	 */
	const CHECKED_META = '_ccf_private_checked';

	/**
	 * Where an older upload used to be, so links in old emails still work.
	 */
	const OLD_PATH_META = '_ccf_private_old_path';

	/**
	 * Folder inside uploads.
	 */
	const DIR = 'ccf-private';

	/**
	 * Option set once every older upload has been handled.
	 */
	const DONE_OPTION = 'ccf_private_files_done';

	/**
	 * Cron hook that moves older uploads.
	 */
	const CRON = 'ccf_move_private_files';

	/**
	 * Folder for the upload in progress, or an empty string.
	 *
	 * @var string
	 */
	private $subdir = '';

	/**
	 * Register hooks.
	 */
	public function setup() {
		// Opening a file.
		add_action( 'wp_loaded', array( $this, 'maybe_serve' ) );
		add_filter( 'wp_get_attachment_url', array( $this, 'attachment_url' ), 99, 2 );
		add_filter( 'image_downsize', array( $this, 'image_downsize' ), 5, 2 );

		// Keeping files out of public lists.
		add_filter( 'rest_attachment_query', array( $this, 'hide_from_rest' ) );
		add_filter( 'rest_request_before_callbacks', array( $this, 'guard_rest_request' ), 10, 3 );
		add_filter( 'rest_prepare_attachment', array( $this, 'guard_rest_item' ), 99, 2 );
		add_filter( 'ajax_query_attachments_args', array( $this, 'hide_from_library' ) );
		add_action( 'pre_get_posts', array( $this, 'hide_from_library_list' ) );
		add_filter( 'posts_where', array( $this, 'hide_where' ), 10, 2 );
		add_action( 'template_redirect', array( $this, 'guard_attachment_page' ), 0 );
		add_filter( 'oembed_response_data', array( $this, 'guard_oembed' ), 99, 2 );

		// Pro's Advanced Upload field sends files to its own address.
		add_filter( 'rest_request_before_callbacks', array( $this, 'before_pro_upload' ), 10, 3 );
		add_filter( 'rest_request_after_callbacks', array( $this, 'after_pro_upload' ), 10, 3 );

		add_action( 'add_attachment', array( $this, 'mark_new' ), 1 );
		add_filter( 'wp_insert_attachment_data', array( $this, 'hide_guid' ) );
		add_action( 'delete_attachment', array( $this, 'remove_folder_later' ) );

		// Older uploads.
		add_action( 'init', array( $this, 'schedule' ) );
		add_action( 'admin_init', array( $this, 'move_some' ) );
		add_action( self::CRON, array( $this, 'move_some' ) );
	}

	/* ------------------------------------------------------------------ */
	/* What counts as a form upload, and who may open it                    */
	/* ------------------------------------------------------------------ */

	/**
	 * Whether an attachment is stored privately.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return bool
	 */
	public static function is_private( $attachment_id ) {
		return (bool) get_post_meta( (int) $attachment_id, self::META, true );
	}

	/**
	 * Whether an attachment came from a form, wherever it is stored. This
	 * also covers signatures and uploads whose form was never sent.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return bool
	 */
	public static function is_form_file( $attachment_id ) {
		$attachment = get_post( (int) $attachment_id );

		if ( ! $attachment || 'attachment' !== $attachment->post_type ) {
			return false;
		}

		if ( $attachment->post_parent && 'ccf_submission' === get_post_type( $attachment->post_parent ) ) {
			return true;
		}

		return self::is_private( $attachment->ID ) || (bool) get_post_meta( $attachment->ID, '_ccfp_pending', true );
	}

	/**
	 * Whether the current user may open a form upload: the same people who
	 * can view the form's entries.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return bool
	 */
	public static function can_view( $attachment_id ) {
		$attachment = get_post( (int) $attachment_id );
		$entry      = $attachment && $attachment->post_parent ? get_post( $attachment->post_parent ) : null;
		$form_id    = $entry && 'ccf_submission' === $entry->post_type ? (int) $entry->post_parent : 0;

		if ( $form_id && 'ccf_form' === get_post_type( $form_id ) ) {
			$allowed = current_user_can( 'edit_post', $form_id );
		} else {
			$allowed = current_user_can( 'edit_others_posts' );
		}

		/**
		 * Filter who may open a file sent through a form.
		 *
		 * @since 7.23.1
		 * @param bool $allowed       Whether the current user may open it.
		 * @param int  $attachment_id Attachment ID.
		 * @param int  $form_id       Form ID, or 0 when it is not known.
		 */
		return (bool) apply_filters( 'ccf_can_view_private_file', $allowed, (int) $attachment_id, $form_id );
	}

	/**
	 * Whether a form publishes this field's files on purpose, by using the
	 * field to fill in posts it creates. Those need a public address.
	 *
	 * @param int    $form_id Form ID.
	 * @param string $slug    Field slug.
	 * @return bool
	 */
	private static function is_published_by_form( $form_id, $slug ) {
		if ( ! $form_id || '' === (string) $slug || ! get_post_meta( $form_id, 'ccf_form_post_creation', true ) ) {
			return false;
		}

		$mappings = get_post_meta( $form_id, 'ccf_form_post_field_mappings', true );

		foreach ( is_array( $mappings ) ? $mappings : array() as $mapping ) {
			if ( isset( $mapping['formField'] ) && (string) $mapping['formField'] === (string) $slug ) {
				return true;
			}
		}

		return false;
	}

	/* ------------------------------------------------------------------ */
	/* Storing new uploads                                                  */
	/* ------------------------------------------------------------------ */

	/**
	 * Send the next upload to the private folder.
	 *
	 * @param int $field_id File field ID, or 0.
	 */
	public function begin( $field_id = 0 ) {
		$form_id = $field_id ? (int) wp_get_post_parent_id( $field_id ) : 0;
		$slug    = $field_id ? (string) get_post_meta( $field_id, 'ccf_field_slug', true ) : '';
		$private = ! self::is_published_by_form( $form_id, $slug );

		/**
		 * Filter whether a file sent through a form is stored privately.
		 *
		 * @since 7.23.1
		 * @param bool $private  Whether to keep it private.
		 * @param int  $form_id  Form ID, or 0 when it is not known.
		 * @param int  $field_id Field ID, or 0 when it is not known.
		 */
		if ( ! apply_filters( 'ccf_private_uploads', $private, $form_id, (int) $field_id ) || ! self::prepare_folder() ) {
			return;
		}

		$this->subdir = self::new_subdir();
		add_filter( 'upload_dir', array( $this, 'upload_dir' ), 99 );
	}

	/**
	 * Go back to normal uploads.
	 */
	public function end() {
		$this->subdir = '';
		remove_filter( 'upload_dir', array( $this, 'upload_dir' ), 99 );
	}

	/**
	 * Point the upload at the private folder.
	 *
	 * @param array $dirs Upload folder details.
	 * @return array
	 */
	public function upload_dir( $dirs ) {
		if ( '' !== $this->subdir ) {
			$dirs['subdir'] = $this->subdir;
			$dirs['path']   = $dirs['basedir'] . $this->subdir;
			$dirs['url']    = $dirs['baseurl'] . $this->subdir;
		}

		return $dirs;
	}

	/**
	 * Mark an attachment stored while a private upload is in progress.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	public function mark_new( $attachment_id ) {
		if ( '' !== $this->subdir ) {
			update_post_meta( $attachment_id, self::META, 1 );
		}
	}

	/**
	 * Keep the real location out of the attachment's GUID.
	 *
	 * @param array $data Attachment data.
	 * @return array
	 */
	public function hide_guid( $data ) {
		if ( '' !== $this->subdir ) {
			$data['guid'] = home_url( '/?ccf-upload=' . md5( $this->subdir . wp_salt() ) );
		}

		return $data;
	}

	/**
	 * Start a private upload when Pro's upload address is called.
	 *
	 * @param mixed           $response Response so far.
	 * @param array           $handler  Route handler.
	 * @param WP_REST_Request $request  Request.
	 * @return mixed
	 */
	public function before_pro_upload( $response, $handler, $request ) {
		if ( ! is_wp_error( $response ) && 'POST' === $request->get_method() && '/ccfp/v1/upload' === untrailingslashit( $request->get_route() ) ) {
			$this->begin();
		}

		return $response;
	}

	/**
	 * Finish a private upload from Pro.
	 *
	 * @param mixed           $response Response.
	 * @param array           $handler  Route handler.
	 * @param WP_REST_Request $request  Request.
	 * @return mixed
	 */
	public function after_pro_upload( $response, $handler, $request ) {
		if ( '/ccfp/v1/upload' === untrailingslashit( $request->get_route() ) ) {
			$this->end();
		}

		return $response;
	}

	/**
	 * A new unguessable folder, relative to uploads.
	 *
	 * @return string
	 */
	private static function new_subdir() {
		return '/' . self::DIR . '/' . strtolower( wp_generate_password( 40, false ) );
	}

	/**
	 * Create the private folder and block direct access where the server
	 * reads .htaccess files. On other servers the random path protects it.
	 *
	 * @return bool
	 */
	private static function prepare_folder() {
		$uploads = wp_get_upload_dir();
		$folder  = $uploads['basedir'] . '/' . self::DIR;

		if ( ! wp_mkdir_p( $folder ) ) {
			return false;
		}

		if ( ! file_exists( $folder . '/.htaccess' ) ) {
			$rules = "<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n\tOrder deny,allow\n\tDeny from all\n</IfModule>\n";
			@file_put_contents( $folder . '/.htaccess', $rules ); // phpcs:ignore
		}

		if ( ! file_exists( $folder . '/index.php' ) ) {
			@file_put_contents( $folder . '/index.php', "<?php\n// Silence is golden.\n" ); // phpcs:ignore
		}

		return true;
	}

	/**
	 * Remove a file's own folder once WordPress has deleted the file.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	public function remove_folder_later( $attachment_id ) {
		$file = self::is_private( $attachment_id ) ? get_attached_file( $attachment_id, true ) : '';

		if ( ! $file || basename( dirname( dirname( $file ) ) ) !== self::DIR ) {
			return;
		}

		$folder = dirname( $file );

		add_action(
			'shutdown',
			function () use ( $folder ) {
				if ( is_dir( $folder ) ) {
					@rmdir( $folder ); // phpcs:ignore -- Only removes it when empty.
				}
			}
		);
	}

	/* ------------------------------------------------------------------ */
	/* Links and downloads                                                  */
	/* ------------------------------------------------------------------ */

	/**
	 * The address that opens a file after checking permission.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return string
	 */
	public static function url( $attachment_id ) {
		return add_query_arg( 'ccf_file', (int) $attachment_id, home_url( '/' ) );
	}

	/**
	 * An address that works without logging in for a limited time, for the
	 * services a site owner sends entries to (webhooks and Zapier). After
	 * that the same address asks for a login.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return string
	 */
	public static function signed_url( $attachment_id ) {
		/**
		 * Filter how long file links sent to webhooks and Zapier stay open.
		 *
		 * @since 7.23.1
		 * @param int $seconds       Seconds. 0 always asks for a login.
		 * @param int $attachment_id Attachment ID.
		 */
		$seconds = (int) apply_filters( 'ccf_private_file_link_lifetime', WEEK_IN_SECONDS, (int) $attachment_id );

		if ( $seconds <= 0 ) {
			return self::url( $attachment_id );
		}

		$expires = time() + $seconds;

		return add_query_arg(
			array(
				'ccf_expires' => $expires,
				'ccf_key'     => self::sign( $attachment_id, $expires ),
			),
			self::url( $attachment_id )
		);
	}

	/**
	 * Signature for a timed link.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @param int $expires       Unix time.
	 * @return string
	 */
	private static function sign( $attachment_id, $expires ) {
		return hash_hmac( 'sha256', 'ccf-file|' . (int) $attachment_id . '|' . (int) $expires, wp_salt( 'auth' ) );
	}

	/**
	 * Use the permission-checked address wherever WordPress asks for a
	 * private file's URL.
	 *
	 * @param string $url           URL.
	 * @param int    $attachment_id Attachment ID.
	 * @return string
	 */
	public function attachment_url( $url, $attachment_id ) {
		return self::is_private( $attachment_id ) ? self::url( $attachment_id ) : $url;
	}

	/**
	 * Private images have one address for every size.
	 *
	 * @param bool|array $downsize      Short-circuit value.
	 * @param int        $attachment_id Attachment ID.
	 * @return bool|array
	 */
	public function image_downsize( $downsize, $attachment_id ) {
		if ( ! self::is_private( $attachment_id ) || ! wp_attachment_is_image( $attachment_id ) ) {
			return $downsize;
		}

		$meta = wp_get_attachment_metadata( $attachment_id );

		return array(
			self::url( $attachment_id ),
			isset( $meta['width'] ) ? (int) $meta['width'] : 0,
			isset( $meta['height'] ) ? (int) $meta['height'] : 0,
			false,
		);
	}

	/**
	 * Open a file for someone allowed to see it.
	 */
	public function maybe_serve() {
		if ( ! isset( $_GET['ccf_file'] ) || ! is_scalar( $_GET['ccf_file'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only; permission or a signed link is checked below.
		$attachment_id = absint( $_GET['ccf_file'] );
		$expires       = isset( $_GET['ccf_expires'] ) && is_scalar( $_GET['ccf_expires'] ) ? absint( $_GET['ccf_expires'] ) : 0;
		$key           = isset( $_GET['ccf_key'] ) && is_string( $_GET['ccf_key'] ) ? sanitize_text_field( wp_unslash( $_GET['ccf_key'] ) ) : '';
		// phpcs:enable

		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
		nocache_headers();

		$signed = $expires >= time() && '' !== $key && hash_equals( self::sign( $attachment_id, $expires ), $key );

		if ( ! $signed ) {
			if ( ! is_user_logged_in() ) {
				auth_redirect();
			}

			if ( ! $attachment_id || ! self::is_private( $attachment_id ) || ! self::can_view( $attachment_id ) ) {
				wp_die( esc_html__( 'You do not have permission to open this file.', 'custom-contact-forms' ), '', array( 'response' => 403 ) );
			}
		}

		$file = self::is_private( $attachment_id ) ? get_attached_file( $attachment_id ) : '';

		if ( ! $file || ! is_file( $file ) || ! is_readable( $file ) ) {
			wp_die( esc_html__( 'This file is no longer available.', 'custom-contact-forms' ), '', array( 'response' => 404 ) );
		}

		$type   = (string) get_post_mime_type( $attachment_id );
		$inline = in_array( $type, array( 'image/jpeg', 'image/png', 'image/gif', 'image/webp', 'application/pdf', 'text/plain' ), true );
		$name   = str_replace( array( '"', '\\', "\r", "\n" ), '', wp_basename( $file ) );

		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}

		header( 'Content-Type: ' . ( $inline ? $type : 'application/octet-stream' ) );
		header( 'Content-Disposition: ' . ( $inline ? 'inline' : 'attachment' ) . '; filename="' . $name . '"; filename*=UTF-8\'\'' . rawurlencode( $name ) );
		header( 'Content-Length: ' . filesize( $file ) );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'X-Robots-Tag: noindex, nofollow' );
		header( 'Referrer-Policy: no-referrer' );

		readfile( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile
		exit;
	}

	/* ------------------------------------------------------------------ */
	/* Keeping form uploads out of public lists                             */
	/* ------------------------------------------------------------------ */

	/**
	 * Leave form uploads out of /wp/v2/media for people who can't manage
	 * other people's content.
	 *
	 * @param array $args Query arguments.
	 * @return array
	 */
	public function hide_from_rest( $args ) {
		if ( ! current_user_can( 'edit_others_posts' ) ) {
			$args['ccf_hide_form_files'] = true;
			$args['suppress_filters']    = false;
		}

		return $args;
	}

	/**
	 * Refuse requests for a single form upload in the REST API.
	 *
	 * @param mixed           $response Response so far.
	 * @param array           $handler  Route handler.
	 * @param WP_REST_Request $request  Request.
	 * @return mixed
	 */
	public function guard_rest_request( $response, $handler, $request ) {
		if ( is_wp_error( $response ) || ! preg_match( '#^/wp/v2/media/(\d+)(/|$)#', $request->get_route(), $match ) ) {
			return $response;
		}

		if ( self::is_form_file( (int) $match[1] ) && ! self::can_view( (int) $match[1] ) ) {
			return new WP_Error( 'rest_forbidden', __( 'Sorry, you are not allowed to do that.', 'custom-contact-forms' ), array( 'status' => rest_authorization_required_code() ) );
		}

		return $response;
	}

	/**
	 * Empty a form upload's details if it reaches a response another way.
	 *
	 * @param WP_REST_Response $response   Response.
	 * @param WP_Post          $attachment Attachment.
	 * @return WP_REST_Response
	 */
	public function guard_rest_item( $response, $attachment ) {
		if ( self::is_form_file( $attachment->ID ) && ! self::can_view( $attachment->ID ) ) {
			return new WP_REST_Response( array( 'id' => (int) $attachment->ID ) );
		}

		return $response;
	}

	/**
	 * Leave form uploads out of the media picker for the same people.
	 *
	 * @param array $args Query arguments.
	 * @return array
	 */
	public function hide_from_library( $args ) {
		return $this->hide_from_rest( $args );
	}

	/**
	 * And out of the Media screen's list view.
	 *
	 * @param WP_Query $query Query.
	 */
	public function hide_from_library_list( $query ) {
		if ( is_admin() && $query->is_main_query() && 'attachment' === $query->get( 'post_type' ) && ! current_user_can( 'edit_others_posts' ) ) {
			$query->set( 'ccf_hide_form_files', true );
		}
	}

	/**
	 * The condition behind ccf_hide_form_files.
	 *
	 * @param string   $where WHERE clause.
	 * @param WP_Query $query Query.
	 * @return string
	 */
	public function hide_where( $where, $query ) {
		global $wpdb;

		if ( ! $query->get( 'ccf_hide_form_files' ) ) {
			return $where;
		}

		$where .= " AND NOT EXISTS ( SELECT 1 FROM {$wpdb->posts} ccf_entry WHERE ccf_entry.ID = {$wpdb->posts}.post_parent AND ccf_entry.post_type = 'ccf_submission' )";
		$where .= $wpdb->prepare(
			" AND NOT EXISTS ( SELECT 1 FROM {$wpdb->postmeta} ccf_private WHERE ccf_private.post_id = {$wpdb->posts}.ID AND ccf_private.meta_key IN ( %s, %s ) )", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			self::META,
			'_ccfp_pending'
		);

		return $where;
	}

	/**
	 * No public attachment page for form uploads. Also sends links from
	 * older emails to a moved file's new address.
	 */
	public function guard_attachment_page() {
		if ( is_attachment() ) {
			$attachment_id = (int) get_queried_object_id();

			if ( self::is_form_file( $attachment_id ) && ! self::can_view( $attachment_id ) ) {
				global $wp_query;

				$wp_query->set_404();
				status_header( 404 );
				nocache_headers();
				remove_action( 'template_redirect', 'redirect_canonical' );
			}
			return;
		}

		if ( is_404() ) {
			$this->redirect_old_link();
		}
	}

	/**
	 * No embed details for form uploads.
	 *
	 * @param array|false $data Embed data.
	 * @param WP_Post     $post Post.
	 * @return array|false
	 */
	public function guard_oembed( $data, $post ) {
		return $post && self::is_form_file( $post->ID ) && ! self::can_view( $post->ID ) ? false : $data;
	}

	/**
	 * Send an old direct link to the permission-checked address.
	 */
	private function redirect_old_link() {
		$uploads = wp_get_upload_dir();
		$base    = trailingslashit( (string) wp_parse_url( $uploads['baseurl'], PHP_URL_PATH ) );
		$path    = isset( $_SERVER['REQUEST_URI'] ) ? rawurldecode( (string) wp_parse_url( wp_unslash( $_SERVER['REQUEST_URI'] ), PHP_URL_PATH ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput

		if ( '/' === $base || 0 !== strpos( $path, $base ) ) {
			return;
		}

		$relative = substr( $path, strlen( $base ) );
		$found    = get_posts(
			array(
				'post_type'      => 'attachment',
				'post_status'    => 'any',
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					array(
						'key'     => self::OLD_PATH_META,
						'value'   => array_unique( array( $relative, preg_replace( '/-\d+x\d+(\.[a-z0-9]+)$/i', '$1', $relative ) ) ),
						'compare' => 'IN',
					),
				),
			)
		);

		if ( $found ) {
			nocache_headers();
			wp_safe_redirect( self::url( $found[0] ) );
			exit;
		}
	}

	/* ------------------------------------------------------------------ */
	/* Moving older uploads                                                 */
	/* ------------------------------------------------------------------ */

	/**
	 * Keep the background move going until every older upload is handled.
	 */
	public function schedule() {
		if ( ! get_option( self::DONE_OPTION ) && ! wp_next_scheduled( self::CRON ) ) {
			wp_schedule_single_event( time() + 30, self::CRON );
		}
	}

	/**
	 * Move a small batch of older uploads.
	 */
	public function move_some() {
		if ( get_option( self::DONE_OPTION ) || get_transient( 'ccf_moving_files' ) ) {
			return;
		}

		set_transient( 'ccf_moving_files', 1, 2 * MINUTE_IN_SECONDS );

		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT f.ID FROM {$wpdb->posts} f
				INNER JOIN {$wpdb->posts} e ON e.ID = f.post_parent AND e.post_type = 'ccf_submission'
				WHERE f.post_type = 'attachment'
				AND NOT EXISTS ( SELECT 1 FROM {$wpdb->postmeta} m WHERE m.post_id = f.ID AND m.meta_key IN ( %s, %s ) )
				ORDER BY f.ID DESC LIMIT 20",
				self::META,
				self::CHECKED_META
			)
		);

		foreach ( $ids as $id ) {
			if ( ! $this->move( (int) $id ) ) {
				update_post_meta( (int) $id, self::CHECKED_META, 1 );
			}
		}

		if ( ! $ids ) {
			update_option( self::DONE_OPTION, CCF_VERSION, true );
			wp_clear_scheduled_hook( self::CRON );
		}

		delete_transient( 'ccf_moving_files' );
	}

	/**
	 * Move one older upload into the private folder. If anything can't be
	 * moved, everything is put back and the file stays where it was.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return bool
	 */
	private function move( $attachment_id ) {
		$uploads  = wp_get_upload_dir();
		$base     = trailingslashit( wp_normalize_path( $uploads['basedir'] ) );
		$file     = wp_normalize_path( (string) get_attached_file( $attachment_id, true ) );
		$entry_id = (int) wp_get_post_parent_id( $attachment_id );
		$form_id  = (int) wp_get_post_parent_id( $entry_id );
		$data     = get_post_meta( $entry_id, 'ccf_submission_data', true );
		$data     = is_array( $data ) ? $data : array();

		// Signatures already have a random name and are shown in emails.
		if ( ! is_file( $file ) || 0 !== strpos( $file, $base ) || 0 === strpos( basename( $file ), 'ccf-signature-' ) ) {
			return false;
		}

		$slug = '';
		foreach ( $data as $key => $value ) {
			if ( is_array( $value ) && isset( $value['id'], $value['url'] ) && (int) $value['id'] === $attachment_id ) {
				$slug = (string) $key;
			}
		}

		if ( self::is_published_by_form( $form_id, $slug ) || $this->used_on_site( $attachment_id, substr( $file, strlen( $base ) ) )
			|| ! apply_filters( 'ccf_private_uploads', true, $form_id, 0 ) || ! self::prepare_folder() ) {
			return false;
		}

		$old_dir = trailingslashit( dirname( $file ) );
		$subdir  = self::new_subdir();
		$new_dir = trailingslashit( untrailingslashit( $base ) . $subdir );
		$meta    = wp_get_attachment_metadata( $attachment_id, true );
		$names   = array( basename( $file ) );

		if ( is_array( $meta ) ) {
			if ( ! empty( $meta['original_image'] ) ) {
				$names[] = basename( $meta['original_image'] );
			}
			foreach ( isset( $meta['sizes'] ) && is_array( $meta['sizes'] ) ? $meta['sizes'] : array() as $size ) {
				if ( ! empty( $size['file'] ) ) {
					$names[] = basename( $size['file'] );
				}
			}
		}

		if ( ! wp_mkdir_p( $new_dir ) ) {
			return false;
		}

		$moved = array();
		foreach ( array_unique( $names ) as $name ) {
			if ( ! file_exists( $old_dir . $name ) ) {
				continue;
			}

			if ( ! @rename( $old_dir . $name, $new_dir . $name ) ) { // phpcs:ignore
				foreach ( $moved as $back ) {
					@rename( $new_dir . $back, $old_dir . $back ); // phpcs:ignore
				}
				@rmdir( $new_dir ); // phpcs:ignore
				return false;
			}
			$moved[] = $name;
		}

		$new_relative = ltrim( $subdir, '/' ) . '/' . basename( $file );

		update_post_meta( $attachment_id, self::OLD_PATH_META, wp_slash( substr( $file, strlen( $base ) ) ) );
		update_post_meta( $attachment_id, '_wp_attached_file', wp_slash( $new_relative ) );
		update_post_meta( $attachment_id, self::META, 1 );

		if ( is_array( $meta ) && isset( $meta['file'] ) ) {
			$meta['file'] = $new_relative;
			update_post_meta( $attachment_id, '_wp_attachment_metadata', wp_slash( $meta ) );
		}

		if ( '' !== $slug ) {
			$data[ $slug ]['url'] = self::url( $attachment_id );
			update_post_meta( $entry_id, 'ccf_submission_data', wp_slash( $data ) );
		}

		return true;
	}

	/**
	 * Whether the site uses an upload in its own content.
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $relative      Path inside uploads.
	 * @return bool
	 */
	private function used_on_site( $attachment_id, $relative ) {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		$featured = $wpdb->get_var( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_thumbnail_id' AND meta_value = %s LIMIT 1", (string) $attachment_id ) );

		if ( $featured ) {
			return true;
		}

		$without_extension = preg_replace( '/\.[^.\/]+$/', '', $relative );

		return (bool) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts} WHERE post_status IN ( 'publish', 'private', 'draft', 'pending', 'future' ) AND post_type NOT IN ( 'ccf_submission', 'attachment', 'revision' ) AND post_content LIKE %s LIMIT 1",
				'%' . $wpdb->esc_like( '/' . $without_extension ) . '%'
			)
		);
		// phpcs:enable
	}

	/**
	 * Return singleton instance of class.
	 *
	 * @return CCF_Private_Files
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
