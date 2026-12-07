<?php
/**
 * A form on a cached page still sends.
 *
 * The public pages with a form are served from LiteSpeed's cache for days,
 * and the nonce the form posts is written into the page when the copy is
 * made — while a WordPress nonce lives 24 hours. On the live site a landing
 * page cached 56 hours earlier refused every enquiry with "פג תוקף החיבור".
 * The script now asks for a fresh nonce when a submission is refused for
 * its own, and sends it once more.
 *
 * @package Kivun
 */

declare( strict_types = 1 );

use PHPUnit\Framework\TestCase;

/**
 * The endpoint that hands out a nonce, and the script that uses it.
 */
final class NonceRefreshTest extends TestCase {

	/**
	 * Start each test with an empty site.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		Kivun_Test_State::reset();
	}

	/**
	 * The endpoint answers with the nonce the form handlers check.
	 *
	 * @return void
	 */
	public function test_a_fresh_nonce_is_handed_out(): void {
		try {
			Kivun_Core::ajax_fresh_nonce();
			$this->fail( 'no answer' );
		} catch ( Kivun_Test_Json $answer ) {
			$this->assertTrue( $answer->ok );
			$this->assertSame( wp_create_nonce( 'kivun_nonce' ), $answer->data['nonce'] );
		}
	}

	/**
	 * Visitors can ask for one — they are who fill the forms in — and the
	 * answer is kept out of every cache, or it would go stale in its turn.
	 *
	 * @return void
	 */
	public function test_visitors_can_ask_and_it_is_never_cached(): void {
		$src = (string) file_get_contents( KIVUN_DIR . 'includes/class-kivun-core.php' );

		$this->assertStringContainsString( "add_action( 'wp_ajax_nopriv_kivun_fresh_nonce', array( __CLASS__, 'ajax_fresh_nonce' ) );", $src );
		$this->assertStringContainsString( "add_action( 'wp_ajax_kivun_fresh_nonce', array( __CLASS__, 'ajax_fresh_nonce' ) );", $src );

		$at   = (int) strpos( $src, 'public static function ajax_fresh_nonce' );
		$body = substr( $src, $at, 300 );
		$this->assertLessThan( strpos( $body, 'wp_send_json_success' ), strpos( $body, 'self::no_cache();' ), 'the nonce is handed out before the response is kept out of the cache' );
	}

	/**
	 * The script sends a refused submission once more with a fresh nonce —
	 * once, and only when it was the nonce that was refused.
	 *
	 * @return void
	 */
	public function test_the_script_sends_it_again_once(): void {
		$js = (string) file_get_contents( KIVUN_DIR . 'assets/js/frontend.js' );

		$this->assertStringContainsString( "body: new URLSearchParams({ action: 'kivun_fresh_nonce' })", $js );
		$this->assertStringContainsString( "if (trimmed === '-1' && !renewed && body && typeof body.has === 'function' && body.has('nonce')) {", $js );
		$this->assertStringContainsString( "body.set('nonce', nonce);", $js );
		$this->assertStringContainsString( 'return post(body, true);', $js );

		// The site loads the minified file, not this one.
		$this->assertStringContainsString( 'kivun_fresh_nonce', (string) file_get_contents( KIVUN_DIR . 'assets/js/frontend.min.js' ) );
	}
}
