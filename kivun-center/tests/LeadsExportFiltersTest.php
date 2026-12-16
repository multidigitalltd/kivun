<?php
/**
 * The leads export holds what the leads table was showing.
 *
 * The export button carried the content filter alone, so a table cut to one
 * city, one status, a search or a week downloaded as every lead of that
 * content — and the file was read as the screen. Asked for by the client:
 * export what the filter shows, not everything (2.67.1). The table and the
 * export now read the filters through one function,
 * Kivun_Content_Creator::lead_filters(), and the button carries all of them.
 *
 * @package Kivun
 */

declare( strict_types = 1 );

use PHPUnit\Framework\TestCase;

require_once KIVUN_DIR . 'includes/class-kivun-export.php';

/**
 * Kivun_Content_Creator::lead_filters() and Kivun_Export::registrations_sql().
 */
final class LeadsExportFiltersTest extends TestCase {

	/**
	 * Start each test with an empty site, and the city column holding two
	 * spellings of Jerusalem and a town off the list.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		Kivun_Test_State::reset();
		$_GET = array();

		$GLOBALS['wpdb']->results_handler = function ( string $sql ) {
			if ( false === strpos( $sql, 'SELECT city, COUNT(*)' ) ) {
				return array();
			}
			return array(
				(object) array(
					'city' => 'ירושלים',
					'n'    => 4,
				),
				(object) array(
					'city' => 'י"ם',
					'n'    => 1,
				),
				(object) array(
					'city' => 'יבנה',
					'n'    => 2,
				),
			);
		};
	}

	/**
	 * Leave no request behind.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		$_GET = array();
	}

	/**
	 * Every filter on the table is a condition: type, status, gender, city
	 * (every way it was written), search and dates — a backwards range
	 * swapped, as the table swaps it.
	 *
	 * @return void
	 */
	public function test_each_filter_is_a_condition(): void {
		$filters = Kivun_Content_Creator::lead_filters(
			array(
				'kivun_ltype'   => array( 'lead', 'not-a-type' ),
				'kivun_lstatus' => array( Kivun_Admin::UNTOUCHED_FILTER ),
				'kivun_lgender' => array( 'female' ),
				'kivun_lcity'   => array( 'ירושלים' ),
				'kivun_ls'      => 'כהן',
				'kivun_lfrom'   => '2026-12-31',
				'kivun_lto'     => '2026-12-01',
			)
		);
		$all     = implode( "\n", $filters['conds'] );

		$this->assertStringContainsString( "r.type IN ( 'lead' )", $all, 'only the types the table offers' );
		$this->assertStringContainsString( "r.status IN ( '',", $all, '"לא טופלו" is the words it stands for' );
		$this->assertStringContainsString( 'r.gender', $all );
		$this->assertStringContainsString( 'r.city IN ( \'ירושלים\', \'י"ם\' )', $all, 'the city as it was written, every way' );
		$this->assertStringContainsString( "r.name LIKE '%כהן%'", $all );
		$this->assertStringContainsString( "r.created_at >= '2026-12-01 00:00:00'", $all );
		$this->assertStringContainsString( "r.created_at <= '2026-12-31 23:59:59'", $all );
		$this->assertSame( '2026-12-01', $filters['from'] );
		$this->assertSame( '2026-12-31', $filters['to'] );
		$this->assertStringNotContainsString( 'holland', $all, 'the table and the export each decide that' );
	}

	/**
	 * No filter, no condition: the export from an unfiltered table is all of
	 * it, as before.
	 *
	 * @return void
	 */
	public function test_no_filter_is_no_condition(): void {
		$this->assertSame( array(), Kivun_Content_Creator::lead_filters( array() )['conds'] );
	}

	/**
	 * The export's query holds the table's conditions.
	 *
	 * @return void
	 */
	public function test_the_export_holds_the_tables_conditions(): void {
		$table = Kivun_Content_Creator::lead_filters(
			array(
				'kivun_lcity' => array( 'ירושלים' ),
				'kivun_ls'    => 'כהן',
			)
		);

		$sql = Kivun_Export::registrations_sql(
			array( 12 ),
			array(
				'from' => '2026-11-01',
				'to'   => '',
			),
			$table
		);

		$this->assertStringContainsString( 'r.course_id IN ( 12 )', $sql );
		$this->assertStringContainsString( "r.created_at >= '2026-11-01 00:00:00'", $sql );
		$this->assertStringContainsString( "r.type <> 'holland'", $sql );
		$this->assertStringContainsString( 'r.city IN ( \'ירושלים\', \'י"ם\' )', $sql );
		$this->assertStringContainsString( "r.name LIKE '%כהן%'", $sql );
		$this->assertStringContainsString( 'ORDER BY r.created_at DESC', $sql );
	}

	/**
	 * The table's conditions arrive whole. They are prepared already, so
	 * they are added after the export prepares its own: a search for "sara"
	 * is LIKE '%sara%', which a second prepare would read as a %s.
	 *
	 * @return void
	 */
	public function test_the_tables_conditions_are_not_prepared_twice(): void {
		$sql = Kivun_Export::registrations_sql(
			array(),
			array(
				'from' => '2026-11-01',
				'to'   => '',
			),
			array( 'conds' => array( "r.name LIKE '%sara%'" ) )
		);

		$this->assertStringContainsString( "r.created_at >= '2026-11-01 00:00:00'", $sql );
		$this->assertStringContainsString( "r.name LIKE '%sara%'", $sql );
	}

	/**
	 * Asking the table for the Holland type does not bring the questionnaire
	 * into a file: the export leaves it out unless asked for it by name,
	 * which only its readers may do.
	 *
	 * @return void
	 */
	public function test_the_table_filters_cannot_reach_holland(): void {
		$table = Kivun_Content_Creator::lead_filters( array( 'kivun_ltype' => array( 'holland' ) ) );
		$sql   = Kivun_Export::registrations_sql(
			array(),
			array(
				'from' => '',
				'to'   => '',
			),
			$table
		);

		$this->assertStringContainsString( "r.type <> 'holland'", $sql );
		$this->assertStringNotContainsString( "IN ( 'holland' )", $sql );
	}

	/**
	 * The button's link carries the filters, and the export reads them with
	 * the table's own function.
	 *
	 * @return void
	 */
	public function test_the_button_carries_the_filters(): void {
		$url = Kivun_Export::url(
			'registrations',
			0,
			0,
			array(
				'kivun_ls'    => 'sara',
				'kivun_lcity' => array( 'ירושלים' ),
			)
		);
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );

		$this->assertSame( 'kivun_export_csv', $query['action'] );
		$this->assertSame( 'registrations', $query['type'] );
		$this->assertSame( 'sara', $query['kivun_ls'] );
		$this->assertSame( array( 'ירושלים' ), $query['kivun_lcity'] );
		$this->assertArrayNotHasKey( 'post_id', $query, 'no content is not content 0' );

		$console = (string) file_get_contents( KIVUN_DIR . 'includes/class-kivun-content-creator.php' );
		$this->assertStringContainsString( "Kivun_Export::url( 'registrations', 0, 0, \$export_args )", $console );
		$this->assertStringContainsString( '$export_args            = $base_args;', $console );
		$this->assertStringContainsString( "unset( \$export_args['kivun_tab'] );", $console );
		$this->assertLessThan(
			strpos( $console, "\$base_args['kivun_lpp'] = \$per_page;" ),
			strpos( $console, '$export_args            = $base_args;' ),
			'the export takes the rows per page — and pages are not a filter'
		);

		$export = (string) file_get_contents( KIVUN_DIR . 'includes/class-kivun-export.php' );
		$this->assertStringContainsString( '$table = Kivun_Content_Creator::lead_filters( wp_unslash( $_GET ) );', $export );
		$this->assertStringContainsString( 'self::export_registrations( $post_ids, self::date_range(), $table );', $export );
	}
}
