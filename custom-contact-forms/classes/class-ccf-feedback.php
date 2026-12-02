<?php
/**
 * Deactivation feedback survey.
 *
 * When a user clicks "Deactivate" on the plugins screen, a short optional
 * survey asks why. If they choose to submit, the reason is emailed to the
 * maintainer via the site's own wp_mail() - no external server is contacted,
 * and nothing is sent unless the user explicitly clicks "Submit & Deactivate."
 * A "Skip & Deactivate" option sends nothing.
 *
 * @package Custom_Contact_Forms
 * @author  Dmitry Alexander
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CCF_Feedback {

	/**
	 * Where feedback is emailed.
	 *
	 * @var string
	 */
	private $admin_email = 'admin@oiopublisher.com';

	/**
	 * This plugin's basename (folder/file.php).
	 *
	 * @var string
	 */
	private $plugin_basename = '';

	/**
	 * Singleton.
	 *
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

	/**
	 * Hook things up.
	 */
	public function setup() {
		$this->plugin_basename = plugin_basename( CCF_PLUGIN_DIR . 'custom-contact-forms.php' );

		add_action( 'admin_footer-plugins.php', array( $this, 'render_modal' ) );
		add_action( 'wp_ajax_ccf_deactivation_feedback', array( $this, 'handle_feedback' ) );
	}

	/**
	 * Copy for the Pro feature match shown after the survey.
	 *
	 * Returns an empty set when the Pro add-on is active, which disables the
	 * match path entirely rather than telling an existing customer about
	 * features they already have.
	 *
	 * @since 7.15.0
	 * @return array
	 */
	private function get_pro_copy() {
		if ( defined( 'CCFP_VERSION' ) ) {
			return array();
		}

		return array(
			'url'        => ccf_pro_url( 'deactivation-survey' ),
			'signature'  => __( 'Before you go: Custom Contact Forms has a free signature field. Open any form, add Signature from the field list, and people can sign with a finger, mouse or stylus.', 'custom-contact-forms' ),
			'payments'   => __( 'Before you go: Custom Contact Forms Pro takes Stripe payments on the form itself. Cards, Apple Pay and Google Pay, with no cart or checkout page.', 'custom-contact-forms' ),
			'pdf'        => __( 'Before you go: Custom Contact Forms Pro attaches a PDF receipt to notification emails, and any submission can be downloaded as a PDF.', 'custom-contact-forms' ),
			'multistep'  => __( 'Before you go: Custom Contact Forms Pro splits long forms into steps, with a progress bar and validation on each step.', 'custom-contact-forms' ),
			'survey'     => __( 'Before you go: Custom Contact Forms Pro adds survey grids and star rating fields.', 'custom-contact-forms' ),
			'agreements' => __( 'Before you go: Custom Contact Forms Pro has a consent field that records the exact terms someone agreed to, and PDF receipts that include the signature. Waiver and agreement templates are included.', 'custom-contact-forms' ),
		);
	}

	/**
	 * The survey reason options.
	 *
	 * @return array
	 */
	private function reasons() {
		return array(
			'found_better'  => __( 'I found a better plugin', 'custom-contact-forms' ),
			'not_working'   => __( "It didn't work the way I expected", 'custom-contact-forms' ),
			'too_complex'   => __( 'It was too complicated to set up', 'custom-contact-forms' ),
			'temporary'     => __( 'Only needed it temporarily', 'custom-contact-forms' ),
			'no_longer'     => __( 'I no longer need a contact form', 'custom-contact-forms' ),
			'other'         => __( 'Other', 'custom-contact-forms' ),
		);
	}

	/**
	 * Follow-up choices when someone picks "It didn't work the way I
	 * expected", so the report says what went wrong (7.22.0).
	 *
	 * @return array
	 */
	private function problems() {
		return array(
			'email'   => __( "Emails from the form didn't arrive", 'custom-contact-forms' ),
			'look'    => __( "The form didn't look right on my site", 'custom-contact-forms' ),
			'submit'  => __( "The form didn't send", 'custom-contact-forms' ),
			'feature' => __( "It couldn't do something I needed", 'custom-contact-forms' ),
			'error'   => __( 'I saw an error', 'custom-contact-forms' ),
			'other'   => __( 'Something else', 'custom-contact-forms' ),
		);
	}

	/**
	 * Comment box wording for each reason and problem.
	 *
	 * @return array
	 */
	private function placeholders() {
		return array(
			''                => __( 'Anything we could do better? (optional)', 'custom-contact-forms' ),
			'found_better'    => __( 'Which plugin, and what does it do better? (optional)', 'custom-contact-forms' ),
			'not_working'     => __( 'What did you expect it to do? (optional)', 'custom-contact-forms' ),
			'too_complex'     => __( 'Which part was hard to set up? (optional)', 'custom-contact-forms' ),
			'problem_email'   => __( 'Did any email arrive, or none at all? (optional)', 'custom-contact-forms' ),
			'problem_look'    => __( 'What looked wrong? Your theme name helps. (optional)', 'custom-contact-forms' ),
			'problem_submit'  => __( 'What happened when you clicked Submit? (optional)', 'custom-contact-forms' ),
			'problem_feature' => __( 'What did you need it to do? (optional)', 'custom-contact-forms' ),
			'problem_error'   => __( 'Where did you see the error? (optional)', 'custom-contact-forms' ),
			'problem_other'   => __( 'What did you expect it to do? (optional)', 'custom-contact-forms' ),
		);
	}

	/**
	 * Render the modal markup, styles, and behavior on the plugins screen.
	 */
	public function render_modal() {
		$nonce = wp_create_nonce( 'ccf_deactivation_feedback' );
		?>
		<div id="ccf-deactivate-overlay" class="ccf-deactivate-overlay" style="display:none;">
			<div class="ccf-deactivate-box" role="dialog" aria-modal="true" aria-labelledby="ccf-deactivate-title">
				<div class="ccf-deactivate-head">
					<h3 id="ccf-deactivate-title"><?php esc_html_e( 'Quick question before you go', 'custom-contact-forms' ); ?></h3>
					<button type="button" class="ccf-deactivate-close" aria-label="<?php esc_attr_e( 'Close', 'custom-contact-forms' ); ?>">&times;</button>
				</div>
				<p class="ccf-deactivate-sub"><?php esc_html_e( "If you have a moment, what's the main reason you're deactivating? This is optional and helps us improve.", 'custom-contact-forms' ); ?></p>

				<ul class="ccf-deactivate-reasons">
					<?php foreach ( $this->reasons() as $key => $label ) : ?>
						<li>
							<label>
								<input type="radio" name="ccf_deactivate_reason" value="<?php echo esc_attr( $key ); ?>" />
								<span><?php echo esc_html( $label ); ?></span>
							</label>
						</li>
					<?php endforeach; ?>
				</ul>

				<div id="ccf-deactivate-problem" hidden>
					<p class="ccf-deactivate-problemlead"><?php esc_html_e( 'What went wrong?', 'custom-contact-forms' ); ?></p>
					<ul class="ccf-deactivate-problems">
						<?php foreach ( $this->problems() as $key => $label ) : ?>
							<li>
								<label>
									<input type="radio" name="ccf_deactivate_problem" value="<?php echo esc_attr( $key ); ?>" />
									<span><?php echo esc_html( $label ); ?></span>
								</label>
							</li>
						<?php endforeach; ?>
					</ul>
					<div id="ccf-deactivate-emailhelp" hidden>
						<p>
							<?php esc_html_e( 'This is usually the site\'s email sending, not the form. Your entries are still saved under Forms > Submissions. Send a test email under Forms > Settings > Email Diagnostics, and if it fails, an SMTP plugin fixes it.', 'custom-contact-forms' ); ?>
						</p>
						<p><a href="<?php echo esc_url( admin_url( 'edit.php?post_type=ccf_form&page=ccf-settings' ) ); ?>" class="button" target="_blank" rel="noopener"><?php esc_html_e( 'Open Email Diagnostics', 'custom-contact-forms' ); ?></a></p>
					</div>
				</div>

				<textarea id="ccf-deactivate-comment" rows="3" placeholder="<?php esc_attr_e( 'Anything we could do better? (optional)', 'custom-contact-forms' ); ?>"></textarea>

				<div id="ccf-deactivate-match" hidden>
					<p class="ccf-deactivate-matchlead"></p>
					<p class="ccf-deactivate-matchactions">
						<a href="#" class="button button-primary" id="ccf-deactivate-matchlink" target="_blank" rel="noopener"><?php esc_html_e( 'Show me', 'custom-contact-forms' ); ?></a>
						<button type="button" class="button" id="ccf-deactivate-matchskip"><?php esc_html_e( 'No thanks, deactivate', 'custom-contact-forms' ); ?></button>
					</p>
				</div>

				<div id="ccf-deactivate-error-wrap" hidden>
					<p class="ccf-deactivate-errorlead"><?php esc_html_e( 'Saw an error message? Paste it below and we will look into it. Error messages usually name the file and line, which is most of the fix.', 'custom-contact-forms' ); ?></p>
					<textarea id="ccf-deactivate-error" rows="3" placeholder="<?php esc_attr_e( 'Paste the error message here (optional)', 'custom-contact-forms' ); ?>"></textarea>
				</div>

				<div class="ccf-deactivate-actions">
					<button type="button" class="button button-primary" id="ccf-deactivate-submit"><?php esc_html_e( 'Submit &amp; Deactivate', 'custom-contact-forms' ); ?></button>
					<a href="#" class="ccf-deactivate-skip" id="ccf-deactivate-skip"><?php esc_html_e( 'Skip &amp; Deactivate', 'custom-contact-forms' ); ?></a>
				</div>

				<p class="ccf-deactivate-review">
					<?php esc_html_e( 'Whatever your reason, a review on WordPress.org helps other site owners decide, and helps us improve Custom Contact Forms.', 'custom-contact-forms' ); ?>
					<a href="<?php echo esc_url( CCF_Review_Request::REVIEW_URL ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Leave a review', 'custom-contact-forms' ); ?></a>
				</p>
			</div>
		</div>

		<style>
			.ccf-deactivate-overlay{position:fixed;inset:0;z-index:100000;background:rgba(0,0,0,.5);display:flex;align-items:center;justify-content:center;}
			.ccf-deactivate-box{background:#fff;width:460px;max-width:92vw;border-radius:10px;box-shadow:0 10px 40px rgba(0,0,0,.25);padding:22px 24px 20px;}
			.ccf-deactivate-head{display:flex;align-items:center;justify-content:space-between;}
			.ccf-deactivate-head h3{margin:0;font-size:17px;color:#1d2327;}
			.ccf-deactivate-close{background:none;border:0;font-size:22px;line-height:1;color:#787c82;cursor:pointer;padding:0 2px;}
			.ccf-deactivate-sub{color:#646970;font-size:13px;margin:8px 0 14px;}
			.ccf-deactivate-reasons{margin:0 0 12px;}
			.ccf-deactivate-reasons li{margin:0 0 8px;}
			.ccf-deactivate-reasons label{display:flex;align-items:center;gap:8px;font-size:13px;color:#2c3338;cursor:pointer;}
			#ccf-deactivate-comment,#ccf-deactivate-error{width:100%;box-sizing:border-box;border:1px solid #dcdcde;border-radius:6px;padding:8px 10px;font-size:13px;resize:vertical;}
			#ccf-deactivate-error-wrap{margin-top:10px;}
			.ccf-deactivate-errorlead{margin:0 0 6px;font-size:12px;color:#646970;}
			#ccf-deactivate-match{margin-top:14px;padding:12px 14px;background:#f3faf7;border:1px solid #d1ede2;border-radius:6px;}
			.ccf-deactivate-matchlead{margin:0 0 10px;font-size:13px;color:#1d2327;}
			.ccf-deactivate-matchactions{margin:0;display:flex;gap:8px;flex-wrap:wrap;}
			.ccf-deactivate-actions{display:flex;align-items:center;gap:14px;margin-top:16px;}
			.ccf-deactivate-skip{color:#787c82;font-size:13px;text-decoration:none;}
			.ccf-deactivate-skip:hover{color:#d63638;}
			.ccf-deactivate-problemlead{margin:0 0 8px;font-size:13px;font-weight:600;color:#1d2327;}
			.ccf-deactivate-problems{margin:0 0 12px 24px;}
			.ccf-deactivate-problems li{margin:0 0 6px;}
			.ccf-deactivate-problems label{display:flex;align-items:center;gap:8px;font-size:13px;color:#2c3338;cursor:pointer;}
			#ccf-deactivate-emailhelp{margin:0 0 12px;padding:10px 12px;background:#f0f6fc;border:1px solid #c5d9ed;border-radius:6px;font-size:12px;color:#1d2327;}
			#ccf-deactivate-emailhelp p{margin:0 0 8px;}
			#ccf-deactivate-emailhelp p:last-child{margin:0;}
			.ccf-deactivate-review{margin:14px 0 0;padding-top:12px;border-top:1px solid #f0f0f1;font-size:12px;color:#646970;}
		</style>

		<script>
		( function () {
			var basename = <?php echo wp_json_encode( $this->plugin_basename ); ?>;
			var nonce = <?php echo wp_json_encode( $nonce ); ?>;
			var deactivateUrl = '';
			var proCopy = <?php echo wp_json_encode( $this->get_pro_copy() ); ?>;

			var overlay = document.getElementById( 'ccf-deactivate-overlay' );
			if ( ! overlay ) { return; }

			// Find this plugin's Deactivate link on the plugins screen.
			var row = document.querySelector( 'tr[data-plugin="' + basename + '"]' );
			var link = row ? row.querySelector( '.deactivate a' ) : null;

			if ( link ) {
				link.addEventListener( 'click', function ( e ) {
					e.preventDefault();
					deactivateUrl = link.getAttribute( 'href' );
					overlay.style.display = 'flex';
				} );
			}

			function go() { if ( deactivateUrl ) { window.location.href = deactivateUrl; } }
			function close() { overlay.style.display = 'none'; }

			overlay.querySelector( '.ccf-deactivate-close' ).addEventListener( 'click', close );
			overlay.addEventListener( 'click', function ( e ) { if ( e.target === overlay ) { close(); } } );

			// Someone reporting a fault has the error on screen in another tab.
			// Ask for it then, rather than leaving "it didn't work" as the whole
			// report - the text usually names the file and line.
			var errorWrap = document.getElementById( 'ccf-deactivate-error-wrap' );
			var commentBox = document.getElementById( 'ccf-deactivate-comment' );

			// Ask a follow-up for "didn't work", and word the comment box to
			// match the reason so a one-line answer is still useful.
			var problemWrap = document.getElementById( 'ccf-deactivate-problem' );
			var emailHelp = document.getElementById( 'ccf-deactivate-emailhelp' );
			var placeholders = <?php echo wp_json_encode( $this->placeholders() ); ?>;

			function pickedProblem() {
				var p = overlay.querySelector( 'input[name="ccf_deactivate_problem"]:checked' );
				return p ? p.value : '';
			}

			function updateFollowUp() {
				var picked = overlay.querySelector( 'input[name="ccf_deactivate_reason"]:checked' );
				var reason = picked ? picked.value : '';
				var problem = 'not_working' === reason ? pickedProblem() : '';
				var key = problem ? 'problem_' + problem : reason;

				problemWrap.hidden = 'not_working' !== reason;
				emailHelp.hidden = 'email' !== problem;
				commentBox.placeholder = placeholders[ key ] || placeholders[''];
			}

			function maybeRevealError() {
				var picked = overlay.querySelector( 'input[name="ccf_deactivate_reason"]:checked' );
				var reason = picked ? picked.value : '';
				var typed = ( commentBox.value || '' ).toLowerCase();
				var problem = 'not_working' === reason ? pickedProblem() : '';

				updateFollowUp();

				var wants = 'error' === problem || 'submit' === problem || 'other' === reason ||
					typed.indexOf( 'error' ) !== -1 ||
					typed.indexOf( 'broke' ) !== -1 ||
					typed.indexOf( 'crash' ) !== -1 ||
					typed.indexOf( 'white screen' ) !== -1 ||
					typed.indexOf( 'fatal' ) !== -1;

				errorWrap.hidden = ! wants;
			}

			overlay.querySelectorAll( 'input[name="ccf_deactivate_reason"], input[name="ccf_deactivate_problem"]' ).forEach( function ( input ) {
				input.addEventListener( 'change', maybeRevealError );
			} );
			commentBox.addEventListener( 'input', maybeRevealError );

			document.getElementById( 'ccf-deactivate-skip' ).addEventListener( 'click', function ( e ) {
				e.preventDefault();
				go();
			} );

			// People who leave because a feature seemed missing have just told
			// us, in their own words, what they were looking for. Where that
			// names something Pro does, say so once. It never blocks the
			// deactivation - they have already decided.
			var proMatches = [
				{ re: /\bsign|signature|e-?sign|initial\b/i, msg: proCopy.signature },
				{ re: /\bpay|payment|stripe|checkout|charge|deposit|invoice|credit card\b/i, msg: proCopy.payments },
				{ re: /\bpdf|receipt\b/i, msg: proCopy.pdf },
				{ re: /\bmulti[- ]?step|multi[- ]?page|wizard|page break\b/i, msg: proCopy.multistep },
				{ re: /\bsurvey|likert|rating|star\b/i, msg: proCopy.survey },
				{ re: /\bwaiver|agreement|terms|consent|contract\b/i, msg: proCopy.agreements }
			];

			function findProMatch( text ) {
				if ( ! text || ! text.trim() ) { return ''; }
				for ( var i = 0; i < proMatches.length; i++ ) {
					if ( proMatches[ i ].re.test( text ) ) { return proMatches[ i ].msg; }
				}
				return '';
			}

			var matchWrap = document.getElementById( 'ccf-deactivate-match' );
			var matchLead = matchWrap.querySelector( '.ccf-deactivate-matchlead' );
			var matchLink = document.getElementById( 'ccf-deactivate-matchlink' );
			var matchShown = false;

			matchLink.href = proCopy.url;
			document.getElementById( 'ccf-deactivate-matchskip' ).addEventListener( 'click', function () {
				send();
			} );

			function send() {
				var checked = overlay.querySelector( 'input[name="ccf_deactivate_reason"]:checked' );
				var reason = checked ? checked.value : '';
				var comment = document.getElementById( 'ccf-deactivate-comment' ).value || '';
				var errorText = document.getElementById( 'ccf-deactivate-error' ).value || '';
				var problem = 'not_working' === reason ? pickedProblem() : '';

				// Nothing selected and nothing written - just deactivate, send nothing.
				if ( ! reason && ! comment.trim() && ! errorText.trim() ) { go(); return; }

				var body = new URLSearchParams();
				body.append( 'action', 'ccf_deactivation_feedback' );
				body.append( 'nonce', nonce );
				body.append( 'reason', reason );
				body.append( 'problem', problem );
				body.append( 'comment', comment );
				body.append( 'error_text', errorText );

				fetch( ajaxurl, {
					method: 'POST',
					credentials: 'same-origin',
					headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
					body: body.toString()
				} ).then( go ).catch( go );
			}

			document.getElementById( 'ccf-deactivate-submit' ).addEventListener( 'click', function () {
				var comment = document.getElementById( 'ccf-deactivate-comment' ).value || '';
				var msg = matchShown ? '' : findProMatch( comment );

				if ( msg ) {
					matchShown = true;
					matchLead.textContent = msg;
					matchWrap.hidden = false;
					return;
				}

				send();
			} );
		} )();
		</script>
		<?php
	}

	/**
	 * Receive the survey submission and email it. Only reached when the user
	 * explicitly submits.
	 */
	public function handle_feedback() {
		if ( ! current_user_can( 'activate_plugins' ) || ! check_ajax_referer( 'ccf_deactivation_feedback', 'nonce', false ) ) {
			wp_send_json_error();
		}

		$reasons = $this->reasons();
		$key     = isset( $_POST['reason'] ) ? sanitize_key( wp_unslash( $_POST['reason'] ) ) : '';
		$reason  = isset( $reasons[ $key ] ) ? $reasons[ $key ] : __( '(none given)', 'custom-contact-forms' );
		$comment = isset( $_POST['comment'] ) ? sanitize_textarea_field( wp_unslash( $_POST['comment'] ) ) : '';

		$problems    = $this->problems();
		$problem_key = isset( $_POST['problem'] ) ? sanitize_key( wp_unslash( $_POST['problem'] ) ) : '';
		$problem     = isset( $problems[ $problem_key ] ) ? $problems[ $problem_key ] : '';

		// Capped: error output can run to hundreds of lines of stack trace, and
		// the first part is where the useful detail is.
		$error_text = isset( $_POST['error_text'] ) ? sanitize_textarea_field( wp_unslash( $_POST['error_text'] ) ) : '';
		$error_text = mb_substr( $error_text, 0, 2000 );

		$form_count = (int) wp_count_posts( 'ccf_form' )->publish;

		// A form count alone cannot tell "used it for a month and moved on"
		// apart from "built a form and never launched it" - which mean
		// opposite things. The submission count separates them.
		$submission_counts = wp_count_posts( 'ccf_submission' );
		$submissions       = isset( $submission_counts->publish ) ? (int) $submission_counts->publish : 0;

		// Forms in the trash keep their entries, so a site can show one young
		// form next to thousands of old entries. Report the trash count too.
		$form_counts = wp_count_posts( 'ccf_form' );
		$forms_trash = isset( $form_counts->trash ) ? (int) $form_counts->trash : 0;
		$forms_line  = (string) $form_count;

		if ( $forms_trash > 0 ) {
			$forms_line .= sprintf( ' (%d in trash)', $forms_trash );
		}

		// No install date has ever been stored, so two proxies are reported:
		// the oldest published form and the oldest saved entry. The oldest
		// entry is the better measure of how long the site has used CCF.
		$oldest_form  = $this->oldest_age( 'ccf_form', '(no forms created)' );
		$oldest_entry = $this->oldest_age( 'ccf_submission', '(no entries)' );

		// Entries in the last 24 hours. A large number here next to a young
		// form points to a spam flood rather than a long-time user.
		$recent = new WP_Query(
			array(
				'post_type'              => 'ccf_submission',
				'post_status'            => 'publish',
				'posts_per_page'         => 1,
				'fields'                 => 'ids',
				'no_found_rows'          => false,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
				'date_query'             => array(
					array(
						// An absolute GMT time, so the site's timezone setting
						// cannot shift the window when compared to post_date_gmt.
						'after'     => gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ),
						'column'    => 'post_date_gmt',
						'inclusive' => true,
					),
				),
			)
		);
		$entries_24h = (int) $recent->found_posts;

		$lines = array( 'Reason:  ' . $reason );

		if ( '' !== $problem ) {
			$lines[] = 'Problem: ' . $problem;
		}

		$lines[] = 'Comment: ' . ( $comment ? $comment : '(none)' );

		if ( '' !== trim( $error_text ) ) {
			$lines[] = '';
			$lines[] = 'Error reported:';
			$lines[] = $error_text;
		}

		$lines = array_merge( $lines, array(
			'',
			'Site:          ' . home_url(),
			'Forms:         ' . $forms_line,
			'Entries:       ' . $submissions,
			'Entries (24h): ' . $entries_24h,
			'Oldest form:   ' . $oldest_form,
			'Oldest entry:  ' . $oldest_entry,
			'Plugin:        ' . ( defined( 'CCF_VERSION' ) ? CCF_VERSION : '?' ),
			'WP:            ' . get_bloginfo( 'version' ),
			'PHP:           ' . PHP_VERSION,
		) );

		$subject = sprintf( 'CCF deactivation feedback: %s', '' !== $problem ? $reason . ' (' . $problem . ')' : $reason );

		wp_mail( $this->admin_email, $subject, implode( "\n", $lines ) );

		wp_send_json_success();
	}

	/**
	 * Age of the oldest published post of a type, as "N days" plus its date.
	 *
	 * @param string $post_type Post type to check.
	 * @param string $empty     Text to return when none exist.
	 * @return string
	 */
	private function oldest_age( $post_type, $empty ) {
		$oldest = get_posts(
			array(
				'post_type'        => $post_type,
				'post_status'      => 'publish',
				'posts_per_page'   => 1,
				'orderby'          => 'date',
				'order'            => 'ASC',
				'fields'           => 'ids',
				'suppress_filters' => true,
			)
		);

		if ( empty( $oldest ) ) {
			return $empty;
		}

		$time = (int) get_post_time( 'U', true, $oldest[0] );
		$days = (int) floor( ( time() - $time ) / DAY_IN_SECONDS );

		return sprintf( '%d day%s (%s)', $days, 1 === $days ? '' : 's', gmdate( 'Y-m-d', $time ) );
	}
}
