<?php
/**
 * The city a visitor lives in, chosen from a list.
 *
 * Every public form that asks for a city offers the same list, with "אחר"
 * last. A list rather than a text box, because the same town typed five ways
 * is five towns in the leads table's city filter and in every report drawn
 * from it.
 *
 * Choosing "אחר" opens a free text box, and what is typed there is what the
 * lead is stored with. A column full of the word "אחר" would be a filter that
 * filters nothing; the word is kept only when the box was left empty, so the
 * row still says the visitor answered.
 *
 * Forms built in Elementor's editor are not drawn by the plugin, and Elementor
 * cannot open a field only when "אחר" is chosen. Their city field is turned
 * into the same list in the browser (assets/js/city-elementor.js), which sends
 * the city typed under "אחר" as the field's own value.
 *
 * Not used for the "יישוב" of a course, event or job in the console: that is
 * where the thing takes place, it is matched against Mercaz Kivun's own list
 * of places for the distance search, and a job in a town that is not on this
 * list is still a job.
 *
 * @package Kivun
 */

defined( 'ABSPATH' ) || exit;

/**
 * The list, the field that offers it, and the value a submission resolves to.
 */
final class Kivun_Cities {

	/**
	 * The last choice, which opens the free text box.
	 */
	const OTHER = 'אחר';

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue_elementor' ) );
	}

	/**
	 * Whether forms built in Elementor get the list.
	 *
	 * @return bool
	 */
	public static function for_elementor(): bool {
		/**
		 * Whether a city field in an Elementor Pro form becomes the list.
		 *
		 * @param bool $on Default: while Elementor Pro is active.
		 */
		return (bool) apply_filters( 'kivun_city_elementor', defined( 'ELEMENTOR_PRO_VERSION' ) );
	}

	/**
	 * Load the script that turns an Elementor form's city field into the
	 * list, with the list itself.
	 *
	 * On every front-end page while Elementor Pro is active: a form can sit
	 * in a page, a template, a popup or the footer, and none of those says
	 * so before the page is drawn. The script is small and does nothing on a
	 * page without one.
	 *
	 * @return void
	 */
	public static function enqueue_elementor(): void {
		if ( is_admin() || ! self::for_elementor() ) {
			return;
		}

		wp_enqueue_script(
			'kivun-city-elementor',
			KIVUN_URL . 'assets/js/' . Kivun_Core::asset( 'city-elementor', 'js' ),
			array(),
			KIVUN_VERSION,
			true
		);
		wp_script_add_data( 'kivun-city-elementor', 'defer', true );
		wp_add_inline_script( 'kivun-city-elementor', 'window.kivunCities = ' . wp_json_encode( self::script_config() ) . ';', 'before' );
	}

	/**
	 * What the Elementor script is handed: the list and its words.
	 *
	 * @return array{cities:array<int,string>,other:string,pick:string,hint:string,label:string}
	 */
	public static function script_config(): array {
		return array(
			'cities' => self::all(),
			'other'  => self::OTHER,
			'pick'   => __( 'בחירת עיר', 'kivun' ),
			'hint'   => __( 'כתבו את שם העיר', 'kivun' ),
			'label'  => __( 'שם העיר', 'kivun' ),
		);
	}

	/**
	 * The cities offered, in the order they are shown. "אחר" is not one of
	 * them: the field adds it after the last.
	 *
	 * @return array<int,string>
	 */
	public static function all(): array {
		$cities = array(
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
		);

		/**
		 * The cities the public forms offer, in the order they are shown.
		 *
		 * "אחר" is added after them by the field itself; a filter that lists
		 * it too would show it twice, so it is taken out here.
		 *
		 * @param array<int,string> $cities The cities.
		 */
		$cities = (array) apply_filters( 'kivun_cities', $cities );

		$out = array();
		foreach ( $cities as $city ) {
			$city = trim( (string) $city );
			if ( '' !== $city && self::OTHER !== $city && ! in_array( $city, $out, true ) ) {
				$out[] = $city;
			}
		}
		return $out;
	}

	/**
	 * The city a submission is stored with.
	 *
	 * @param string $chosen What the list was set to.
	 * @param string $other  What was typed in the box "אחר" opens.
	 * @return string The chosen city, the typed one when "אחר" was chosen, or
	 *                "אחר" itself when the box was left empty.
	 */
	public static function resolve( string $chosen, string $other ): string {
		$chosen = trim( $chosen );
		if ( self::OTHER !== $chosen ) {
			return $chosen;
		}

		$other = trim( $other );
		return '' !== $other ? $other : self::OTHER;
	}

	// ── Reading back what was stored ─────────────────────────────────────────
	//
	// Leads from before the list carry whatever the visitor typed: "י"ם",
	// "יורשלים", "Jerusalem", "פ"ת". The stored value is left exactly as it
	// was written — it is what the person said — and is read as a city on
	// the list wherever the console groups leads by city.

	/**
	 * Other names and spellings of the cities on the list, as comparison
	 * keys (see key()). A spelling that differs only in a letter, a space or
	 * a mark is caught by key() and the one-letter tolerance instead.
	 *
	 * @return array<string,string> Key => the city as the list spells it.
	 */
	private static function aliases(): array {
		return array(
			// ירושלים.
			'ים'            => 'ירושלים', // י"ם, י״ם, י ם.
			'ירושלם'        => 'ירושלים',
			'jerusalem'     => 'ירושלים',
			'yerushalayim'  => 'ירושלים',
			'jlm'           => 'ירושלים',
			// קרית יערים, better known by its other name.
			'טלזסטון'       => 'קרית יערים',
			'telzstone'     => 'קרית יערים',
			'kiryatyearim'  => 'קרית יערים',
			'givatzeev'     => 'גבעת זאב',
			'telzion'       => 'תל ציון',
			'kochavyaakov'  => 'כוכב יעקב',
			'מעאדומים'      => 'מעלה אדומים', // מע' אדומים.
			'maaleadumim'   => 'מעלה אדומים',
			'מבשרת'         => 'מבשרת ציון',
			'mevaseret'     => 'מבשרת ציון',
			'mevaseretzion' => 'מבשרת ציון',
			// אדם is also called גבע בנימין.
			'גבעבנימין'     => 'אדם',
			'gevabinyamin'  => 'אדם',
			'maaleamos'     => 'מעלה עמוס',
			'בב'            => 'בני ברק', // ב"ב.
			'bneibrak'      => 'בני ברק',
			'bneybrak'      => 'בני ברק',
			'elad'          => 'אלעד',
			// קרית ספר was מודיעין עילית's name before it was renamed.
			'קריתספר'       => 'מודיעין עילית',
			'modiinillit'   => 'מודיעין עילית',
			'kiryatsefer'   => 'מודיעין עילית',
			'haifa'         => 'חיפה',
			'afula'         => 'עפולה',
			'פת'            => 'פתח תקווה', // פ"ת.
			'petahtikva'    => 'פתח תקווה',
			'petachtikva'   => 'פתח תקווה',
			'ביתר'          => 'ביתר עילית',
			'betar'         => 'ביתר עילית',
			'beitar'        => 'ביתר עילית',
			'betarillit'    => 'ביתר עילית',
			'beitarillit'   => 'ביתר עילית',
			'ashdod'        => 'אשדוד',
			'tiberias'      => 'טבריה',
			'tveria'        => 'טבריה',
		);
	}

	/**
	 * A value reduced to what tells one town from another: no case, no
	 * quotes or geresh, no hyphens or spaces, and the spellings Hebrew allows
	 * both ways (קרית/קריית, עלית/עילית, תקוה/תקווה) made one.
	 *
	 * @param string $value A city as somebody wrote it.
	 * @param bool   $spaced Keep single spaces between words.
	 * @return string
	 */
	private static function key( string $value, bool $spaced = false ): string {
		$v = mb_strtolower( trim( $value ) );
		$v = str_replace( array( '"', "'", '״', '׳', '`', '’', '‘', '“', '”', '.', ',', '(', ')' ), ' ', $v );
		$v = str_replace( array( '-', '־', '–', '—', '_', '/', '\\' ), ' ', $v );
		$v = str_replace( array( 'קריית', 'עלית', 'תקוה' ), array( 'קרית', 'עילית', 'תקווה' ), $v );
		$v = trim( (string) preg_replace( '/\s+/u', ' ', $v ) );
		return $spaced ? $v : str_replace( ' ', '', $v );
	}

	/**
	 * Whether two keys are one slip of the hand apart at most: a letter
	 * added, left out or changed, or two neighbours swapped — "יורשלים" for
	 * "ירושלים" is the last of these.
	 *
	 * @param string $a A key.
	 * @param string $b Another.
	 * @return bool
	 */
	private static function one_apart( string $a, string $b ): bool {
		$x = mb_str_split( $a );
		$y = mb_str_split( $b );
		if ( count( $x ) < count( $y ) ) {
			list( $x, $y ) = array( $y, $x );
		}
		$n = count( $x );
		$m = count( $y );
		if ( $n - $m > 1 ) {
			return false;
		}

		$i = 0;
		while ( $i < $m && $x[ $i ] === $y[ $i ] ) {
			++$i;
		}
		if ( $i === $m ) {
			return true;
		}

		if ( $n > $m ) {
			// The longer one has a letter the other has not.
			return array_slice( $x, $i + 1 ) === array_slice( $y, $i );
		}
		if ( array_slice( $x, $i + 1 ) === array_slice( $y, $i + 1 ) ) {
			return true;
		}
		return $i + 1 < $n
			&& $x[ $i ] === $y[ $i + 1 ]
			&& $x[ $i + 1 ] === $y[ $i ]
			&& array_slice( $x, $i + 2 ) === array_slice( $y, $i + 2 );
	}

	/**
	 * The city on the list a stored value stands for, however it was spelled.
	 *
	 * Matched in this order: the name itself, an alias (י"ם, פ"ת, טלז סטון),
	 * the name followed by more words ("ירושלים - רמות"), and a name of five
	 * letters or more with one slip in it ("יורשלים", two letters swapped).
	 * Shorter names are not guessed at: one letter is too much of "אדם" or
	 * "אלעד" to be sure.
	 *
	 * @param string $value A city as stored.
	 * @return string The city as the list spells it, or '' when it is none of them.
	 */
	public static function canonical( string $value ): string {
		$key = self::key( $value );
		if ( '' === $key ) {
			return '';
		}

		$by_key = array();
		foreach ( self::all() as $city ) {
			$by_key[ self::key( $city ) ] = $city;
		}

		if ( isset( $by_key[ $key ] ) ) {
			return $by_key[ $key ];
		}

		$aliases = self::aliases();
		if ( isset( $aliases[ $key ] ) && in_array( $aliases[ $key ], self::all(), true ) ) {
			return $aliases[ $key ];
		}

		$spaced = self::key( $value, true );
		foreach ( self::all() as $city ) {
			if ( 0 === strpos( $spaced, self::key( $city, true ) . ' ' ) ) {
				return $city;
			}
		}

		if ( mb_strlen( $key ) >= 5 ) {
			foreach ( $by_key as $city_key => $city ) {
				if ( mb_strlen( $city_key ) >= 5 && self::one_apart( $key, $city_key ) ) {
					return $city;
				}
			}
		}

		return '';
	}

	/**
	 * The choices of the console's city filter: the list, then "אחר".
	 *
	 * The same every time, and the same as the forms — not the values that
	 * happen to be stored, which held every spelling anybody ever typed.
	 *
	 * @return array<int,string>
	 */
	public static function filter_choices(): array {
		$choices   = self::all();
		$choices[] = self::OTHER;
		return $choices;
	}

	/**
	 * What the console's city filter was set to, read one way everywhere.
	 *
	 * Two fields: the list itself (`kivun_lcity[]`: the cities and "אחר") and,
	 * once "אחר" is chosen, the towns filed under it (`kivun_lcity_other[]`).
	 * A value in the first that is neither — a view bookmarked when the filter
	 * listed whatever was stored — is put where it belongs now: under its
	 * city when it is a spelling of one ("י"ם"), under "אחר" when it is not
	 * ("יבנה"), so the bookmark both keeps narrowing and shows what it is
	 * narrowing to.
	 *
	 * @param array<int,string> $chosen The list's choices.
	 * @param array<int,string> $others The towns chosen under "אחר".
	 * @return array{cities:array<int,string>,other:bool,others:array<int,string>}
	 */
	public static function filter_state( array $chosen, array $others = array() ): array {
		$cities = array();
		$under  = array();
		$other  = false;

		// Read apart: in the list "אחר" is the choice of everything off it,
		// while under it the same word is the leads that chose "אחר" and
		// wrote no town — one entry among the others.
		foreach ( array( $chosen, $others ) as $field => $values ) {
			foreach ( $values as $value ) {
				$value = trim( (string) $value );
				if ( '' === $value ) {
					continue;
				}
				if ( 0 === $field && self::OTHER === $value ) {
					$other = true;
					continue;
				}
				$city = in_array( $value, self::all(), true ) ? $value : self::canonical( $value );
				if ( '' !== $city ) {
					$cities[] = $city;
					continue;
				}
				// A town off the list: chosen under "אחר", so "אחר" is chosen.
				$other   = true;
				$under[] = $value;
			}
		}

		return array(
			'cities' => array_values( array_unique( $cities ) ),
			'other'  => $other,
			'others' => array_values( array_unique( $under ) ),
		);
	}

	/**
	 * The stored values that fall under what the filter was set to.
	 *
	 * A city on the list takes every spelling of it. "אחר" takes everything
	 * that is no city on the list — the word "אחר" among it — or, when towns
	 * were chosen under it, those towns alone, each in every spelling that
	 * differs only in spaces, marks or case.
	 *
	 * @param array<int,string> $chosen The list's choices (`kivun_lcity[]`).
	 * @param array<int,string> $stored The distinct values in the city column.
	 * @param array<int,string> $others The towns chosen under "אחר" (`kivun_lcity_other[]`).
	 * @return array<int,string> Values to match the column against; empty
	 *                           when nothing stored falls under them.
	 */
	public static function matching( array $chosen, array $stored, array $others = array() ): array {
		$state  = self::filter_state( $chosen, $others );
		$cities = array_flip( $state['cities'] );
		$under  = array();
		foreach ( $state['others'] as $town ) {
			$under[ self::key( $town ) ] = true;
		}

		$out = array();
		foreach ( $stored as $raw ) {
			$raw = (string) $raw;
			if ( '' === trim( $raw ) ) {
				continue;
			}
			$city = self::canonical( $raw );
			if ( '' !== $city ) {
				if ( isset( $cities[ $city ] ) ) {
					$out[] = $raw;
				}
				continue;
			}
			if ( $state['other'] && ( ! $under || isset( $under[ self::key( $raw ) ] ) ) ) {
				$out[] = $raw;
			}
		}

		return $out;
	}

	/**
	 * The towns filed under "אחר", for the list that opens beneath it.
	 *
	 * Every stored value that is no city on the list, one entry per town:
	 * spellings that differ only in spaces, marks or case are one entry,
	 * named the way most leads wrote it. Leads that chose "אחר" and wrote no
	 * town are one entry of their own, last.
	 *
	 * @param array<string,int> $stored   The city column's values and how many leads carry each.
	 * @param array<int,string> $selected The towns chosen under "אחר" (filter_state()['others']),
	 *                                    matched in any spelling of them.
	 * @return array<int,array{value:string,label:string,count:int,on:bool}> In alphabetical order.
	 */
	public static function other_choices( array $stored, array $selected = array() ): array {
		$chosen = array();
		foreach ( $selected as $town ) {
			$chosen[ self::key( (string) $town ) ] = true;
		}

		$groups = array();
		foreach ( $stored as $raw => $count ) {
			$raw = trim( (string) $raw );
			if ( '' === $raw || '' !== self::canonical( $raw ) ) {
				continue;
			}
			$key = self::key( $raw );
			if ( ! isset( $groups[ $key ] ) ) {
				$groups[ $key ] = array(
					'spellings' => array(),
					'count'     => 0,
				);
			}
			$groups[ $key ]['spellings'][ $raw ] = ( $groups[ $key ]['spellings'][ $raw ] ?? 0 ) + (int) $count;
			$groups[ $key ]['count']            += (int) $count;
		}

		$out     = array();
		$no_town = null;
		foreach ( $groups as $key => $group ) {
			arsort( $group['spellings'] );
			$name = (string) array_key_first( $group['spellings'] );
			if ( self::key( self::OTHER ) === $key ) {
				$no_town = array(
					'value' => self::OTHER,
					'label' => __( 'בלי שם עיר', 'kivun' ),
					'count' => $group['count'],
					'on'    => isset( $chosen[ $key ] ),
				);
				continue;
			}
			$out[] = array(
				'value' => $name,
				'label' => $name,
				'count' => $group['count'],
				'on'    => isset( $chosen[ $key ] ),
			);
		}

		usort(
			$out,
			static function ( array $a, array $b ): int {
				return strcmp( $a['label'], $b['label'] );
			}
		);
		if ( $no_town ) {
			$out[] = $no_town;
		}
		return $out;
	}

	/**
	 * The list and the free text box beside it, for a form to place under its
	 * own label.
	 *
	 * Written on one line: a page builder that runs wpautop() turns a newline
	 * between two tags into a `<br />`. The box is posted as `{$name}_other`,
	 * and is disabled while hidden so a city typed and then abandoned for one
	 * on the list is not sent along with it.
	 *
	 * @param string $name    The name the list is posted under.
	 * @param string $id      The list's id, for a label's `for`; '' for none.
	 * @param string $classes Extra classes for the list.
	 * @return string The markup.
	 */
	public static function field( string $name = 'city', string $id = '', string $classes = '' ): string {
		$options = '<option value="">' . esc_html__( 'בחירת עיר', 'kivun' ) . '</option>';
		foreach ( self::all() as $city ) {
			$options .= '<option value="' . esc_attr( $city ) . '">' . esc_html( $city ) . '</option>';
		}
		$options .= '<option value="' . esc_attr( self::OTHER ) . '">' . esc_html( self::OTHER ) . '</option>';

		$select = sprintf(
			'<select name="%1$s"%2$s class="%3$s" autocomplete="address-level2" data-kivun-city="%4$s">%5$s</select>',
			esc_attr( $name ),
			'' !== $id ? ' id="' . esc_attr( $id ) . '"' : '',
			esc_attr( trim( 'kivun-city-select ' . $classes ) ),
			esc_attr( self::OTHER ),
			$options
		);

		$other = sprintf(
			'<input type="text" name="%1$s" class="kivun-city-other" maxlength="100" aria-label="%2$s" placeholder="%3$s" hidden disabled>',
			esc_attr( $name . '_other' ),
			esc_attr__( 'שם העיר', 'kivun' ),
			esc_attr__( 'כתבו את שם העיר', 'kivun' )
		);

		return $select . $other;
	}
}
