<?php
/**
 * Core bootstrap: loads includes and registers plugin assets.
 *
 * @package Kivun
 */

defined( 'ABSPATH' ) || exit;

/**
 * Bootstraps the plugin by loading includes and registering assets.
 */
class Kivun_Core {

	/**
	 * Initializes all plugin modules and registers core hooks.
	 *
	 * @return void
	 */
	public static function init(): void {
		self::load_includes();

		Kivun_Installer::maybe_upgrade();

		Kivun_Post_Types::init();
		Kivun_Shortcodes::init();
		Kivun_Courses::init();
		Kivun_Workshops::init();
		Kivun_Landing::init();
		Kivun_Jobs::init();
		Kivun_Employer::init();
		Kivun_Turnstile_Login::init();
		Kivun_Admin::init();
		Kivun_Admin_Settings::init();
		Kivun_WooCommerce::init();
		Kivun_Notifications::init();
		Kivun_Export::init();
		Kivun_Cron::init();
		Kivun_Accessibility::init();
		Kivun_Cookies::init();
		Kivun_WhatsApp::init();
		Kivun_Support::init();
		Kivun_CTA::init();
		Kivun_Forms_Router::init();
		Kivun_Lead_Capture::init();
		Kivun_Utm::init();
		Kivun_Campaigns::init();
		Kivun_Publishers::init();
		Kivun_Newspapers::init();
		Kivun_Short_Links::init();
		Kivun_Mercaz::init();
		Kivun_Mercaz_Sync::init();
		Kivun_CRM_Webhook::init();
		Kivun_Lead_Webhook::init();
		Kivun_Phones::init();
		Kivun_Duplicate::init();
		Kivun_Thank_You::init();
		Kivun_Cities::init();
		Kivun_Content_Creator::init();
		Kivun_Unified_Meta::init();
		Kivun_AI_Image::init();
		Kivun_AI_Content::init();
		Kivun_Event_Popup::init();
		Kivun_Share_Image::init();
		Kivun_Holland::init();
		Kivun_Holland_Dashboard::init();

		// Elementor — only when Elementor Pro is active.
		add_action(
			'elementor/loaded',
			function () {
				require_once KIVUN_DIR . 'elementor/class-kivun-elementor.php';
				Kivun_Elementor::init();
			}
		);

		// Register the custom Forms action as early as possible so we never miss
		// the Forms registrar hook. The class file only declares a class (no
		// Elementor symbols are resolved at parse time), so it is safe to load
		// unconditionally; both callbacks bail out when Pro Forms is absent.
		require_once KIVUN_DIR . 'elementor/class-kivun-elementor.php';
		add_action( 'elementor_pro/forms/actions/register', array( 'Kivun_Elementor', 'register_form_actions' ) );
		add_action( 'elementor_pro/init', array( 'Kivun_Elementor', 'register_form_actions_legacy' ), 99 );

		// Management screens must never be served from a page cache — see
		// prevent_caching() for why this is not optional.
		add_action( 'template_redirect', array( __CLASS__, 'prevent_caching' ), 0 );

		// A fresh nonce for a page that was served from a cache — see
		// ajax_fresh_nonce(). Open to visitors, who are who fill the forms in.
		add_action( 'wp_ajax_kivun_fresh_nonce', array( __CLASS__, 'ajax_fresh_nonce' ) );
		add_action( 'wp_ajax_nopriv_kivun_fresh_nonce', array( __CLASS__, 'ajax_fresh_nonce' ) );

		add_filter( 'show_admin_bar', array( __CLASS__, 'admin_bar_for_admins_only' ) );

		add_filter( 'body_class', array( __CLASS__, 'body_classes' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue_frontend' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_admin' ) );
		add_action( 'plugins_loaded', array( __CLASS__, 'load_textdomain' ) );
		add_filter( 'do_shortcode_tag', array( __CLASS__, 'maybe_enqueue_for_shortcode' ), 10, 2 );
	}

	/**
	 * Loads all plugin include and module files.
	 *
	 * @return void
	 */
	private static function load_includes(): void {
		$dir = KIVUN_DIR . 'includes/';
		foreach ( array(
			'functions',
			'class-kivun-post-types',
			'class-kivun-courses',
			'class-kivun-jobs',
			'class-kivun-employer',
			'class-kivun-turnstile-login',
			'class-kivun-workshops',
			'class-kivun-landing',
			'class-kivun-mailer',
			'class-kivun-woocommerce',
			'class-kivun-notifications',
			'class-kivun-export',
			'class-kivun-cron',
			'class-kivun-admin',
			'class-kivun-accessibility',
			'class-kivun-cookies',
			'class-kivun-whatsapp',
			'class-kivun-support',
			'class-kivun-cta',
			'class-kivun-forms-router',
			'class-kivun-coordinators',
			'class-kivun-form-details',
			'class-kivun-custom-forms',
			'class-kivun-privacy-consent',
			'class-kivun-cities',
			'class-kivun-share-image',
			'class-kivun-lead-capture',
			'class-kivun-utm',
			'class-kivun-campaigns',
			'class-kivun-publishers',
			'class-kivun-newspapers',
			'class-kivun-short-links',
			'class-kivun-mercaz',
			'class-kivun-mercaz-sync',
			'class-kivun-crm-webhook',
			'class-kivun-lead-webhook',
			'class-kivun-phones',
			'class-kivun-duplicate',
			'class-kivun-thank-you',
			'class-kivun-content-creator',
			'class-kivun-unified-meta',
			'class-kivun-ai-image',
			'class-kivun-ai-content',
			'class-kivun-event-popup',
			'class-kivun-holland',
			'class-kivun-holland-dashboard',
		) as $file ) {
			require_once $dir . $file . '.php';
		}
		require_once KIVUN_DIR . 'admin/class-kivun-admin-settings.php';
		require_once KIVUN_DIR . 'shortcodes/class-kivun-shortcodes.php';
	}

	/**
	 * The shortcodes that render a live management screen.
	 *
	 * @return array<int,string>
	 */
	private static function management_shortcodes(): array {
		return array(
			'kivun_content_creator',
			'kivun_employer_dashboard',
			'kivun_my_applications',
			// Not a management screen, but cached it fails the same way: the
			// nonce baked into the page goes stale, and every login is then
			// refused as an expired session.
			'kivun_holland',
			'kivun_holland_dashboard',
		);
	}

	/**
	 * Keep the management screens out of every page cache.
	 *
	 * These pages show live data and carry a nonce. Cached, they fail twice
	 * over: the tables show whatever was true when the copy was taken — a lead
	 * submitted minutes ago is simply absent — and the nonce baked into the
	 * HTML was minted for whoever the page was cached for, so every action
	 * posted from it is rejected and reads as a random error.
	 *
	 * Being logged in is not protection: plenty of setups cache for logged-in
	 * users, and server-level caches (Varnish, FastCGI, a host's own layer)
	 * never see WordPress at all.
	 *
	 * @return void
	 */
	public static function prevent_caching(): void {
		if ( is_admin() || ! is_singular() ) {
			return;
		}

		$post = get_post();
		if ( ! $post instanceof \WP_Post ) {
			return;
		}

		// The builder's data as well as the content. A page built in Elementor
		// keeps its shortcode in `_elementor_data`, so looking only at
		// post_content found nothing on exactly the pages this site uses — the
		// screen was then cached, and a job posted a minute ago was missing
		// from a copy taken before it existed.
		$haystack = (string) $post->post_content . (string) get_post_meta( $post->ID, '_elementor_data', true );

		$found = false;
		foreach ( self::management_shortcodes() as $tag ) {
			if ( has_shortcode( $haystack, $tag ) ) {
				$found = true;
				break;
			}
		}

		/**
		 * Filter whether the current page is a management screen.
		 *
		 * Page builders keep their content outside post_content, so a site
		 * whose console lives in an Elementor template can say so here.
		 *
		 * @param bool     $found Whether a management shortcode was found.
		 * @param \WP_Post $post  The current post.
		 */
		$found = (bool) apply_filters( 'kivun_is_management_page', $found, $post );

		if ( ! $found ) {
			return;
		}

		self::no_cache();
	}

	/**
	 * A nonce minted now, for a form on a page that was served from a cache.
	 *
	 * The public pages with a form on them — landing pages, courses, events,
	 * jobs — are cached, and rightly: they are what campaigns send people to.
	 * But the nonce the form posts is written into the page when the copy is
	 * made, and a WordPress nonce lives 24 hours at most. LiteSpeed keeps its
	 * copy for days, so a day after a purge every visitor was handed a
	 * nonce already dead, and every enquiry was refused with "פג תוקף
	 * החיבור". Seen on the live site: a landing page cached 56 hours earlier.
	 *
	 * The script asks here when a submission comes back refused for its
	 * nonce, and sends it again once with this one. Nothing was saved the
	 * first time — the nonce is the first thing every handler checks — so the
	 * second send is the only one. A visitor's nonce is the same for every
	 * visitor and is in every page already; a signed-in user's is readable
	 * only by their own pages. Handing one out gives nobody anything new.
	 *
	 * @return void
	 */
	public static function ajax_fresh_nonce(): void {
		self::no_cache();
		wp_send_json_success( array( 'nonce' => wp_create_nonce( 'kivun_nonce' ) ) );
	}

	/**
	 * Tell every cache in the stack to skip this response.
	 *
	 * Also called when a management shortcode actually renders: page builders
	 * keep their content out of post_content, so the check on template_redirect
	 * cannot always see the shortcode coming. Most caching plugins buffer the
	 * page and re-check the constant before storing it, so setting it late
	 * still works — the headers are the part that needs to be early.
	 *
	 * @return void
	 */
	public static function no_cache(): void {
		// The constant the major caching plugins agree on.
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
		if ( ! defined( 'DONOTCACHEOBJECT' ) ) {
			define( 'DONOTCACHEOBJECT', true );
		}
		if ( ! defined( 'DONOTCACHEDB' ) ) {
			define( 'DONOTCACHEDB', true );
		}

		// LiteSpeed and WP Rocket listen for their own signals rather than the
		// constant alone.
		do_action( 'litespeed_control_set_nocache', 'Kivun management screen' );
		add_filter( 'rocket_cache_reject_uri', array( __CLASS__, 'reject_current_uri' ) );

		// And the HTTP layer, for the caches that never load WordPress.
		if ( ! headers_sent() ) {
			nocache_headers();
			header( 'Cache-Control: no-cache, no-store, must-revalidate, max-age=0' );
		}
	}

	/**
	 * Add the current URL to WP Rocket's never-cache list.
	 *
	 * @param array<int,string> $uris Existing rejected URIs.
	 * @return array<int,string>
	 */
	public static function reject_current_uri( $uris ): array {
		$uris   = is_array( $uris ) ? $uris : array();
		$path   = wp_parse_url( home_url( add_query_arg( array() ) ), PHP_URL_PATH );
		$uris[] = is_string( $path ) ? $path : '';

		return array_values( array_filter( $uris ) );
	}

	/**
	 * Keep WordPress's toolbar for administrators, and hide it from everyone
	 * else.
	 *
	 * The black bar across the top is WordPress's own furniture: it says
	 * "WordPress", it links into wp-admin, and most of what it offers is
	 * refused to the roles this plugin adds. A publisher, a leads reader, an
	 * agency and an employer all work from a screen of their own, and a strip
	 * of somebody else's navigation above it is at best noise and at worst an
	 * invitation to a page that will turn them away.
	 *
	 * An administrator keeps whatever they chose for themselves in their
	 * profile, which is what $show already carries.
	 *
	 * Worth knowing: the toolbar is also where WordPress puts the log-out
	 * link. Every screen this plugin hands a non-administrator carries its
	 * own — the console and the employer dashboard both do — so nobody who
	 * works here loses the way out. Somebody logged in with no role to speak
	 * of, reading an ordinary page, no longer has one.
	 *
	 * @param bool $show Whether WordPress intends to show it.
	 * @return bool
	 */
	public static function admin_bar_for_admins_only( $show ): bool {
		if ( current_user_can( 'manage_options' ) ) {
			return (bool) $show;
		}

		/**
		 * Whether a non-administrator sees WordPress's toolbar after all.
		 *
		 * The escape hatch for a site that wants it back for somebody,
		 * without editing the plugin.
		 *
		 * @param bool $show Whether to show it. Default false.
		 */
		return (bool) apply_filters( 'kivun_show_admin_bar', false );
	}

	/**
	 * Add state classes to the <body> on a single event, so an Elementor (or
	 * theme) template can show/hide the registration form via CSS:
	 *  - kivun-event-open / kivun-event-closed
	 *  - kivun-event-mode-form / kivun-event-mode-external
	 *
	 * @param array $classes Existing body classes.
	 * @return array
	 */
	public static function body_classes( $classes ): array {
		if ( is_singular( 'kivun_event' ) ) {
			$id        = (int) get_queried_object_id();
			$classes[] = kivun_event_registration_open( $id ) ? 'kivun-event-open' : 'kivun-event-closed';
			$classes[] = 'kivun-event-mode-' . kivun_event_mode( $id );
		}

		return $classes;
	}

	/**
	 * Enqueues and localizes front-end styles and scripts.
	 *
	 * @return void
	 */
	public static function enqueue_frontend(): void {
		// Always register + localize so the assets are available the moment a
		// Kivun shortcode renders (see maybe_enqueue_for_shortcode), then
		// enqueue eagerly on the obvious contexts (CPT singular/archive/tax).
		wp_register_style(
			'kivun-frontend',
			KIVUN_URL . 'assets/css/' . self::asset( 'frontend', 'css' ),
			array(),
			KIVUN_VERSION
		);

		wp_register_script(
			'kivun-frontend',
			KIVUN_URL . 'assets/js/' . self::asset( 'frontend', 'js' ),
			array(),
			KIVUN_VERSION,
			true
		);
		wp_script_add_data( 'kivun-frontend', 'defer', true );

		// The searchable filter dropdowns. Their own pair rather than part of
		// the bundle above, because the same control is wanted in wp-admin,
		// which loads none of this. Registered as a dependency so the two
		// always arrive together and in order.
		wp_register_style(
			'kivun-picker',
			KIVUN_URL . 'assets/css/' . self::asset( 'picker', 'css' ),
			array(),
			KIVUN_VERSION
		);
		wp_register_script(
			'kivun-picker',
			KIVUN_URL . 'assets/js/' . self::asset( 'picker', 'js' ),
			array(),
			KIVUN_VERSION,
			true
		);
		wp_script_add_data( 'kivun-picker', 'defer', true );

		// The Holland questionnaire's own pair. Registered here with the rest
		// so the list below can see it; enqueued only on the page that has
		// the shortcode (Kivun_Holland::enqueue()).
		wp_register_style(
			'kivun-holland',
			KIVUN_URL . 'assets/css/' . self::asset( 'holland', 'css' ),
			array(),
			KIVUN_VERSION
		);
		wp_register_script(
			'kivun-holland',
			KIVUN_URL . 'assets/js/' . self::asset( 'holland', 'js' ),
			array( 'kivun-frontend' ),
			KIVUN_VERSION,
			true
		);
		wp_script_add_data( 'kivun-holland', 'defer', true );

		/*
		 * Keep the stylesheet out of "unused CSS" optimisers.
		 *
		 * They build one file per page by scanning that page's HTML and
		 * discarding every rule they cannot find a match for. Half of this
		 * plugin's markup does not exist at that moment: the application form
		 * lives in a popup, the success dialog is created after a submission,
		 * and rows appear as filters are used. Those rules get thrown away and
		 * the form arrives unstyled — which is what a scan of the live page
		 * showed, with .kivun-apply-form, .kivun-apply-opt and .kivun-apply-done
		 * all missing from the generated file.
		 *
		 * data-no-optimize is the convention LiteSpeed and Autoptimize both
		 * read. An optimiser that does not know it simply ignores the
		 * attribute, so this costs nothing where it is not needed.
		 *
		 * Every stylesheet of ours that a page may need is listed, not just
		 * the main one. The picker is the clearest case there is: its markup
		 * is built by script after the page loads, so a scan of the HTML
		 * finds not one of its classes and an optimiser drops the file
		 * whole — leaving a bare text input beside a native select.
		 */
		$kivun_unoptimised = array( 'kivun-frontend', 'kivun-picker', 'kivun-holland' );

		add_filter(
			'style_loader_tag',
			static function ( $tag, $handle ) use ( $kivun_unoptimised ) {
				if ( ! in_array( $handle, $kivun_unoptimised, true ) ) {
					return $tag;
				}
				return str_replace( '<link ', '<link data-no-optimize="1" data-no-defer="1" ', $tag );
			},
			10,
			2
		);

		wp_register_script(
			'kivun-voice',
			KIVUN_URL . 'assets/js/' . self::asset( 'voice', 'js' ),
			array(),
			KIVUN_VERSION,
			true
		);
		wp_script_add_data( 'kivun-voice', 'defer', true );

		wp_localize_script(
			'kivun-frontend',
			'kivun',
			array(
				'ajax_url' => admin_url( 'admin-ajax.php' ),
				'nonce'    => wp_create_nonce( 'kivun_nonce' ),
				'i18n'     => array(
					'sending'                       => __( 'שולח...', 'kivun' ),
					'confirm_delete'                => __( 'האם למחוק משרה זו?', 'kivun' ),
					'error_generic'                 => __( 'אירעה שגיאה, נסה שוב.', 'kivun' ),
					'city_unknown'                  => __( 'היישוב הזה לא קיים ברשימה של מרכז כיוון — המשרה תישלח בלי יישוב ולא תימצא שם בחיפוש לפי מרחק.', 'kivun' ),
					'city_did_you_mean'             => __( 'אולי התכוונתם ל:', 'kivun' ),
					'session_expired'               => __( 'פג תוקף החיבור. רעננו את הדף ונסו שוב.', 'kivun' ),
					'bad_response'                  => __( 'התקבלה תשובה לא תקינה מהשרת. ייתכן שתוסף אחר מפריע.', 'kivun' ),
					/* translators: %d: HTTP status code. */
					'server_error'                  => __( 'השרת החזיר שגיאה (%d). נסו שוב, ואם זה חוזר פנו לתמיכה.', 'kivun' ),
					'saved'                         => __( '✓ נשמר', 'kivun' ),
					'save_error'                    => __( 'שגיאה', 'kivun' ),
					'confirm_send_login'            => __( 'לשלוח למפרסם מייל עם קישור להגדרת סיסמה?', 'kivun' ),
					'confirm_disable_employer'      => __( 'להשבית את המפרסם? הוא לא יוכל להתחבר ולא יופיע ברשימת הפרסום. המשרות וההגשות שלו יישמרו.', 'kivun' ),
					'renew_prompt'                  => __( 'תאריך סגירה חדש למשרה (YYYY-MM-DD):', 'kivun' ),
					'confirm_delete_campaign'       => __( 'למחוק את הקמפיין וכל הקישורים שתחתיו? הפניות שהגיעו דרכם יישמרו.', 'kivun' ),
					'confirm_delete_link'           => __( 'למחוק את הקישור? הפניות שהגיעו דרכו יישמרו.', 'kivun' ),
					'confirm_delete_publisher'      => __( 'להסיר את המפרסם מהרשימה? הקישורים שלו בקמפיינים שכבר נוצרו יישארו ויעבדו.', 'kivun' ),
					'confirm_delete_newspaper'      => __( 'להסיר את העיתון מהרשימה? מספרים שכבר שויכו לו בקמפיינים יישארו.', 'kivun' ),
					'confirm_replace_whatsapp'      => __( 'כבר יש הודעה בתיבה. ליצור אותה מחדש ולהחליף את מה שכתוב?', 'kivun' ),
					'confirm_new_campaign_whatsapp' => __( 'ליצור הודעה חדשה? אחרי השמירה היא תחליף את ההודעה אצל כל המפרסמים בקמפיין, כל אחד עם הקישור שלו.', 'kivun' ),
					'wa_from_fields'                => __( 'נוצר מהשדות (ללא AI)', 'kivun' ),
					'confirm_delete_phone'          => __( 'להסיר את המספר ואת כל השיוכים שלו? השיחות שנרשמו יישמרו.', 'kivun' ),
					'confirm_delete_assignment'     => __( 'למחוק את השיוך? השיחות שנרשמו בתקופה יישארו ללא שיוך לקמפיין.', 'kivun' ),
					'confirm_remove_viewer'         => __( 'להסיר את הגישה ללידים? חשבון המשתמש יישאר.', 'kivun' ),
				),
			)
		);

		if ( self::needs_frontend_assets() ) {
			self::enqueue_frontend_assets();
		}
	}

	/**
	 * Enqueue the (already registered) front-end style and script. Safe to
	 * call multiple times and late (e.g. while a shortcode renders).
	 *
	 * @return void
	 */
	public static function enqueue_frontend_assets(): void {
		wp_enqueue_style( 'kivun-frontend' );
		wp_enqueue_script( 'kivun-frontend' );
		wp_enqueue_style( 'kivun-picker' );
		wp_enqueue_script( 'kivun-picker' );
	}


	/**
	 * Ensure the front-end assets load whenever a Kivun shortcode actually
	 * renders — including inside Elementor's Shortcode widget, page-builder
	 * blocks, or widgets that bypass post_content detection.
	 *
	 * @param string $output The shortcode output.
	 * @param string $tag    The shortcode tag being processed.
	 * @return string The unmodified shortcode output.
	 */
	public static function maybe_enqueue_for_shortcode( $output, $tag ) {
		if ( is_string( $tag ) && 0 === strpos( $tag, 'kivun_' ) ) {
			self::enqueue_frontend_assets();
		}
		return $output;
	}

	/**
	 * Decide whether the current request actually renders Kivun output, so
	 * front-end CSS/JS load only where needed instead of site-wide.
	 *
	 * @return bool
	 */
	private static function needs_frontend_assets(): bool {
		$cpts       = array( 'kivun_job', 'kivun_course', 'kivun_workshop', 'kivun_session', 'kivun_event' );
		$taxonomies = array(
			'kivun_job_scope',
			'kivun_job_region',
			'kivun_job_field',
			'kivun_course_cat',
			'kivun_workshop_cat',
		);
		$needs      = is_singular( $cpts ) || is_post_type_archive( $cpts ) || is_tax( $taxonomies );

		if ( ! $needs ) {
			$post = get_post();
			if ( $post instanceof WP_Post ) {
				$shortcodes = array(
					'kivun_courses',
					'kivun_course_single',
					'kivun_course_register',
					'kivun_course_interest',
					'kivun_lead_form',
					'kivun_workshops',
					'kivun_workshop_single',
					'kivun_jobs',
					'kivun_apply',
					'kivun_spots_left',
					'kivun_my_applications',
					'kivun_employer_register',
					'kivun_employer_dashboard',
					'kivun_holland',
					'kivun_holland_dashboard',
				);

				// Elementor keeps page content (including Shortcode widgets) in
				// post meta rather than post_content, so scan both sources.
				$elementor = get_post_meta( $post->ID, '_elementor_data', true );
				$elementor = is_string( $elementor ) ? $elementor : '';

				foreach ( $shortcodes as $shortcode ) {
					if ( has_shortcode( $post->post_content, $shortcode )
						|| ( '' !== $elementor && false !== strpos( $elementor, '[' . $shortcode ) ) ) {
						$needs = true;
						break;
					}
				}
			}
		}

		/**
		 * Allow themes/page-builders that render Kivun output without a
		 * shortcode or CPT context to force-load the front-end assets.
		 *
		 * @param bool $needs Whether the assets are required on this request.
		 */
		return (bool) apply_filters( 'kivun_load_frontend_assets', $needs );
	}

	/**
	 * Return the minified asset file name when available (and not debugging),
	 * otherwise the original. Keeps a single source of truth for the file name.
	 *
	 * @param string $name Base file name without extension (e.g. 'frontend').
	 * @param string $ext  Extension, 'css' or 'js'.
	 * @return string File name to load (e.g. 'frontend.min.js').
	 */
	public static function asset( string $name, string $ext ): string {
		$debug = ( defined( 'SCRIPT_DEBUG' ) && SCRIPT_DEBUG );
		$dir   = ( 'css' === $ext ) ? 'assets/css/' : 'assets/js/';
		$min   = $name . '.min.' . $ext;

		if ( ! $debug && file_exists( KIVUN_DIR . $dir . $min ) ) {
			return $min;
		}

		return $name . '.' . $ext;
	}

	/**
	 * Enqueues admin styles and scripts on Kivun post-type edit screens.
	 *
	 * @param string $hook The current admin page hook suffix.
	 * @return void
	 */
	public static function enqueue_admin( string $hook ): void {
		if ( ! in_array( $hook, array( 'post.php', 'post-new.php' ), true ) ) {
			return;
		}
		$screen      = get_current_screen();
		$kivun_types = array( 'kivun_course', 'kivun_workshop', 'kivun_job', 'kivun_event' );
		if ( ! $screen || ! in_array( $screen->post_type, $kivun_types, true ) ) {
			return;
		}

		// The event editor has a media-library image picker for the popup image.
		if ( 'kivun_event' === $screen->post_type ) {
			wp_enqueue_media();
		}

		wp_enqueue_style( 'kivun-admin', KIVUN_URL . 'assets/css/' . self::asset( 'admin', 'css' ), array(), KIVUN_VERSION );

		wp_enqueue_script(
			'kivun-voice',
			KIVUN_URL . 'assets/js/' . self::asset( 'voice', 'js' ),
			array(),
			KIVUN_VERSION,
			true
		);

		wp_enqueue_script(
			'kivun-admin-crm',
			KIVUN_URL . 'assets/js/' . self::asset( 'admin-crm', 'js' ),
			array(),
			KIVUN_VERSION,
			true
		);
		wp_localize_script(
			'kivun-admin-crm',
			'kivunCrm',
			array(
				'ajax_url' => admin_url( 'admin-ajax.php' ),
				'nonce'    => wp_create_nonce( 'kivun_admin_nonce' ),
			)
		);
	}

	/**
	 * Loads the plugin text domain for translations.
	 *
	 * @return void
	 */
	public static function load_textdomain(): void {
		load_plugin_textdomain( 'kivun', false, dirname( plugin_basename( KIVUN_FILE ) ) . '/languages' );
	}
}
