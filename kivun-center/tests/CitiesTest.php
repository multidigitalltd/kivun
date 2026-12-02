<?php
/**
 * The city a visitor picks from a list, and "אחר" that opens a box.
 *
 * The forms asked for a city in a free text box, and the same town came back
 * spelled five ways — five towns in the city filter and in every report. Now
 * every public form that asks offers one list; a town that is not on it is
 * typed in the box "אחר" opens, and that town is what the lead is stored
 * with.
 *
 * @package Kivun
 */

declare( strict_types = 1 );

use PHPUnit\Framework\TestCase;

require_once KIVUN_DIR . 'includes/class-kivun-jobs.php';

/**
 * The list, what a submission resolves to, and the forms that offer it.
 */
final class CitiesTest extends TestCase {

	/**
	 * Start each test with an empty site and no filters.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		Kivun_Test_State::reset();
		global $kivun_test_filters;
		$kivun_test_filters = array();
	}

	/**
	 * Leave no filter behind for the next test.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		global $kivun_test_filters;
		$kivun_test_filters = array();
	}

	/**
	 * The cities as the field shows them, "אחר" included.
	 *
	 * @param string $html The field's markup.
	 * @return array<int,string> The option values, the empty first one left out.
	 */
	private function options( string $html ): array {
		preg_match_all( '#<option value="([^"]*)">#u', $html, $m );
		return array_values( array_filter( $m[1], static fn( string $v ): bool => '' !== $v ) );
	}

	// ── The list ─────────────────────────────────────────────────────────────

	/**
	 * The cities the client listed, in their order, and "אחר" after them.
	 *
	 * @return void
	 */
	public function test_the_list_is_the_clients_in_their_order(): void {
		$this->assertSame(
			array(
				'ירושלים',
				'קרית יערים',
				'גבעת זאב',
				'תל ציון',
				'כוכב יעקב',
				'מעלה אדומים',
				'מבשרת ציון',
				'אדם',
				'מעלה עמוס',
				'בני ברק',
				'אלעד',
				'מודיעין עילית',
				'חיפה',
				'עפולה',
				'פתח תקווה',
				'ביתר עילית',
				'אשדוד',
				'טבריה',
				'אחר',
			),
			$this->options( Kivun_Cities::field() )
		);
	}

	/**
	 * A filter that lists "אחר" itself does not get it shown twice.
	 *
	 * @return void
	 */
	public function test_other_is_shown_once_whatever_a_filter_returns(): void {
		add_filter(
			'kivun_cities',
			static fn( array $cities ): array => array_merge( array( 'אחר', ' ' ), $cities, array( 'ירושלים', 'אחר' ) )
		);

		$options = $this->options( Kivun_Cities::field() );

		$this->assertSame( 1, count( array_keys( $options, 'אחר', true ) ) );
		$this->assertSame( 'אחר', end( $options ) );
		$this->assertSame( 1, count( array_keys( $options, 'ירושלים', true ) ) );
		$this->assertNotContains( '', $options );
	}

	/**
	 * Nothing chosen to begin with: a form that preselected the first city
	 * would record Jerusalem for everyone who skipped the question.
	 *
	 * @return void
	 */
	public function test_nothing_is_chosen_to_begin_with(): void {
		$html = Kivun_Cities::field();

		$this->assertStringContainsString( '<option value="">בחירת עיר</option>', $html );
		$this->assertStringNotContainsString( 'selected', $html );
	}

	// ── The box "אחר" opens ──────────────────────────────────────────────────

	/**
	 * The box is there, hidden and disabled until "אחר" is chosen, and is
	 * posted under the list's name with `_other`.
	 *
	 * @return void
	 */
	public function test_the_box_waits_hidden_and_disabled(): void {
		$html = Kivun_Cities::field( 'address' );

		$this->assertMatchesRegularExpression( '#<select name="address"[^>]*data-kivun-city="אחר"#u', $html );
		$this->assertMatchesRegularExpression( '#<input type="text" name="address_other" class="kivun-city-other"[^>]* hidden disabled>#u', $html );
		$this->assertMatchesRegularExpression( '#name="address_other"[^>]*aria-label="[^"]+"#u', $html );
	}

	/**
	 * One line: a page builder's wpautop() turns a newline between two tags
	 * into a `<br />`.
	 *
	 * @return void
	 */
	public function test_the_field_is_written_on_one_line(): void {
		$this->assertStringNotContainsString( "\n", Kivun_Cities::field( 'city', 'x' ) );
	}

	// ── What is stored ───────────────────────────────────────────────────────

	/**
	 * A city from the list is stored as chosen, and anything typed in a box
	 * that was not open is ignored.
	 *
	 * @return void
	 */
	public function test_a_city_from_the_list_is_stored_as_chosen(): void {
		$this->assertSame( 'בני ברק', Kivun_Cities::resolve( 'בני ברק', '' ) );
		$this->assertSame( 'בני ברק', Kivun_Cities::resolve( 'בני ברק', 'רמת גן' ) );
	}

	/**
	 * "אחר" stores the city typed in the box, not the word.
	 *
	 * @return void
	 */
	public function test_other_stores_the_city_typed(): void {
		$this->assertSame( 'רמת גן', Kivun_Cities::resolve( 'אחר', '  רמת גן ' ) );
	}

	/**
	 * "אחר" with the box left empty still says the visitor answered.
	 *
	 * @return void
	 */
	public function test_other_with_nothing_typed_keeps_the_word(): void {
		$this->assertSame( 'אחר', Kivun_Cities::resolve( 'אחר', '   ' ) );
	}

	/**
	 * No city chosen stays empty, as it always did.
	 *
	 * @return void
	 */
	public function test_no_city_stays_empty(): void {
		$this->assertSame( '', Kivun_Cities::resolve( '', 'רמת גן' ) );
	}

	/**
	 * Both handlers read the box, under the name the field posts it as.
	 *
	 * @return void
	 */
	public function test_both_handlers_read_the_box(): void {
		$leads = (string) file_get_contents( KIVUN_DIR . 'includes/class-kivun-workshops.php' );
		$jobs  = (string) file_get_contents( KIVUN_DIR . 'includes/class-kivun-jobs.php' );

		$this->assertMatchesRegularExpression( "#'city'\s*=> Kivun_Cities::resolve\(\s*sanitize_text_field\( wp_unslash\( \\\$_POST\['city'\][^\n]*\n\s*sanitize_text_field\( wp_unslash\( \\\$_POST\['city_other'\]#", $leads );
		$this->assertMatchesRegularExpression( "#\\\$address = Kivun_Cities::resolve\(\s*sanitize_text_field\( wp_unslash\( \\\$_POST\['address'\][^\n]*\n\s*sanitize_text_field\( wp_unslash\( \\\$_POST\['address_other'\]#", $jobs );
	}

	// ── The forms ────────────────────────────────────────────────────────────

	/**
	 * Render a template with the variables it expects.
	 *
	 * @param string              $template Relative to templates/.
	 * @param array<string,mixed> $vars     Its variables.
	 * @return string The markup.
	 */
	private function render( string $template, array $vars ): string {
		extract( $vars ); // phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- The way kivun_get_template() hands a template its variables.
		ob_start();
		include KIVUN_DIR . 'templates/' . $template;
		return (string) ob_get_clean();
	}

	/**
	 * Every public form that asks for a city.
	 *
	 * @return array<string,array{0:string,1:array<string,mixed>,2:string}>
	 */
	public static function forms(): array {
		return array(
			'event registration'  => array( 'events/register-form.php', array( 'post_type' => 'kivun_event' ), 'city' ),
			'course interest'     => array( 'courses/interest-form.php', array( 'post_type' => 'kivun_course' ), 'city' ),
			'landing page'        => array( 'landing/custom-form.php', array( 'post_type' => 'kivun_workshop' ), 'city' ),
			'job application'     => array( 'jobs/apply-form.php', array(), 'address' ),
		);
	}

	/**
	 * Each offers the list in place of the text box it had.
	 *
	 * @dataProvider forms
	 * @param string              $template The form.
	 * @param array<string,mixed> $vars     Its variables.
	 * @param string              $name     The name the city is posted under.
	 * @return void
	 */
	public function test_every_form_offers_the_list( string $template, array $vars, string $name ): void {
		Kivun_Test_State::$posts[9] = array( 'post_type' => $vars['post_type'] ?? 'kivun_job' );
		if ( 'landing/custom-form.php' === $template ) {
			Kivun_Custom_Forms::save( 9, array( array( 'label' => 'מסלול', 'type' => 'text' ) ), array( 'city' ) );
		}

		$html = $this->render( $template, $vars + array( 'post_id' => 9, 'job_id' => 9 ) );

		$this->assertMatchesRegularExpression( '#<select name="' . $name . '"[^>]*data-kivun-city="אחר"#u', $html );
		$this->assertStringContainsString( 'name="' . $name . '_other"', $html );
		$this->assertDoesNotMatchRegularExpression( '#<input[^>]*name="' . $name . '"#', $html, 'the old text box is gone' );
		$this->assertContains( 'אחר', $this->options( $html ) );
	}

	/**
	 * The landing page's label still points at the list.
	 *
	 * @return void
	 */
	public function test_the_landing_page_label_points_at_the_list(): void {
		Kivun_Test_State::$posts[9] = array( 'post_type' => 'kivun_workshop' );
		Kivun_Custom_Forms::save( 9, array( array( 'label' => 'מסלול', 'type' => 'text' ) ), array( 'city' ) );

		$html = $this->render( 'landing/custom-form.php', array( 'post_id' => 9, 'post_type' => 'kivun_workshop' ) );

		$this->assertStringContainsString( 'for="kivun-cf-city-9"', $html );
		$this->assertMatchesRegularExpression( '#<select name="city" id="kivun-cf-city-9"#', $html );
	}

	// ── Forms built in Elementor ─────────────────────────────────────────────

	/**
	 * Without Elementor Pro there is nothing to load.
	 *
	 * @return void
	 */
	public function test_nothing_is_loaded_without_elementor_pro(): void {
		Kivun_Cities::enqueue_elementor();

		$this->assertNotContains( 'kivun-city-elementor', Kivun_Test_State::$enqueued );
	}

	/**
	 * With it, the script is loaded and handed the same list the plugin's
	 * own forms draw, with the same words.
	 *
	 * @return void
	 */
	public function test_the_elementor_script_is_handed_the_same_list(): void {
		add_filter( 'kivun_city_elementor', static fn(): bool => true );

		Kivun_Cities::enqueue_elementor();

		$this->assertContains( 'kivun-city-elementor', Kivun_Test_State::$enqueued );
		$inline = implode( '', Kivun_Test_State::$inline['kivun-city-elementor'] ?? array() );
		$this->assertMatchesRegularExpression( '#^window\.kivunCities = \{.*\};$#s', $inline );

		$cfg = json_decode( substr( $inline, strlen( 'window.kivunCities = ' ), -1 ), true );
		$this->assertSame( Kivun_Cities::all(), $cfg['cities'] );
		$this->assertSame( 'אחר', $cfg['other'] );
		$this->assertSame( 'בחירת עיר', $cfg['pick'] );
		$this->assertNotSame( '', $cfg['hint'] );
		$this->assertNotSame( '', $cfg['label'] );
	}

	/**
	 * The script is built, and checked like every other: the site loads the
	 * minified copy, and a build that skipped it would ship nothing.
	 *
	 * @return void
	 */
	public function test_the_elementor_script_is_built_and_checked(): void {
		$package = (string) file_get_contents( KIVUN_DIR . 'package.json' );
		$check   = (string) file_get_contents( KIVUN_DIR . 'bin/check-assets.sh' );

		$this->assertFileExists( KIVUN_DIR . 'assets/js/city-elementor.min.js' );
		$this->assertStringContainsString( 'terser assets/js/city-elementor.js -c -m -o assets/js/city-elementor.min.js', $package );
		$this->assertMatchesRegularExpression( '#for name in [^;]*\bcity-elementor\b[^;]*; do#', $check );
	}

	/**
	 * The plugin starts it.
	 *
	 * @return void
	 */
	public function test_the_plugin_starts_it(): void {
		$core = (string) file_get_contents( KIVUN_DIR . 'includes/class-kivun-core.php' );

		$this->assertStringContainsString( 'Kivun_Cities::init();', $core );
		$this->assertStringContainsString( "'class-kivun-cities',", $core );
	}

	// ── Reading back what was stored ─────────────────────────────────────────

	/**
	 * Spellings people wrote before the list, each read as its city.
	 *
	 * The first ones are from the live site's filter: "י ם", "י"ם" and
	 * "יורשלים" were listed there as towns of their own.
	 *
	 * @return array<string,array{0:string,1:string}>
	 */
	public static function spellings(): array {
		return array(
			'י"ם'                  => array( 'י"ם', 'ירושלים' ),
			'י״ם (gershayim)'      => array( 'י״ם', 'ירושלים' ),
			'י ם'                  => array( 'י ם', 'ירושלים' ),
			'two letters swapped'  => array( 'יורשלים', 'ירושלים' ),
			'one letter added'     => array( 'ירושליים', 'ירושלים' ),
			'one letter changed'   => array( 'טבריא', 'טבריה' ),
			'trailing space'       => array( 'ירושלים ', 'ירושלים' ),
			'English'              => array( 'Jerusalem', 'ירושלים' ),
			'with a neighbourhood' => array( 'ירושלים - רמות', 'ירושלים' ),
			'ב"ב'                  => array( 'ב"ב', 'בני ברק' ),
			'hyphenated'           => array( 'בני-ברק', 'בני ברק' ),
			'פ"ת'                  => array( 'פ"ת', 'פתח תקווה' ),
			'תקוה with one ו'      => array( 'פתח תקוה', 'פתח תקווה' ),
			'קריית'                => array( 'קריית יערים', 'קרית יערים' ),
			'its other name'       => array( 'טלז סטון', 'קרית יערים' ),
			'עלית'                 => array( 'מודיעין עלית', 'מודיעין עילית' ),
			'its old name'         => array( 'קרית ספר', 'מודיעין עילית' ),
			'ביתר alone'           => array( 'ביתר', 'ביתר עילית' ),
			'מבשרת alone'          => array( 'מבשרת', 'מבשרת ציון' ),
			'מע\' אדומים'          => array( "מע' אדומים", 'מעלה אדומים' ),
			'גבע בנימין'           => array( 'גבע בנימין', 'אדם' ),
			'every city as listed' => array( 'כוכב יעקב', 'כוכב יעקב' ),
		);
	}

	/**
	 * Each spelling is read as the city on the list.
	 *
	 * @dataProvider spellings
	 * @param string $stored What was stored.
	 * @param string $city   The city it stands for.
	 * @return void
	 */
	public function test_a_spelling_is_read_as_its_city( string $stored, string $city ): void {
		$this->assertSame( $city, Kivun_Cities::canonical( $stored ) );
	}

	/**
	 * Every city on the list reads as itself.
	 *
	 * @return void
	 */
	public function test_every_city_reads_as_itself(): void {
		foreach ( Kivun_Cities::all() as $city ) {
			$this->assertSame( $city, Kivun_Cities::canonical( $city ) );
		}
	}

	/**
	 * Towns that are not on the list stay off it — including the ones one
	 * letter from a short name, which is too little to be sure of.
	 *
	 * @return void
	 */
	public function test_other_towns_are_not_guessed_at(): void {
		foreach ( array( 'יבנה', 'יבנאל', 'יד בנימין', 'יקנעם עילית', 'צפת', 'אחר', 'אדמית', 'אלעזר', 'אשדות יעקב', 'ים המלח', '', '   ' ) as $town ) {
			$this->assertSame( '', Kivun_Cities::canonical( $town ), $town . ' was read as a city on the list' );
		}
	}

	/**
	 * The filter offers the forms' list and "אחר", whatever is stored.
	 *
	 * @return void
	 */
	public function test_the_filter_offers_the_list(): void {
		$this->assertSame( array_merge( Kivun_Cities::all(), array( 'אחר' ) ), Kivun_Cities::filter_choices() );
	}

	/**
	 * A city takes every spelling of it, "אחר" everything else, an empty
	 * city nothing, and a value bookmarked from the old filter still itself.
	 *
	 * @return void
	 */
	public function test_a_choice_takes_its_spellings(): void {
		$stored = array( 'ירושלים', 'י"ם', 'יורשלים', 'בני ברק', 'ב"ב', 'יבנה', 'אחר', 'צפת', '', ' ' );

		$this->assertSame( array( 'ירושלים', 'י"ם', 'יורשלים' ), Kivun_Cities::matching( array( 'ירושלים' ), $stored ) );
		$this->assertSame( array( 'ירושלים', 'י"ם', 'יורשלים', 'בני ברק', 'ב"ב' ), Kivun_Cities::matching( array( 'ירושלים', 'בני ברק' ), $stored ) );
		$this->assertSame( array( 'יבנה', 'אחר', 'צפת' ), Kivun_Cities::matching( array( 'אחר' ), $stored ) );
		$this->assertSame( array( 'יבנה' ), Kivun_Cities::matching( array( 'יבנה' ), $stored ) );
		$this->assertSame( array(), Kivun_Cities::matching( array( 'חיפה' ), $stored ) );
	}

	/**
	 * The console's filter is wired to both: it lists the choices, and turns
	 * a choice into the stored values — an empty table, not the whole one,
	 * when nothing falls under it.
	 *
	 * @return void
	 */
	public function test_the_console_filter_uses_them(): void {
		$src = (string) file_get_contents( KIVUN_DIR . 'includes/class-kivun-content-creator.php' );

		$this->assertStringContainsString( '$city_list = Kivun_Cities::filter_choices();', $src );
		$this->assertStringContainsString( '$city_values = Kivun_Cities::matching( $city_filter, array_map( \'strval\', array_keys( $stored_cities ) ), $city_other_filter );', $src );
		$this->assertStringContainsString( "\$conds[] = '1 = 0';", $src );
		$this->assertStringContainsString( '$wpdb->prepare( "r.city IN ( {$marks} )", $city_values )', $src );
		$this->assertStringNotContainsString( '"r.city IN ( {$marks} )", $city_filter', $src, 'the raw choice is matched against the column again' );
	}

	// ── The towns under "אחר" ────────────────────────────────────────────────

	/**
	 * What the column holds, with how many leads carry each value.
	 *
	 * @return array<string,int>
	 */
	private function stored(): array {
		return array(
			'ירושלים'     => 9,
			'י"ם'         => 2,
			'יבנה'        => 3,
			'יבנה '       => 1,
			'יבנה.'       => 1,
			'יקנעם עילית' => 1,
			'רמת גן'      => 2,
			'אחר'         => 4,
			'צפת'         => 1,
		);
	}

	/**
	 * The list under "אחר": each town off the list once, in every spelling
	 * that differs only in marks, named the way most leads wrote it, with
	 * how many there are; the leads that wrote no town last.
	 *
	 * @return void
	 */
	public function test_the_towns_under_other_are_listed_once_each(): void {
		$choices = Kivun_Cities::other_choices( $this->stored() );

		$this->assertSame(
			array( 'יבנה', 'יקנעם עילית', 'צפת', 'רמת גן', 'אחר' ),
			array_column( $choices, 'value' )
		);
		$this->assertSame( array( 5, 1, 1, 2, 4 ), array_column( $choices, 'count' ) );
		$this->assertSame( 'בלי שם עיר', end( $choices )['label'] );
		$this->assertNotContains( 'ירושלים', array_column( $choices, 'value' ), 'a city on the list is not filed under אחר' );
		$this->assertNotContains( 'י"ם', array_column( $choices, 'value' ), 'a spelling of a city on the list is not filed under אחר' );
	}

	/**
	 * A town chosen under "אחר" is shown chosen, in any spelling of it.
	 *
	 * @return void
	 */
	public function test_a_chosen_town_is_shown_chosen(): void {
		$on = array_column( Kivun_Cities::other_choices( $this->stored(), array( 'יבנה.' ) ), 'on', 'value' );

		$this->assertTrue( $on['יבנה'] );
		$this->assertFalse( $on['צפת'] );
	}

	/**
	 * "אחר" alone is every town off the list; with towns chosen under it,
	 * those towns alone — each in every spelling.
	 *
	 * @return void
	 */
	public function test_towns_under_other_narrow_it(): void {
		$stored = array_keys( $this->stored() );

		$this->assertSame( array( 'יבנה', 'יבנה ', 'יבנה.', 'יקנעם עילית', 'רמת גן', 'אחר', 'צפת' ), Kivun_Cities::matching( array( 'אחר' ), $stored ) );
		$this->assertSame( array( 'יבנה', 'יבנה ', 'יבנה.', 'צפת' ), Kivun_Cities::matching( array( 'אחר' ), $stored, array( 'יבנה', 'צפת' ) ) );
		$this->assertSame( array( 'ירושלים', 'י"ם', 'רמת גן' ), Kivun_Cities::matching( array( 'ירושלים', 'אחר' ), $stored, array( 'רמת גן' ) ) );
	}

	/**
	 * Under "אחר", the word itself is the leads that wrote no town — not all
	 * of "אחר" again.
	 *
	 * @return void
	 */
	public function test_no_town_is_a_choice_of_its_own(): void {
		$this->assertSame( array( 'אחר' ), Kivun_Cities::matching( array( 'אחר' ), array_keys( $this->stored() ), array( 'אחר' ) ) );
	}

	/**
	 * A bookmark from the old filter is put where it belongs now: a spelling
	 * of a city under that city, a town off the list under "אחר" — so the
	 * form shows what the table is narrowed to, and keeps it when the next
	 * filter is applied.
	 *
	 * @return void
	 */
	public function test_an_old_bookmark_is_shown_where_it_belongs(): void {
		$this->assertSame(
			array(
				'cities' => array( 'ירושלים' ),
				'other'  => true,
				'others' => array( 'יבנה' ),
			),
			Kivun_Cities::filter_state( array( 'י"ם', 'יבנה' ) )
		);
		$this->assertSame( array( 'ירושלים', 'י"ם', 'יבנה', 'יבנה ', 'יבנה.' ), Kivun_Cities::matching( array( 'י"ם', 'יבנה' ), array_keys( $this->stored() ) ) );
	}

	/**
	 * The console opens the list under "אחר", keeps it across pages, and
	 * shows the state rather than the raw query.
	 *
	 * @return void
	 */
	public function test_the_console_opens_the_towns_under_other(): void {
		$src = (string) file_get_contents( KIVUN_DIR . 'includes/class-kivun-content-creator.php' );
		$js  = (string) file_get_contents( KIVUN_DIR . 'assets/js/frontend.js' );

		$this->assertStringContainsString( 'name="kivun_lcity_other[]"', $src );
		$this->assertStringContainsString( "\$base_args['kivun_lcity_other'] = \$city_other_filter;", $src );
		$this->assertStringContainsString( "data-city-other <?php echo \$city_state['other'] ? '' : 'hidden'; ?>", $src );
		$this->assertStringContainsString( "Kivun_Cities::OTHER === \$kivun_city ? \$city_state['other']", $src );
		$this->assertStringContainsString( "select[data-city-other-value]", $js );
	}

	/**
	 * The form builder's preview draws the city as the list it now is.
	 *
	 * @return void
	 */
	public function test_the_builder_preview_draws_a_list(): void {
		$js = (string) file_get_contents( KIVUN_DIR . 'assets/js/frontend.js' );

		$this->assertStringContainsString( "{ key: 'city', label: 'עיר', type: 'select' }", $js );
	}
}
