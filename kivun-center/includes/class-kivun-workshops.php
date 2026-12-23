<?php
/**
 * Workshop registration and shared lead form AJAX handlers.
 *
 * @package Kivun
 */

defined( 'ABSPATH' ) || exit;

/**
 * Handles workshop registrations and the shared "lead / interest" form
 * used by both workshops and courses.
 *
 * Lead flow: visitor submits interest → stored as type='lead' → email to admin.
 * Workshop flow: same as lead — rep calls back.
 */
class Kivun_Workshops {

	/**
	 * Register the lead submission AJAX hooks.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_action( 'wp_ajax_kivun_submit_lead', array( __CLASS__, 'ajax_submit_lead' ) );
		add_action( 'wp_ajax_nopriv_kivun_submit_lead', array( __CLASS__, 'ajax_submit_lead' ) );

		// Where a workshop's sign-up stands, on its own page: a shortcode for
		// a page built in Elementor, and above the content for one that is not.
		add_shortcode( 'kivun_session_status', array( __CLASS__, 'session_status_shortcode' ) );
		add_filter( 'the_content', array( __CLASS__, 'prepend_session_status' ) );
	}

	/**
	 * Workshops whose notice is already on this page, so the shortcode and
	 * the content filter never print it twice.
	 *
	 * @var array<int,bool>
	 */
	private static array $shown = array();

	/**
	 * The notice saying where a workshop's sign-up stands.
	 *
	 * Before the date: until when this cycle takes sign-ups. After it: that
	 * sign-ups now go to the next cycle — and, for a recurring workshop
	 * ("סדנה שוטפת") with a date set, when that cycle opens.
	 *
	 * @param int $post_id The workshop (kivun_session) post ID.
	 * @return string Escaped HTML, or '' when there is nothing to say.
	 */
	public static function session_status_html( int $post_id ): string {
		if ( 'kivun_session' !== get_post_type( $post_id ) ) {
			return '';
		}

		$cycle = kivun_session_cycle( $post_id );
		if ( 'none' === $cycle['state'] ) {
			return '';
		}

		if ( '' !== $cycle['date'] ) {
			// A recurring workshop with dates: sign-up is for the nearest,
			// and the ones after it are named so nobody waits for a date
			// that is already on the calendar.
			$tone  = 'open';
			$title = sprintf(
				/* translators: %s: the workshop date sign-ups are for, e.g. 05/01/2027. */
				__( 'ההרשמה פתוחה למועד הקרוב: %s', 'kivun' ),
				kivun_display_date( $cycle['date'] )
			);
			$body = $cycle['later']
				? sprintf(
					/* translators: %s: the dates after the nearest one, e.g. 12/01/2027, 19/01/2027. */
					__( 'המועדים הבאים: %s', 'kivun' ),
					implode( ', ', array_map( 'kivun_display_date', $cycle['later'] ) )
				)
				: '';
		} elseif ( 'open' === $cycle['state'] ) {
			$tone  = 'open';
			$title = sprintf(
				/* translators: %s: the last day of sign-up, e.g. 20/11/2026. */
				__( 'ההרשמה למחזור הנוכחי פתוחה עד %s', 'kivun' ),
				kivun_display_date( $cycle['until'] )
			);
			$body = '';
		} elseif ( '' !== $cycle['next'] ) {
			$tone  = 'next';
			$title = sprintf(
				/* translators: %s: the day the next cycle opens, e.g. 01/12/2026. */
				__( 'המחזור הבא נפתח ב־%s', 'kivun' ),
				kivun_display_date( $cycle['next'] )
			);
			$body = __( 'ההרשמה למחזור הנוכחי נסגרה. אפשר להירשם כבר עכשיו — נשמור לך מקום במחזור הבא.', 'kivun' );
		} else {
			$tone  = 'next';
			$title = __( 'ההרשמה למחזור הנוכחי נסגרה', 'kivun' );
			$body  = __( 'אפשר להירשם כבר עכשיו למחזור הבא — נעדכן אותך כשייפתח.', 'kivun' );
		}

		self::$shown[ $post_id ] = true;

		return sprintf(
			'<div class="kivun-cycle kivun-cycle--%1$s" role="status">%2$s<span class="kivun-cycle__dot" aria-hidden="true"></span><div class="kivun-cycle__text"><strong class="kivun-cycle__title">%3$s</strong>%4$s</div></div>',
			esc_attr( $tone ),
			$cycle['recurring'] ? '<span class="kivun-cycle__tag">' . esc_html__( 'סדנה שוטפת', 'kivun' ) . '</span>' : '',
			esc_html( $title ),
			'' !== $body ? '<span class="kivun-cycle__body">' . esc_html( $body ) . '</span>' : ''
		);
	}

	/**
	 * `[kivun_session_status]`, or `[kivun_session_status id="123"]`.
	 *
	 * @param array|string $atts Shortcode attributes.
	 * @return string
	 */
	public static function session_status_shortcode( $atts ): string {
		$atts    = shortcode_atts( array( 'id' => 0 ), (array) $atts, 'kivun_session_status' );
		$post_id = absint( $atts['id'] );
		if ( ! $post_id ) {
			$post_id = (int) get_the_ID();
		}

		return $post_id ? self::session_status_html( $post_id ) : '';
	}

	/**
	 * Put the notice above a workshop's own content on its page, unless the
	 * shortcode has already placed it.
	 *
	 * @param string $content The post content.
	 * @return string
	 */
	public static function prepend_session_status( $content ) {
		if ( ! is_singular( 'kivun_session' ) || ! in_the_loop() || ! is_main_query() ) {
			return $content;
		}

		$post_id = (int) get_the_ID();
		if ( ! $post_id || isset( self::$shown[ $post_id ] ) || has_shortcode( (string) $content, 'kivun_session_status' ) ) {
			return $content;
		}

		return self::session_status_html( $post_id ) . $content;
	}

	/**
	 * Unified lead handler — covers:
	 *  - Course interest form  (post_type = kivun_course,    type = 'lead')
	 *  - Workshop registration (post_type = kivun_workshop,  type = 'workshop')
	 *
	 * @return void
	 */
	public static function ajax_submit_lead(): void {
		check_ajax_referer( 'kivun_nonce', 'nonce' );

		$post_id = absint( wp_unslash( $_POST['post_id'] ?? 0 ) );
		$data    = array(
			'name'              => sanitize_text_field( wp_unslash( $_POST['name'] ?? '' ) ),
			'email'             => sanitize_email( wp_unslash( $_POST['email'] ?? '' ) ),
			'phone'             => sanitize_text_field( wp_unslash( $_POST['phone'] ?? '' ) ),
			// Chosen from a list; "אחר" opens a box, and the city typed
			// there is the one stored.
			'city'              => Kivun_Cities::resolve(
				sanitize_text_field( wp_unslash( $_POST['city'] ?? '' ) ),
				sanitize_text_field( wp_unslash( $_POST['city_other'] ?? '' ) )
			),
			'gender'            => sanitize_text_field( wp_unslash( $_POST['gender'] ?? '' ) ),
			'marketing_consent' => empty( $_POST['marketing_consent'] ) ? 0 : 1,
			'privacy_consent'   => empty( $_POST['privacy_consent'] ) ? 0 : 1,
			'message'           => sanitize_textarea_field( wp_unslash( $_POST['message'] ?? '' ) ),
		);

		// Enforced here as well as in the markup: `required` is a convenience
		// for the person filling the form in, and anything posting to this
		// endpoint directly never saw it. A consent that can be skipped by
		// posting around the form is not a record of anything.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified above.
		if ( Kivun_Privacy_Consent::asked() && ! Kivun_Privacy_Consent::given( wp_unslash( $_POST ) ) ) {
			wp_send_json_error( array( 'message' => Kivun_Privacy_Consent::refusal() ) );
		}

		// This page's own questions, if it has any. Read and validated before
		// the lead is written: a required one that nobody answered must stop
		// the submission rather than be noticed later in the table.
		if ( Kivun_Custom_Forms::enabled( $post_id ) ) {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized per field in collect().
			$answers = Kivun_Custom_Forms::collect( $post_id, (array) wp_unslash( $_POST['kivun_q'] ?? array() ) );
			if ( is_wp_error( $answers ) ) {
				wp_send_json_error( array( 'message' => $answers->get_error_message() ) );
			}

			$data['answers'] = $answers;
			$data['message'] = Kivun_Custom_Forms::lines( $answers, $data['message'] );
		}

		$result = self::save_lead( $post_id, $data );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}

		$post_type = get_post_type( $post_id );
		$cycle     = 'kivun_session' === $post_type ? kivun_session_cycle( $post_id ) : array();
		if ( '' !== ( $cycle['date'] ?? '' ) ) {
			$msg = sprintf(
				/* translators: %s: the workshop date signed up for, e.g. 05/01/2027. */
				__( 'ההרשמה התקבלה למועד %s! נציג יצור איתך קשר בהקדם.', 'kivun' ),
				kivun_display_date( $cycle['date'] )
			);
		} elseif ( 'kivun_session' === $post_type && ! kivun_session_registration_open( $post_id ) && '' !== ( $cycle['next'] ?? '' ) ) {
			$msg = sprintf(
				/* translators: %s: the day the next cycle opens, e.g. 01/12/2026. */
				__( 'נרשמת למחזור הבא, שנפתח ב־%s. נעדכן אותך!', 'kivun' ),
				kivun_display_date( $cycle['next'] )
			);
		} elseif ( 'kivun_session' === $post_type && ! kivun_session_registration_open( $post_id ) ) {
			$msg = __( 'המחזור הנוכחי סגור — נרשמת לרשימה למחזור הבא. נעדכן אותך כשייפתח!', 'kivun' );
		} elseif ( in_array( $post_type, array( 'kivun_workshop', 'kivun_session', 'kivun_event' ), true ) ) {
			$msg = __( 'ההרשמה התקבלה! נציג יצור איתך קשר בהקדם.', 'kivun' );
		} else {
			$msg = __( 'פנייתך התקבלה! נציג יצור איתך קשר בהקדם לפרטים נוספים.', 'kivun' );
		}

		wp_send_json_success( array( 'message' => $msg ) );
	}

	/**
	 * Validate and store a lead/registration: capacity (workshops/landing pages),
	 * de-duplication, DB row, mailer, and the kivun_after_lead hook.
	 *
	 * Shared by the built-in AJAX form and the Elementor Forms lead action so
	 * both paths run the exact same pipeline.
	 *
	 * @param int    $post_id The course or landing-page (kivun_workshop) ID.
	 * @param array  $data    Associative data: name, email, phone, message.
	 * @param string $context Where the lead came from. 'board' is the jobs
	 *                        board, which is an archive and not a post, so it
	 *                        is named rather than pointed at.
	 * @return true|\WP_Error True on success, WP_Error with a user message on failure.
	 */
	public static function save_lead( int $post_id, array $data, string $context = '' ) {
		$name    = sanitize_text_field( $data['name'] ?? '' );
		$email   = sanitize_email( $data['email'] ?? '' );
		$phone   = sanitize_text_field( $data['phone'] ?? '' );
		$city    = sanitize_text_field( $data['city'] ?? '' );
		$gender  = sanitize_text_field( $data['gender'] ?? '' );
		$consent = empty( $data['marketing_consent'] ) ? 0 : 1;
		$agreed  = empty( $data['privacy_consent'] ) ? 0 : 1;
		$message = sanitize_textarea_field( $data['message'] ?? '' );

		if ( ! $name || ! $phone ) {
			return new \WP_Error( 'kivun_invalid', __( 'נא למלא שם וטלפון.', 'kivun' ) );
		}

		// The jobs board collects general enquiries from people looking for
		// work. It is the post type's archive, so there is no post to hang the
		// lead on — and inventing a hidden page to stand in for one would be a
		// prop, not a source. The lead is filed against the board itself.
		$is_board = ( 'board' === $context );

		$post_type = $is_board ? '' : get_post_type( $post_id );
		if ( $is_board ) {
			$post_id = 0;
		} elseif ( ! $post_id || ! in_array( $post_type, array( 'kivun_course', 'kivun_workshop', 'kivun_session', 'kivun_event' ), true ) ) {
			return new \WP_Error( 'kivun_no_post', __( 'לא נמצא הדף לשיוך הפנייה. בדקו את הגדרת "מקור הדף" או את השדה הנסתר.', 'kivun' ) );
		}

		// Event registration closes permanently once the event date has passed.
		if ( 'kivun_event' === $post_type && ! kivun_event_registration_open( $post_id ) ) {
			return new \WP_Error( 'kivun_event_closed', __( 'ההרשמה לאירוע נסגרה — האירוע כבר התקיים.', 'kivun' ) );
		}

		// Session validity: once the deadline passes the CURRENT cycle closes, but
		// registration stays open — new sign-ups are collected for the NEXT cycle
		// (the admin reopens the current cycle by setting a new future date).
		$is_next_cycle = ( 'kivun_session' === $post_type && ! kivun_session_registration_open( $post_id ) );

		// Capacity applies to the currently-open cycle only. Next-cycle sign-ups are
		// a waiting list and are never blocked by the current cycle being full.
		if ( in_array( $post_type, array( 'kivun_workshop', 'kivun_session', 'kivun_event' ), true ) && ! $is_next_cycle && kivun_is_full( $post_id ) ) {
			return new \WP_Error( 'kivun_full', __( 'מצטערים, ההרשמה מלאה כרגע. השאירו פרטים ונעדכן אם ייפתח מקום.', 'kivun' ) );
		}

		$type = 'lead';
		if ( $is_board ) {
			$type = 'jobs_board';
		} elseif ( 'kivun_workshop' === $post_type ) {
			$type = 'workshop';
		} elseif ( 'kivun_session' === $post_type ) {
			$type = 'session';
		} elseif ( 'kivun_event' === $post_type ) {
			$type = 'event';
		}

		// What the lead is filed against, in words, for the source column and
		// the subject line of the notification.
		$title = $is_board ? __( 'לוח משרות', 'kivun' ) : (string) get_the_title( $post_id );

		// Mark next-cycle sign-ups so staff can tell them apart in the CRM.
		$status = $is_next_cycle ? 'next_cycle' : 'new_lead';

		// The date a recurring workshop's sign-up is for: the nearest one
		// still ahead, chosen here rather than by the person, so it moves on
		// by itself the day after each date. Kept on the row, which is what
		// the leads table filters by.
		$session_date = ( 'kivun_session' === $post_type && ! $is_next_cycle ) ? kivun_session_upcoming_date( $post_id ) : '';

		// Duplicate check — phone is mandatory for leads, use it as primary key.
		global $wpdb;
		$duplicate_sql = "SELECT id FROM {$wpdb->prefix}kivun_registrations
			 WHERE course_id = %d AND (phone = %s OR (email != '' AND email = %s))";
		$duplicate_arg = array( $post_id, $phone, $email ? $email : '__no_email__' );
		// For a workshop, per date: whoever came on the 5th may well sign up
		// for the 19th, and that is a second sign-up, not the first one sent
		// twice. Without dates every row is '' and this is the old check.
		if ( 'kivun_session' === $post_type ) {
			$duplicate_sql  .= ' AND session_date = %s';
			$duplicate_arg[] = $session_date;
		}
		$duplicate = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Built above from literals and the table name, with a placeholder per value.
			$wpdb->prepare( $duplicate_sql . ' LIMIT 1', $duplicate_arg )
		);
		if ( $duplicate ) {
			return new \WP_Error( 'kivun_duplicate', __( 'פנייתך כבר התקבלה — נציג יחזור אליך בהקדם.', 'kivun' ) );
		}

		$row = array(
			'course_id'         => $post_id,
			'name'              => $name,
			'email'             => $email ? $email : '',
			'phone'             => $phone,
			'city'              => $city,
			'gender'            => $gender,
			'marketing_consent' => $consent,
			'privacy_consent'   => $agreed,
			'message'           => $message,
			'source'            => Kivun_Utm::append_source( $title ),
			'status'            => $status,
			'type'              => $type,
			'created_at'        => current_time( 'mysql' ),
		);

		// Kept structurally as well as in the message, so a report can give
		// each question its own column without parsing the lines back — a
		// label with a colon in it would not survive that round trip.
		if ( ! empty( $data['answers'] ) && is_array( $data['answers'] ) ) {
			$row['answers'] = (string) wp_json_encode( $data['answers'] );
		}
		if ( '' !== $session_date ) {
			$row['session_date'] = $session_date;
		}
		// The campaign a lead is credited to is read from these columns, not
		// from the source text above.
		foreach ( Kivun_Utm::columns() as $column => $value ) {
			$row[ $column ] = $value;
		}

		// Positional, and matched to $row by order alone: a column added in
		// the middle without a placeholder beside it shifts every format
		// after it onto the wrong value, which $wpdb writes without
		// complaint. Built from the keys so the two cannot come apart.
		$integers = array( 'course_id', 'marketing_consent', 'privacy_consent' );
		$fmt      = array();
		foreach ( array_keys( $row ) as $column ) {
			$fmt[] = in_array( $column, $integers, true ) ? '%d' : '%s';
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->insert( $wpdb->prefix . 'kivun_registrations', $row, $fmt );

		// Who is handling this one. Recorded here rather than put in the row
		// above, because this path files the lead before the rota is
		// consulted — the choice does not exist yet at this point. The page
		// is named too: a landing page's lead is nobody's on the rota, and
		// the address that page sends its leads to is who has it.
		Kivun_Coordinators::attach_to_lead( (int) $wpdb->insert_id, (int) $post_id );

		$notify                 = compact( 'name', 'email', 'phone', 'city', 'gender', 'message' );
		$notify['next_cycle']   = $is_next_cycle;
		$notify['session_date'] = $session_date;
		Kivun_Mailer::send_lead_notification( $post_id, $notify, $type, $title );
		do_action( 'kivun_after_lead', $post_id, compact( 'name', 'email', 'phone', 'city', 'gender', 'message' ) );

		return true;
	}
}
