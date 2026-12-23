<?php
/**
 * Outbound webhook: every new lead, to the client's management system.
 *
 * Asked for by the client (2.68.0): each time somebody fills a form on the
 * site, the details are posted to their system's address as JSON — the
 * shape their system documented (name, phone, email, city, form, subject,
 * message, source, utm_*), and any other field kept on the person's card.
 *
 * Every path that files a lead ends in Kivun_Coordinators::attach_to_lead(),
 * which fires `kivun_lead_saved`; this listens there, so a form added later
 * is sent without being wired in here. A job application is kept in a table
 * of its own and fires `kivun_application_saved`. The address carries the
 * system's key, so it is a setting typed on the site and never written in
 * the code.
 *
 * Their system is somebody else's server, so nothing here assumes it is fast
 * or awake: the send never holds up the visitor's form, a failure is tried
 * again with a widening gap, and the last deliveries are listed in the
 * settings so a missing lead can be seen.
 *
 * @package Kivun
 */

defined( 'ABSPATH' ) || exit;

/**
 * Sends each new lead to the configured management system.
 */
class Kivun_Lead_Webhook {

	/**
	 * The cron hook a delivery runs on.
	 */
	const HOOK = 'kivun_lead_webhook_send';

	/**
	 * How many times one lead is attempted before it is given up on.
	 */
	const MAX_ATTEMPTS = 4;

	/**
	 * The option holding the recent deliveries.
	 */
	const LOG = 'kivun_lead_webhook_log';

	/**
	 * How many deliveries the log keeps.
	 */
	const LOG_SIZE = 20;

	/**
	 * A row in kivun_registrations.
	 */
	const LEAD = 'lead';

	/**
	 * A row in kivun_applications.
	 */
	const APPLICATION = 'application';

	/**
	 * What was saved in this request, sent once the visitor has their answer:
	 * "kind:id" => [id, kind].
	 *
	 * @var array<string,array{0:int,1:string}>
	 */
	private static array $pending = array();

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_action( 'kivun_lead_saved', array( __CLASS__, 'queue' ), 10, 1 );
		add_action( 'kivun_application_saved', array( __CLASS__, 'queue_application' ), 10, 1 );
		add_action( self::HOOK, array( __CLASS__, 'send' ), 10, 3 );
		add_action( 'wp_ajax_kivun_lead_webhook_test', array( __CLASS__, 'ajax_test' ) );
	}

	// ── Configuration ─────────────────────────────────────────────────────────.

	/**
	 * The address leads are posted to, or '' when the connection is off.
	 *
	 * @return string
	 */
	public static function endpoint(): string {
		return trim( (string) Kivun_Admin_Settings::get( 'lead_webhook_url', '' ) );
	}

	/**
	 * Whether an address is configured.
	 *
	 * @return bool
	 */
	public static function configured(): bool {
		return '' !== self::endpoint();
	}

	/**
	 * What the "source" field says — the site, as the system names it.
	 *
	 * @return string
	 */
	public static function source(): string {
		$source = trim( (string) Kivun_Admin_Settings::get( 'lead_webhook_source', '' ) );
		return '' !== $source ? $source : __( 'אתר כיוון', 'kivun' );
	}

	// ── Triggering ────────────────────────────────────────────────────────────.

	/**
	 * A lead was saved: schedule it, and send it as soon as the visitor's
	 * request is done.
	 *
	 * The cron event is the copy that survives — on a server that cannot
	 * finish a request early, it is what sends. Where the server can, the
	 * lead goes out at the end of this request instead of waiting for the
	 * next visitor to wake WP-Cron, and the event is taken back first.
	 *
	 * @param int    $id   The row id.
	 * @param string $kind self::LEAD or self::APPLICATION.
	 * @return void
	 */
	public static function queue( int $id, string $kind = self::LEAD ): void {
		if ( $id <= 0 || ! self::configured() ) {
			return;
		}

		$args = array( $id, 1, $kind );
		if ( ! wp_next_scheduled( self::HOOK, $args ) ) {
			wp_schedule_single_event( time() + 60, self::HOOK, $args );
		}

		if ( ! self::$pending ) {
			add_action( 'shutdown', array( __CLASS__, 'send_pending' ), 100 );
		}
		self::$pending[ $kind . ':' . $id ] = array( $id, $kind );
	}

	/**
	 * A job application was saved.
	 *
	 * @param int $application_id The row id in kivun_applications.
	 * @return void
	 */
	public static function queue_application( int $application_id ): void {
		self::queue( $application_id, self::APPLICATION );
	}

	/**
	 * Send this request's leads after the visitor has their answer.
	 *
	 * Only where the server can close the response first. Otherwise the form
	 * would wait on somebody else's server, and the scheduled event sends.
	 *
	 * @return void
	 */
	public static function send_pending(): void {
		$ids           = self::$pending;
		self::$pending = array();

		if ( ! $ids || ! self::finish_request() ) {
			return;
		}

		foreach ( $ids as list( $id, $kind ) ) {
			$args = array( $id, 1, $kind );
			$when = wp_next_scheduled( self::HOOK, $args );
			if ( ! $when ) {
				// Already sent, by a cron run that got there first.
				continue;
			}
			wp_unschedule_event( $when, self::HOOK, $args );
			self::send( $id, 1, $kind );
		}
	}

	/**
	 * Close the response to the visitor, where the server allows it.
	 *
	 * @return bool Whether it was closed.
	 */
	private static function finish_request(): bool {
		if ( function_exists( 'litespeed_finish_request' ) ) {
			return (bool) litespeed_finish_request();
		}
		if ( function_exists( 'fastcgi_finish_request' ) ) {
			return (bool) fastcgi_finish_request();
		}
		return false;
	}

	// ── Payload ───────────────────────────────────────────────────────────────.

	/**
	 * One saved row.
	 *
	 * @param int    $id   The row id.
	 * @param string $kind self::LEAD or self::APPLICATION.
	 * @return array<string,mixed>|null
	 */
	private static function row( int $id, string $kind ): ?array {
		global $wpdb;
		$table = self::APPLICATION === $kind ? $wpdb->prefix . 'kivun_applications' : $wpdb->prefix . 'kivun_registrations';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	/**
	 * The body sent for one lead, in the shape the system documented.
	 *
	 * The documented fields first, always present so the shape is fixed; then
	 * what else the site knows about the lead, each in a field of its own,
	 * which the system keeps on the person's card. A landing page's own
	 * questions arrive the same way, one field per question.
	 *
	 * The Holland questionnaire is sent without its message and answers:
	 * they hold the participant's ID number and their responses, and its
	 * results are open to the site's administrators only.
	 *
	 * @param array<string,mixed> $row A kivun_registrations row.
	 * @return array<string,string>
	 */
	public static function payload( array $row ): array {
		$type    = (string) ( $row['type'] ?? '' );
		$holland = Kivun_Holland::LEAD_TYPE === $type;
		$post_id = (int) ( $row['course_id'] ?? 0 );
		$title   = $post_id ? (string) get_the_title( $post_id ) : '';
		$labels  = Kivun_Admin::reg_type_labels();
		$kind    = $labels[ $type ] ?? ( $holland ? __( 'שאלון הולנד', 'kivun' ) : $type );

		// The source column is the form's name and page, with the campaign
		// appended to it at capture ("… · UTM: …"); the campaign has its own
		// fields below.
		$origin = Kivun_Content_Creator::parse_source( (string) ( $row['source'] ?? '' ) )['origin'];
		$form   = '' !== $origin ? $origin : ( '' !== $title ? $title : $kind );

		$body = array(
			'name'         => (string) ( $row['name'] ?? '' ),
			'phone'        => (string) ( $row['phone'] ?? '' ),
			'email'        => (string) ( $row['email'] ?? '' ),
			'city'         => (string) ( $row['city'] ?? '' ),
			'form'         => $form,
			// What the person is interested in: the course, event or landing
			// page they signed up through. A general form on some page names
			// no such thing — its page is in "form".
			'subject'      => 'form' === $type || $holland ? '' : $title,
			'message'      => $holland ? '' : (string) ( $row['message'] ?? '' ),
			'source'       => self::source(),
			'utm_source'   => (string) ( $row['utm_source'] ?? '' ),
			'utm_medium'   => (string) ( $row['utm_medium'] ?? '' ),
			'utm_campaign' => (string) ( $row['utm_campaign'] ?? '' ),
		);

		$extra = array(
			'utm_content'       => (string) ( $row['utm_content'] ?? '' ),
			'lead_type'         => $kind,
			// Which of a recurring workshop's dates the sign-up is for.
			'session_date'      => kivun_display_date( (string) ( $row['session_date'] ?? '' ) ),
			'gender'            => (string) ( $row['gender'] ?? '' ),
			'marketing_consent' => empty( $row['marketing_consent'] ) ? 'לא' : 'כן',
			'page_url'          => $post_id ? (string) get_permalink( $post_id ) : '',
			'site_lead_id'      => (string) (int) ( $row['id'] ?? 0 ),
			'created_at'        => (string) ( $row['created_at'] ?? '' ),
		);
		foreach ( $extra as $key => $value ) {
			if ( '' !== $value ) {
				$body[ $key ] = $value;
			}
		}

		if ( ! $holland ) {
			foreach ( self::answers( (string) ( $row['answers'] ?? '' ) ) as $label => $value ) {
				// A question worded like a field of ours, or like another
				// question, gets a number rather than overwriting it.
				$key = $label;
				for ( $n = 2; isset( $body[ $key ] ); $n++ ) {
					$key = $label . ' (' . $n . ')';
				}
				$body[ $key ] = $value;
			}
		}

		return $body;
	}

	/**
	 * The body sent for one job application, in the same shape.
	 *
	 * The CV itself stays on the site — it is a private file, and the
	 * coordinators already receive it by email. The card says whether one
	 * was attached.
	 *
	 * @param array<string,mixed> $row A kivun_applications row.
	 * @return array<string,string>
	 */
	public static function application_payload( array $row ): array {
		$job_id = (int) ( $row['job_id'] ?? 0 );
		$title  = $job_id ? (string) get_the_title( $job_id ) : '';

		$body = array(
			'name'         => (string) ( $row['applicant_name'] ?? '' ),
			'phone'        => (string) ( $row['applicant_phone'] ?? '' ),
			'email'        => (string) ( $row['applicant_email'] ?? '' ),
			'city'         => (string) ( $row['address'] ?? '' ),
			'form'         => __( 'הגשת מועמדות למשרה', 'kivun' ),
			'subject'      => $title,
			'message'      => (string) ( $row['message'] ?? '' ),
			'source'       => self::source(),
			'utm_source'   => '',
			'utm_medium'   => '',
			'utm_campaign' => '',
		);

		$extra = array(
			'lead_type'           => __( 'מועמדות למשרה', 'kivun' ),
			'company'             => $job_id ? (string) get_post_meta( $job_id, '_kivun_company', true ) : '',
			'gender'              => (string) ( $row['gender'] ?? '' ),
			'has_cv'              => '' !== (string) ( $row['cv_file'] ?? '' ) ? 'כן' : 'לא',
			'page_url'            => $job_id ? (string) get_permalink( $job_id ) : '',
			'site_application_id' => (string) (int) ( $row['id'] ?? 0 ),
			'created_at'          => (string) ( $row['created_at'] ?? '' ),
		);
		foreach ( $extra as $key => $value ) {
			if ( '' !== $value ) {
				$body[ $key ] = $value;
			}
		}

		return $body;
	}

	/**
	 * A landing page's own questions and their answers, label => answer.
	 *
	 * @param string $stored The row's answers column, JSON.
	 * @return array<string,string>
	 */
	private static function answers( string $stored ): array {
		$decoded = '' !== trim( $stored ) ? json_decode( $stored, true ) : null;
		if ( ! is_array( $decoded ) ) {
			return array();
		}

		$out = array();
		foreach ( $decoded as $answer ) {
			if ( ! is_array( $answer ) || ! isset( $answer['label'] ) ) {
				continue;
			}
			$label = trim( (string) $answer['label'] );
			$value = trim( (string) ( $answer['value'] ?? '' ) );
			if ( '' !== $label && '' !== $value && ! isset( $out[ $label ] ) ) {
				$out[ $label ] = $value;
			}
		}
		return $out;
	}

	// ── Delivery ──────────────────────────────────────────────────────────────.

	/**
	 * POST one body to the system and read its answer.
	 *
	 * The system answers {"ok": true, "status": "created"|"existing", "id": n},
	 * or {"ok": false, "error": "…"}. A refusal in the body is a refusal even
	 * when it comes with a 200.
	 *
	 * @param array<string,string> $body The payload.
	 * @return array{status:string,id:string}|\WP_Error
	 */
	public static function deliver( array $body ) {
		$url = self::endpoint();
		if ( '' === $url ) {
			return new \WP_Error( 'kivun_lead_webhook_off', __( 'לא הוגדרה כתובת לשליחת הלידים.', 'kivun' ) );
		}

		$response = wp_remote_post(
			$url,
			array(
				'timeout' => 15,
				'headers' => array(
					'Content-Type' => 'application/json; charset=utf-8',
					'Accept'       => 'application/json',
				),
				'body'    => (string) wp_json_encode( $body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ),
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code   = (int) wp_remote_retrieve_response_code( $response );
		$raw    = (string) wp_remote_retrieve_body( $response );
		$answer = json_decode( $raw, true );
		$answer = is_array( $answer ) ? $answer : array();

		if ( $code < 200 || $code >= 300 || ( isset( $answer['ok'] ) && ! $answer['ok'] ) ) {
			$error = trim( isset( $answer['error'] ) ? (string) $answer['error'] : wp_strip_all_tags( $raw ) );
			/* translators: %d: HTTP status code. */
			$message = sprintf( __( 'המערכת דחתה את הליד (%d).', 'kivun' ), $code );
			if ( '' !== $error ) {
				/* translators: 1: HTTP status code, 2: the system's error. */
				$message = sprintf( __( 'המערכת דחתה את הליד (%1$d): %2$s', 'kivun' ), $code, mb_substr( $error, 0, 300 ) );
			}
			return new \WP_Error( 'kivun_lead_webhook_' . $code, $message, array( 'status' => $code ) );
		}

		// A 200 is not yet an acknowledgement: a maintenance page, a login
		// page or an empty body comes back as 200 too, and taking that for
		// "received" loses the lead without a word. Only the answer the
		// system documented counts; anything else is treated as an outage —
		// status 0, so it is tried again.
		if ( true !== ( $answer['ok'] ?? null ) || ! in_array( $answer['status'] ?? null, array( 'created', 'existing' ), true ) ) {
			$snippet = trim( preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $raw ) ) );
			return new \WP_Error(
				'kivun_lead_webhook_unrecognised',
				'' !== $snippet
					/* translators: 1: HTTP status code, 2: the start of the response. */
					? sprintf( __( 'תשובה לא מזוהה מהמערכת (%1$d): %2$s', 'kivun' ), $code, mb_substr( $snippet, 0, 120 ) )
					/* translators: %d: HTTP status code. */
					: sprintf( __( 'תשובה ריקה מהמערכת (%d).', 'kivun' ), $code ),
				array( 'status' => 0 )
			);
		}

		return array(
			'status' => (string) ( $answer['status'] ?? '' ),
			'id'     => isset( $answer['id'] ) ? (string) $answer['id'] : '',
		);
	}

	/**
	 * Send one lead, trying a failure again a few times before giving up.
	 *
	 * @param int    $id      The row id.
	 * @param int    $attempt Which attempt this is, from 1.
	 * @param string $kind    self::LEAD or self::APPLICATION.
	 * @return array{status:string,id:string}|\WP_Error
	 */
	public static function send( int $id, int $attempt = 1, string $kind = self::LEAD ) {
		$kind = self::APPLICATION === $kind ? self::APPLICATION : self::LEAD;
		$row  = self::row( $id, $kind );
		if ( ! $row ) {
			return new \WP_Error( 'kivun_lead_webhook_missing', __( 'הליד לא נמצא — אולי נמחק.', 'kivun' ) );
		}

		$body = self::APPLICATION === $kind ? self::application_payload( $row ) : self::payload( $row );
		$name = '' !== $body['name'] ? $body['name'] : $body['phone'];

		// The system needs a phone or an email to file anybody, and says so
		// by refusing — which would be tried again for nothing.
		if ( '' === trim( $body['phone'] ) && '' === trim( $body['email'] ) ) {
			$result = new \WP_Error( 'kivun_lead_webhook_contact', __( 'לא נשלח: אין לליד טלפון או אימייל.', 'kivun' ), array( 'status' => -1 ) );
			self::record( $body['form'], $name, $result );
			return $result;
		}

		$result = self::deliver( $body );
		self::record( $body['form'], $name, $result, $attempt );

		if ( is_wp_error( $result ) ) {
			// A refusal is not a hiccup: a wrong address or a rejected key is
			// refused as firmly in ten minutes, so only a network failure or
			// a server-side error is worth another try.
			$status    = (int) ( $result->get_error_data()['status'] ?? 0 );
			$temporary = 0 === $status || $status >= 500 || 429 === $status || 408 === $status;
			if ( $temporary && $attempt < self::MAX_ATTEMPTS ) {
				wp_schedule_single_event(
					time() + ( 300 * ( 2 ** ( $attempt - 1 ) ) ),
					self::HOOK,
					array( $id, $attempt + 1, $kind )
				);
			}
		}

		return $result;
	}

	/**
	 * Add one delivery to the log the settings screen shows.
	 *
	 * @param string                         $form    Which form it came from.
	 * @param string                         $name    Who.
	 * @param array<string,string>|\WP_Error $result  What happened.
	 * @param int                            $attempt Which attempt.
	 * @return void
	 */
	private static function record( string $form, string $name, $result, int $attempt = 1 ): void {
		if ( is_wp_error( $result ) ) {
			$detail = $result->get_error_message();
			$status = (int) ( $result->get_error_data()['status'] ?? 0 );
			$again  = ( 0 === $status || $status >= 500 || 429 === $status || 408 === $status ) && $attempt < self::MAX_ATTEMPTS;
			if ( $again ) {
				$detail .= ' ' . __( '(יישלח שוב אוטומטית)', 'kivun' );
			}
		} else {
			$detail = 'existing' === $result['status']
				? __( 'נקלט — הפונה כבר קיים במערכת', 'kivun' )
				: __( 'נקלט — נוצר פונה חדש', 'kivun' );
			if ( '' !== $result['id'] ) {
				$detail .= ' (#' . $result['id'] . ')';
			}
		}

		$log = get_option( self::LOG, array() );
		$log = is_array( $log ) ? $log : array();
		array_unshift(
			$log,
			array(
				'time'   => current_time( 'mysql' ),
				'form'   => $form,
				'name'   => $name,
				'ok'     => ! is_wp_error( $result ),
				'detail' => $detail,
			)
		);
		update_option( self::LOG, array_slice( $log, 0, self::LOG_SIZE ), false );
	}

	/**
	 * The recent deliveries, newest first.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function log(): array {
		$log = get_option( self::LOG, array() );
		return is_array( $log ) ? $log : array();
	}

	// ── Test ──────────────────────────────────────────────────────────────────.

	/**
	 * Send one test lead from the settings screen, to a phone or email the
	 * administrator types — the system files somebody, so it should be them.
	 *
	 * @return void
	 */
	public static function ajax_test(): void {
		check_ajax_referer( 'kivun_lead_webhook', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'אין לך הרשאה.', 'kivun' ) ) );
		}
		if ( ! self::configured() ) {
			wp_send_json_error( array( 'message' => __( 'הזינו את הכתובת ושמרו את ההגדרות, ואז אפשר לבדוק.', 'kivun' ) ) );
		}

		$phone = sanitize_text_field( wp_unslash( $_POST['phone'] ?? '' ) );
		$email = sanitize_email( wp_unslash( $_POST['email'] ?? '' ) );
		if ( '' === $phone && '' === $email ) {
			wp_send_json_error( array( 'message' => __( 'הזינו טלפון או אימייל לפנייה לבדיקה.', 'kivun' ) ) );
		}

		$body = array(
			'name'         => __( 'פנייה לבדיקה – אתר כיוון', 'kivun' ),
			'phone'        => $phone,
			'email'        => $email,
			'city'         => '',
			'form'         => __( 'בדיקת חיבור מהגדרות האתר', 'kivun' ),
			'subject'      => '',
			'message'      => __( 'זו פנייה לבדיקת החיבור בין האתר למערכת. אפשר למחוק אותה.', 'kivun' ),
			'source'       => self::source(),
			'utm_source'   => '',
			'utm_medium'   => '',
			'utm_campaign' => '',
			'test'         => 'כן',
		);

		$result = self::deliver( $body );
		self::record( $body['form'], $body['name'], $result );

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}

		wp_send_json_success(
			array(
				'message' => 'existing' === $result['status']
					? __( 'המערכת קיבלה את הפנייה — הפונה כבר היה קיים אצלם.', 'kivun' )
					: __( 'המערכת קיבלה את הפנייה ויצרה פונה חדש.', 'kivun' ),
				'id'      => $result['id'],
			)
		);
	}
}
