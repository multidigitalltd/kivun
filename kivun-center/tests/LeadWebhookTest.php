<?php
/**
 * Every new lead, sent to the client's management system (2.68.0).
 *
 * The system documented its own shape — name, phone, email, city, form,
 * subject, message, source and the utm fields, anything else kept on the
 * person's card — and answers {"ok":true,"status":"created"|"existing"} or
 * {"ok":false,"error":"…"}. What is checked here is that shape, that the
 * Holland questionnaire goes without the participant's ID number, that a
 * refusal is not retried while an outage is, and that every path that files
 * a lead is the one that announces it.
 *
 * @package Kivun
 */

declare( strict_types = 1 );

use PHPUnit\Framework\TestCase;

/**
 * Kivun_Lead_Webhook.
 */
final class LeadWebhookTest extends TestCase {

	/**
	 * A stand-in for the system's address. Not the client's: theirs carries
	 * a key and lives only in the site's settings.
	 */
	const URL = 'https://crm.example.test/hooks/leads?key=test-only';

	/**
	 * A clean slate, with the address set.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		Kivun_Test_State::reset();
		$_POST                                       = array();
		Kivun_Test_State::$options['kivun_settings'] = array( 'lead_webhook_url' => self::URL );
	}

	/**
	 * Leave no request behind.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		$_POST = array();
	}

	/**
	 * Serve one row for the lead or application read.
	 *
	 * @param array<string,mixed> $row The row.
	 * @return void
	 */
	private function serve( array $row ): void {
		$GLOBALS['wpdb']->row_handler = static fn() => $row;
	}

	/**
	 * A landing-page lead the way the workshop path saves it.
	 *
	 * @return array<string,mixed>
	 */
	private function landing_lead(): array {
		Kivun_Test_State::$posts[42] = array( 'post_title' => 'קורס הנהלת חשבונות' );

		return array(
			'id'                => 7,
			'course_id'         => 42,
			'name'              => 'ישראל ישראלי',
			'email'             => 'a@example.test',
			'phone'             => '0501234567',
			'city'              => 'בני ברק',
			'gender'            => 'זכר',
			'marketing_consent' => 1,
			'message'           => 'מתי מתחילים?',
			'source'            => 'קורס הנהלת חשבונות · UTM: facebook / cpc / winter',
			'type'              => 'workshop',
			'utm_source'        => 'facebook',
			'utm_medium'        => 'cpc',
			'utm_campaign'      => 'winter',
			'utm_content'       => '',
			'answers'           => (string) wp_json_encode(
				array(
					array(
						'key'   => 'q1',
						'label' => 'גיל',
						'value' => '34',
					),
					array(
						'key'   => 'q2',
						'label' => 'city',
						'value' => 'should not overwrite',
					),
					array(
						'key'   => 'q3',
						'label' => 'ריק',
						'value' => '',
					),
				)
			),
			'created_at'        => '2026-12-22 10:00:00',
		);
	}

	/**
	 * The fields the system documented, in its order and always present.
	 *
	 * @return void
	 */
	public function test_the_documented_fields_lead_the_body(): void {
		$body = Kivun_Lead_Webhook::payload( $this->landing_lead() );

		$this->assertSame(
			array( 'name', 'phone', 'email', 'city', 'form', 'subject', 'message', 'source', 'utm_source', 'utm_medium', 'utm_campaign' ),
			array_slice( array_keys( $body ), 0, 11 )
		);
		$this->assertSame( 'ישראל ישראלי', $body['name'] );
		$this->assertSame( '0501234567', $body['phone'] );
		$this->assertSame( 'בני ברק', $body['city'] );
		$this->assertSame( 'קורס הנהלת חשבונות', $body['form'], 'the campaign belongs in utm_*, not in the form name' );
		$this->assertSame( 'קורס הנהלת חשבונות', $body['subject'] );
		$this->assertSame( 'אתר כיוון', $body['source'], 'the default source, as the system asked' );
		$this->assertSame( 'facebook', $body['utm_source'] );
		$this->assertSame( 'cpc', $body['utm_medium'] );
		$this->assertSame( 'winter', $body['utm_campaign'] );
	}

	/**
	 * Anything else the site knows goes in a field of its own, for the card.
	 *
	 * @return void
	 */
	public function test_extra_details_and_questions_are_their_own_fields(): void {
		$body = Kivun_Lead_Webhook::payload( $this->landing_lead() );

		$this->assertSame( '34', $body['גיל'] );
		$this->assertSame( 'בני ברק', $body['city'], 'a question named like a field must not overwrite it' );
		$this->assertSame( 'should not overwrite', $body['city (2)'] );
		$this->assertArrayNotHasKey( 'ריק', $body, 'an unanswered question adds nothing' );
		$this->assertSame( 'דף נחיתה', $body['lead_type'] );
		$this->assertSame( 'זכר', $body['gender'] );
		$this->assertSame( 'כן', $body['marketing_consent'] );
		$this->assertSame( '7', $body['site_lead_id'] );
		$this->assertArrayNotHasKey( 'utm_content', $body, 'an empty extra is left out' );
		foreach ( $body as $value ) {
			$this->assertIsString( $value );
		}
	}

	/**
	 * The source can be renamed in the settings.
	 *
	 * @return void
	 */
	public function test_the_source_is_a_setting(): void {
		Kivun_Test_State::$options['kivun_settings']['lead_webhook_source'] = 'כיוון – בני ברק';

		$this->assertSame( 'כיוון – בני ברק', Kivun_Lead_Webhook::payload( $this->landing_lead() )['source'] );
	}

	/**
	 * A general form names its page, not a subject.
	 *
	 * @return void
	 */
	public function test_a_general_form_has_no_subject(): void {
		$row            = $this->landing_lead();
		$row['type']    = 'form';
		$row['source']  = 'צור קשר · אודות';
		$row['answers'] = '';

		$body = Kivun_Lead_Webhook::payload( $row );

		$this->assertSame( 'צור קשר · אודות', $body['form'] );
		$this->assertSame( '', $body['subject'] );
	}

	/**
	 * The Holland questionnaire goes without its message and answers: they
	 * hold the ID number, and the results are for administrators only.
	 *
	 * @return void
	 */
	public function test_holland_goes_without_the_id_number(): void {
		$row = array(
			'id'        => 9,
			'course_id' => 0,
			'name'      => 'משתתפת',
			'email'     => '',
			'phone'     => '0521111111',
			'message'   => "ת\"ז: 123456782\nקוד: AES",
			'source'    => 'שאלון הולנד',
			'type'      => 'holland',
			'answers'   => (string) wp_json_encode(
				array(
					array(
						'key'   => 'id',
						'label' => 'ת"ז',
						'value' => '123456782',
					),
				)
			),
		);

		$body = Kivun_Lead_Webhook::payload( $row );
		$json = (string) wp_json_encode( $body, JSON_UNESCAPED_UNICODE );

		$this->assertStringNotContainsString( '123456782', $json );
		$this->assertSame( '', $body['message'] );
		$this->assertSame( '', $body['subject'] );
		$this->assertSame( 'שאלון הולנד', $body['form'] );
		$this->assertSame( '0521111111', $body['phone'] );
	}

	/**
	 * A job application, from its own table, in the same shape.
	 *
	 * @return void
	 */
	public function test_an_application_is_sent_in_the_same_shape(): void {
		Kivun_Test_State::$posts[5]                  = array( 'post_title' => 'מנהלת חשבונות' );
		Kivun_Test_State::$meta[5]['_kivun_company'] = 'חברה בע"מ';

		$body = Kivun_Lead_Webhook::application_payload(
			array(
				'id'              => 3,
				'job_id'          => 5,
				'applicant_name'  => 'מועמד',
				'applicant_email' => 'c@example.test',
				'applicant_phone' => '0533333333',
				'cv_file'         => '/private/cv.pdf',
				'message'         => 'שלום',
				'address'         => 'ביתר עילית',
				'created_at'      => '2026-12-22 11:00:00',
			)
		);

		$this->assertSame(
			array( 'name', 'phone', 'email', 'city', 'form', 'subject', 'message', 'source', 'utm_source', 'utm_medium', 'utm_campaign' ),
			array_slice( array_keys( $body ), 0, 11 )
		);
		$this->assertSame( 'מועמד', $body['name'] );
		$this->assertSame( 'ביתר עילית', $body['city'] );
		$this->assertSame( 'הגשת מועמדות למשרה', $body['form'] );
		$this->assertSame( 'מנהלת חשבונות', $body['subject'] );
		$this->assertSame( 'חברה בע"מ', $body['company'] );
		$this->assertSame( 'כן', $body['has_cv'] );
		$this->assertStringNotContainsString( 'cv.pdf', (string) wp_json_encode( $body ), 'the CV is a private file and stays on the site' );
	}

	/**
	 * The request: JSON, to the configured address, Hebrew as Hebrew.
	 *
	 * @return void
	 */
	public function test_the_request_is_json_to_the_address(): void {
		$result = Kivun_Lead_Webhook::deliver( array( 'name' => 'ישראל' ) );

		$this->assertSame(
			array(
				'status' => 'created',
				'id'     => '1',
			),
			$result
		);
		$this->assertCount( 1, Kivun_Test_State::$http );
		$request = Kivun_Test_State::$http[0];
		$this->assertSame( self::URL, $request['url'] );
		$this->assertStringStartsWith( 'application/json', $request['args']['headers']['Content-Type'] );
		$this->assertSame( '{"name":"ישראל"}', $request['args']['body'] );
	}

	/**
	 * "existing" is a success: the person was already in the system.
	 *
	 * @return void
	 */
	public function test_an_existing_contact_is_a_success(): void {
		Kivun_Test_State::$http_response = array(
			'response' => array( 'code' => 200 ),
			'body'     => '{"ok":true,"status":"existing","id":123}',
		);
		$this->serve( $this->landing_lead() );

		$result = Kivun_Lead_Webhook::send( 7 );

		$this->assertSame( 'existing', $result['status'] );
		$log = Kivun_Lead_Webhook::log();
		$this->assertTrue( $log[0]['ok'] );
		$this->assertStringContainsString( 'כבר קיים', $log[0]['detail'] );
		$this->assertStringContainsString( '#123', $log[0]['detail'] );
	}

	/**
	 * A 200 is not an acknowledgement by itself: a maintenance page, a login
	 * page or an empty body must not count as "received", and is tried again.
	 *
	 * @return void
	 */
	public function test_a_200_that_is_not_the_documented_answer_is_tried_again(): void {
		$this->serve( $this->landing_lead() );

		foreach ( array(
			'<html><body><h1>Maintenance</h1> back soon</body></html>' => 'Maintenance back soon',
			''                                => 'ריקה',
			'{"ok":"yes","status":"created"}' => 'לא מזוהה',
			'{"ok":true}'                     => 'לא מזוהה',
			'{"ok":true,"status":"queued"}'   => 'לא מזוהה',
		) as $body => $said ) {
			Kivun_Test_State::$cron          = array();
			Kivun_Test_State::$http_response = array(
				'response' => array( 'code' => 200 ),
				'body'     => (string) $body,
			);

			$result = Kivun_Lead_Webhook::send( 7, 1 );

			$this->assertInstanceOf( WP_Error::class, $result, 'counted as received: ' . $body );
			$this->assertStringContainsString( $said, $result->get_error_message() );
			$this->assertSame( array( 7, 2, 'lead' ), Kivun_Test_State::$cron[0]['args'] ?? null, 'not tried again: ' . $body );
			$this->assertFalse( Kivun_Lead_Webhook::log()[0]['ok'] );
		}
	}

	/**
	 * The test button does not report success on an unrecognised answer.
	 *
	 * @return void
	 */
	public function test_the_test_button_does_not_confirm_a_page_for_an_answer(): void {
		kivun_test_set_caps( array( 'manage_options' ) );
		$_POST                           = array( 'phone' => '0509999999' );
		Kivun_Test_State::$http_response = array(
			'response' => array( 'code' => 200 ),
			'body'     => '<html>Please log in</html>',
		);

		try {
			Kivun_Lead_Webhook::ajax_test();
			$this->fail( 'expected an answer' );
		} catch ( Kivun_Test_Json $answer ) {
			$this->assertFalse( $answer->ok );
			$this->assertStringContainsString( 'Please log in', $answer->data['message'] );
		}
	}

	/**
	 * A refusal in the body is a refusal, even with a 200 — and is not
	 * tried again, since it would be refused again.
	 *
	 * @return void
	 */
	public function test_a_refusal_is_reported_and_not_retried(): void {
		Kivun_Test_State::$http_response = array(
			'response' => array( 'code' => 200 ),
			'body'     => '{"ok":false,"error":"phone or email required"}',
		);
		$this->serve( $this->landing_lead() );

		$result = Kivun_Lead_Webhook::send( 7 );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertStringContainsString( 'phone or email required', $result->get_error_message() );
		$this->assertSame( array(), Kivun_Test_State::$cron, 'a refusal is not worth another try' );
		$this->assertFalse( Kivun_Lead_Webhook::log()[0]['ok'] );
	}

	/**
	 * An outage is tried again later, with the attempt counted, up to a limit.
	 *
	 * @return void
	 */
	public function test_an_outage_is_tried_again(): void {
		Kivun_Test_State::$http_response = array(
			'response' => array( 'code' => 503 ),
			'body'     => 'down',
		);
		$this->serve( $this->landing_lead() );

		Kivun_Lead_Webhook::send( 7, 1 );

		$this->assertCount( 1, Kivun_Test_State::$cron );
		$this->assertSame( Kivun_Lead_Webhook::HOOK, Kivun_Test_State::$cron[0]['hook'] );
		$this->assertSame( array( 7, 2, 'lead' ), Kivun_Test_State::$cron[0]['args'] );
		$this->assertStringContainsString( 'יישלח שוב', Kivun_Lead_Webhook::log()[0]['detail'] );

		Kivun_Test_State::$cron = array();
		Kivun_Lead_Webhook::send( 7, Kivun_Lead_Webhook::MAX_ATTEMPTS );
		$this->assertSame( array(), Kivun_Test_State::$cron, 'the last attempt is the last' );

		Kivun_Test_State::$http_response = new WP_Error( 'http_request_failed', 'cURL error 28: timed out' );
		Kivun_Lead_Webhook::send( 7, 1 );
		$this->assertCount( 1, Kivun_Test_State::$cron, 'a network failure is an outage too' );
	}

	/**
	 * Without a phone or an email the system cannot file anybody.
	 *
	 * @return void
	 */
	public function test_a_lead_without_contact_details_is_not_sent(): void {
		$row          = $this->landing_lead();
		$row['phone'] = '';
		$row['email'] = '';
		$this->serve( $row );

		$result = Kivun_Lead_Webhook::send( 7 );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( array(), Kivun_Test_State::$http );
		$this->assertSame( array(), Kivun_Test_State::$cron );
		$this->assertStringContainsString( 'אין לליד טלפון או אימייל', Kivun_Lead_Webhook::log()[0]['detail'] );
	}

	/**
	 * A new lead is scheduled once; nothing is scheduled with no address.
	 *
	 * @return void
	 */
	public function test_a_new_lead_is_queued_once(): void {
		Kivun_Lead_Webhook::queue( 7 );
		Kivun_Lead_Webhook::queue( 7 );
		Kivun_Lead_Webhook::queue_application( 7 );

		$this->assertSame(
			array( array( 7, 1, 'lead' ), array( 7, 1, 'application' ) ),
			array_column( Kivun_Test_State::$cron, 'args' )
		);

		Kivun_Test_State::$cron                      = array();
		Kivun_Test_State::$options['kivun_settings'] = array();
		Kivun_Lead_Webhook::queue( 8 );
		$this->assertSame( array(), Kivun_Test_State::$cron, 'no address, no sending' );
	}

	/**
	 * Where the response cannot be closed early, the visitor is not kept
	 * waiting on somebody else's server: the scheduled event sends.
	 *
	 * @return void
	 */
	public function test_the_visitor_is_not_kept_waiting(): void {
		Kivun_Lead_Webhook::queue( 7 );
		Kivun_Lead_Webhook::send_pending();

		$this->assertSame( array(), Kivun_Test_State::$http, 'the command line cannot close a response, so nothing is sent inline' );
		$this->assertCount( 1, Kivun_Test_State::$cron, 'the scheduled event is still there to send it' );
	}

	/**
	 * The log keeps the latest deliveries, newest first, and never the address.
	 *
	 * @return void
	 */
	public function test_the_log_is_short_and_keeps_the_key_out(): void {
		$this->serve( $this->landing_lead() );
		for ( $i = 0; $i < Kivun_Lead_Webhook::LOG_SIZE + 5; $i++ ) {
			Kivun_Lead_Webhook::send( 7 );
		}

		$this->assertCount( Kivun_Lead_Webhook::LOG_SIZE, Kivun_Lead_Webhook::log() );
		$this->assertStringNotContainsString( 'test-only', (string) wp_json_encode( Kivun_Lead_Webhook::log() ) );
	}

	/**
	 * The test button: an administrator, a phone or an email, and the
	 * system's answer back.
	 *
	 * @return void
	 */
	public function test_the_test_button_sends_one_marked_lead(): void {
		kivun_test_set_caps( array( 'manage_options' ) );

		try {
			Kivun_Lead_Webhook::ajax_test();
			$this->fail( 'expected an answer' );
		} catch ( Kivun_Test_Json $answer ) {
			$this->assertFalse( $answer->ok, 'a test lead needs a phone or an email' );
		}
		$this->assertSame( array(), Kivun_Test_State::$http );

		$_POST = array( 'phone' => '0509999999' );
		try {
			Kivun_Lead_Webhook::ajax_test();
			$this->fail( 'expected an answer' );
		} catch ( Kivun_Test_Json $answer ) {
			$this->assertTrue( $answer->ok );
			$this->assertStringContainsString( 'יצרה פונה חדש', $answer->data['message'] );
		}

		$sent = json_decode( Kivun_Test_State::$http[0]['args']['body'], true );
		$this->assertSame( '0509999999', $sent['phone'] );
		$this->assertSame( 'כן', $sent['test'] );
		$this->assertStringContainsString( 'בדיקה', $sent['name'] );
	}

	/**
	 * Only an administrator can send one.
	 *
	 * @return void
	 */
	public function test_the_test_button_is_for_administrators(): void {
		kivun_test_set_caps( array( 'can_manage_leads' ) );
		$_POST = array( 'phone' => '0509999999' );

		try {
			Kivun_Lead_Webhook::ajax_test();
			$this->fail( 'expected an answer' );
		} catch ( Kivun_Test_Json $answer ) {
			$this->assertFalse( $answer->ok );
		}
		$this->assertSame( array(), Kivun_Test_State::$http );
	}

	/**
	 * Every path that files a lead announces it through one place, and a
	 * job application right after its row is written.
	 *
	 * @return void
	 */
	public function test_every_lead_path_is_announced(): void {
		$coordinators = (string) file_get_contents( KIVUN_DIR . 'includes/class-kivun-coordinators.php' );
		$this->assertMatchesRegularExpression(
			'/function attach_to_lead\(.*?\$lead_id <= 0.*?do_action\( \'kivun_lead_saved\', \$lead_id, \$post_id \);/s',
			$coordinators
		);

		foreach ( array( 'class-kivun-lead-capture', 'class-kivun-workshops', 'class-kivun-courses', 'class-kivun-woocommerce', 'class-kivun-holland' ) as $file ) {
			$source = (string) file_get_contents( KIVUN_DIR . 'includes/' . $file . '.php' );
			$this->assertStringContainsString( 'Kivun_Coordinators::attach_to_lead(', $source, $file . ' files a lead without announcing it' );
		}

		$jobs = (string) file_get_contents( KIVUN_DIR . 'includes/class-kivun-jobs.php' );
		$this->assertMatchesRegularExpression(
			'/if \( false === \$inserted \) \{.*?\n\t\t\}\n.*?do_action\( \'kivun_application_saved\', \(int\) \$wpdb->insert_id \);\n\n\t\t\$details =/s',
			$jobs,
			'the application must be announced before the mail and the rota move insert_id'
		);

		$core = (string) file_get_contents( KIVUN_DIR . 'includes/class-kivun-core.php' );
		$this->assertStringContainsString( "'class-kivun-lead-webhook',", $core );
		$this->assertStringContainsString( 'Kivun_Lead_Webhook::init();', $core );
	}

	/**
	 * The address is a setting, hidden on the screen, and only a web address.
	 *
	 * @return void
	 */
	public function test_the_address_is_a_hidden_setting(): void {
		$settings = (string) file_get_contents( KIVUN_DIR . 'admin/class-kivun-admin-settings.php' );

		$this->assertStringContainsString( "'lead_webhook_url'           => trim( esc_url_raw( wp_unslash( \$_POST['lead_webhook_url'] ?? '' ), array( 'https', 'http' ) ) ),", $settings );
		$this->assertStringContainsString( "'lead_webhook_source'        => sanitize_text_field(", $settings );
		$this->assertMatchesRegularExpression( '/<input type="password" name="lead_webhook_url" .*? autocomplete="off"/', $settings );
	}

	/**
	 * The older, generic webhook ("Webhook URL (n8n / Zapier / Make)") is
	 * gone, at the client's request (2.69.1): one address on the settings
	 * page that leads are sent to, so there is no second box to paste the
	 * management system's address into by mistake — where it would have
	 * gone out in another shape, unacknowledged and never retried.
	 *
	 * @return void
	 */
	public function test_the_old_webhook_is_gone(): void {
		$this->assertFileDoesNotExist( KIVUN_DIR . 'includes/class-kivun-notifications.php' );
		$this->assertFalse( class_exists( 'Kivun_Notifications', false ) );

		$core = (string) file_get_contents( KIVUN_DIR . 'includes/class-kivun-core.php' );
		$this->assertStringNotContainsString( 'Kivun_Notifications', $core );
		$this->assertStringNotContainsString( 'class-kivun-notifications', $core );

		$settings = (string) file_get_contents( KIVUN_DIR . 'admin/class-kivun-admin-settings.php' );
		$this->assertStringNotContainsString( 'name="webhook_url"', $settings );
		$this->assertStringNotContainsString( "'webhook_url'", $settings );
		$this->assertStringNotContainsString( 'n8n / Zapier / Make', $settings );
	}
}
