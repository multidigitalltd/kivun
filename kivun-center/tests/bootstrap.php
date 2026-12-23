<?php
/**
 * Test bootstrap: just enough WordPress for the plugin's own logic to run.
 *
 * The units under test are the ones that have actually gone wrong on this
 * site — date parsing, phone matching, the coordinator rota, filter scoping,
 * campaign links. None of them need a database or a WordPress install; they
 * need the handful of helpers WordPress would have provided. Those are stubbed
 * here, faithfully enough that a test failing means the plugin is wrong rather
 * than the stub is.
 *
 * @package Kivun
 */

declare(strict_types=1);

// WordPress does this in wp-settings.php, and it is the reason a stored
// datetime read with strtotime() comes out three hours late here: PHP takes
// the naive string as UTC, and the site then renders it in Jerusalem. Without
// it these tests would run in whatever zone the machine happens to be in, and
// a date bug that is real on the site would pass.
date_default_timezone_set( 'UTC' ); // phpcs:ignore WordPress.DateTime.RestrictedFunctions.timezone_change_date_default_timezone_set -- Reproducing what WordPress itself does.

define( 'ABSPATH', __DIR__ . '/' );
define( 'KIVUN_VERSION', 'test' );
define( 'KIVUN_DIR', dirname( __DIR__ ) . '/' );
define( 'KIVUN_URL', 'https://example.test/wp-content/plugins/kivun-center/' );
define( 'DAY_IN_SECONDS', 86400 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'PHP_INT_MAX_SAFE', PHP_INT_MAX );

/**
 * Everything the stubs let a test set up and inspect.
 *
 * Reset between tests by Kivun_Test_State::reset(), so one test's options
 * cannot leak into the next.
 */
final class Kivun_Test_State {

	/**
	 * Stored options, keyed by name.
	 *
	 * @var array<string,mixed>
	 */
	public static array $options = array();

	/**
	 * Post meta, keyed by post id then meta key.
	 *
	 * @var array<int,array<string,mixed>>
	 */
	public static array $meta = array();

	/**
	 * Terms attached to posts: [ post_id ][ taxonomy ] => array of names.
	 *
	 * @var array<int,array<string,array<int,string>>>
	 */
	public static array $terms = array();

	/**
	 * Transients, by key.
	 *
	 * @var array<string,mixed>
	 */
	public static array $transients = array();

	/**
	 * Posts, keyed by id: each an array of post fields.
	 *
	 * @var array<int,array<string,mixed>>
	 */
	public static array $posts = array();

	/**
	 * Capabilities the current user holds.
	 *
	 * @var array<string,bool>
	 */
	public static array $caps = array();

	/**
	 * Mail accepted for delivery, newest last.
	 *
	 * @var array<int,array<string,mixed>>
	 */
	public static array $mail = array();

	/**
	 * Whether wp_mail should report that it could not accept the message.
	 *
	 * @var bool
	 */
	public static bool $mail_fails = false;

	/**
	 * Rows written by $wpdb->update(), newest last.
	 *
	 * @var array<int,array<string,mixed>>
	 */
	public static array $updates = array();

	/**
	 * Rows written by $wpdb->insert(), newest last.
	 *
	 * @var array<int,array<string,mixed>>
	 */
	public static array $inserts = array();

	/**
	 * Rows removed by $wpdb->delete(), oldest first.
	 *
	 * @var array<int,array<string,mixed>>
	 */
	public static array $deletes = array();

	/**
	 * The site's timezone for the run.
	 */
	public static string $timezone = 'Asia/Jerusalem';

	/**
	 * The post being viewed, which get_the_ID() reports.
	 */
	public static int $current_post = 0;

	/**
	 * Templates kivun_get_template() was asked for, in order.
	 *
	 * @var array<int,array{template:string,vars:array}>
	 */
	public static array $templates = array();

	/**
	 * Handles passed to wp_enqueue_script()/wp_enqueue_style().
	 *
	 * A form drawn without its script submits nothing, and says nothing
	 * about it, so what was asked for is worth being able to check.
	 *
	 * @var array<int,string>
	 */
	public static array $enqueued = array();

	/**
	 * Code passed to wp_add_inline_script(), keyed by handle.
	 *
	 * @var array<string,array<int,string>>
	 */
	public static array $inline = array();

	/**
	 * Requests passed to wp_remote_post(), oldest first: [url, args].
	 *
	 * @var array<int,array{url:string,args:array}>
	 */
	public static array $http = array();

	/**
	 * What wp_remote_post() answers: a response array, a WP_Error, or a
	 * callable given (url, args) that returns one of those.
	 *
	 * @var mixed
	 */
	public static $http_response = null;

	/**
	 * Events scheduled with wp_schedule_single_event(): [time, hook, args].
	 *
	 * @var array<int,array{time:int,hook:string,args:array}>
	 */
	public static array $cron = array();

	/**
	 * Forget everything, so tests do not leak into one another.
	 *
	 * @return void
	 */
	public static function reset(): void {
		self::$options    = array();
		self::$meta       = array();
		self::$terms      = array();
		self::$transients = array();
		self::$posts      = array();
		self::$caps       = array();
		self::$mail       = array();
		self::$mail_fails = false;
		self::$updates    = array();
		self::$inserts    = array();
		self::$deletes    = array();
		if ( isset( $GLOBALS['wpdb'] ) && $GLOBALS['wpdb'] instanceof Kivun_Test_Wpdb ) {
			$GLOBALS['wpdb']->var_handler     = null;
			$GLOBALS['wpdb']->row_handler     = null;
			$GLOBALS['wpdb']->results_handler = null;
			$GLOBALS['wpdb']->col_handler     = null;
			$GLOBALS['wpdb']->insert_id       = 0;
			$GLOBALS['wpdb']->queries         = array();
		}
		self::$timezone      = 'Asia/Jerusalem';
		self::$current_post  = 0;
		self::$templates     = array();
		self::$enqueued      = array();
		self::$inline        = array();
		self::$http          = array();
		self::$http_response = null;
		self::$cron          = array();

		// Whether an address has already been written to is remembered for
		// the rest of the request, which across tests is the rest of the run.
		if ( class_exists( 'Kivun_Mailer' ) ) {
			Kivun_Mailer::forget_notified();
		}
		if ( class_exists( 'Kivun_Forms_Router' ) ) {
			Kivun_Forms_Router::forget_routing();
		}

		// The rota remembers its last pick for the rest of the request, which
		// across tests is the rest of the run: one test choosing a
		// coordinator left the next one filing its lead against that person.
		// It leaks silently — the write happens, it is simply the wrong name.
		if ( class_exists( 'Kivun_Coordinators' ) ) {
			Kivun_Coordinators::forget_current();
		}
	}
}

// ── Escaping and sanitising ───────────────────────────────────────────────────

/**
 * Escape for HTML output.
 *
 * @param mixed $text The text.
 * @return string
 */
function esc_html( $text ): string {
	return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
}

/**
 * Escape for an attribute.
 *
 * @param mixed $text The text.
 * @return string
 */
function esc_attr( $text ): string {
	return esc_html( $text );
}

/**
 * Escape a URL for output.
 *
 * @param mixed $url The URL.
 * @return string
 */
function esc_url( $url ): string {
	return esc_html( $url );
}

/**
 * Escape a URL for storage.
 *
 * @param mixed $url The URL.
 * @return string
 */
function esc_url_raw( $url ): string {
	return (string) $url;
}

/**
 * Escape textarea content.
 *
 * @param mixed $text The text.
 * @return string
 */
function esc_textarea( $text ): string {
	return esc_html( $text );
}

/**
 * Strip tags and line breaks from a single-line field.
 *
 * @param mixed $str The value.
 * @return string
 */
function sanitize_text_field( $str ): string {
	$str = (string) $str;
	$str = wp_strip_all_tags( $str );
	$str = str_replace( array( "\r", "\n", "\t" ), ' ', $str );

	// Core drops percent-encoded sequences here. Reproduced exactly, because a
	// bug this site actually hit depended on it.
	while ( preg_match( '/%[a-f0-9]{2}/i', $str, $match ) ) {
		$str = str_replace( $match[0], '', $str );
	}

	return trim( preg_replace( '/ +/', ' ', $str ) );
}

/**
 * Strip tags from a multi-line field, keeping line breaks.
 *
 * @param mixed $str The value.
 * @return string
 */
function sanitize_textarea_field( $str ): string {
	$str = wp_strip_all_tags( (string) $str );

	while ( preg_match( '/%[a-f0-9]{2}/i', $str, $match ) ) {
		$str = str_replace( $match[0], '', $str );
	}

	return trim( $str );
}

/**
 * Remove every tag from a string.
 *
 * @param string $text The text.
 * @return string
 */
function wp_strip_all_tags( string $text ): string {
	return trim( wp_kses_no_tags( $text ) );
}

/**
 * Strip tags, including the contents of script and style.
 *
 * @param string $text The text.
 * @return string
 */
function wp_kses_no_tags( string $text ): string {
	$text = preg_replace( '@<(script|style)[^>]*?>.*?</\\1>@si', '', $text );
	return (string) wp_strip_tags_only( (string) $text );
}

/**
 * Plain tag stripping.
 *
 * @param string $text The text.
 * @return string
 */
function wp_strip_tags_only( string $text ): string {
	return strip_tags( $text );
}

/**
 * Reduce a value to lowercase letters, digits, dashes and underscores.
 *
 * @param mixed $key The value.
 * @return string
 */
function sanitize_key( $key ): string {
	return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
}

/**
 * Clean an email address.
 *
 * @param mixed $email The value.
 * @return string
 */
function sanitize_email( $email ): string {
	return (string) filter_var( (string) $email, FILTER_SANITIZE_EMAIL );
}

/**
 * Clean a username.
 *
 * @param string $username The value.
 * @param bool   $strict   Whether to be strict.
 * @return string
 */
function sanitize_user( string $username, bool $strict = false ): string {
	unset( $strict );
	return preg_replace( '/[^a-zA-Z0-9 _.\-@]/', '', $username );
}

/**
 * Whether a value is an email address.
 *
 * @param mixed $email The value.
 * @return bool
 */
function is_email( $email ): bool {
	return (bool) filter_var( (string) $email, FILTER_VALIDATE_EMAIL );
}

/**
 * Remove slashes added by the request layer.
 *
 * @param mixed $value The value.
 * @return mixed
 */
function wp_slash( $value ) {
	if ( is_array( $value ) ) {
		return array_map( 'wp_slash', $value );
	}
	return is_string( $value ) ? addslashes( $value ) : $value;
}

/**
 * Strip slashes the way WordPress does on the way out of a request.
 *
 * @param mixed $value The value.
 * @return mixed
 */
function wp_unslash( $value ) {
	if ( is_array( $value ) ) {
		return array_map( 'wp_unslash', $value );
	}
	return is_string( $value ) ? stripslashes( $value ) : $value;
}

/**
 * A non-negative integer.
 *
 * @param mixed $value The value.
 * @return int
 */
function absint( $value ): int {
	return abs( (int) $value );
}

// ── Translation ───────────────────────────────────────────────────────────────

/**
 * Translate a string.
 *
 * @param string $text   The text.
 * @param string $domain The text domain.
 * @return string
 */
function __( string $text, string $domain = 'default' ): string {
	unset( $domain );
	return $text;
}

/**
 * Translate and escape.
 *
 * @param string $text   The text.
 * @param string $domain The text domain.
 * @return string
 */
function esc_html__( string $text, string $domain = 'default' ): string {
	return esc_html( __( $text, $domain ) );
}

/**
 * Translate, escape and print — the template form of esc_html__().
 *
 * @param string $text   The text.
 * @param string $domain The text domain.
 * @return void
 */
function esc_html_e( string $text, string $domain = 'default' ): void {
	echo esc_html__( $text, $domain );
}

/**
 * Translate and escape for an attribute.
 *
 * @param string $text   The text.
 * @param string $domain The text domain.
 * @return string
 */
function esc_attr__( string $text, string $domain = 'default' ): string {
	return esc_attr( __( $text, $domain ) );
}

/**
 * Translate, escape for an attribute and print.
 *
 * @param string $text   The text.
 * @param string $domain The text domain.
 * @return void
 */
function esc_attr_e( string $text, string $domain = 'default' ): void {
	echo esc_attr( __( $text, $domain ) );
}

/**
 * The selected attribute, as core emits it.
 *
 * Both sides are cast to a string before being compared, which is the part
 * worth keeping faithful: it is what makes selected( false, false ) true —
 * how an option with no value is marked as the chosen one.
 *
 * @param mixed $selected One value to compare.
 * @param mixed $current  The other.
 * @param bool  $display  Whether to print it.
 * @return string
 */
function selected( $selected, $current = true, bool $display = true ): string {
	$html = (string) $selected === (string) $current ? " selected='selected'" : '';

	if ( $display ) {
		echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	return $html;
}

/**
 * Pick a singular or plural form.
 *
 * @param string $single The singular.
 * @param string $plural The plural.
 * @param int    $number The count.
 * @param string $domain The text domain.
 * @return string
 */
function _n( string $single, string $plural, int $number, string $domain = 'default' ): string {
	unset( $domain );
	return 1 === $number ? $single : $plural;
}

/**
 * Format a number for display.
 *
 * @param float|int $number   The number.
 * @param int       $decimals How many decimals.
 * @return string
 */
function number_format_i18n( $number, int $decimals = 0 ): string {
	return number_format( (float) $number, $decimals );
}

// ── Hooks ─────────────────────────────────────────────────────────────────────

/**
 * Apply filters — the stub returns the value unchanged unless a test hooked it.
 *
 * @param string $tag   The filter name.
 * @param mixed  $value The value.
 * @param mixed  ...$args Further arguments.
 * @return mixed
 */
function apply_filters( string $tag, $value, ...$args ) {
	global $kivun_test_filters;

	if ( empty( $kivun_test_filters[ $tag ] ) ) {
		return $value;
	}

	foreach ( $kivun_test_filters[ $tag ] as $callback ) {
		$value = $callback( $value, ...$args );
	}

	return $value;
}

/**
 * Register a filter, for a test that needs one.
 *
 * @param string   $tag      The filter name.
 * @param callable $callback The callback.
 * @return void
 */
function add_filter( string $tag, callable $callback ): void {
	global $kivun_test_filters;
	$kivun_test_filters[ $tag ][] = $callback;
}

/**
 * Register an action. Nothing listens in the stubs.
 *
 * @param mixed ...$args Ignored.
 * @return void
 */
function add_action( ...$args ): void {
	unset( $args );
}

/**
 * Fire an action. Nothing listens in the stubs.
 *
 * @param mixed ...$args Ignored.
 * @return void
 */
function do_action( ...$args ): void {
	unset( $args );
}

// ── Options, posts and meta ───────────────────────────────────────────────────

/**
 * Read an option.
 *
 * @param string $name    The option name.
 * @param mixed  $default_value What to return when it is not set.
 * @return mixed
 */
function get_option( string $name, $default_value = false ) {
	return Kivun_Test_State::$options[ $name ] ?? $default_value;
}

/**
 * Write an option.
 *
 * @param string $name     The option name.
 * @param mixed  $value    The value.
 * @param bool   $autoload Ignored.
 * @return bool
 */
function update_option( string $name, $value, bool $autoload = true ): bool {
	unset( $autoload );
	Kivun_Test_State::$options[ $name ] = $value;
	return true;
}

/**
 * Read post meta.
 *
 * @param int    $post_id The post.
 * @param string $key     The meta key.
 * @param bool   $single  Whether to return a single value.
 * @return mixed
 */
function get_post_meta( int $post_id, string $key = '', bool $single = false ) {
	$value = Kivun_Test_State::$meta[ $post_id ][ $key ] ?? '';
	return $single ? $value : array( $value );
}

/**
 * Write post meta.
 *
 * @param int    $post_id The post.
 * @param string $key     The meta key.
 * @param mixed  $value   The value.
 * @return bool
 */
function update_post_meta( int $post_id, string $key, $value ): bool {
	// Unslashed, as update_metadata() does. Storing the value verbatim let a
	// JSON definition pass a test it would have failed on a real site, where
	// every backslash in it is eaten on the way in.
	Kivun_Test_State::$meta[ $post_id ][ $key ] = wp_unslash( $value );
	return true;
}

/**
 * Remove post meta.
 *
 * @param int    $post_id The post.
 * @param string $key     The meta key.
 * @return bool Whether there was anything to remove, as WordPress reports.
 */
function delete_post_meta( int $post_id, string $key ): bool {
	$had = isset( Kivun_Test_State::$meta[ $post_id ][ $key ] );
	unset( Kivun_Test_State::$meta[ $post_id ][ $key ] );
	return $had;
}

/**
 * Terms attached to a post in one taxonomy.
 *
 * Objects with a name, which is all the code under test reads: the two
 * sites match their vocabularies by name, not by id.
 *
 * @param int    $post_id  The post.
 * @param string $taxonomy The taxonomy.
 * @return array<int,object>|false
 */
/**
 * Read a cached value.
 *
 * @param string $key The transient key.
 * @return mixed False when nothing is stored, as WordPress returns.
 */
function get_transient( string $key ) {
	return Kivun_Test_State::$transients[ $key ] ?? false;
}

/**
 * Cache a value. The expiry is not modelled: no test turns the clock.
 *
 * @param string $key        The transient key.
 * @param mixed  $value      The value.
 * @param int    $expiration Seconds, ignored here.
 * @return bool
 */
function set_transient( string $key, $value, int $expiration = 0 ): bool {
	Kivun_Test_State::$transients[ $key ] = $value;
	return true;
}

/**
 * Forget a cached value.
 *
 * @param string $key The transient key.
 * @return bool
 */
function delete_transient( string $key ): bool {
	unset( Kivun_Test_State::$transients[ $key ] );
	return true;
}

function get_the_terms( int $post_id, string $taxonomy ) {
	$names = Kivun_Test_State::$terms[ $post_id ][ $taxonomy ] ?? array();
	if ( ! $names ) {
		return false;
	}

	return array_map(
		static function ( $name ) {
			return (object) array( 'name' => $name );
		},
		$names
	);
}

/**
 * A post's featured image, as WordPress stores it.
 *
 * @param int $post_id The post.
 * @return int
 */
function get_post_thumbnail_id( int $post_id = 0 ): int {
	return (int) ( Kivun_Test_State::$meta[ $post_id ]['_thumbnail_id'] ?? 0 );
}

/**
 * A post's type.
 *
 * @param int $post_id The post.
 * @return string|false
 */
function get_post_type( int $post_id = 0 ) {
	return Kivun_Test_State::$posts[ $post_id ]['post_type'] ?? false;
}

/**
 * The post being viewed.
 *
 * @return int|false
 */
function get_the_ID() {
	return Kivun_Test_State::$current_post ? Kivun_Test_State::$current_post : false;
}

/**
 * Shortcode attributes over their defaults.
 *
 * Keeps only the keys the shortcode declared, the way WordPress does: an
 * attribute nobody asked for must not reach the handler.
 *
 * @param array  $pairs    The defaults.
 * @param array  $atts     What was written in the shortcode.
 * @param string $shortcode The tag.
 * @return array
 */
function shortcode_atts( array $pairs, $atts, string $shortcode = '' ): array {
	$atts = (array) $atts;
	$out  = array();
	foreach ( $pairs as $name => $default ) {
		$out[ $name ] = array_key_exists( $name, $atts ) ? $atts[ $name ] : $default;
	}
	return $out;
}

/**
 * Registering a shortcode.
 *
 * @param string $tag      The tag.
 * @param mixed  $callback Its handler.
 * @return void
 */
function add_shortcode( string $tag, $callback ): void {
	Kivun_Test_State::$options[ 'shortcode:' . $tag ] = $callback;
}

/**
 * Load a template — recorded rather than rendered, so a test can ask which
 * form a render site chose without the template's own output in the way.
 *
 * @param string $template The template path.
 * @param array  $vars     Its variables.
 * @return void
 */
function kivun_get_template( string $template, array $vars = array() ): void {
	Kivun_Test_State::$templates[] = array(
		'template' => $template,
		'vars'     => $vars,
	);
}

/**
 * A post's title.
 *
 * @param int $post_id The post.
 * @return string
 */
function get_the_title( int $post_id = 0 ): string {
	return (string) ( Kivun_Test_State::$posts[ $post_id ]['post_title'] ?? '' );
}

/**
 * A single post field.
 *
 * @param string $field   The field name.
 * @param int    $post_id The post.
 * @return string
 */
function get_post_field( string $field, int $post_id = 0 ): string {
	return (string) ( Kivun_Test_State::$posts[ $post_id ][ $field ] ?? '' );
}

/**
 * A post's permalink.
 *
 * @param int $post_id The post.
 * @return string
 */
function get_permalink( int $post_id = 0 ): string {
	return (string) ( Kivun_Test_State::$posts[ $post_id ]['permalink'] ?? '' );
}

/**
 * Resolve a URL to a post id, by the permalinks the test registered.
 *
 * @param string $url The URL.
 * @return int
 */
function url_to_postid( string $url ): int {
	$path = rtrim( (string) wp_parse_url( $url, PHP_URL_PATH ), '/' );

	foreach ( Kivun_Test_State::$posts as $id => $post ) {
		if ( empty( $post['permalink'] ) ) {
			continue;
		}
		if ( rtrim( (string) wp_parse_url( $post['permalink'], PHP_URL_PATH ), '/' ) === $path ) {
			return (int) $id;
		}
	}

	return 0;
}

/**
 * The archive link for a post type.
 *
 * @param string $post_type The post type.
 * @return string|false
 */
function get_post_type_archive_link( string $post_type ) {
	return Kivun_Test_State::$options[ 'archive_' . $post_type ] ?? false;
}

/**
 * Posts matching a query — only the arguments the plugin actually uses.
 *
 * @param array<string,mixed> $args The query.
 * @return array<int,mixed>
 */
function get_posts( array $args = array() ): array {
	$types  = (array) ( $args['post_type'] ?? array() );
	$key    = $args['meta_key'] ?? '';
	$value  = $args['meta_value'] ?? null;
	$fields = $args['fields'] ?? '';
	$found  = array();

	foreach ( Kivun_Test_State::$posts as $id => $post ) {
		if ( $types && ! in_array( $post['post_type'] ?? '', $types, true ) ) {
			continue;
		}
		if ( '' !== $key && ( Kivun_Test_State::$meta[ $id ][ $key ] ?? null ) !== $value ) {
			continue;
		}
		$found[] = 'ids' === $fields ? (int) $id : (object) array_merge( array( 'ID' => (int) $id ), $post );
	}

	return $found;
}

/**
 * A random password, as core's (letters and digits only here).
 *
 * @param int  $length        How long.
 * @param bool $special_chars Unused: the stand-in never adds them.
 * @return string
 */
function wp_generate_password( int $length = 12, bool $special_chars = true ): string {
	unset( $special_chars );
	$chars = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';
	$out   = '';
	for ( $i = 0; $i < $length; $i++ ) {
		$out .= $chars[ random_int( 0, strlen( $chars ) - 1 ) ];
	}
	return $out;
}

/**
 * A fresh UUID, as core's.
 *
 * @return string
 */
function wp_generate_uuid4(): string {
	$b    = random_bytes( 16 );
	$b[6] = chr( ord( $b[6] ) & 0x0f | 0x40 );
	$b[8] = chr( ord( $b[8] ) & 0x3f | 0x80 );
	return vsprintf( '%s%s-%s-%s-%s-%s%s%s', str_split( bin2hex( $b ), 4 ) );
}

/**
 * Whether a string contains a shortcode.
 *
 * @param string $content The content.
 * @param string $tag     The shortcode tag.
 * @return bool
 */
function has_shortcode( string $content, string $tag ): bool {
	return (bool) preg_match( '/\[' . preg_quote( $tag, '/' ) . '[\s\]\/]/', $content );
}

// ── Users and capabilities ────────────────────────────────────────────────────

/**
 * Whether the current user has a capability.
 *
 * @param string $capability The capability.
 * @return bool
 */
function current_user_can( string $capability ): bool {
	return ! empty( Kivun_Test_State::$caps[ $capability ] );
}

/**
 * Give the current user a set of capabilities, for one test.
 *
 * @param array<int,string> $caps The capabilities.
 * @return void
 */
function kivun_test_set_caps( array $caps ): void {
	Kivun_Test_State::$caps = array_fill_keys( $caps, true );
}

/**
 * Whether someone is logged in: anyone holding a capability is, unless a
 * test says otherwise through the "logged_in" option.
 *
 * @return bool
 */
function is_user_logged_in(): bool {
	return (bool) ( Kivun_Test_State::$options['logged_in'] ?? ! empty( Kivun_Test_State::$caps ) );
}

/**
 * The login page, with where to come back to.
 *
 * @param string $redirect Where to go after.
 * @return string
 */
function wp_login_url( string $redirect = '' ): string {
	return 'https://example.test/wp-login.php' . ( '' !== $redirect ? '?redirect_to=' . rawurlencode( $redirect ) : '' );
}

/**
 * A post's status, from what the test registered.
 *
 * @param int $post_id The post.
 * @return string|false
 */
function get_post_status( $post_id = 0 ) {
	return Kivun_Test_State::$posts[ (int) $post_id ]['status'] ?? false;
}

/**
 * Parse a query string.
 *
 * @param string $input  The query string.
 * @param mixed  $result Filled with the values.
 * @return void
 */
function wp_parse_str( string $input, &$result ): void {
	parse_str( $input, $result );
}

/**
 * A URL with a nonce on it.
 *
 * @param string $url    The URL.
 * @param string $action The nonce action.
 * @return string
 */
function wp_nonce_url( string $url, $action = -1 ): string {
	return add_query_arg( '_wpnonce', 'nonce-' . $action, $url );
}

// ── AJAX ──────────────────────────────────────────────────────────────────────

/**
 * What an AJAX handler answered.
 *
 * Thrown rather than returned, because that is what the real functions do to
 * the handler: they send and exit, so nothing after the call runs. A test
 * that returned instead would let a handler carry on past a refusal and pass
 * on the second answer it gave.
 */
final class Kivun_Test_Json extends Exception {

	/**
	 * Whether it was a success.
	 */
	public bool $ok;

	/**
	 * The payload.
	 *
	 * @var mixed
	 */
	public $data;

	/**
	 * The HTTP status, where one was given.
	 */
	public int $status;

	/**
	 * @param bool  $ok   Whether it was a success.
	 * @param mixed $data The payload.
	 * @param int   $code The HTTP status.
	 */
	public function __construct( bool $ok, $data = null, int $code = 200 ) {
		parent::__construct( $ok ? 'success' : 'error' );
		$this->ok     = $ok;
		$this->data   = $data;
		$this->status = $code;
	}
}

/**
 * Answer an AJAX request and stop.
 *
 * @param mixed $data The payload.
 * @param int   $code The HTTP status.
 * @return void
 * @throws Kivun_Test_Json Always — it is the answer.
 */
function wp_send_json_success( $data = null, int $code = 200 ): void {
	throw new Kivun_Test_Json( true, $data, $code );
}

/**
 * Refuse an AJAX request and stop.
 *
 * @param mixed $data The payload.
 * @param int   $code The HTTP status.
 * @return void
 * @throws Kivun_Test_Json Always.
 */
function wp_send_json_error( $data = null, int $code = 200 ): void {
	throw new Kivun_Test_Json( false, $data, $code );
}

/**
 * What wp_die() was called with. Thrown so a handler stops where WordPress
 * would have stopped it.
 */
final class Kivun_Test_Die extends Exception {

	/**
	 * The HTTP status, where one was given.
	 */
	public int $status;

	/**
	 * @param string $message The message.
	 * @param int    $status  The HTTP status.
	 */
	public function __construct( string $message = '', int $status = 500 ) {
		parent::__construct( $message );
		$this->status = $status;
	}
}

/**
 * Stop with a message.
 *
 * @param string $message The message.
 * @param string $title   Unused.
 * @param array  $args    May carry the response code.
 * @return void
 */
function wp_die( $message = '', $title = '', $args = array() ): void {
	unset( $title );
	throw new Kivun_Test_Die( (string) $message, (int) ( $args['response'] ?? 500 ) );
}

/**
 * The admin referer check; the nonce itself is not what these tests are about.
 *
 * @param string $action The action.
 * @return int
 */
function check_admin_referer( string $action = '-1' ): int {
	unset( $action );
	return 1;
}

/**
 * A nonce: stable per action, which is all a test can check.
 *
 * @param string $action The action.
 * @return string
 */
function wp_create_nonce( string $action = '-1' ): string {
	return substr( md5( 'nonce|' . $action ), 0, 10 );
}

/**
 * The admin URL.
 *
 * @param string $path Path under wp-admin.
 * @return string
 */
function admin_url( string $path = '' ): string {
	return 'https://example.test/wp-admin/' . ltrim( $path, '/' );
}

/**
 * WordPress's keyed hash. Keyed with a fixed salt here, which is all a test
 * needs: the same input always gives the same token, and a different one
 * does not.
 *
 * @param string $data What to hash.
 * @return string
 */
function wp_hash( string $data ): string {
	return hash_hmac( 'md5', $data, 'kivun-test-salt' );
}

/**
 * The nonce check. Tests drive the handlers directly, so there is no request
 * to have signed; what the check is for — a stale page — has its own path in
 * the handlers and is not what these tests are about.
 *
 * @param string $action The action.
 * @param string $field  The field holding the nonce.
 * @param bool   $die    Whether to die on failure.
 * @return bool
 */
function check_ajax_referer( string $action = '-1', string $field = '', bool $die = true ): bool {
	unset( $action, $field, $die );
	return true;
}

// ── Time ──────────────────────────────────────────────────────────────────────

/**
 * The site's timezone.
 *
 * @return DateTimeZone
 */
function wp_timezone(): DateTimeZone {
	return new DateTimeZone( Kivun_Test_State::$timezone );
}

/**
 * Format a timestamp in the site's timezone.
 *
 * @param string   $format    The format.
 * @param int|null $timestamp The timestamp, or null for now.
 * @return string
 */
function wp_date( string $format, ?int $timestamp = null ): string {
	$when = new DateTimeImmutable( '@' . ( $timestamp ?? time() ) );
	return $when->setTimezone( wp_timezone() )->format( $format );
}

/**
 * The current time, in the site's timezone.
 *
 * @param string $type 'mysql' or 'timestamp'.
 * @return string|int
 */
function current_time( string $type = 'mysql' ) {
	if ( 'timestamp' === $type || 'U' === $type ) {
		return time();
	}

	// Any other format is a date() format, as in WordPress. Ignoring it
	// handed 'Y-m-d' callers a whole timestamp, which compares later than
	// the same day's date and made today look past.
	return wp_date( 'mysql' === $type ? 'Y-m-d H:i:s' : $type );
}

// ── URLs ──────────────────────────────────────────────────────────────────────

/**
 * Parse a URL.
 *
 * @param string $url       The URL.
 * @param int    $component Which part, or -1 for all.
 * @return mixed
 */
function wp_parse_url( string $url, int $component = -1 ) {
	return parse_url( $url, $component );
}

/**
 * The site's home URL.
 *
 * @param string $path A path to append.
 * @return string
 */
function home_url( string $path = '/' ): string {
	return 'https://example.test' . $path;
}

/**
 * The privacy policy page's URL. None is set on the test site.
 *
 * @return string
 */
function get_privacy_policy_url(): string {
	return '';
}

/**
 * Add query arguments to a URL.
 *
 * Core takes either a map and a URL, or one key, one value and a URL, and
 * the plugin uses both. A stub that took only the first form would reject
 * code that works — and reject it with a type error, so the test would read
 * as the feature being broken.
 *
 * @param array<string,mixed>|string $args The arguments, or one key.
 * @param string                     $url  The URL, or the value when a key was given.
 * @param string                     $rest The URL, when a key and value were given.
 * @return string
 */
function add_query_arg( $args, string $url = '', string $rest = '' ): string {
	if ( ! is_array( $args ) ) {
		$args = array( $args => $url );
		$url  = $rest;
	}

	$parts = wp_parse_url( $url );
	$query = array();
	if ( ! empty( $parts['query'] ) ) {
		parse_str( $parts['query'], $query );
	}

	$query = array_merge( $query, $args );
	$base  = ( $parts['scheme'] ?? 'https' ) . '://' . ( $parts['host'] ?? 'example.test' ) . ( $parts['path'] ?? '/' );

	return $base . ( $query ? '?' . http_build_query( $query ) : '' );
}

/**
 * Remove query arguments from a URL.
 *
 * @param string|array<int,string> $keys The arguments to remove.
 * @param string                   $url  The URL.
 * @return string
 */
function remove_query_arg( $keys, string $url = '' ): string {
	$parts = wp_parse_url( $url );
	$query = array();
	if ( ! empty( $parts['query'] ) ) {
		parse_str( $parts['query'], $query );
	}
	foreach ( (array) $keys as $key ) {
		unset( $query[ $key ] );
	}
	$base = ( $parts['scheme'] ?? 'https' ) . '://' . ( $parts['host'] ?? 'example.test' ) . ( $parts['path'] ?? '/' );

	return $base . ( $query ? '?' . http_build_query( $query ) : '' );
}

/**
 * The signed-in user's id: somebody, when the test gave them a capability.
 *
 * @return int
 */
function get_current_user_id(): int {
	return empty( Kivun_Test_State::$caps ) ? 0 : 1;
}

/**
 * Remove a trailing slash.
 *
 * @param string $string_value The value.
 * @return string
 */
function untrailingslashit( string $string_value ): string {
	return rtrim( $string_value, '/\\' );
}

/**
 * Add a trailing slash.
 *
 * @param string $string_value The value.
 * @return string
 */
function trailingslashit( string $string_value ): string {
	return untrailingslashit( $string_value ) . '/';
}

// ── Site information ──────────────────────────────────────────────────────────

/**
 * A piece of site information.
 *
 * @param string $show Which piece.
 * @return string
 */
function get_bloginfo( string $show = '' ): string {
	if ( 'language' === $show ) {
		return 'he-IL';
	}
	return (string) ( Kivun_Test_State::$options[ 'blog_' . $show ] ?? 'מרכז כיוון' );
}

/**
 * A theme modification.
 *
 * @param string $name          The setting.
 * @param mixed  $default_value The fallback.
 * @return mixed
 */
function get_theme_mod( string $name, $default_value = false ) {
	return Kivun_Test_State::$options[ 'theme_mod_' . $name ] ?? $default_value;
}

/**
 * An attachment's image URL.
 *
 * @param int    $attachment_id The attachment.
 * @param string $size          The size.
 * @return string|false
 */
function wp_get_attachment_image_url( int $attachment_id, string $size = 'thumbnail' ) {
	unset( $size );
	return Kivun_Test_State::$options[ 'attachment_' . $attachment_id ] ?? false;
}

/**
 * The site icon URL.
 *
 * @param int $size The size.
 * @return string
 */
function get_site_icon_url( int $size = 512 ): string {
	unset( $size );
	return (string) ( Kivun_Test_State::$options['site_icon'] ?? '' );
}

// ── Mail ──────────────────────────────────────────────────────────────────────

/**
 * Accept mail for delivery, recording it for the test to inspect.
 *
 * @param string|array      $to          Recipient.
 * @param string            $subject     Subject.
 * @param string            $message     Body.
 * @param string|array      $headers     Headers.
 * @param array<int,string> $attachments Attachments.
 * @return bool
 */
function wp_mail( $to, string $subject, string $message, $headers = '', array $attachments = array() ): bool {
	if ( Kivun_Test_State::$mail_fails ) {
		return false;
	}
	Kivun_Test_State::$mail[] = compact( 'to', 'subject', 'message', 'headers', 'attachments' );
	return true;
}

// ── Templates ─────────────────────────────────────────────────────────────────

/**
 * Print a nonce field. The value is of no interest to a rendering test; that
 * the field is there, named, is.
 *
 * @param string $action  The action the nonce is for.
 * @param string $name    The field name.
 * @param bool   $referer Whether to add the referer field too.
 * @return void
 */
function wp_nonce_field( string $action = '-1', string $name = '_wpnonce', bool $referer = true ): void {
	unset( $action, $referer );
	printf( '<input type="hidden" name="%s" value="testnonce">', esc_attr( $name ) );
}

/**
 * Keep only the tags a caller allowed.
 *
 * Enough of the real thing for what this plugin asks of it: the allowed tags
 * survive, everything else is stripped. A stub that let a <script> through
 * would make an escaping test pass while the escaping was gone.
 *
 * @param string $content The markup.
 * @param array  $allowed Tag name => allowed attributes.
 * @return string
 */
function wp_kses( string $content, array $allowed = array() ): string {
	$keep = array_keys( $allowed );

	return $keep
		? strip_tags( $content, '<' . implode( '><', $keep ) . '>' ) // phpcs:ignore
		: wp_strip_all_tags( $content );
}

/**
 * Register a script. Nothing is rendered, as in WordPress.
 *
 * @param mixed ...$args Whatever the caller passes.
 * @return void
 */
function wp_enqueue_script( ...$args ): void {
	Kivun_Test_State::$enqueued[] = (string) ( $args[0] ?? '' );
}

/**
 * Attach data to a registered script. Nothing reads it here.
 *
 * @param mixed ...$args Whatever the caller passes.
 * @return bool
 */
function wp_script_add_data( ...$args ): bool {
	unset( $args );
	return true;
}

/**
 * Add code beside a script. Recorded, so what a script is handed can be read.
 *
 * @param string $handle   The script.
 * @param string $data     The code.
 * @param string $position 'before' or 'after'.
 * @return bool
 */
function wp_add_inline_script( string $handle, string $data, string $position = 'after' ): bool {
	unset( $position );
	Kivun_Test_State::$inline[ $handle ][] = $data;
	return true;
}

/**
 * Whether this is an admin screen. The tests run as the front end.
 *
 * @return bool
 */
function is_admin(): bool {
	return false;
}

/**
 * Enqueue a stylesheet. Recorded for the same reason as the script above.
 *
 * @param mixed ...$args Whatever the caller passes.
 * @return void
 */
function wp_enqueue_style( ...$args ): void {
	Kivun_Test_State::$enqueued[] = (string) ( $args[0] ?? '' );
}

// ── Miscellaneous ─────────────────────────────────────────────────────────────

/**
 * A random integer.
 *
 * @param int $min Lowest.
 * @param int $max Highest.
 * @return int
 */
function wp_rand( int $min = 0, int $max = 0 ): int {
	return random_int( $min, $max ? $max : PHP_INT_MAX );
}

/**
 * JSON encoding.
 *
 * @param mixed $data    The data.
 * @param int   $options Flags.
 * @return string|false
 */
function wp_json_encode( $data, int $options = 0 ) {
	// WordPress does not add JSON_UNESCAPED_UNICODE, and forcing it here hid
	// a real bug: Hebrew really does encode to \u05de..., and whether those
	// backslashes survive the trip into the database is the whole question.
	return json_encode( $data, $options ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
}

/**
 * Whether a value is a WP_Error.
 *
 * @param mixed $thing The value.
 * @return bool
 */
function is_wp_error( $thing ): bool {
	return $thing instanceof WP_Error;
}

/**
 * The minimal error object the plugin passes around.
 */
class WP_Error {

	/**
	 * The error code.
	 */
	private string $code;

	/**
	 * The message.
	 */
	private string $message;

	/**
	 * The data passed along with it.
	 *
	 * @var mixed
	 */
	private $data;

	/**
	 * Build an error.
	 *
	 * @param string $code    The code.
	 * @param string $message The message.
	 * @param mixed  $data    Data, as WordPress keeps it.
	 */
	public function __construct( string $code = '', string $message = '', $data = null ) {
		$this->code    = $code;
		$this->message = $message;
		$this->data    = $data;
	}

	/**
	 * The data passed along with it.
	 *
	 * @return mixed
	 */
	public function get_error_data() {
		return $this->data;
	}

	/**
	 * The error code.
	 *
	 * @return string
	 */
	public function get_error_code(): string {
		return $this->code;
	}

	/**
	 * The message.
	 *
	 * @return string
	 */
	public function get_error_message(): string {
		return $this->message;
	}
}

// ── The database ──────────────────────────────────────────────────────────────

/**
 * Only as much of $wpdb as the units under test touch. Writes are recorded
 * rather than performed; nothing here pretends to be a database.
 */
class Kivun_Test_Wpdb {

	/**
	 * The table prefix.
	 */
	public string $prefix = 'wp_';

	/**
	 * The posts table.
	 *
	 * @var string
	 */
	public string $posts = 'wp_posts';

	/**
	 * The id the last insert would have produced.
	 */
	public int $insert_id = 0;

	/**
	 * Answers single-value reads. A test sets this to a callable taking the
	 * interpolated SQL, so it can say what the database would hold without
	 * this stub pretending to be one.
	 *
	 * @var callable|null
	 */
	public $var_handler = null;

	/**
	 * Read one value.
	 *
	 * @param string $sql The query.
	 * @return mixed
	 */
	public function get_var( string $sql ) {
		return is_callable( $this->var_handler ) ? call_user_func( $this->var_handler, $sql ) : null;
	}

	/**
	 * Answers single-row reads, the same way $var_handler answers values.
	 *
	 * @var callable|null
	 */
	public $row_handler = null;

	/**
	 * Answers many-row reads.
	 *
	 * @var callable|null
	 */
	public $results_handler = null;

	/**
	 * Answers one-column reads.
	 *
	 * @var callable|null
	 */
	public $col_handler = null;

	/**
	 * Read one column.
	 *
	 * @param string $sql The query.
	 * @return array<int,mixed>
	 */
	public function get_col( string $sql ): array {
		return is_callable( $this->col_handler ) ? (array) call_user_func( $this->col_handler, $sql ) : array();
	}

	/**
	 * Read one row.
	 *
	 * @param string $sql The query.
	 * @return object|null
	 */
	public function get_row( string $sql ) {
		return is_callable( $this->row_handler ) ? call_user_func( $this->row_handler, $sql ) : null;
	}

	/**
	 * Read many rows.
	 *
	 * @param string $sql The query.
	 * @return array<int,object>
	 */
	public function get_results( string $sql ): array {
		return is_callable( $this->results_handler ) ? (array) call_user_func( $this->results_handler, $sql ) : array();
	}

	/**
	 * Record an insert and hand out the next id.
	 *
	 * @param string              $table  The table.
	 * @param array<string,mixed> $data   The row.
	 * @param array<int,string>   $format Value formats.
	 * @return int
	 */
	public function insert( string $table, array $data, array $format = array() ): int {
		Kivun_Test_State::$inserts[] = compact( 'table', 'data', 'format' );
		$this->insert_id             = 100 + count( Kivun_Test_State::$inserts );
		return 1;
	}

	/**
	 * Interpolate a query. Faithful enough for the fragments under test: %s
	 * is quoted, %d is cast, and nothing else is claimed.
	 *
	 * @param string $sql     The query with placeholders.
	 * @param mixed  ...$args The values.
	 * @return string
	 */
	public function prepare( string $sql, ...$args ): string {
		if ( isset( $args[0] ) && is_array( $args[0] ) ) {
			$args = $args[0];
		}

		foreach ( $args as $value ) {
			$replacement = is_int( $value ) || is_float( $value )
				? (string) $value
				: "'" . str_replace( "'", "\\'", (string) $value ) . "'";

			$sql = preg_replace( '/%[sdf]/', $replacement, $sql, 1 );
		}

		return (string) $sql;
	}

	/**
	 * Escape the wildcards LIKE would otherwise read as patterns.
	 *
	 * @param string $text The text.
	 * @return string
	 */
	public function esc_like( string $text ): string {
		return addcslashes( $text, '_%\\' );
	}

	/**
	 * Record an update.
	 *
	 * @param string              $table         The table.
	 * @param array<string,mixed> $data          Columns to set.
	 * @param array<string,mixed> $where         Which rows.
	 * @param array<int,string>   $format        Value formats.
	 * @param array<int,string>   $where_format  Where formats.
	 * @return int
	 */
	public function update( string $table, array $data, array $where, array $format = array(), array $where_format = array() ): int {
		unset( $format, $where_format );
		Kivun_Test_State::$updates[] = compact( 'table', 'data', 'where' );
		return 1;
	}

	/**
	 * Record a delete.
	 *
	 * @param string              $table        The table.
	 * @param array<string,mixed> $where        Which rows.
	 * @param array<int,string>   $where_format Where formats.
	 * @return int
	 */
	public function delete( string $table, array $where, array $where_format = array() ): int {
		unset( $where_format );
		Kivun_Test_State::$deletes[] = compact( 'table', 'where' );
		return 1;
	}

	/**
	 * Statements run through query(), in order.
	 *
	 * @var array<int,string>
	 */
	public array $queries = array();

	/**
	 * Record a statement; nothing is affected.
	 *
	 * @param string $sql The statement.
	 * @return int
	 */
	public function query( string $sql ): int {
		$this->queries[] = $sql;
		return 0;
	}
}

$GLOBALS['wpdb'] = new Kivun_Test_Wpdb();

// ── HTTP and cron ─────────────────────────────────────────────────────────────

if ( ! defined( 'ARRAY_A' ) ) {
	define( 'ARRAY_A', 'ARRAY_A' );
}

/**
 * Record a POST and answer with Kivun_Test_State::$http_response.
 *
 * @param string $url  Where.
 * @param array  $args The request.
 * @return array|WP_Error
 */
function wp_remote_post( string $url, array $args = array() ) {
	Kivun_Test_State::$http[] = array(
		'url'  => $url,
		'args' => $args,
	);
	$answer                   = Kivun_Test_State::$http_response;
	if ( is_callable( $answer ) ) {
		$answer = $answer( $url, $args );
	}
	return null === $answer
		? array(
			'response' => array( 'code' => 200 ),
			'body'     => '{"ok":true,"status":"created","id":1}',
		)
		: $answer;
}

/**
 * The status code of a response.
 *
 * @param array|WP_Error $response The response.
 * @return int|string
 */
function wp_remote_retrieve_response_code( $response ) {
	return is_array( $response ) ? (int) ( $response['response']['code'] ?? 0 ) : '';
}

/**
 * The body of a response.
 *
 * @param array|WP_Error $response The response.
 * @return string
 */
function wp_remote_retrieve_body( $response ): string {
	return is_array( $response ) ? (string) ( $response['body'] ?? '' ) : '';
}

/**
 * Record a one-off event.
 *
 * @param int    $timestamp When.
 * @param string $hook      The action.
 * @param array  $args      Its arguments.
 * @return bool
 */
function wp_schedule_single_event( int $timestamp, string $hook, array $args = array() ): bool {
	Kivun_Test_State::$cron[] = array(
		'time' => $timestamp,
		'hook' => $hook,
		'args' => $args,
	);
	return true;
}

/**
 * When an event with these arguments is next due, or false.
 *
 * @param string $hook The action.
 * @param array  $args Its arguments.
 * @return int|false
 */
function wp_next_scheduled( string $hook, array $args = array() ) {
	foreach ( Kivun_Test_State::$cron as $event ) {
		if ( $event['hook'] === $hook && $event['args'] === $args ) {
			return $event['time'];
		}
	}
	return false;
}

/**
 * Take back a scheduled event.
 *
 * @param int    $timestamp When it was due.
 * @param string $hook      The action.
 * @param array  $args      Its arguments.
 * @return bool
 */
function wp_unschedule_event( int $timestamp, string $hook, array $args = array() ): bool {
	foreach ( Kivun_Test_State::$cron as $i => $event ) {
		if ( $event['time'] === $timestamp && $event['hook'] === $hook && $event['args'] === $args ) {
			unset( Kivun_Test_State::$cron[ $i ] );
			Kivun_Test_State::$cron = array_values( Kivun_Test_State::$cron );
			return true;
		}
	}
	return false;
}

// ── The plugin ────────────────────────────────────────────────────────────────

require_once KIVUN_DIR . 'admin/class-kivun-admin-settings.php';

foreach ( array(
	'class-kivun-coordinators',
	'class-kivun-utm',
	'class-kivun-mailer',
	'class-kivun-phones',
	'class-kivun-forms-router',
	'class-kivun-content-creator',
	'class-kivun-admin',
	'class-kivun-core',
	'class-kivun-custom-forms',
	'class-kivun-privacy-consent',
	'class-kivun-cities',
	'class-kivun-share-image',
	'class-kivun-holland',
	'class-kivun-holland-dashboard',
	'class-kivun-lead-webhook',
) as $kivun_test_class ) {
	require_once KIVUN_DIR . 'includes/' . $kivun_test_class . '.php';
}

require_once KIVUN_DIR . 'shortcodes/class-kivun-shortcodes.php';

/**
 * Just enough of a post for code that is handed one.
 */
// phpcs:ignore Generic.Classes.OpeningBraceSameLine.ContentAfterBrace
class WP_Post {

	/**
	 * The post id.
	 *
	 * @var int
	 */
	public $ID = 0;

	/**
	 * The post type.
	 *
	 * @var string
	 */
	public $post_type = '';

	/**
	 * Build one.
	 *
	 * @param int    $id   The post id.
	 * @param string $type The post type.
	 */
	public function __construct( int $id = 0, string $type = '' ) {
		$this->ID        = $id;
		$this->post_type = $type;
	}
}
