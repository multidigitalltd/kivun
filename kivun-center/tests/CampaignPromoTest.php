<?php
/**
 * One WhatsApp message for the whole campaign.
 *
 * The client builds a campaign — "קהילה אנגלית" — and a link under it for
 * each place it is published. Each link was given a message of its own, so
 * every publisher sent different words. The rule now: the campaign has one
 * message, the first one written; each link carries it with its own address,
 * which is what tells the publishers apart; and a change made on any link
 * is a change on all of them.
 *
 * @package Kivun
 */

declare( strict_types = 1 );

use PHPUnit\Framework\TestCase;

require_once KIVUN_DIR . 'includes/class-kivun-short-links.php';
require_once KIVUN_DIR . 'includes/class-kivun-campaigns.php';
require_once KIVUN_DIR . 'includes/class-kivun-ai-content.php';

/**
 * The message shared by a campaign's links.
 */
final class CampaignPromoTest extends TestCase {

	/**
	 * The links table, as the fake database answers it.
	 *
	 * @var array<int,array{campaign_id:int,slug:string,final_url:string,whatsapp:string}>
	 */
	private array $links = array();

	/**
	 * A link's short address.
	 *
	 * @param string $slug The code.
	 * @return string
	 */
	private static function go( string $slug ): string {
		return 'https://example.test/go/' . $slug;
	}

	/**
	 * Start each test with a campaign of three publishers and one link of
	 * another campaign, and a database that answers from them.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		Kivun_Test_State::reset();
		$_POST = array();

		$this->links = array(
			// "eng" and "eng-2": the second code was drawn because the first
			// was taken, so one is the other with something added.
			11 => array( 'campaign_id' => 3, 'slug' => 'eng', 'final_url' => 'https://example.test/landing/eng/?utm_source=whatsapp', 'whatsapp' => "קהילה אנגלית נפתחת!\nלהרשמה: " . self::go( 'eng' ) . '.' ),
			12 => array( 'campaign_id' => 3, 'slug' => 'eng-2', 'final_url' => 'https://example.test/landing/eng/?utm_source=facebook', 'whatsapp' => 'הודעה אחרת לגמרי ' . self::go( 'eng-2' ) ),
			13 => array( 'campaign_id' => 3, 'slug' => 'kd7q', 'final_url' => 'https://example.test/landing/eng/?utm_source=newsletter', 'whatsapp' => '' ),
			21 => array( 'campaign_id' => 4, 'slug' => 'zz9z', 'final_url' => 'https://example.test/other/?utm_source=sms', 'whatsapp' => 'קמפיין אחר ' . self::go( 'zz9z' ) ),
		);

		// Reads see what was written before them, as on the site: a save
		// that is then spread reads back the text it has just stored.
		$row = function ( int $id ): ?object {
			$this->written();
			return isset( $this->links[ $id ] ) ? (object) ( array( 'id' => $id ) + $this->links[ $id ] ) : null;
		};

		$wpdb = $GLOBALS['wpdb'];

		$wpdb->row_handler = function ( string $sql ) use ( $row ) {
			// The campaign's message: its first link to have one, not counting $except.
			if ( preg_match( '/WHERE campaign_id = (\d+) AND id <> (\d+) AND TRIM.*LIMIT 1/s', $sql, $m ) ) {
				foreach ( $this->links as $id => $link ) {
					if ( $link['campaign_id'] === (int) $m[1] && $id !== (int) $m[2] && '' !== trim( $link['whatsapp'] ) ) {
						return $row( $id );
					}
				}
				return null;
			}
			if ( preg_match( '/WHERE id = (\d+)/', $sql, $m ) ) {
				return $row( (int) $m[1] );
			}
			return null;
		};

		$wpdb->results_handler = function ( string $sql ) use ( $row ): array {
			$out = array();
			if ( preg_match( '/WHERE campaign_id = (\d+) AND id <> (\d+) ORDER BY id/', $sql, $m ) ) {
				foreach ( $this->links as $id => $link ) {
					if ( $link['campaign_id'] === (int) $m[1] && $id !== (int) $m[2] ) {
						$out[] = $row( $id );
					}
				}
			}
			return $out;
		};

		$wpdb->var_handler = function ( string $sql ) {
			if ( preg_match( '/SELECT (slug|final_url) FROM .* WHERE id = (\d+)/', $sql, $m ) ) {
				return $this->links[ (int) $m[2] ][ $m[1] ] ?? null;
			}
			return null;
		};

		$wpdb->col_handler = function ( string $sql ): array {
			$first = array();
			foreach ( $this->links as $id => $link ) {
				if ( '' !== trim( $link['whatsapp'] ) && ! isset( $first[ $link['campaign_id'] ] ) ) {
					$first[ $link['campaign_id'] ] = $id;
				}
			}
			return array_values( $first );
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
	 * Apply what was written, so the table reads as the site's would.
	 *
	 * @return array<int,string> Link id => message written.
	 */
	private function written(): array {
		$out = array();
		foreach ( Kivun_Test_State::$updates as $update ) {
			if ( isset( $update['data']['whatsapp'], $update['where']['id'] ) ) {
				$out[ (int) $update['where']['id'] ]                   = $update['data']['whatsapp'];
				$this->links[ (int) $update['where']['id'] ]['whatsapp'] = $update['data']['whatsapp'];
			}
		}
		return $out;
	}

	// ── Putting one address where another was ────────────────────────────────

	/**
	 * A whole address is replaced, also at the end of a sentence.
	 *
	 * @return void
	 */
	public function test_an_address_is_replaced_whole(): void {
		$this->assertSame(
			'להרשמה: ' . self::go( 'kd7q' ) . '.',
			Kivun_Campaigns::swap_address( 'להרשמה: ' . self::go( 'eng' ) . '.', array( self::go( 'eng' ) ), self::go( 'kd7q' ) )
		);
	}

	/**
	 * Not where it is the start of another publisher's address: /go/eng is
	 * inside /go/eng-2, and replacing it there would make a third address
	 * that is nobody's.
	 *
	 * @return void
	 */
	public function test_another_address_starting_the_same_is_left_alone(): void {
		$text = 'אצלנו: ' . self::go( 'eng-2' ) . ' ושם: ' . self::go( 'eng' ) . '/?x=1';

		$this->assertSame( $text, Kivun_Campaigns::swap_address( $text, array( self::go( 'eng' ) ), self::go( 'kd7q' ) ) );
	}

	// ── The campaign's message ───────────────────────────────────────────────

	/**
	 * A message saved on one link is written to every link of its campaign,
	 * each with its own address — and to nobody else's campaign.
	 *
	 * @return void
	 */
	public function test_a_message_is_spread_to_the_whole_campaign(): void {
		$messages = Kivun_Campaigns::spread_promo( 11 );
		$written  = $this->written();

		$this->assertSame( "קהילה אנגלית נפתחת!\nלהרשמה: " . self::go( 'eng-2' ) . '.', $written[12] );
		$this->assertSame( "קהילה אנגלית נפתחת!\nלהרשמה: " . self::go( 'kd7q' ) . '.', $written[13] );
		$this->assertArrayNotHasKey( 21, $written, 'another campaign was changed' );
		$this->assertSame( array( 11, 12, 13 ), array_keys( $messages ) );
	}

	/**
	 * Emptying one link's box is not a reason to empty everybody's.
	 *
	 * @return void
	 */
	public function test_an_empty_message_is_not_spread(): void {
		$this->links[11]['whatsapp'] = '   ';

		Kivun_Campaigns::spread_promo( 11 );

		$this->assertSame( array(), $this->written() );
	}

	/**
	 * A new link in the campaign is given its message: the first one
	 * written, with the new link's address.
	 *
	 * @return void
	 */
	public function test_a_new_link_takes_the_first_message(): void {
		$source = Kivun_Campaigns::campaign_promo_source( 3 );

		$this->assertSame( 11, (int) $source->id );
		$this->assertSame(
			"קהילה אנגלית נפתחת!\nלהרשמה: " . self::go( 'new1' ) . '.',
			Kivun_Campaigns::promo_for( $source, self::go( 'new1' ) )
		);
	}

	/**
	 * Campaigns made before the rule are brought to their first link's
	 * message, once, on the upgrade.
	 *
	 * @return void
	 */
	public function test_old_campaigns_are_brought_to_their_first_message(): void {
		Kivun_Campaigns::unify_promos();
		$this->written();

		$this->assertSame( "קהילה אנגלית נפתחת!\nלהרשמה: " . self::go( 'eng-2' ) . '.', $this->links[12]['whatsapp'], 'the second publisher still has a message of its own' );
		$this->assertSame( "קהילה אנגלית נפתחת!\nלהרשמה: " . self::go( 'kd7q' ) . '.', $this->links[13]['whatsapp'] );
		$this->assertSame( 'קמפיין אחר ' . self::go( 'zz9z' ), $this->links[21]['whatsapp'] );
	}

	/**
	 * Rewording a message in any publisher's row rewords it for all of
	 * them — and a message pasted from another publisher's row keeps this
	 * row's own address. The other rows' new text comes back for the screen.
	 *
	 * @return void
	 */
	public function test_a_change_in_any_row_changes_every_row(): void {
		kivun_test_set_caps( array( 'edit_others_posts' ) );
		$_POST = array(
			'id'       => '12',
			// Pasted from the first publisher's row, address and all.
			'whatsapp' => 'נוסח חדש לכולם: ' . self::go( 'eng' ),
		);

		try {
			Kivun_Campaigns::ajax_save_whatsapp();
			$this->fail( 'no answer' );
		} catch ( Kivun_Test_Json $answer ) {
			$this->assertTrue( $answer->ok );
			$written = $this->written();

			$this->assertSame( 'נוסח חדש לכולם: ' . self::go( 'eng-2' ), $written[12], 'the row saved kept another publisher\'s address' );
			$this->assertSame( 'נוסח חדש לכולם: ' . self::go( 'eng' ), $written[11] );
			$this->assertSame( 'נוסח חדש לכולם: ' . self::go( 'kd7q' ), $written[13] );
			$this->assertArrayNotHasKey( 21, $written );

			$this->assertSame( $written[11], $answer->data['messages'][11] );
			$this->assertStringContainsString( '2', $answer->data['message'] );
		}
	}

	/**
	 * The "write a message" button, on a link of a campaign that has one,
	 * gives that message with this link's address — a new wording only when
	 * it is asked for over one already in the box.
	 *
	 * @return void
	 */
	public function test_the_button_gives_the_campaigns_message(): void {
		kivun_test_set_caps( array( 'edit_others_posts' ) );
		$GLOBALS['wpdb']->row_handler = ( function ( $inner ) {
			return function ( string $sql ) use ( $inner ) {
				if ( false !== strpos( $sql, 'kivun_campaigns WHERE id' ) ) {
					return (object) array(
						'id'           => 3,
						'label'        => 'קהילה אנגלית',
						'target_url'   => 'https://example.test/landing/eng/',
						'utm_campaign' => 'english',
					);
				}
				return $inner( $sql );
			};
		} )( $GLOBALS['wpdb']->row_handler );

		$_POST = array(
			'campaign_id' => '3',
			'utm_source'  => 'telegram',
			'link_id'     => '0',
			'slug'        => 'tg1',
		);

		try {
			Kivun_Campaigns::ajax_whatsapp();
			$this->fail( 'no answer' );
		} catch ( Kivun_Test_Json $answer ) {
			$this->assertSame( 'campaign', $answer->data['source'] );
			$this->assertSame( "קהילה אנגלית נפתחת!\nלהרשמה: " . self::go( 'tg1' ) . '.', $answer->data['text'] );
		}

		$_POST['fresh'] = '1';
		try {
			Kivun_Campaigns::ajax_whatsapp();
			$this->fail( 'no answer' );
		} catch ( Kivun_Test_Json $answer ) {
			$this->assertNotSame( 'campaign', $answer->data['source'], 'a new wording was asked for and the old one came back' );
		}
	}

	/**
	 * The upgrade brings the old campaigns over, once, and the screen
	 * updates the other rows from the answer.
	 *
	 * @return void
	 */
	public function test_it_is_wired_in(): void {
		$installer = (string) file_get_contents( KIVUN_DIR . 'includes/class-kivun-installer.php' );
		$js        = (string) file_get_contents( KIVUN_DIR . 'assets/js/frontend.js' );

		$this->assertSame( 2, substr_count( $installer, 'self::unify_campaign_promos();' ), 'both the upgrade and the activation run it' );
		$this->assertStringContainsString( "get_option( 'kivun_promos_unified' )", $installer );
		$this->assertStringContainsString( 'res.data.messages', $js );
		// The folded edit forms as well, or the next edit of a publisher's
		// name sends the old wording back to every publisher.
		$this->assertStringContainsString( "'.kivun-camplink-form[data-id=\"' + id + '\"] .kivun-link-wa-text'", $js );
		$this->assertStringContainsString( 'fresh: fresh ? 1 : 0', $js );
	}
}
