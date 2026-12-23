<?php
/**
 * A recurring workshop's dates (2.69.0).
 *
 * Asked for by the client: the same workshop can run five times in a month,
 * so a recurring workshop ("סדנה שוטפת") takes a list of dates. Sign-up is
 * always for the nearest one still ahead and moves on by itself the day
 * after it; each sign-up keeps its date, and the leads table and its export
 * filter by it.
 *
 * @package Kivun
 */

declare( strict_types = 1 );

use PHPUnit\Framework\TestCase;

require_once KIVUN_DIR . 'includes/class-kivun-workshops.php';
require_once KIVUN_DIR . 'includes/class-kivun-export.php';

/**
 * The dates, the sign-up that follows them, and the filter.
 */
final class SessionDatesTest extends TestCase {

	/**
	 * A recurring workshop with no dates yet.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		Kivun_Test_State::reset();
		Kivun_Test_State::$posts[51] = array(
			'post_type'   => 'kivun_session',
			'post_title'  => 'סדנת קורות חיים',
			'post_status' => 'publish',
		);
		Kivun_Test_State::$meta[51]  = array( '_kivun_session_recurring' => '1' );
	}

	/**
	 * A date some days from today, as stored.
	 *
	 * @param int $days Days from today; negative for the past.
	 * @return string
	 */
	private function day( int $days ): string {
		return wp_date( 'Y-m-d', time() + $days * DAY_IN_SECONDS );
	}

	/**
	 * Give the workshop its dates.
	 *
	 * @param string[] $dates The dates, in any order.
	 * @return void
	 */
	private function dates( array $dates ): void {
		Kivun_Test_State::$meta[51]['_kivun_session_dates'] = $dates;
	}

	/**
	 * What is kept is a real date, once, earliest first — from a list or
	 * from one line of them.
	 *
	 * @return void
	 */
	public function test_only_real_dates_are_kept_in_order(): void {
		$this->assertSame(
			array( '2027-01-05', '2027-01-19' ),
			kivun_session_clean_dates( array( '2027-01-19', '', 'not a date', '2027-01-05', '2027-02-31', '2027-01-19' ) )
		);
		$this->assertSame( array( '2027-01-05', '2027-01-12' ), kivun_session_clean_dates( '2027-01-12, 2027-01-05' ) );
		$this->assertSame( array(), kivun_session_clean_dates( '' ) );
	}

	/**
	 * The dates belong to the switch: a workshop switched back to a one-off
	 * has none, whatever is stored.
	 *
	 * @return void
	 */
	public function test_a_one_off_workshop_has_no_dates(): void {
		$this->dates( array( $this->day( 3 ) ) );
		$this->assertSame( array( $this->day( 3 ) ), kivun_session_dates( 51 ) );

		Kivun_Test_State::$meta[51]['_kivun_session_recurring'] = '';
		$this->assertSame( array(), kivun_session_dates( 51 ) );
		$this->assertSame( '', kivun_session_upcoming_date( 51 ) );
	}

	/**
	 * Sign-up is for the nearest date not passed — today's counts — and
	 * the day after a date it is the next one's turn.
	 *
	 * @return void
	 */
	public function test_sign_up_moves_on_the_day_after_each_date(): void {
		$this->dates( array( $this->day( 14 ), $this->day( -7 ), $this->day( 0 ), $this->day( 7 ) ) );
		$this->assertSame( $this->day( 0 ), kivun_session_upcoming_date( 51 ), 'the day itself still takes sign-ups' );

		$this->dates( array( $this->day( 14 ), $this->day( -7 ), $this->day( -1 ), $this->day( 7 ) ) );
		$this->assertSame( $this->day( 7 ), kivun_session_upcoming_date( 51 ) );

		$this->dates( array( $this->day( -7 ), $this->day( -1 ) ) );
		$this->assertSame( '', kivun_session_upcoming_date( 51 ) );
	}

	/**
	 * With dates, the dates decide whether the workshop is open — not
	 * "open until", in either direction.
	 *
	 * @return void
	 */
	public function test_the_dates_decide_and_not_open_until(): void {
		Kivun_Test_State::$meta[51]['_kivun_session_valid_until'] = $this->day( -30 );
		$this->dates( array( $this->day( 5 ) ) );
		$this->assertTrue( kivun_session_registration_open( 51 ) );

		Kivun_Test_State::$meta[51]['_kivun_session_valid_until'] = $this->day( 30 );
		$this->dates( array( $this->day( -5 ) ) );
		$this->assertFalse( kivun_session_registration_open( 51 ), 'every date has passed' );

		// No dates: "open until" as before.
		$this->dates( array() );
		$this->assertTrue( kivun_session_registration_open( 51 ) );
	}

	/**
	 * The cycle names the date sign-ups go to and the ones after it; once
	 * the last has gone by it is the next cycle's turn.
	 *
	 * @return void
	 */
	public function test_the_cycle_names_the_date_and_the_ones_after(): void {
		$this->dates( array( $this->day( -3 ), $this->day( 4 ), $this->day( 11 ), $this->day( 18 ) ) );
		$cycle = kivun_session_cycle( 51 );
		$this->assertSame( 'open', $cycle['state'] );
		$this->assertSame( $this->day( 4 ), $cycle['date'] );
		$this->assertSame( array( $this->day( 11 ), $this->day( 18 ) ), $cycle['later'] );

		Kivun_Test_State::$meta[51]['_kivun_session_next_open'] = $this->day( 20 );
		$this->dates( array( $this->day( -10 ), $this->day( -3 ) ) );
		$cycle = kivun_session_cycle( 51 );
		$this->assertSame( 'next', $cycle['state'] );
		$this->assertSame( '', $cycle['date'] );
		$this->assertSame( array(), $cycle['later'] );
		$this->assertSame( $this->day( 20 ), $cycle['next'] );
	}

	/**
	 * The page says which date sign-up is for, and which come after.
	 *
	 * @return void
	 */
	public function test_the_page_names_the_nearest_date(): void {
		$this->dates( array( $this->day( 4 ), $this->day( 11 ), $this->day( 18 ) ) );
		$html = Kivun_Workshops::session_status_html( 51 );
		$this->assertStringContainsString( 'kivun-cycle--open', $html );
		$this->assertStringContainsString( 'ההרשמה פתוחה למועד הקרוב: ' . kivun_display_date( $this->day( 4 ) ), $html );
		$this->assertStringContainsString( 'המועדים הבאים: ' . kivun_display_date( $this->day( 11 ) ) . ', ' . kivun_display_date( $this->day( 18 ) ), $html );

		// The last date: nothing after it to name.
		$this->dates( array( $this->day( -4 ), $this->day( 2 ) ) );
		$html = Kivun_Workshops::session_status_html( 51 );
		$this->assertStringContainsString( 'ההרשמה פתוחה למועד הקרוב: ' . kivun_display_date( $this->day( 2 ) ), $html );
		$this->assertStringNotContainsString( 'המועדים הבאים', $html );
	}

	/**
	 * The places are per date: the count is of this date's sign-ups.
	 *
	 * @return void
	 */
	public function test_the_places_are_counted_per_date(): void {
		Kivun_Test_State::$meta[51]['_kivun_capacity'] = '20';
		$this->dates( array( $this->day( -4 ), $this->day( 3 ) ) );

		$asked                        = array();
		$GLOBALS['wpdb']->var_handler = static function ( string $sql ) use ( &$asked ) {
			$asked[] = $sql;
			return '12';
		};

		$this->assertSame( 8, kivun_get_spots_left( 51 ) );
		$this->assertStringContainsString( "session_date = '" . $this->day( 3 ) . "'", $asked[0] );

		// Without dates, every sign-up for the workshop, as before.
		$this->dates( array() );
		$asked = array();
		kivun_get_spots_left( 51 );
		$this->assertStringNotContainsString( 'session_date', $asked[0] );
	}

	/**
	 * A sign-up is kept with its date, the duplicate check is per date, and
	 * the mail says which date it is.
	 *
	 * @return void
	 */
	public function test_a_sign_up_is_kept_with_its_date(): void {
		$this->dates( array( $this->day( -4 ), $this->day( 3 ), $this->day( 10 ) ) );

		$asked                        = array();
		$GLOBALS['wpdb']->var_handler = static function ( string $sql ) use ( &$asked ) {
			$asked[] = $sql;
			return null;
		};

		$result = Kivun_Workshops::save_lead(
			51,
			array(
				'name'  => 'דנה',
				'phone' => '0501234567',
			)
		);
		$this->assertTrue( $result );

		$row = Kivun_Test_State::$inserts[0]['data'];
		$this->assertSame( $this->day( 3 ), $row['session_date'] );
		$this->assertSame( 'new_lead', $row['status'] );
		$this->assertCount( count( $row ), Kivun_Test_State::$inserts[0]['format'], 'a column without a format' );

		$duplicate = implode( "\n", array_filter( $asked, static fn( $sql ) => false !== strpos( $sql, 'SELECT id FROM' ) ) );
		$this->assertStringContainsString( "session_date = '" . $this->day( 3 ) . "'", $duplicate, 'the same person on another date is not a duplicate' );

		$this->assertNotEmpty( Kivun_Test_State::$mail );
		$this->assertStringContainsString( kivun_display_date( $this->day( 3 ) ), Kivun_Test_State::$mail[0]['subject'] );
	}

	/**
	 * Once the last date has passed, a sign-up is for the next cycle and
	 * has no date of its own.
	 *
	 * @return void
	 */
	public function test_after_the_last_date_a_sign_up_waits_for_the_next_cycle(): void {
		$this->dates( array( $this->day( -10 ), $this->day( -3 ) ) );
		$GLOBALS['wpdb']->var_handler = static fn() => null;

		$this->assertTrue(
			Kivun_Workshops::save_lead(
				51,
				array(
					'name'  => 'דנה',
					'phone' => '0501234567',
				)
			)
		);

		$row = Kivun_Test_State::$inserts[0]['data'];
		$this->assertArrayNotHasKey( 'session_date', $row );
		$this->assertSame( 'next_cycle', $row['status'] );
	}

	/**
	 * The filter takes a workshop and a date together, several joined with
	 * OR, and nothing that is not a number and a real date.
	 *
	 * @return void
	 */
	public function test_the_filter_takes_a_workshop_and_a_date(): void {
		$filters = Kivun_Content_Creator::lead_filters(
			array(
				'kivun_ldate' => array( '51:2027-01-05', '51:2027-01-19', '51:2027-02-31', '0:2027-01-05', "51:2027-01-05' OR 1=1", 'abc' ),
			)
		);

		$this->assertSame( array( '51:2027-01-05', '51:2027-01-19' ), $filters['session_date'] );
		$this->assertContains(
			"( ( r.course_id = 51 AND r.session_date = '2027-01-05' ) OR ( r.course_id = 51 AND r.session_date = '2027-01-19' ) )",
			$filters['conds']
		);

		// Nothing chosen, no condition.
		$none = Kivun_Content_Creator::lead_filters( array() );
		$this->assertSame( array(), $none['session_date'] );
		foreach ( $none['conds'] as $cond ) {
			$this->assertStringNotContainsString( 'session_date', $cond );
		}
	}

	/**
	 * The export takes the date filter with the rest, as the table does.
	 *
	 * @return void
	 */
	public function test_the_export_takes_the_date_filter(): void {
		$table = Kivun_Content_Creator::lead_filters( array( 'kivun_ldate' => array( '51:2027-01-05' ) ) );
		$sql   = Kivun_Export::registrations_sql(
			array(),
			array(
				'from' => '',
				'to'   => '',
			),
			$table
		);
		$this->assertStringContainsString( "( r.course_id = 51 AND r.session_date = '2027-01-05' )", $sql );
	}

	/**
	 * The choices are the workshops and dates people signed up for, each
	 * with its count — a deleted workshop's still among them.
	 *
	 * @return void
	 */
	public function test_the_choices_are_what_people_signed_up_for(): void {
		$GLOBALS['wpdb']->results_handler = static function ( string $sql ) {
			if ( false === strpos( $sql, 'r.session_date <> \'\'' ) ) {
				return array();
			}
			return array(
				(object) array(
					'course_id'    => 51,
					'session_date' => '2027-01-19',
					'n'            => 3,
					'post_title'   => 'סדנת קורות חיים',
				),
				(object) array(
					'course_id'    => 77,
					'session_date' => '2026-11-02',
					'n'            => 1,
					'post_title'   => null,
				),
			);
		};

		$this->assertSame(
			array(
				array(
					'value' => '51:2027-01-19',
					'label' => '19/01/2027 · סדנת קורות חיים (3)',
				),
				array(
					'value' => '77:2026-11-02',
					'label' => '02/11/2026 · סדנה שנמחקה (1)',
				),
			),
			Kivun_Content_Creator::session_date_choices()
		);
	}

	/**
	 * The date reaches the management system with the rest of the lead.
	 *
	 * @return void
	 */
	public function test_the_date_is_sent_with_the_lead(): void {
		$body = Kivun_Lead_Webhook::payload(
			array(
				'id'           => 9,
				'course_id'    => 51,
				'type'         => 'session',
				'name'         => 'דנה',
				'phone'        => '0501234567',
				'session_date' => '2027-01-05',
			)
		);
		$this->assertSame( '05/01/2027', $body['session_date'] );

		$body = Kivun_Lead_Webhook::payload(
			array(
				'id'    => 9,
				'type'  => 'lead',
				'name'  => 'דנה',
				'phone' => '0501234567',
			)
		);
		$this->assertArrayNotHasKey( 'session_date', $body );
	}

	/**
	 * The dates reach the console, wp-admin, the save, the table, the file
	 * and the database.
	 *
	 * @return void
	 */
	public function test_the_dates_are_wired_through(): void {
		$cc = (string) file_get_contents( KIVUN_DIR . 'includes/class-kivun-content-creator.php' );
		$this->assertStringContainsString( 'name="session_dates[]"', $cc );
		$this->assertStringContainsString( "'_kivun_session_dates'       => empty( \$_POST['session_recurring'] ) ? array() : kivun_session_clean_dates(", $cc );
		$this->assertStringContainsString( 'name="kivun_ldate[]"', $cc );
		$this->assertStringContainsString( "\$base_args['kivun_ldate'] = \$sdate_filter;", $cc, 'the paging and the export lose the date filter' );

		$admin = (string) file_get_contents( KIVUN_DIR . 'includes/class-kivun-admin.php' );
		$this->assertStringContainsString( 'name="_kivun_session_dates[]"', $admin );
		$this->assertStringContainsString( "update_post_meta( \$post_id, '_kivun_session_dates', kivun_session_clean_dates(", $admin );

		$export = (string) file_get_contents( KIVUN_DIR . 'includes/class-kivun-export.php' );
		$this->assertStringContainsString( "array( 'ID', 'קורס / סדנה', 'מועד הסדנה' )", $export );
		$this->assertStringContainsString( "kivun_display_date( (string) ( \$r['session_date'] ?? '' ) )", $export );

		$installer = (string) file_get_contents( KIVUN_DIR . 'includes/class-kivun-installer.php' );
		$this->assertStringContainsString( "'session_date'      => \"varchar(10) NOT NULL DEFAULT ''\",", $installer );
		$this->assertStringContainsString( "session_date varchar(10)        NOT NULL DEFAULT '',", $installer );

		foreach ( array( 'assets/js/frontend.js', 'assets/js/frontend.min.js' ) as $script ) {
			$js = (string) file_get_contents( KIVUN_DIR . $script );
			$this->assertStringContainsString( 'kivun-sessdate-add', $js, $script );
		}
	}
}
