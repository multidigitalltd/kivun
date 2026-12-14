<?php
/**
 * The fixed list of publishers, and ticking them into a campaign.
 *
 * The client spreads most campaigns through the same publishers, and typed
 * each one in again under every campaign. The list keeps them once; a
 * campaign ticks the ones it wants, and each becomes a link under it with
 * everything a link saved by hand would have: the campaign's destination
 * tagged with the publisher's details, a short code, and the campaign's
 * message with the link's own address in it.
 *
 * @package Kivun
 */

declare( strict_types = 1 );

use PHPUnit\Framework\TestCase;

require_once KIVUN_DIR . 'includes/class-kivun-short-links.php';
require_once KIVUN_DIR . 'includes/class-kivun-campaigns.php';
require_once KIVUN_DIR . 'includes/class-kivun-publishers.php';

/**
 * Kivun_Publishers and Kivun_Campaigns::add_link().
 */
final class PublishersTest extends TestCase {

	/**
	 * The campaign the tests add to.
	 *
	 * @return object
	 */
	private static function campaign(): object {
		return (object) array(
			'id'           => 3,
			'label'        => 'קהילה אנגלית',
			'utm_campaign' => 'english',
			'target_url'   => 'https://example.test/landing/eng/',
		);
	}

	/**
	 * A publisher on the list.
	 *
	 * @param int    $id      Its id.
	 * @param string $label   Its name.
	 * @param string $source  utm_source.
	 * @param string $medium  utm_medium.
	 * @param string $content utm_content.
	 * @return object
	 */
	private static function publisher( int $id, string $label, string $source, string $medium = '', string $content = '' ): object {
		return (object) array(
			'id'          => $id,
			'label'       => $label,
			'utm_source'  => $source,
			'utm_medium'  => $medium,
			'utm_content' => $content,
		);
	}

	/**
	 * Labels of links already in campaign 3, as the fake database knows them.
	 *
	 * @var array<int,string>
	 */
	private array $existing = array();

	/**
	 * The campaign's message, where it has one: the link it is on.
	 *
	 * @var object|null
	 */
	private ?object $message_link = null;

	/**
	 * Start each test with an empty site whose database answers the
	 * questions add_link() asks.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		Kivun_Test_State::reset();
		$_POST              = array();
		$this->existing     = array();
		$this->message_link = null;

		$wpdb = $GLOBALS['wpdb'];

		$wpdb->var_handler = function ( string $sql ) {
			// A link with this arrival label already in the campaign?
			if ( preg_match( "/kivun_campaign_links WHERE campaign_id = 3 AND utm_label = '([^']*)'/u", $sql, $m ) ) {
				return in_array( stripslashes( $m[1] ), $this->existing, true ) ? 9 : null;
			}
			// A publisher with these details on the list already?
			if ( preg_match( "/kivun_publishers WHERE utm_source = '([^']*)'/", $sql, $m ) ) {
				return 'whatsapp' === $m[1] && false !== strpos( $sql, "utm_medium = 'group'" ) ? 41 : null;
			}
			// No short code is taken.
			return null;
		};

		$wpdb->row_handler = function ( string $sql ) {
			if ( false !== strpos( $sql, 'ORDER BY id ASC LIMIT 1' ) ) {
				return $this->message_link;
			}
			return null;
		};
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
	 * The row add_link() wrote.
	 *
	 * @return array<string,mixed>
	 */
	private function written(): array {
		$last = end( Kivun_Test_State::$inserts );
		$this->assertSame( 'wp_kivun_campaign_links', $last['table'] );
		return $last['data'];
	}

	// ── A publisher, made a link ────────────────────────────────────────────

	/**
	 * Everything a link saved by hand has: the campaign's destination tagged
	 * with the publisher's details and the campaign, its arrival label, a
	 * short code, and the publisher's name.
	 *
	 * @return void
	 */
	public function test_a_publisher_becomes_a_complete_link(): void {
		$id  = Kivun_Campaigns::add_link( self::campaign(), 'קבוצת הורים', array( 'source' => 'WhatsApp', 'medium' => 'group', 'content' => 'beit shemesh' ) );
		$row = $this->written();

		$this->assertIsInt( $id );
		$this->assertSame( 3, $row['campaign_id'] );
		$this->assertSame( 'קבוצת הורים', $row['label'] );
		$this->assertSame( 'whatsapp', $row['utm_source'] );
		$this->assertSame( 'beit-shemesh', $row['utm_content'] );
		$this->assertSame( 'whatsapp / group / english / beit-shemesh', $row['utm_label'] );
		$this->assertStringStartsWith( 'https://example.test/landing/eng/?', $row['final_url'] );
		foreach ( array( 'utm_source=whatsapp', 'utm_medium=group', 'utm_campaign=english', 'utm_content=beit-shemesh' ) as $part ) {
			$this->assertStringContainsString( $part, $row['final_url'] );
		}
		$this->assertMatchesRegularExpression( '/^[a-z0-9-]{3,}$/', $row['slug'], 'no short code' );
		$this->assertSame( '', $row['whatsapp'], 'a campaign with no message yet gives none' );
	}

	/**
	 * In a campaign that has its message, the new link gets it — with its
	 * own short address in it (2.64.0).
	 *
	 * @return void
	 */
	public function test_the_link_gets_the_campaigns_message(): void {
		$this->message_link = (object) array(
			'id'        => 7,
			'slug'      => 'eng',
			'final_url' => 'https://example.test/landing/eng/?utm_source=facebook',
			'whatsapp'  => 'קהילה אנגלית נפתחת! להרשמה: https://example.test/go/eng',
		);

		Kivun_Campaigns::add_link( self::campaign(), 'ניוזלטר', array( 'source' => 'newsletter' ) );
		$row = $this->written();

		$this->assertSame( 'קהילה אנגלית נפתחת! להרשמה: https://example.test/go/' . $row['slug'], $row['whatsapp'] );
	}

	/**
	 * A publisher already in the campaign is not added twice, and one with
	 * no source, or a campaign with no destination, adds nothing.
	 *
	 * @return void
	 */
	public function test_nothing_is_added_twice_or_half_made(): void {
		$this->existing = array( 'whatsapp / english' );

		$this->assertInstanceOf( WP_Error::class, Kivun_Campaigns::add_link( self::campaign(), 'וואטסאפ', array( 'source' => 'whatsapp' ) ) );
		$this->assertInstanceOf( WP_Error::class, Kivun_Campaigns::add_link( self::campaign(), 'בלי מקור', array( 'source' => '' ) ) );

		$no_target             = self::campaign();
		$no_target->target_url = '';
		$this->assertInstanceOf( WP_Error::class, Kivun_Campaigns::add_link( $no_target, 'טלגרם', array( 'source' => 'telegram' ) ) );

		$this->assertSame( array(), Kivun_Test_State::$inserts );
	}

	// ── The list against a campaign ──────────────────────────────────────────

	/**
	 * A publisher is in a campaign when a link there has the label its link
	 * would have — also one added by hand before the list existed.
	 *
	 * @return void
	 */
	public function test_publishers_already_in_a_campaign_are_known(): void {
		$list  = array(
			self::publisher( 1, 'קבוצת הורים', 'whatsapp', 'group', 'beit-shemesh' ),
			self::publisher( 2, 'ניוזלטר', 'newsletter' ),
			self::publisher( 3, 'פייסבוק', 'facebook', 'social' ),
		);
		$links = array(
			(object) array( 'utm_label' => 'whatsapp / group / english / beit-shemesh' ),
			(object) array( 'utm_label' => 'facebook / social / english' ),
		);

		$this->assertSame( 'newsletter / english', Kivun_Publishers::label_in( $list[1], 'english' ) );
		$this->assertSame( array( 1 => true, 3 => true ), Kivun_Publishers::in_campaign( $list, self::campaign(), $links ) );
	}

	/**
	 * The ticked ids come as a list or joined by commas, and nothing else
	 * gets through.
	 *
	 * @return void
	 */
	public function test_ticked_ids_are_read_either_way(): void {
		$this->assertSame( array( 4, 9 ), Kivun_Publishers::posted_ids( '4,9,4,,x' ) );
		$this->assertSame( array( 4, 9 ), Kivun_Publishers::posted_ids( array( '4', '9' ) ) );
		$this->assertSame( array(), Kivun_Publishers::posted_ids( '' ) );
	}

	/**
	 * What the console says it did: how many were added, and who was
	 * already there.
	 *
	 * @return void
	 */
	public function test_the_report_says_what_happened(): void {
		$this->assertSame( 'מפרסם אחד נוסף לקמפיין.', Kivun_Publishers::report( array( 'added' => array( 'א' ), 'skipped' => array() ) ) );
		$this->assertSame(
			'3 מפרסמים נוספו לקמפיין. כבר היו בקמפיין: פייסבוק.',
			Kivun_Publishers::report( array( 'added' => array( 'א', 'ב', 'ג' ), 'skipped' => array( 'פייסבוק' ) ) )
		);
	}

	/**
	 * Only a link already there is "already in the campaign". A publisher
	 * whose link could not be made — here, an id so long that the encoded
	 * address outgrows its column — is reported apart, with the reason, and
	 * as a warning the console shows after its reload (2.66.0).
	 *
	 * @return void
	 */
	public function test_a_failed_link_is_not_called_already_there(): void {
		$this->existing = array( 'facebook / social / english' );
		$list           = array(
			self::publisher( 1, 'פייסבוק', 'facebook', 'social' ),
			self::publisher( 2, 'ארוך', 'newsletter', '', str_repeat( 'מזהה ארוך ', 14 ) ),
			self::publisher( 3, 'טלגרם', 'telegram' ),
		);
		$GLOBALS['wpdb']->results_handler = function ( string $sql ) use ( $list ) {
			return false !== strpos( $sql, 'FROM wp_kivun_publishers WHERE id IN' ) ? $list : array();
		};

		$result = Kivun_Publishers::add_to_campaign( self::campaign(), array( 1, 2, 3 ) );

		$this->assertSame( array( 'טלגרם' ), $result['added'] );
		$this->assertSame( array( 'פייסבוק' ), $result['skipped'], 'a failed link was called already there' );
		$this->assertSame( array( 'ארוך (הכתובת המלאה ארוכה מדי. כדאי לקצר את מזהה הפרסום)' ), $result['failed'] );
		$this->assertCount( 1, Kivun_Test_State::$inserts, 'an address too long for its column was written' );

		$warning = Kivun_Publishers::warning( $result );
		$this->assertSame( 'לא נוספו לקמפיין: ארוך (הכתובת המלאה ארוכה מדי. כדאי לקצר את מזהה הפרסום).', $warning );
		$this->assertSame( 'מפרסם אחד נוסף לקמפיין. כבר היו בקמפיין: פייסבוק. ' . $warning, Kivun_Publishers::report( $result ) );
		$this->assertSame( '', Kivun_Publishers::warning( array( 'added' => array( 'א' ), 'skipped' => array() ) ) );
	}

	// ── The publishers the campaigns already had ─────────────────────────────

	/**
	 * The list starts from the campaigns' links: one publisher for each
	 * source, medium and id, by the name it had most often (the latest of
	 * names used as often), none already on the list, none without a source.
	 *
	 * @return void
	 */
	public function test_the_list_starts_from_the_campaigns_links(): void {
		$link  = static function ( string $label, string $source, string $medium = '', string $content = '' ): object {
			return (object) array(
				'label'       => $label,
				'utm_source'  => $source,
				'utm_medium'  => $medium,
				'utm_content' => $content,
			);
		};
		$links = array( // Newest first, as asked for.
			$link( 'ניוזלטר מרץ', 'newsletter', 'email' ),
			$link( 'ניוזלטר חודשי', 'newsletter', 'email' ),
			$link( 'ניוזלטר חודשי', 'newsletter', 'email' ),
			$link( 'פייסבוק', 'Facebook', 'Social' ),
			$link( 'פייסבוק המרכז', 'facebook', 'social' ),
			$link( 'וואטסאפ', 'whatsapp', 'group' ),
			$link( '', 'telegram' ),
			$link( 'בלי מקור', '' ),
			$link( 'בית שמש', 'whatsapp', 'group', 'beit shemesh' ),
		);
		$GLOBALS['wpdb']->results_handler = function ( string $sql ) use ( $links ) {
			if ( false !== strpos( $sql, 'FROM wp_kivun_campaign_links ORDER BY id DESC' ) ) {
				return $links;
			}
			if ( false !== strpos( $sql, 'FROM wp_kivun_publishers ORDER BY' ) ) {
				return array( self::publisher( 41, 'קבוצת הורים', 'whatsapp', 'group' ) );
			}
			return array();
		};

		$this->assertSame( 4, Kivun_Publishers::import_from_links() );

		$made = array_map(
			static function ( array $insert ): string {
				return $insert['data']['label'] . ' = ' . $insert['data']['utm_source'] . '/' . $insert['data']['utm_medium'] . '/' . $insert['data']['utm_content'] . ' by ' . $insert['data']['created_by'];
			},
			array_filter(
				Kivun_Test_State::$inserts,
				static function ( array $insert ): bool {
					return 'wp_kivun_publishers' === $insert['table'];
				}
			)
		);
		$this->assertSame(
			array(
				'ניוזלטר חודשי = newsletter/email/ by 0',
				'פייסבוק = facebook/social/ by 0',
				'telegram = telegram// by 0',
				'בית שמש = whatsapp/group/beit-shemesh by 0',
			),
			array_values( $made )
		);
		$this->assertCount( 4, Kivun_Test_State::$inserts, 'the import wrote somewhere other than the list' );
	}

	// ── Keeping a publisher ───────────────────────────────────────────────────

	/**
	 * A publisher added by hand is kept on the list — once: one with the
	 * same source, medium and id is already there.
	 *
	 * @return void
	 */
	public function test_a_new_publisher_is_kept_once(): void {
		$this->assertSame( 41, Kivun_Publishers::remember( 'אותה קבוצה', array( 'source' => 'whatsapp', 'medium' => 'group', 'content' => '' ) ) );
		$this->assertSame( array(), Kivun_Test_State::$inserts, 'a publisher already on the list was added again' );

		Kivun_Publishers::remember( 'טלגרם', array( 'source' => 'telegram', 'medium' => '', 'content' => '' ) );
		$this->assertSame( 'wp_kivun_publishers', Kivun_Test_State::$inserts[0]['table'] );
		$this->assertSame( 'טלגרם', Kivun_Test_State::$inserts[0]['data']['label'] );
	}

	/**
	 * The list refuses a publisher without a source, and a second one with
	 * the same details.
	 *
	 * @return void
	 */
	public function test_the_list_refuses_what_could_not_be_told_apart(): void {
		kivun_test_set_caps( array( 'edit_others_posts' ) );

		foreach (
			array(
				array( 'label' => 'בלי מקור' ),
				array(
					'label'      => 'כפול',
					'utm_source' => 'whatsapp',
					'utm_medium' => 'group',
				),
			) as $post
		) {
			$_POST = $post;
			try {
				Kivun_Publishers::ajax_save();
				$this->fail( 'no answer' );
			} catch ( Kivun_Test_Json $answer ) {
				$this->assertFalse( $answer->ok, 'saved: ' . $post['label'] );
			}
		}
		$this->assertSame( array(), Kivun_Test_State::$inserts );
	}

	// ── Wired in ─────────────────────────────────────────────────────────────

	/**
	 * The plugin loads it and makes its table; a new campaign adds the
	 * publishers ticked in its form; a link added by hand is kept when asked;
	 * and the console offers all of it.
	 *
	 * @return void
	 */
	public function test_it_is_wired_in(): void {
		$core      = (string) file_get_contents( KIVUN_DIR . 'includes/class-kivun-core.php' );
		$installer = (string) file_get_contents( KIVUN_DIR . 'includes/class-kivun-installer.php' );
		$campaigns = (string) file_get_contents( KIVUN_DIR . 'includes/class-kivun-campaigns.php' );
		$console   = (string) file_get_contents( KIVUN_DIR . 'includes/class-kivun-content-creator.php' );
		$js        = (string) file_get_contents( KIVUN_DIR . 'assets/js/frontend.js' );

		$this->assertStringContainsString( "'class-kivun-publishers',", $core );
		$this->assertStringContainsString( 'Kivun_Publishers::init();', $core );
		$this->assertStringContainsString( 'CREATE TABLE IF NOT EXISTS {$wpdb->prefix}kivun_publishers', $installer );
		// The import runs once, on activation and on the update that brings it.
		$this->assertStringContainsString( "get_option( 'kivun_publishers_imported' )", $installer );
		$this->assertSame( 2, substr_count( $installer, 'self::import_publishers();' ) );
		$this->assertStringContainsString( "'warning' => \$warning,", $campaigns );
		$this->assertStringContainsString( 'Kivun_Publishers::add_to_campaign( $created, $picked )', $campaigns );
		$this->assertStringContainsString( 'Kivun_Publishers::remember(', $campaigns );

		$this->assertStringContainsString( 'class="kivun-publisher-form"', $console );
		$this->assertStringContainsString( 'class="kivun-pubadd-form"', $console );
		$this->assertStringContainsString( 'class="kivun-link-remember" checked', $console );
		$this->assertStringContainsString( 'self::publisher_picks( $kivun_list );', $console );

		$this->assertStringContainsString( 'publishers: kivunPubTicked(campForm),', $js );
		$this->assertStringContainsString( "action: 'kivun_add_publishers',", $js );
		$this->assertStringContainsString( "window.sessionStorage.setItem('kivunCampNotice', res.data.warning)", $js );
		$this->assertStringContainsString( "window.sessionStorage.getItem('kivunCampNotice')", $js );
		$this->assertStringContainsString( "remember: (linkForm.querySelector('.kivun-link-remember') || {}).checked ? 1 : 0", $js );
	}
}
