<?php
/**
 * The newspapers list, and giving newspapers free numbers in a campaign.
 *
 * The client advertises a campaign in several newspapers, each with its own
 * tracking number, and used to pick the numbers by hand in the phones tab.
 * Now the newspapers are ticked on the campaign, and each is given a number
 * from the pool with nothing assigned for a month from a date — after which
 * the number is free again (2.67.0).
 *
 * @package Kivun
 */

declare( strict_types = 1 );

use PHPUnit\Framework\TestCase;

require_once KIVUN_DIR . 'includes/class-kivun-short-links.php';
require_once KIVUN_DIR . 'includes/class-kivun-campaigns.php';
require_once KIVUN_DIR . 'includes/class-kivun-publishers.php';
require_once KIVUN_DIR . 'includes/class-kivun-phones.php';
require_once KIVUN_DIR . 'includes/class-kivun-newspapers.php';

/**
 * Kivun_Newspapers.
 */
final class NewspapersTest extends TestCase {

	/**
	 * A newspaper on the list.
	 *
	 * @param int    $id    Its id.
	 * @param string $label Its name.
	 * @return object
	 */
	private static function paper( int $id, string $label ): object {
		return (object) array(
			'id'    => $id,
			'label' => $label,
		);
	}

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
	 * Leave no request behind.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		$_POST = array();
	}

	/**
	 * A month is a calendar month, ending the day before the same date next
	 * month — and a date next month does not have ends inside it.
	 *
	 * @return void
	 */
	public function test_a_number_is_given_for_a_month(): void {
		$this->assertSame( '2027-01-14', Kivun_Newspapers::month_end( '2026-12-15' ) );
		$this->assertSame( '2026-12-31', Kivun_Newspapers::month_end( '2026-12-01' ) );
		$this->assertSame( '2027-02-27', Kivun_Newspapers::month_end( '2027-01-31' ) );
		$this->assertSame( '2028-02-28', Kivun_Newspapers::month_end( '2028-01-29' ) );
	}

	/**
	 * A free number is an active one with nothing assigned in the dates —
	 * an open-ended period counts as running for ever — and of those the
	 * one that has rested longest.
	 *
	 * @return void
	 */
	public function test_a_free_number_is_one_with_nothing_in_those_dates(): void {
		$asked = '';
		$GLOBALS['wpdb']->row_handler = function ( string $sql ) use ( &$asked ) {
			$asked = $sql;
			return (object) array(
				'id'     => 5,
				'number' => '072-1111111',
			);
		};

		$number = Kivun_Newspapers::free_number( '2026-12-15', '2027-01-14' );

		$this->assertSame( 5, $number->id );
		$this->assertStringContainsString( 'n.is_active = 1', $asked );
		$this->assertStringContainsString( "a.starts_on <= '2027-01-14'", $asked );
		$this->assertStringContainsString( "COALESCE( a.ends_on, '9999-12-31' ) >= '2026-12-15'", $asked );
		$this->assertStringContainsString( 'ORDER BY rested_since IS NOT NULL, rested_since ASC', $asked );
	}

	/**
	 * Each newspaper ticked gets a free number for a month, as the same
	 * assignment the phones tab makes, named by the newspaper; one with a
	 * number in the campaign already is not given a second; and one left
	 * without a number is said so, with the reason.
	 *
	 * @return void
	 */
	public function test_ticked_newspapers_get_free_numbers(): void {
		$wpdb = $GLOBALS['wpdb'];

		$wpdb->results_handler = function ( string $sql ) {
			return false !== strpos( $sql, 'FROM wp_kivun_newspapers WHERE id IN' )
				? array( self::paper( 1, 'המודיע' ), self::paper( 2, 'יתד נאמן' ), self::paper( 3, 'משפחה' ) )
				: array();
		};
		// Yated has a number in this campaign already.
		$wpdb->var_handler = function ( string $sql ) {
			return false !== strpos( $sql, "media = 'יתד נאמן'" ) ? 12 : null;
		};
		// One number left in the pool.
		$free              = array(
			(object) array(
				'id'     => 5,
				'number' => '072-1111111',
			),
		);
		$wpdb->row_handler = function () use ( &$free ) {
			return array_shift( $free );
		};

		$campaign = (object) array( 'id' => 3 );
		$result   = Kivun_Newspapers::add_to_campaign( $campaign, array( 1, 2, 3 ), '2026-12-15' );

		$this->assertSame( array( 'המודיע — 072-1111111' ), $result['added'] );
		$this->assertSame( array( 'יתד נאמן' ), $result['skipped'] );
		$this->assertSame( array( 'משפחה (אין מספר פנוי בתאריכים האלה)' ), $result['failed'] );

		$this->assertCount( 1, Kivun_Test_State::$inserts );
		$row = Kivun_Test_State::$inserts[0];
		$this->assertSame( 'wp_kivun_phone_assignments', $row['table'] );
		$this->assertSame( 5, $row['data']['number_id'] );
		$this->assertSame( 3, $row['data']['campaign_id'] );
		$this->assertSame( 'המודיע', $row['data']['media'], 'the newspaper is the medium the call log shows' );
		$this->assertSame( '2026-12-15', $row['data']['starts_on'] );
		$this->assertSame( '2027-01-14', $row['data']['ends_on'], 'not for a month' );

		// Calls already in on those dates are the newspaper's.
		$this->assertCount( 1, $wpdb->queries );
		$this->assertStringContainsString( 'UPDATE wp_kivun_calls', $wpdb->queries[0] );

		$this->assertSame(
			'מספרים לעיתונים: המודיע — 072-1111111. כבר יש מספר בקמפיין: יתד נאמן. לא קיבלו מספר: משפחה (אין מספר פנוי בתאריכים האלה). אפשר להוסיף מספרים בלשונית „טלפונים”.',
			Kivun_Newspapers::report( $result )
		);
	}

	/**
	 * A newspaper has a number in a campaign while one of its assignments
	 * covers the date — also one made by hand in the phones tab.
	 *
	 * @return void
	 */
	public function test_newspapers_with_a_live_number_are_known(): void {
		$papers      = array( self::paper( 1, 'המודיע' ), self::paper( 2, 'יתד נאמן' ), self::paper( 3, 'משפחה' ) );
		$assignments = array(
			(object) array(
				'media'     => 'המודיע',
				'starts_on' => '2026-12-01',
				'ends_on'   => '2026-12-31',
			),
			(object) array(
				'media'     => 'יתד נאמן',
				'starts_on' => '2026-10-01',
				'ends_on'   => '2026-10-31',
			),
			(object) array(
				'media'     => 'משפחה',
				'starts_on' => '2026-12-10',
				'ends_on'   => null,
			),
		);

		$this->assertSame( array( 1 => true, 3 => true ), Kivun_Newspapers::in_campaign( $papers, $assignments, '2026-12-15' ) );
	}

	/**
	 * The start asked for, or today when it is not a date.
	 *
	 * @return void
	 */
	public function test_the_start_is_a_date_or_today(): void {
		$this->assertSame( '2027-01-03', Kivun_Newspapers::posted_start( '2027-01-03' ) );
		$this->assertSame( wp_date( 'Y-m-d' ), Kivun_Newspapers::posted_start( '' ) );
		$this->assertSame( wp_date( 'Y-m-d' ), Kivun_Newspapers::posted_start( '2027-02-30' ) );
	}

	/**
	 * The list starts from the media the phones tab was given — named
	 * outlets only, each once, none already on the list.
	 *
	 * @return void
	 */
	public function test_the_list_starts_from_the_media_already_used(): void {
		$wpdb                  = $GLOBALS['wpdb'];
		$wpdb->col_handler     = function () {
			return array( 'עיתון', 'newspaper', 'המודיע', ' המודיע ', 'רדיו קול חי', 'רדיו', 'יתד נאמן', 'אחר' );
		};
		$wpdb->results_handler = function ( string $sql ) {
			return false !== strpos( $sql, 'FROM wp_kivun_newspapers ORDER BY' ) ? array( self::paper( 7, 'יתד נאמן' ) ) : array();
		};

		$this->assertSame( 2, Kivun_Newspapers::import_from_assignments() );
		$this->assertSame(
			array( 'המודיע', 'רדיו קול חי' ),
			array_map(
				static function ( array $insert ): string {
					return $insert['data']['label'];
				},
				Kivun_Test_State::$inserts
			)
		);
		$this->assertSame( 0, Kivun_Test_State::$inserts[0]['data']['created_by'] );
	}

	/**
	 * The list refuses a newspaper without a name, and a second by the same
	 * name; and only whoever manages the numbers may change it.
	 *
	 * @return void
	 */
	public function test_the_list_refuses_what_it_cannot_tell_apart(): void {
		$GLOBALS['wpdb']->var_handler = function ( string $sql ) {
			return false !== strpos( $sql, "label = 'המודיע'" ) ? 4 : null;
		};

		foreach ( array( '  ', 'המודיע', ' המודיע  ' ) as $name ) {
			kivun_test_set_caps( array( 'edit_others_posts' ) );
			$_POST = array( 'label' => $name );
			try {
				Kivun_Newspapers::ajax_save();
				$this->fail( 'no answer' );
			} catch ( Kivun_Test_Json $answer ) {
				$this->assertFalse( $answer->ok, 'saved: ' . $name );
			}
		}

		kivun_test_set_caps( array() );
		$_POST = array( 'label' => 'משפחה' );
		try {
			Kivun_Newspapers::ajax_save();
			$this->fail( 'no answer' );
		} catch ( Kivun_Test_Json $answer ) {
			$this->assertFalse( $answer->ok, 'saved without the right to manage numbers' );
		}

		$this->assertSame( array(), Kivun_Test_State::$inserts );
	}

	/**
	 * Loaded, tabled and imported once; a new campaign gives the ticked
	 * newspapers numbers, for whoever manages them; the phones tab keeps the
	 * list and a campaign offers it; and a period saved by hand credits its
	 * calls through the same helper.
	 *
	 * @return void
	 */
	public function test_it_is_wired_in(): void {
		$core      = (string) file_get_contents( KIVUN_DIR . 'includes/class-kivun-core.php' );
		$installer = (string) file_get_contents( KIVUN_DIR . 'includes/class-kivun-installer.php' );
		$campaigns = (string) file_get_contents( KIVUN_DIR . 'includes/class-kivun-campaigns.php' );
		$phones    = (string) file_get_contents( KIVUN_DIR . 'includes/class-kivun-phones.php' );
		$console   = (string) file_get_contents( KIVUN_DIR . 'includes/class-kivun-content-creator.php' );
		$js        = (string) file_get_contents( KIVUN_DIR . 'assets/js/frontend.js' );

		$this->assertStringContainsString( "'class-kivun-newspapers',", $core );
		$this->assertStringContainsString( 'Kivun_Newspapers::init();', $core );
		$this->assertStringContainsString( 'CREATE TABLE IF NOT EXISTS {$wpdb->prefix}kivun_newspapers', $installer );
		$this->assertStringContainsString( "get_option( 'kivun_newspapers_imported' )", $installer );
		$this->assertSame( 2, substr_count( $installer, 'self::import_newspapers();' ) );

		$this->assertStringContainsString( 'if ( $papers && Kivun_Newspapers::can_manage() ) {', $campaigns );
		$this->assertStringContainsString( 'Kivun_Newspapers::add_to_campaign( $created, $papers, $starts )', $campaigns );
		$this->assertStringContainsString( 'self::credit_calls( $assignment_id, $number_id, $starts, $ends );', $phones );

		$this->assertStringContainsString( 'class="kivun-newspaper-form"', $console );
		$this->assertStringContainsString( 'class="kivun-paperadd-form"', $console );
		$this->assertStringContainsString( 'self::newspaper_picks( $kivun_paper_list );', $console );

		$this->assertStringContainsString( 'newspapers: kivunPaperTicked(campForm),', $js );
		$this->assertStringContainsString( "action: 'kivun_add_newspapers',", $js );
		$this->assertStringContainsString( "}, err, 'calls');", $js );
	}
}
