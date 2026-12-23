<?php
/**
 * What the security review of 2.69.1 closed.
 *
 * Each test holds one door shut: a leads reader stays out of the campaigns,
 * an author edits only what is theirs, a lead is written only by whoever may
 * read it, a CV cannot be fetched by guessing its name, and text from a title
 * or from another site is parsed rather than run.
 *
 * @package Kivun
 */

declare( strict_types = 1 );

use PHPUnit\Framework\TestCase;

require_once KIVUN_DIR . 'includes/class-kivun-campaigns.php';
require_once KIVUN_DIR . 'includes/class-kivun-employer.php';
require_once KIVUN_DIR . 'includes/class-kivun-jobs.php';
require_once KIVUN_DIR . 'includes/class-kivun-newspapers.php';

/**
 * The doors the review found open.
 */
final class SecurityHardeningTest extends TestCase {

	/**
	 * Start each test with an empty site.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		Kivun_Test_State::reset();
		$_POST = array();
	}

	/**
	 * Put the request back.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		$_POST = array();
	}

	// ── The leads reader ──────────────────────────────────────────────────────

	/**
	 * A person invited to read the leads is promised the leads and nothing
	 * else. The console hid the campaigns from them, but the handlers asked
	 * the leads question — so a request sent by hand could re-point every
	 * short link already in print.
	 *
	 * @return void
	 */
	public function test_a_leads_reader_runs_no_campaigns(): void {
		kivun_test_set_caps( array( 'read', 'kivun_view_leads' ) );

		$this->assertTrue( Kivun_Content_Creator::can_manage_leads(), 'the leads themselves stay open to them' );
		$this->assertFalse( Kivun_Campaigns::can_manage() );
		$this->assertFalse( Kivun_Phones::can_manage() );
		$this->assertFalse( Kivun_Newspapers::can_manage() );
	}

	/**
	 * Editors and administrators keep all of it.
	 *
	 * @return void
	 */
	public function test_editors_and_administrators_still_run_them(): void {
		foreach ( array( 'edit_others_posts', 'manage_options' ) as $cap ) {
			kivun_test_set_caps( array( 'read', $cap ) );

			$this->assertTrue( Kivun_Campaigns::can_manage(), $cap );
			$this->assertTrue( Kivun_Phones::can_manage(), $cap );
			$this->assertTrue( Kivun_Newspapers::can_manage(), $cap );
		}
	}

	// ── Writing a lead ────────────────────────────────────────────────────────

	/**
	 * An author may publish a page (edit_posts) and does not see the leads
	 * table — so sets neither the status nor the note of a lead on it.
	 *
	 * @return void
	 */
	public function test_writing_a_lead_takes_the_right_to_read_it(): void {
		kivun_test_set_caps( array( 'edit_posts' ) );
		$this->assertFalse( Kivun_Admin::may_write_row( 'registrations' ) );
		$this->assertFalse( Kivun_Admin::may_write_row( 'applications' ) );

		kivun_test_set_caps( array( 'kivun_view_leads' ) );
		$this->assertTrue( Kivun_Admin::may_write_row( 'registrations' ) );
		$this->assertFalse( Kivun_Admin::may_write_row( 'applications' ) );

		kivun_test_set_caps( array( 'kivun_employer', 'kivun_manage_jobs' ) );
		$this->assertTrue( Kivun_Admin::may_write_row( 'applications' ), 'the jobs-board manager works the applications' );

		kivun_test_set_caps( array( 'edit_posts', 'edit_others_posts' ) );
		$this->assertTrue( Kivun_Admin::may_write_row( 'registrations' ) );
		$this->assertTrue( Kivun_Admin::may_write_row( 'applications' ) );
	}

	/**
	 * The sign-ups box on a course's edit screen is the same list, so it is
	 * there only for those who may read it.
	 *
	 * @return void
	 */
	public function test_the_sign_ups_box_asks_the_same_question(): void {
		$admin = (string) file_get_contents( KIVUN_DIR . 'includes/class-kivun-admin.php' );

		$this->assertMatchesRegularExpression(
			"/if \\( Kivun_Content_Creator::can_manage_leads\\(\\) \\) \\{\\s*add_meta_box\\( 'kivun_course_leads'/",
			$admin
		);
		$this->assertMatchesRegularExpression(
			"/if \\( self::may_write_row\\( 'applications' \\) \\) \\{\\s*add_meta_box\\( 'kivun_job_apps'/",
			$admin
		);
	}

	// ── Someone else's content ────────────────────────────────────────────────

	/**
	 * The group comes from the request. Saving into a group that holds a
	 * post this user may not edit is refused before anything is written —
	 * otherwise an author could overwrite a live page, and the address its
	 * leads are mailed to.
	 *
	 * @return void
	 */
	public function test_saving_into_someone_elses_group_is_refused(): void {
		kivun_test_set_caps( array( 'edit_posts' ) );
		Kivun_Test_State::$posts[5]                        = array( 'post_type' => 'kivun_course' );
		Kivun_Test_State::$meta[5]['_kivun_content_group'] = 'their-group';
		$_POST = array(
			'title'   => 'כותרת',
			'group'   => 'their-group',
			'publish' => array( 'course' ),
			'email'   => 'someone@example.test',
		);

		$result = Kivun_Content_Creator::run_save();

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'kivun_cannot_edit', $result->get_error_code() );
		$this->assertSame( array(), Kivun_Test_State::$updates );
		$this->assertSame( array(), Kivun_Test_State::$inserts );
	}

	/**
	 * Going live needs publish_posts, and every other door into someone
	 * else's post asks edit_post on it: the landing form, the duplicate and
	 * the archive. An upload needs upload_files.
	 *
	 * @return void
	 */
	public function test_the_other_doors_ask_too(): void {
		$console = (string) file_get_contents( KIVUN_DIR . 'includes/class-kivun-content-creator.php' );
		$landing = (string) file_get_contents( KIVUN_DIR . 'includes/class-kivun-landing.php' );

		$this->assertStringContainsString( "if ( 'draft' !== \$status['status'] && ! current_user_can( 'publish_posts' ) ) {", $console );
		$this->assertStringContainsString( "&& current_user_can( 'edit_post', \$post_id ) ) {\n\t\t\t\$group = wp_generate_uuid4();", $console, 'the duplicate' );
		$this->assertMatchesRegularExpression( "/if \\( ! current_user_can\\( 'edit_post', \\\$id \\) \\) \\{\\s*wp_send_json_error\\( array\\( 'message' => __\\( 'אין לך הרשאה לערוך את התוכן הזה\\.'/", $console, 'the archive' );
		$this->assertStringContainsString( "! empty( \$_FILES[ \$file_field ]['name'] ) && current_user_can( 'upload_files' )", $console );

		$this->assertStringContainsString( "if ( \$landing_id && ! current_user_can( 'edit_post', \$landing_id ) ) {", $landing );
		$this->assertStringContainsString( "if ( 'publish' === \$status && ! current_user_can( 'publish_posts' ) ) {", $landing );
		$this->assertStringContainsString( "! empty( \$_FILES['thumbnail_file']['name'] ) && current_user_can( 'upload_files' )", $landing );
	}

	// ── The job board ─────────────────────────────────────────────────────────

	/**
	 * A stored CV starts with a random prefix. The folder is closed to the
	 * web, but a server that ignores that would hand "cv.pdf" to anyone who
	 * asked; the applicant's own name stays, for the download and the mail.
	 *
	 * @return void
	 */
	public function test_a_stored_cv_cannot_be_found_by_guessing(): void {
		$dir   = sys_get_temp_dir();
		$first = Kivun_Jobs::cv_file_name( $dir, 'cv.pdf', '.pdf' );
		$again = Kivun_Jobs::cv_file_name( $dir, 'cv.pdf', '.pdf' );

		$this->assertMatchesRegularExpression( '/^[a-z0-9]{16}-cv\.pdf$/', $first );
		$this->assertNotSame( $first, $again );

		$jobs = (string) file_get_contents( KIVUN_DIR . 'includes/class-kivun-jobs.php' );
		$this->assertStringContainsString( "'unique_filename_callback' => array( __CLASS__, 'cv_file_name' ),", $jobs );
	}

	/**
	 * Nobody opens an employer account on their own any more. An open sign-up
	 * published a job at once and mailed every applicant's CV to whoever had
	 * signed up; accounts are now opened by the jobs-board manager.
	 *
	 * @return void
	 */
	public function test_there_is_no_self_registration(): void {
		$employer = (string) file_get_contents( KIVUN_DIR . 'includes/class-kivun-employer.php' );
		$js       = (string) file_get_contents( KIVUN_DIR . 'assets/js/frontend.js' );

		$this->assertStringNotContainsString( 'kivun_register_employer', $employer );
		$this->assertStringNotContainsString( 'function ajax_register_employer', $employer );
		$this->assertStringContainsString( "add_action( 'wp_ajax_kivun_create_employer'", $employer, 'the manager still opens accounts' );
		$this->assertStringNotContainsString( 'kivun_register_employer', $js );
		$this->assertFileDoesNotExist( KIVUN_DIR . 'templates/employer/register-form.php' );

		// A page that still carries the shortcode explains, and offers no form.
		$html = Kivun_Shortcodes::render_employer_register();
		$this->assertStringContainsString( 'class="kivun-notice"', $html );
		$this->assertStringNotContainsString( '<form', $html );
		$this->assertStringNotContainsString( 'password', $html );
	}

	/**
	 * A disabled publisher is out of every job action, choosing the job's
	 * coordinator included.
	 *
	 * @return void
	 */
	public function test_a_disabled_publisher_picks_no_coordinator(): void {
		$employer = (string) file_get_contents( KIVUN_DIR . 'includes/class-kivun-employer.php' );
		$start    = strpos( $employer, 'public static function ajax_set_coordinator' );
		$body     = substr( $employer, (int) $start, 900 );

		$this->assertStringContainsString( 'self::require_employer();', $body );
	}

	// ── Text that is parsed, not run ──────────────────────────────────────────

	/**
	 * The WhatsApp message is built from the title and the other fields. An
	 * entity-encoded tag in a title decodes into a real one, and assigning it
	 * to innerHTML — even of a div that is never shown — runs its onerror.
	 *
	 * @return void
	 */
	public function test_the_whatsapp_text_is_parsed_not_injected(): void {
		$js    = (string) file_get_contents( KIVUN_DIR . 'assets/js/frontend.js' );
		$start = strpos( $js, 'function kivunWaField' );
		$body  = substr( $js, (int) $start, (int) strpos( $js, 'function kivunWaShareLink' ) - (int) $start );

		$this->assertStringNotContainsString( '.innerHTML =', $body );
		$this->assertStringContainsString( "new DOMParser().parseFromString(text, 'text/html').body.textContent", $body );

		// The site loads the built file, so it has to carry the change.
		$min = (string) file_get_contents( KIVUN_DIR . 'assets/js/frontend.min.js' );
		$this->assertSame( substr_count( $js, 'new DOMParser' ), substr_count( $min, 'new DOMParser' ) );
	}

	/**
	 * The settings page writes a list from another site into option values.
	 * Its escape now covers the quotes an attribute ends on.
	 *
	 * @return void
	 */
	public function test_the_settings_page_escapes_quotes(): void {
		$settings = (string) file_get_contents( KIVUN_DIR . 'admin/class-kivun-admin-settings.php' );

		$this->assertSame( 0, substr_count( $settings, "return d.innerHTML;\n" ) );
		$this->assertSame( 3, substr_count( $settings, "return d.innerHTML.replace( /\"/g, '&quot;' ).replace( /'/g, '&#39;' );" ) );
	}
}
