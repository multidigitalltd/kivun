<?php
/**
 * Admin settings page for the Kivun Center plugin.
 *
 * @package Kivun
 */

defined( 'ABSPATH' ) || exit;

/**
 * Handles the Kivun Center admin settings screen and option storage.
 */
class Kivun_Admin_Settings {

	/**
	 * Option key used to store the plugin settings.
	 *
	 * @var string
	 */
	private static string $option_key = 'kivun_settings';

	/**
	 * Snapshot of the full admin menu (slug => label), taken before any items
	 * are hidden, so the settings screen can still list everything to toggle.
	 *
	 * @var array<string,string>
	 */
	private static array $menu_snapshot = array();

	/**
	 * Register the admin hooks for the settings screen.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_action( 'admin_menu', array( __CLASS__, 'add_menu' ) );
		add_action( 'admin_post_kivun_save_settings', array( __CLASS__, 'save' ) );
		add_action( 'admin_post_kivun_test_router_email', array( __CLASS__, 'send_test_email' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );

		// Hide the admin menu items the operator chose to hide (runs last so all
		// Kivun menus are already registered).
		add_action( 'admin_menu', array( __CLASS__, 'hide_menus' ), 999999 );

		// And again once nothing can be added any more. A plugin that
		// registers its menu after admin_menu — or puts it back afterwards,
		// which the big page builders do — slipped through the pass above
		// and went on showing in a list the operator had already unticked.
		// The menu is printed after this hook, so this is the last moment
		// the removal still counts.
		add_action( 'adminmenu', array( __CLASS__, 'hide_menus_again' ) );

		// Always keep a Settings link on the Plugins page — a safety net in case
		// the Settings menu itself was hidden.
		add_filter( 'plugin_action_links_' . plugin_basename( KIVUN_FILE ), array( __CLASS__, 'action_links' ) );
	}

	// ── Menu ──────────────────────────────────────────────────────────────────

	/**
	 * Add the top-level admin menu page.
	 *
	 * @return void
	 */
	public static function add_menu(): void {
		add_menu_page(
			__( 'Kivun Center', 'kivun' ),
			__( 'Kivun Center', 'kivun' ),
			'manage_options',
			'kivun-settings',
			array( __CLASS__, 'render_page' ),
			'dashicons-businessman',
			4
		);
	}

	// ── Enqueue Select2 for WC product picker (metabox) ───────────────────────

	/**
	 * Enqueue admin assets for the settings page and course metabox.
	 *
	 * @param string $hook The current admin page hook suffix.
	 * @return void
	 */
	public static function enqueue( string $hook ): void {
		// Settings page.
		if ( 'toplevel_page_kivun-settings' === $hook ) {
			wp_enqueue_style( 'kivun-admin', KIVUN_URL . 'assets/css/admin.css', array(), KIVUN_VERSION );
		}

		// Course metabox — Select2 product picker.
		if ( in_array( $hook, array( 'post.php', 'post-new.php' ), true ) ) {
			$screen = get_current_screen();
			if ( $screen && 'kivun_course' === $screen->post_type && class_exists( 'WooCommerce' ) ) {
				wp_enqueue_script( 'select2' );
				wp_enqueue_style( 'select2' );
				wp_enqueue_script(
					'kivun-admin-course',
					KIVUN_URL . 'assets/js/admin-course.js',
					array( 'jquery', 'select2' ),
					KIVUN_VERSION,
					true
				);
				wp_localize_script(
					'kivun-admin-course',
					'kivunAdmin',
					array(
						'ajax_url'           => admin_url( 'admin-ajax.php' ),
						'nonce'              => wp_create_nonce( 'kivun_admin_nonce' ),
						'search_placeholder' => __( 'חפש מוצר...', 'kivun' ),
					)
				);
			}
		}
	}

	// ── Admin menu visibility ──────────────────────────────────────────────────

	/**
	 * Read the current global $menu into a slug => label map (separators skipped,
	 * count bubbles stripped from labels).
	 *
	 * @return array<string,string>
	 */
	private static function read_menu(): array {
		global $menu;
		$items = array();
		if ( ! is_array( $menu ) ) {
			return $items;
		}
		foreach ( $menu as $item ) {
			if ( ! is_array( $item ) || empty( $item[0] ) ) {
				continue;
			}
			$slug = isset( $item[2] ) ? (string) $item[2] : '';
			if ( '' === $slug || 0 === strpos( $slug, 'separator' ) ) {
				continue;
			}
			$label = trim( wp_strip_all_tags( (string) $item[0] ) );
			// Drop a trailing update/comment count number for a cleaner label.
			$label          = trim( (string) preg_replace( '/\s*\d+\s*$/', '', $label ) );
			$items[ $slug ] = '' !== $label ? $label : $slug;
		}
		return $items;
	}

	/**
	 * Every top-level admin menu (core + plugins) for the settings checklist —
	 * from the snapshot taken before hiding, so hidden items still appear here.
	 *
	 * @return array<string,string>
	 */
	public static function all_admin_menus(): array {
		return self::$menu_snapshot ? self::$menu_snapshot : self::read_menu();
	}

	/**
	 * The checklist rows, with a distinguishing mark where a name is not enough.
	 *
	 * Some plugins register two top-level menus under one name — Elementor puts
	 * up both "Elementor" and its app under the same word. Two identical rows
	 * are a coin toss: unticking one and watching the menu stay put reads as
	 * the setting being broken, which is exactly what happened here.
	 *
	 * So where a name is shared, each row also carries the menu's own
	 * identifier, which is what the removal actually works on.
	 *
	 * @param array<string,string>|null $menus Slug => label; the live menus when null.
	 * @return array<int,array{slug:string,label:string,hint:string}>
	 */
	public static function menu_choices( ?array $menus = null ): array {
		$menus  = null === $menus ? self::all_admin_menus() : $menus;
		$counts = array_count_values( array_map( 'strval', array_values( $menus ) ) );

		$rows = array();
		foreach ( $menus as $slug => $label ) {
			$slug   = (string) $slug;
			$label  = (string) $label;
			$rows[] = array(
				'slug'  => $slug,
				'label' => $label,
				// A label equal to its own slug is already as distinct as it gets.
				'hint'  => ( ( $counts[ $label ] ?? 0 ) > 1 && $label !== $slug ) ? $slug : '',
			);
		}
		return $rows;
	}

	/**
	 * Remove every admin menu the operator chose to hide (core, plugins, or this
	 * plugin's own). Runs late so all menus are registered first.
	 *
	 * The full menu is snapshotted first so the settings checklist can still show
	 * every item. Hidden pages stay reachable by direct URL (and Kivun settings
	 * via the Plugins page) — this only cleans up the visible menu.
	 *
	 * @return void
	 */
	public static function hide_menus(): void {
		self::$menu_snapshot = self::read_menu();

		$hidden = self::get( 'admin_menu_hidden', array() );
		if ( ! is_array( $hidden ) || ! $hidden ) {
			return;
		}
		foreach ( $hidden as $slug ) {
			remove_menu_page( (string) $slug );
		}
	}

	/**
	 * Take the hidden items out again, immediately before the menu is drawn.
	 *
	 * Removal only reaches what is registered at the time it runs. This
	 * is the same removal at the last possible moment, so an item added or
	 * restored after admin_menu does not survive to the screen.
	 *
	 * The snapshot is deliberately not retaken here: it is what fills the
	 * settings checklist, and an item hidden by the earlier pass is already
	 * gone from the menu by now — retaking it would drop that item from the
	 * list and leave no way to turn it back on.
	 *
	 * @return void
	 */
	public static function hide_menus_again(): void {
		$hidden = self::get( 'admin_menu_hidden', array() );
		if ( ! is_array( $hidden ) || ! $hidden ) {
			return;
		}

		foreach ( $hidden as $slug ) {
			remove_menu_page( (string) $slug );
		}
	}

	/**
	 * Add a "Settings" link to the plugin's row on the Plugins page.
	 *
	 * @param array $links Existing action links.
	 * @return array
	 */
	public static function action_links( $links ): array {
		$settings = '<a href="' . esc_url( admin_url( 'admin.php?page=kivun-settings' ) ) . '">' . esc_html__( 'הגדרות', 'kivun' ) . '</a>';
		array_unshift( $links, $settings );
		return $links;
	}

	// ── Save ──────────────────────────────────────────────────────────────────

	/**
	 * Persist the submitted settings form.
	 *
	 * @return void
	 */
	public static function save(): void {
		check_admin_referer( 'kivun_settings_save' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Unauthorized' );
		}

		// Menu visibility. Hidden = items shown in the form but unticked, PLUS any
		// previously-hidden menu not currently present (e.g. a deactivated plugin),
		// so its state is preserved.
		$menu_all    = isset( $_POST['menu_all'] ) ? array_map( 'sanitize_text_field', (array) wp_unslash( $_POST['menu_all'] ) ) : array();
		$menu_shown  = isset( $_POST['menu_show'] ) ? array_map( 'sanitize_text_field', (array) wp_unslash( $_POST['menu_show'] ) ) : array();
		$menu_prev   = (array) self::get( 'admin_menu_hidden', array() );
		$menu_hidden = array_values(
			array_unique(
				array_merge(
					array_diff( $menu_all, $menu_shown ),
					array_diff( $menu_prev, $menu_all )
				)
			)
		);

		update_option(
			self::$option_key,
			array(
				'admin_menu_hidden'          => $menu_hidden,
				'admin_email'                => sanitize_email( wp_unslash( $_POST['admin_email'] ?? '' ) ),
				'jobs_per_page'              => absint( $_POST['jobs_per_page'] ?? 10 ),
				'cookie_banner_enabled'      => ! empty( $_POST['cookie_banner_enabled'] ),
				'cookie_policy_url'          => esc_url_raw( wp_unslash( $_POST['cookie_policy_url'] ?? '' ) ),
				'privacy_consent_enabled'    => ! empty( $_POST['privacy_consent_enabled'] ),
				'privacy_url'                => esc_url_raw( wp_unslash( $_POST['privacy_url'] ?? '' ) ),
				'terms_url'                  => esc_url_raw( wp_unslash( $_POST['terms_url'] ?? '' ) ),
				'allow_cv_upload'            => ! empty( $_POST['allow_cv_upload'] ),
				'cv_max_size_mb'             => absint( $_POST['cv_max_size_mb'] ?? 5 ),
				'webhook_url'                => esc_url_raw( wp_unslash( $_POST['webhook_url'] ?? '' ) ),
				'forms_router_email'         => sanitize_email( wp_unslash( $_POST['forms_router_email'] ?? '' ) ),
				'forms_router_webhook'       => esc_url_raw( wp_unslash( $_POST['forms_router_webhook'] ?? '' ) ),
				'lead_webhook_url'           => trim( esc_url_raw( wp_unslash( $_POST['lead_webhook_url'] ?? '' ), array( 'https', 'http' ) ) ),
				'lead_webhook_source'        => sanitize_text_field( wp_unslash( $_POST['lead_webhook_source'] ?? '' ) ),
				'coordinators_male'          => sanitize_textarea_field( wp_unslash( $_POST['coordinators_male'] ?? '' ) ),
				'coordinators_female'        => sanitize_textarea_field( wp_unslash( $_POST['coordinators_female'] ?? '' ) ),
				'coordinators_forms'         => sanitize_textarea_field( wp_unslash( $_POST['coordinators_forms'] ?? '' ) ),
				'applications_archive_email' => sanitize_email( wp_unslash( $_POST['applications_archive_email'] ?? '' ) ),
				'holland_notify_email'       => implode( ', ', Kivun_Holland::email_list( sanitize_textarea_field( wp_unslash( $_POST['holland_notify_email'] ?? '' ) ) ) ),
				'whatsapp_enabled'           => ! empty( $_POST['whatsapp_enabled'] ),
				'whatsapp_number'            => sanitize_text_field( wp_unslash( $_POST['whatsapp_number'] ?? '' ) ),
				'whatsapp_message'           => sanitize_text_field( wp_unslash( $_POST['whatsapp_message'] ?? '' ) ),
				'openai_api_key'             => sanitize_text_field( wp_unslash( $_POST['openai_api_key'] ?? '' ) ),
				'mercaz_user'                => sanitize_text_field( wp_unslash( $_POST['mercaz_user'] ?? '' ) ),
				'mercaz_pass'                => sanitize_text_field( wp_unslash( $_POST['mercaz_pass'] ?? '' ) ),
				'mercaz_auto'                => ! empty( $_POST['mercaz_auto'] ),
				'crm_webhook_url'            => esc_url_raw( wp_unslash( $_POST['crm_webhook_url'] ?? '' ) ),
				'crm_webhook_secret'         => sanitize_text_field( wp_unslash( $_POST['crm_webhook_secret'] ?? '' ) ),
				'crm_webhook_headers'        => sanitize_textarea_field( wp_unslash( $_POST['crm_webhook_headers'] ?? '' ) ),
				'crm_webhook_updates'        => ! empty( $_POST['crm_webhook_updates'] ),
				'ai_image_model'             => sanitize_text_field( wp_unslash( $_POST['ai_image_model'] ?? Kivun_AI_Image::MODELS[0] ) ),
				'ai_image_quality'           => sanitize_key( wp_unslash( $_POST['ai_image_quality'] ?? 'medium' ) ),
				'ai_image_width'             => absint( $_POST['ai_image_width'] ?? Kivun_AI_Image::DEFAULT_WIDTH ),
				'ai_image_height'            => absint( $_POST['ai_image_height'] ?? Kivun_AI_Image::DEFAULT_HEIGHT ),
				'turnstile_site_key'         => sanitize_text_field( wp_unslash( $_POST['turnstile_site_key'] ?? '' ) ),
				'turnstile_secret_key'       => sanitize_text_field( wp_unslash( $_POST['turnstile_secret_key'] ?? '' ) ),
				'thankyou_page_id'           => absint( $_POST['thankyou_page_id'] ?? 0 ),
				'thankyou_elementor'         => ! empty( $_POST['thankyou_elementor'] ),
				'thankyou_title'             => sanitize_text_field( wp_unslash( $_POST['thankyou_title'] ?? '' ) ),
				'thankyou_message'           => sanitize_textarea_field( wp_unslash( $_POST['thankyou_message'] ?? '' ) ),
				'thankyou_popup'             => ! empty( $_POST['thankyou_popup'] ),
				'thankyou_btn_label'         => sanitize_text_field( wp_unslash( $_POST['thankyou_btn_label'] ?? '' ) ),
				'thankyou_btn_url'           => esc_url_raw( wp_unslash( $_POST['thankyou_btn_url'] ?? '' ) ),
			)
		);

		// phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- Internal admin URL redirect.
		wp_redirect( admin_url( 'admin.php?page=kivun-settings&saved=1' ) );
		exit;
	}

	/**
	 * Send a test email to the central forms-router address, to verify that
	 * wp_mail delivers and the address is correct — independent of Elementor.
	 *
	 * @return void
	 */
	public static function send_test_email(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Unauthorized' );
		}
		check_admin_referer( 'kivun_test_router_email' );

		$to     = (string) self::get( 'forms_router_email', '' );
		$result = 'empty';

		if ( '' !== trim( $to ) && is_email( $to ) ) {
			$sent = wp_mail(
				$to,
				sprintf( '[%s] מייל בדיקה — ניתוב טפסים', get_bloginfo( 'name' ) ),
				sprintf(
					'<p>%s</p>',
					sprintf(
						/* translators: %s: destination email address. */
						esc_html__( 'זהו מייל בדיקה מהניתוב הכללי של Kivun Center. אם קיבלת אותו — הניתוב לכתובת %s תקין.', 'kivun' ),
						esc_html( $to )
					)
				),
				array(
					'Content-Type: text/html; charset=UTF-8',
					sprintf( 'From: %s <%s>', get_bloginfo( 'name' ), get_option( 'admin_email' ) ),
				)
			);
			$result = $sent ? 'ok' : 'fail';
		}

		// phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- Internal admin URL redirect.
		wp_redirect( admin_url( 'admin.php?page=kivun-settings&router_test=' . $result ) );
		exit;
	}

	/**
	 * Retrieve a single stored setting value.
	 *
	 * @param string $key           The setting key to read.
	 * @param mixed  $default_value The fallback value when the key is unset.
	 * @return mixed The stored value or the fallback.
	 */
	public static function get( string $key, $default_value = '' ) {
		$opts = get_option( self::$option_key, array() );
		return $opts[ $key ] ?? $default_value;
	}

	// ── Page ──────────────────────────────────────────────────────────────────

	/**
	 * Render the settings admin page with its tabs.
	 *
	 * @return void
	 */
	public static function render_page(): void {
		?>
		<div class="wrap kivun-settings-wrap">
			<h1>
				<span class="dashicons dashicons-businessman" style="font-size:28px;height:28px;margin-left:8px;color:#2563eb"></span>
				Kivun Center
			</h1>

			<?php // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only display. ?>
			<?php if ( ! empty( $_GET['saved'] ) ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'ההגדרות נשמרו.', 'kivun' ); ?></p></div>
			<?php endif; ?>

			<?php // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only display. ?>
			<?php $router_test = isset( $_GET['router_test'] ) ? sanitize_key( wp_unslash( $_GET['router_test'] ) ) : ''; ?>
			<?php if ( 'ok' === $router_test ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'מייל הבדיקה נשלח. בדקו את תיבת הדואר (כולל ספאם). אם לא הגיע — קיימת בעיית שליחת דואר בשרת (מומלץ תוסף SMTP).', 'kivun' ); ?></p></div>
			<?php elseif ( 'fail' === $router_test ) : ?>
				<div class="notice notice-error is-dismissible"><p><?php esc_html_e( 'שליחת מייל הבדיקה נכשלה — wp_mail החזיר שגיאה. השרת אינו שולח דואר. התקינו תוסף SMTP (למשל WP Mail SMTP).', 'kivun' ); ?></p></div>
			<?php elseif ( 'empty' === $router_test ) : ?>
				<div class="notice notice-warning is-dismissible"><p><?php esc_html_e( 'לא הוגדרה כתובת "אימייל מרכזי לכל הטפסים". הזינו כתובת ושמרו לפני הבדיקה.', 'kivun' ); ?></p></div>
			<?php endif; ?>

			<?php // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only display. ?>
			<?php if ( ! empty( $_GET['thankyou_created'] ) ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'דף התודה נוצר ונבחר, וההפניה הופעלה. אפשר לעצב אותו ב-Elementor.', 'kivun' ); ?></p></div>
			<?php endif; ?>

			<div class="kivun-tab-content kivun-tab-content--single">
				<?php self::tab_settings(); ?>
			</div>
		</div>
		<?php
	}

	// ── Tab: Settings ────────────────────────────────────────────────────────

	/**
	 * Render the general settings tab.
	 *
	 * @return void
	 */
	private static function tab_settings(): void {
		$o = fn( $k, $d = '' ) => self::get( $k, $d );
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<?php wp_nonce_field( 'kivun_settings_save' ); ?>
			<input type="hidden" name="action" value="kivun_save_settings">

			<table class="form-table">
				<tr>
					<th colspan="2" style="padding-top:8px"><h2 style="margin:0"><?php esc_html_e( 'לשוניות בלוח הבקרה', 'kivun' ); ?></h2>
					<p class="description" style="font-weight:400"><?php esc_html_e( 'בחרו אילו תפריטים יופיעו בסרגל הניהול — כל התפריטים באתר (וורדפרס ותוספים אחרים) — כדי לתת ללקוח לוח בקרה נקי. פריט שהוסתר עדיין נגיש בכתובת ישירה, וההגדרות של Kivun תמיד זמינות מעמוד התוספים.', 'kivun' ); ?></p></th>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'הצגת תפריטים', 'kivun' ); ?></th>
					<td>
						<?php
						$kivun_menu_hidden = (array) $o( 'admin_menu_hidden', array() );
						$kivun_menu_rows   = self::menu_choices();
						?>
						<fieldset style="display:grid;grid-template-columns:repeat(auto-fill,minmax(210px,1fr));gap:4px 20px;max-width:820px;max-height:340px;overflow:auto;padding:10px 12px;border:1px solid #dcdcde;border-radius:8px;background:#fff">
							<?php foreach ( $kivun_menu_rows as $kivun_row ) : ?>
								<label style="display:flex;align-items:center;gap:7px;margin:0">
									<input type="checkbox" name="menu_show[]" value="<?php echo esc_attr( $kivun_row['slug'] ); ?>" <?php checked( ! in_array( $kivun_row['slug'], $kivun_menu_hidden, true ) ); ?>>
									<input type="hidden" name="menu_all[]" value="<?php echo esc_attr( $kivun_row['slug'] ); ?>">
									<span><?php echo esc_html( $kivun_row['label'] ); ?></span>
									<?php if ( '' !== $kivun_row['hint'] ) : ?>
										<code dir="ltr" style="font-size:11px;opacity:.6;background:none;padding:0"><?php echo esc_html( $kivun_row['hint'] ); ?></code>
									<?php endif; ?>
								</label>
							<?php endforeach; ?>
						</fieldset>
						<p class="description"><?php esc_html_e( 'מסומן = מוצג בתפריט. הסירו סימון כדי להסתיר. ברירת מחדל: הכל מוצג.', 'kivun' ); ?></p>
						<p class="description"><?php esc_html_e( 'כששני תפריטים נושאים את אותו שם — אלמנטור, למשל, רושם שניים — מופיע לצידם גם השם הפנימי שלהם, כדי שאפשר יהיה לדעת איזה מהם מוסתר.', 'kivun' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'אימייל לקבלת התראות', 'kivun' ); ?></th>
					<td>
						<input type="email" name="admin_email" value="<?php echo esc_attr( $o( 'admin_email', get_option( 'admin_email' ) ) ); ?>" class="regular-text">
						<p class="description"><?php esc_html_e( 'ישלחו לכאן הרשמות לקורסים חינמיים. ניתן לדרוס לכל קורס בנפרד מהמטאבוקס.', 'kivun' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'שאלון הולנד — התראה על סיום', 'kivun' ); ?></th>
					<td>
						<input type="text" name="holland_notify_email" value="<?php echo esc_attr( $o( 'holland_notify_email' ) ); ?>" class="regular-text" dir="ltr" placeholder="rep@example.com">
						<p class="description">
							<?php esc_html_e( 'כשמשתתף/ת מסיים/ת את שאלון הולנד, נשלח לכתובת הזו מייל עם השם, הטלפון, הקוד וכפתור לדוח להדפסה. אפשר כמה כתובות, מופרדות בפסיקים.', 'kivun' ); ?><br>
							<?php esc_html_e( 'ריק — המייל יישלח לכתובת ההתראות הכללית שלמעלה.', 'kivun' ); ?>
						</p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'משרות לעמוד בלוח', 'kivun' ); ?></th>
					<td>
						<input type="number" name="jobs_per_page" value="<?php echo esc_attr( $o( 'jobs_per_page', 10 ) ); ?>" min="1" max="100" class="small-text">
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'אישור מדיניות פרטיות', 'kivun' ); ?></th>
					<td>
						<label>
							<input type="checkbox" name="privacy_consent_enabled" value="1" <?php checked( (bool) $o( 'privacy_consent_enabled', false ) ); ?>>
							<?php esc_html_e( 'דרוש אישור מדיניות פרטיות בטפסי הלידים.', 'kivun' ); ?>
						</label>
						<p class="description">
							<?php esc_html_e( 'תיבת סימון חובה בטופס המתעניינים ובטופס המותאם של דף נחיתה. האישור נשמר עם הליד ומופיע בטבלה ובייצוא.', 'kivun' ); ?>
						</p>
						<p>
							<label>
								<?php esc_html_e( 'קישור למדיניות הפרטיות', 'kivun' ); ?><br>
								<input type="url" name="privacy_url" value="<?php echo esc_attr( $o( 'privacy_url', '' ) ); ?>" class="regular-text" placeholder="<?php echo esc_attr( function_exists( 'get_privacy_policy_url' ) ? (string) get_privacy_policy_url() : '' ); ?>">
							</label>
						</p>
						<p>
							<label>
								<?php esc_html_e( 'קישור לתנאי השימוש (לא חובה)', 'kivun' ); ?><br>
								<input type="url" name="terms_url" value="<?php echo esc_attr( $o( 'terms_url', '' ) ); ?>" class="regular-text">
							</label>
						</p>
						<p class="description">
							<?php esc_html_e( 'אם לא ימולא קישור למדיניות — ואין עמוד מדיניות פרטיות מוגדר בוורדפרס — התיבה לא תוצג כלל, כדי שלא תידרש הסכמה למסמך שאין אליו קישור.', 'kivun' ); ?>
						</p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'באנר אישור עוגיות', 'kivun' ); ?></th>
					<td>
						<label>
							<input type="checkbox" name="cookie_banner_enabled" value="1" <?php checked( (bool) $o( 'cookie_banner_enabled', true ) ); ?>>
							<?php esc_html_e( 'הצג באנר אישור עוגיות (Cookie Consent) באתר.', 'kivun' ); ?>
						</label>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'קישור למדיניות פרטיות', 'kivun' ); ?></th>
					<td>
						<input type="url" name="cookie_policy_url" value="<?php echo esc_attr( $o( 'cookie_policy_url' ) ); ?>" class="regular-text" placeholder="https://...">
						<p class="description">
							<?php
							$kivun_wp_policy = (string) get_privacy_policy_url();
							if ( '' !== $kivun_wp_policy ) {
								printf(
									/* translators: %s: the site's privacy policy URL. */
									esc_html__( 'אם השדה ריק, הבאנר מקשר לעמוד מדיניות הפרטיות של האתר: %s', 'kivun' ),
									esc_url( $kivun_wp_policy )
								);
							} else {
								esc_html_e( 'אם השדה ריק, הבאנר מקשר לעמוד מדיניות הפרטיות שמוגדר בהגדרות → פרטיות. כרגע לא מוגדר עמוד כזה, ולכן לא יוצג קישור.', 'kivun' );
							}
							?>
						</p>
						<p class="description"><?php esc_html_e( 'מוצג כקישור בבאנר העוגיות. השאר ריק כדי להסתיר את הקישור.', 'kivun' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'אפשר העלאת קו"ח', 'kivun' ); ?></th>
					<td>
						<label>
							<input type="checkbox" name="allow_cv_upload" value="1" <?php checked( $o( 'allow_cv_upload', true ) ); ?>>
							<?php esc_html_e( 'מתן אפשרות למועמדים לצרף קובץ PDF/Word', 'kivun' ); ?>
						</label>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'גודל מקסימלי לקו"ח (MB)', 'kivun' ); ?></th>
					<td>
						<input type="number" name="cv_max_size_mb" value="<?php echo esc_attr( $o( 'cv_max_size_mb', 5 ) ); ?>" min="1" max="20" class="small-text">
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Webhook URL (n8n / Zapier / Make)', 'kivun' ); ?></th>
					<td>
						<input type="url" name="webhook_url" value="<?php echo esc_attr( $o( 'webhook_url' ) ); ?>" class="large-text" placeholder="https://...">
						<p class="description">
							<?php esc_html_e( 'POST (JSON) יישלח לכתובת זו בכל ליד, הרשמה או מועמדות חדשה.', 'kivun' ); ?><br>
							<?php esc_html_e( 'משדות: event, post_id, post_title, name, email, phone, message, timestamp.', 'kivun' ); ?>
						</p>
					</td>
				</tr>
				<tr>
					<th colspan="2" style="padding-top:20px"><h2 style="margin:0"><?php esc_html_e( 'שליחת כל הלידים למערכת הניהול', 'kivun' ); ?></h2>
					<p class="description" style="font-weight:400"><?php esc_html_e( 'כל ליד שנקלט באתר — הרשמה, מתעניין/ת, דף נחיתה, סדנה, אירוע, טופס Elementor, שאלון הולנד (בלי ת"ז ותשובות) והגשת מועמדות למשרה — נשלח לכתובת הזו בפורמט JSON: name, phone, email, city, form, subject, message, source, utm_source, utm_medium, utm_campaign, ושדות נוספים לכרטיס הפונה. השליחה רצה אחרי שהגולש כבר קיבל תשובה, וכישלון רגעי נשלח שוב אוטומטית.', 'kivun' ); ?></p></th>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'כתובת השליחה', 'kivun' ); ?></th>
					<td>
						<input type="password" name="lead_webhook_url" value="<?php echo esc_attr( $o( 'lead_webhook_url' ) ); ?>" class="large-text" dir="ltr" autocomplete="off" spellcheck="false" placeholder="https://...">
						<p class="description"><?php esc_html_e( 'הכתובת שקיבלתם ממערכת הניהול. היא כוללת מפתח אבטחה, ולכן מוצגת מוסתרת ונשמרת רק כאן — לא בקוד. השאירו ריק כדי לכבות את השליחה.', 'kivun' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'שם המקור (source)', 'kivun' ); ?></th>
					<td>
						<input type="text" name="lead_webhook_source" value="<?php echo esc_attr( $o( 'lead_webhook_source' ) ); ?>" class="regular-text" placeholder="<?php echo esc_attr__( 'אתר כיוון', 'kivun' ); ?>">
						<p class="description"><?php esc_html_e( 'מה שיופיע בשדה source בכל ליד. ריק = "אתר כיוון".', 'kivun' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'פנייה לבדיקה', 'kivun' ); ?></th>
					<td>
						<input type="tel" class="regular-text kivun-lead-hook-phone" dir="ltr" placeholder="<?php echo esc_attr__( 'טלפון', 'kivun' ); ?>">
						<input type="email" class="regular-text kivun-lead-hook-email" dir="ltr" placeholder="<?php echo esc_attr__( 'אימייל', 'kivun' ); ?>">
						<button type="button" class="button kivun-lead-hook-test" data-nonce="<?php echo esc_attr( wp_create_nonce( 'kivun_lead_webhook' ) ); ?>">
							<?php esc_html_e( 'שליחת פנייה לבדיקה', 'kivun' ); ?>
						</button>
						<p class="description"><?php esc_html_e( 'שמרו את ההגדרות קודם. נשלחת פנייה אחת בשם "פנייה לבדיקה – אתר כיוון" לטלפון או לאימייל שתזינו (צריך לפחות אחד מהם), ומוצגת התשובה של המערכת.', 'kivun' ); ?></p>
						<div class="kivun-lead-hook-result" style="margin-top:10px"></div>
						<?php $kivun_lead_log = Kivun_Lead_Webhook::log(); ?>
						<?php if ( $kivun_lead_log ) : ?>
							<details style="margin-top:8px"<?php echo empty( $kivun_lead_log[0]['ok'] ) ? ' open' : ''; ?>>
								<summary><strong><?php esc_html_e( 'שליחות אחרונות', 'kivun' ); ?></strong>
									— <?php echo esc_html( (string) $kivun_lead_log[0]['time'] ); ?>
									— <span style="color:<?php echo empty( $kivun_lead_log[0]['ok'] ) ? '#b32d2e' : '#008a20'; ?>"><?php echo esc_html( (string) $kivun_lead_log[0]['detail'] ); ?></span>
								</summary>
								<table class="widefat striped" style="margin-top:6px;max-width:900px">
									<tbody>
									<?php foreach ( $kivun_lead_log as $kivun_entry ) : ?>
										<tr>
											<td style="white-space:nowrap"><?php echo esc_html( (string) ( $kivun_entry['time'] ?? '' ) ); ?></td>
											<td><?php echo esc_html( (string) ( $kivun_entry['name'] ?? '' ) ); ?></td>
											<td><?php echo esc_html( (string) ( $kivun_entry['form'] ?? '' ) ); ?></td>
											<td style="color:<?php echo empty( $kivun_entry['ok'] ) ? '#b32d2e' : '#008a20'; ?>"><?php echo esc_html( (string) ( $kivun_entry['detail'] ?? '' ) ); ?></td>
										</tr>
									<?php endforeach; ?>
									</tbody>
								</table>
							</details>
						<?php endif; ?>
						<script>
						( function () {
							var btn = document.querySelector( '.kivun-lead-hook-test' );
							var box = document.querySelector( '.kivun-lead-hook-result' );
							if ( ! btn || ! box ) { return; }

							var esc = function ( t ) {
								var d = document.createElement( 'div' );
								d.textContent = String( t == null ? '' : t );
								return d.innerHTML;
							};

							btn.addEventListener( 'click', function () {
								btn.disabled = true;
								box.innerHTML = '<em><?php echo esc_js( __( 'שולח…', 'kivun' ) ); ?></em>';

								var body = new URLSearchParams();
								body.append( 'action', 'kivun_lead_webhook_test' );
								body.append( 'nonce', btn.dataset.nonce );
								body.append( 'phone', document.querySelector( '.kivun-lead-hook-phone' ).value );
								body.append( 'email', document.querySelector( '.kivun-lead-hook-email' ).value );

								fetch( ajaxurl, { method: 'POST', credentials: 'same-origin', body: body } )
									.then( function ( r ) { return r.json(); } )
									.then( function ( res ) {
										btn.disabled = false;
										if ( ! res.success ) {
											box.innerHTML = '<div class="notice notice-error inline"><p>' + esc( res.data && res.data.message ) + '</p></div>';
											return;
										}
										box.innerHTML = '<div class="notice notice-success inline"><p><strong>' + esc( res.data.message ) + '</strong>'
											+ ( res.data.id ? ' (#' + esc( res.data.id ) + ')' : '' ) + '</p></div>';
									} )
									.catch( function () {
										btn.disabled = false;
										box.innerHTML = '<div class="notice notice-error inline"><p><?php echo esc_js( __( 'הבקשה נכשלה.', 'kivun' ) ); ?></p></div>';
									} );
							} );
						} () );
						</script>
					</td>
				</tr>
				<tr>
					<th colspan="2" style="padding-top:20px"><h2 style="margin:0"><?php esc_html_e( 'ניתוב גלובלי לכל טפסי Elementor', 'kivun' ); ?></h2>
					<p class="description" style="font-weight:400"><?php esc_html_e( 'חל על כל טופס Elementor באתר (לא רק טפסי הקורסים/דפי הנחיתה). כל הגשה תישלח גם ליעדים הבאים — בנוסף לפעולות של הטופס עצמו.', 'kivun' ); ?></p></th>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'אימייל מרכזי לכל הטפסים', 'kivun' ); ?></th>
					<td>
						<input type="email" name="forms_router_email" value="<?php echo esc_attr( $o( 'forms_router_email' ) ); ?>" class="regular-text" placeholder="leads@example.com">
						<a class="button" style="margin-inline-start:6px" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=kivun_test_router_email' ), 'kivun_test_router_email' ) ); ?>"><?php esc_html_e( 'שליחת מייל בדיקה', 'kivun' ); ?></a>
						<p class="description"><?php esc_html_e( 'כל הגשת טופס Elementor באתר תישלח גם לכתובת הזו. השאר ריק כדי לבטל.', 'kivun' ); ?><br><?php esc_html_e( 'אם הטופס נשלח מקורס / סדנה / דף נחיתה שהוגדר לו "אימייל לקבלת הלידים" — הכתובת הספציפית של אותו עמוד גוברת על הכתובת המרכזית.', 'kivun' ); ?><br><strong><?php esc_html_e( 'לבדיקה: שמרו כתובת, לחצו "שליחת מייל בדיקה" — כך תדעו אם הבעיה בשליחת הדואר של השרת או בטופס.', 'kivun' ); ?></strong></p>
						<?php $router_last = get_option( 'kivun_forms_router_last', array() ); ?>
						<?php if ( is_array( $router_last ) && ! empty( $router_last['time'] ) ) : ?>
							<p class="description" style="background:#f6f7f7;border:1px solid #dcdcde;border-radius:6px;padding:8px 10px">
								<strong><?php esc_html_e( 'ניתוב אחרון של טופס:', 'kivun' ); ?></strong>
								<?php echo esc_html( (string) $router_last['time'] ); ?>
								— <?php echo esc_html( (string) ( $router_last['result'] ?? '' ) ); ?>
								<?php if ( ! empty( $router_last['email'] ) ) : ?>
									→ <code><?php echo esc_html( (string) $router_last['email'] ); ?></code>
								<?php endif; ?>
							</p>
						<?php else : ?>
							<p class="description" style="color:#b45309"><?php esc_html_e( '⚠️ עדיין לא נרשם ניתוב של אף טופס. אם שלחתם טופס ולא מופיע כאן — ההוק של Elementor לא מגיע לתוסף (בדקו שאתם על Elementor Pro, או שהטופס משתמש בפעולת Kivun שיש לה גיבוי ניתוב מובנה).', 'kivun' ); ?></p>
						<?php endif; ?>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Webhook לכל הטפסים (CRM)', 'kivun' ); ?></th>
					<td>
						<input type="url" name="forms_router_webhook" value="<?php echo esc_attr( $o( 'forms_router_webhook' ) ); ?>" class="large-text" placeholder="https://...">
						<p class="description">
							<?php esc_html_e( 'POST (JSON) לכל הגשת טופס Elementor. שדות: event, form_name, page_url, site, fields.', 'kivun' ); ?>
						</p>
					</td>
				</tr>
				<tr>
					<th colspan="2" style="padding-top:20px"><h2 style="margin:0"><?php esc_html_e( 'חלוקת פניות בין רכזים', 'kivun' ); ?></h2>
					<p class="description" style="font-weight:400"><?php esc_html_e( 'חל על לוח המשרות בלבד: הגשות מועמדות, וטפסים שנשלחו מעמוד לוח המשרות או מעמוד של משרה. פנייה שיש בה שדה מגדר מנותבת גם לרכז/ת שתורו הגיע, לפי החלוקה שכאן. שורה לכל רכז, בפורמט "כתובת = חלק". החלוקה נשמרת לאורך זמן ולא מוגרלת — פנייה נשלחת למי שהכי מפגר אחרי המכסה שלו, כך שרצף פניות לא נוחת כולו על אותו שולחן. לידים של קורסים, סדנאות ודפי נחיתה אינם מחולקים בין הרכזים — להם יש "אימייל לקבלת הלידים" משלהם בכל עמוד. השאירו ריק כדי לכבות.', 'kivun' ); ?></p></th>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'רכזים לפניות של גברים', 'kivun' ); ?></th>
					<td>
						<textarea name="coordinators_male" rows="3" class="large-text" dir="ltr" placeholder="first@kivun.org.il = 1&#10;second@kivun.org.il = 1"><?php echo esc_textarea( $o( 'coordinators_male' ) ); ?></textarea>
						<p class="description"><?php esc_html_e( 'שני רכזים עם "= 1" כל אחד נותנים חצי-חצי. אפשר להוסיף שם וטלפון, מופרדים בפסיקים — הם יופיעו בחתימה של המייל והחלון שהמועמד מקבל. למשל: יהודה, yehudaf@kivun.org.il, 052-1234567 = 1', 'kivun' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'רכזיות לפניות של נשים', 'kivun' ); ?></th>
					<td>
						<textarea name="coordinators_female" rows="3" class="large-text" dir="ltr" placeholder="first@kivun.org.il = 1&#10;second@kivun.org.il = 3"><?php echo esc_textarea( $o( 'coordinators_female' ) ); ?></textarea>
						<p class="description"><?php esc_html_e( '"= 1" ו-"= 3" נותנים רבע ושלושה רבעים. אפשר לכתוב גם 1/4 ו-3/4. גם כאן אפשר שם וטלפון לפני הכתובת, מופרדים בפסיקים.', 'kivun' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'עותק של כל ההגשות', 'kivun' ); ?></th>
					<td>
						<input type="email" name="applications_archive_email" value="<?php echo esc_attr( $o( 'applications_archive_email' ) ); ?>" class="regular-text" placeholder="archive@example.com">
						<p class="description">
							<?php esc_html_e( 'כל הגשת מועמדות תישלח גם לכתובת הזו, בנוסף לרכז/ת שהמשרה שויכה אליו/ה. כך יש לארגון תיעוד מלא במקום אחד, ורכז/ת שנמצא/ת בחופשה לא אומר/ת שקורות חיים לא נראו.', 'kivun' ); ?><br>
							<?php esc_html_e( 'השאירו ריק כדי לבטל.', 'kivun' ); ?>
						</p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'טפסים נוספים לחלוקה', 'kivun' ); ?></th>
					<td>
						<textarea name="coordinators_forms" rows="3" class="large-text" dir="ltr" placeholder="35e8f9e&#10;טופס מועמדים"><?php echo esc_textarea( $o( 'coordinators_forms' ) ); ?></textarea>
						<p class="description">
							<?php esc_html_e( 'בדרך כלל אין צורך למלא כאן כלום: טפסים שיושבים בעמוד לוח המשרות או בעמוד של משרה מחולקים בין הרכזים ממילא.', 'kivun' ); ?><br>
							<?php esc_html_e( 'מלאו כאן רק אם טופס המועמדים הועבר לעמוד אחר. שורה לכל טופס — שם הטופס כפי שהוגדר באלמנטור, או המזהה שלו.', 'kivun' ); ?><br>
							<?php esc_html_e( 'את המזהה מוצאים בעמוד שבו הטופס יושב: לחיצה ימנית על הטופס ← "בדיקת רכיב", ומחפשים את השורה form_id (למשל 35e8f9e).', 'kivun' ); ?>
						</p>
					</td>
				</tr>
				<tr>
					<th colspan="2" style="padding-top:20px"><h2 style="margin:0"><?php esc_html_e( 'כפתור וואטסאפ דביק', 'kivun' ); ?></h2>
					<p class="description" style="font-weight:400"><?php esc_html_e( 'כפתור וואטסאפ צף שמופיע בכל עמודי האתר. הגולש לוחץ ונפתחת שיחה אליכם.', 'kivun' ); ?></p></th>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'הצג כפתור וואטסאפ', 'kivun' ); ?></th>
					<td>
						<label>
							<input type="checkbox" name="whatsapp_enabled" value="1" <?php checked( (bool) $o( 'whatsapp_enabled', false ) ); ?>>
							<?php esc_html_e( 'הפעל את כפתור הוואטסאפ הדביק בכל האתר.', 'kivun' ); ?>
						</label>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'מספר וואטסאפ', 'kivun' ); ?></th>
					<td>
						<input type="text" name="whatsapp_number" value="<?php echo esc_attr( $o( 'whatsapp_number' ) ); ?>" class="regular-text" dir="ltr" placeholder="972501234567">
						<p class="description"><?php esc_html_e( 'בפורמט בינלאומי ללא + וללא רווחים. לדוגמה: מספר ישראלי 050-123-4567 יוזן כ‑972501234567.', 'kivun' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'הודעת פתיחה', 'kivun' ); ?></th>
					<td>
						<input type="text" name="whatsapp_message" value="<?php echo esc_attr( $o( 'whatsapp_message' ) ); ?>" class="large-text" placeholder="<?php esc_attr_e( 'היי, הגעתי מהאתר ואשמח לקבל פרטים', 'kivun' ); ?>">
						<p class="description"><?php esc_html_e( 'טקסט שיופיע כבר מוכן בשיחה כשהגולש לוחץ. השאר ריק לשיחה ריקה.', 'kivun' ); ?></p>
					</td>
				</tr>
				<tr>
					<th colspan="2" style="padding-top:20px"><h2 style="margin:0"><?php esc_html_e( 'דף תודה לאחר שליחת טופס', 'kivun' ); ?></h2>
					<p class="description" style="font-weight:400"><?php esc_html_e( 'הפניה אוטומטית לדף תודה מעוצב אחרי כל טופס — כולל כל טפסי Elementor — מהגדרה אחת, בלי לערוך כל טופס בנפרד.', 'kivun' ); ?></p></th>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'דף התודה', 'kivun' ); ?></th>
					<td>
						<?php
						wp_dropdown_pages(
							array(
								'name'              => 'thankyou_page_id',
								'selected'          => (int) $o( 'thankyou_page_id', 0 ),
								'show_option_none'  => esc_html__( '— בחרו עמוד —', 'kivun' ),
								'option_none_value' => 0,
							)
						);
						?>
						<a class="button" style="margin-inline-start:6px" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=kivun_create_thankyou' ), 'kivun_create_thankyou' ) ); ?>"><?php esc_html_e( 'צור דף תודה מעוצב', 'kivun' ); ?></a>
						<p class="description"><?php esc_html_e( 'בחרו עמוד קיים (שמכיל את השורטקוד [kivun_thank_you]) או לחצו "צור דף תודה" ליצירה אוטומטית.', 'kivun' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'הפניית טפסי Elementor', 'kivun' ); ?></th>
					<td>
						<label>
							<input type="checkbox" name="thankyou_elementor" value="1" <?php checked( (bool) $o( 'thankyou_elementor', false ) ); ?>>
							<?php esc_html_e( 'הפנה כל טופס Elementor באתר לדף התודה אחרי שליחה.', 'kivun' ); ?>
						</label>
						<p class="description"><?php esc_html_e( 'טופס עם הפניה משלו (למשל קורס בתשלום → תשלום) ישמור עליה — דף התודה חל רק כשאין הפניה אחרת.', 'kivun' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'כותרת דף התודה', 'kivun' ); ?></th>
					<td>
						<input type="text" name="thankyou_title" value="<?php echo esc_attr( $o( 'thankyou_title' ) ); ?>" class="regular-text" placeholder="<?php esc_attr_e( 'תודה רבה!', 'kivun' ); ?>">
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'תוכן דף התודה', 'kivun' ); ?></th>
					<td>
						<textarea name="thankyou_message" rows="2" class="large-text" placeholder="<?php esc_attr_e( 'פנייתך התקבלה בהצלחה. ניצור איתך קשר בהקדם.', 'kivun' ); ?>"><?php echo esc_textarea( $o( 'thankyou_message' ) ); ?></textarea>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'חלון תודה בטפסי התוסף', 'kivun' ); ?></th>
					<td>
						<label>
							<input type="checkbox" name="thankyou_popup" value="1" <?php checked( (bool) $o( 'thankyou_popup', true ) ); ?>>
							<?php esc_html_e( 'להציג חלון תודה אחרי שליחת טופס בדף נחיתה, קורס, סדנה או אירוע', 'kivun' ); ?>
						</label>
						<p class="description">
							<?php esc_html_e( 'חל על הטפסים של התוסף בלבד. טפסי אלמנטור ממשיכים לעבוד לפי ההגדרה שלמעלה (הפניה לעמוד תודה) — שתי ההגדרות אינן מתנגשות.', 'kivun' ); ?>
						</p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'כפתור בחלון התודה', 'kivun' ); ?></th>
					<td>
						<input type="text" name="thankyou_btn_label" value="<?php echo esc_attr( $o( 'thankyou_btn_label' ) ); ?>" class="regular-text" placeholder="<?php esc_attr_e( 'לאתר מרכז כיוון', 'kivun' ); ?>">
						<p class="description"><?php esc_html_e( 'הטקסט על הכפתור. אם ריק — יוצג "לאתר מרכז כיוון".', 'kivun' ); ?></p>

						<input type="url" name="thankyou_btn_url" value="<?php echo esc_attr( $o( 'thankyou_btn_url' ) ); ?>" class="regular-text" dir="ltr" placeholder="https://..." style="margin-top:6px">
						<p class="description">
							<?php
							printf(
								/* translators: %s: the site's home page URL. */
								esc_html__( 'לאן הכפתור מוביל. אם ריק — יוביל לעמוד הבית של האתר הזה (%s).', 'kivun' ),
								esc_url( home_url( '/' ) )
							);
							?>
						</p>
					</td>
				</tr>
				<tr><th colspan="2" style="padding-top:20px"><h2 style="margin:0"><?php esc_html_e( 'חיבור למרכז כיוון (Content & Jobs API)', 'kivun' ); ?></h2></th></tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'כתובת', 'kivun' ); ?></th>
					<td>
						<code dir="ltr"><?php echo esc_html( Kivun_Mercaz::base_url() ); ?></code>
						<p class="description"><?php esc_html_e( 'קבועה — אין מה למלא.', 'kivun' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'שם משתמש', 'kivun' ); ?></th>
					<td>
						<input type="text" name="mercaz_user" value="<?php echo esc_attr( $o( 'mercaz_user' ) ); ?>" class="regular-text" dir="ltr" autocomplete="off">
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'סיסמת יישום', 'kivun' ); ?></th>
					<td>
						<input type="password" name="mercaz_pass" value="<?php echo esc_attr( $o( 'mercaz_pass' ) ); ?>" class="regular-text" dir="ltr" autocomplete="off" placeholder="xxxx xxxx xxxx xxxx xxxx xxxx">
						<p class="description">
							<?php esc_html_e( 'Application Password מתוך פרופיל המשתמש באתר מרכז כיוון — לא סיסמת ההתחברות הרגילה. אפשר להדביק עם או בלי רווחים.', 'kivun' ); ?>
						</p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'שליחה אוטומטית', 'kivun' ); ?></th>
					<td>
						<label>
							<input type="checkbox" name="mercaz_auto" value="1" <?php checked( (bool) $o( 'mercaz_auto' ) ); ?>>
							<?php esc_html_e( 'לשלוח תוכן למרכז כיוון בכל פרסום ועדכון', 'kivun' ); ?>
						</label>
						<p class="description">
							<?php esc_html_e( 'השליחה רצה ברקע ולא מעכבת את השמירה. גם כשהאפשרות כבויה אפשר לשלוח ידנית מכל פריט. טיוטה נשלחת כטיוטה, כך שאפשר לבדוק שם לפני הפרסום.', 'kivun' ); ?>
						</p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'בדיקה', 'kivun' ); ?></th>
					<td>
						<button type="button" class="button kivun-mercaz-test" data-nonce="<?php echo esc_attr( wp_create_nonce( 'kivun_mercaz' ) ); ?>">
							<?php esc_html_e( 'בדיקת חיבור', 'kivun' ); ?>
						</button>
						<button type="button" class="button kivun-mercaz-vocab" data-nonce="<?php echo esc_attr( wp_create_nonce( 'kivun_mercaz' ) ); ?>" data-taxonomy="job-type">
							<?php esc_html_e( 'רשימת סוגי משרה שלהם', 'kivun' ); ?>
						</button>
						<button type="button" class="button kivun-mercaz-vocab" data-nonce="<?php echo esc_attr( wp_create_nonce( 'kivun_mercaz' ) ); ?>" data-taxonomy="job_cat">
							<?php esc_html_e( 'רשימת תחומים שלהם', 'kivun' ); ?>
						</button>
						<button type="button" class="button button-primary kivun-mercaz-sync" data-nonce="<?php echo esc_attr( wp_create_nonce( 'kivun_mercaz' ) ); ?>">
							<?php esc_html_e( 'סנכרן את הרשימות עכשיו', 'kivun' ); ?>
						</button>
						<p class="description">
							<?php esc_html_e( 'מאמת את הפרטים ומדווח באיזה תפקיד התחברתם. משתמש במה שכתוב בשדות למעלה, גם לפני שמירה.', 'kivun' ); ?>
						</p>
						<p class="description">
							<?php esc_html_e( 'משרה מותאמת לרשימה שלהם לפי שם, ושם שאין להם נופל בשקט. שתי הרשימות זו מול זו מראות אילו מהערכים שלנו מתקבלים ואילו לא.', 'kivun' ); ?>
						</p>
						<p class="description">
							<?php esc_html_e( 'הסנכרון מושך את הרשימות שלהם לכאן: ערך חדש אצלם נוסף, ושם שהם שינו מתעדכן. הוא רץ אוטומטית כל לילה, והכפתור רק מקדים אותו. ערך שלנו שאין להם לא נמחק — מחיקה הייתה מסירה את התיוג מכל משרה שנשאה אותו.', 'kivun' ); ?>
						</p>
						<div class="kivun-mercaz-result" style="margin-top:10px"></div>
						<script>
						( function () {
							var box = document.querySelector( '.kivun-mercaz-result' );
							if ( ! box ) { return; }

							var say = function ( html ) { box.innerHTML = html; };
							var esc = function ( t ) {
								var d = document.createElement( 'div' );
								d.textContent = String( t == null ? '' : t );
								return d.innerHTML;
							};

							var call = function ( btn, body, done ) {
								btn.disabled = true;
								say( '<em><?php echo esc_js( __( 'בודק…', 'kivun' ) ); ?></em>' );
								body.append( 'nonce', btn.dataset.nonce );

								// Send what is typed in, so the button works before saving.
								var u = document.querySelector( '[name="mercaz_user"]' );
								var w = document.querySelector( '[name="mercaz_pass"]' );
								if ( u ) { body.append( 'user', u.value ); }
								if ( w ) { body.append( 'pass', w.value ); }
								fetch( ajaxurl, { method: 'POST', credentials: 'same-origin', body: body } )
									.then( function ( r ) { return r.json(); } )
									.then( function ( res ) {
										btn.disabled = false;
										if ( ! res.success ) {
											say( '<div class="notice notice-error inline"><p>' + esc( res.data && res.data.message ) + '</p></div>' );
											return;
										}
										done( res.data );
									} )
									.catch( function () {
										btn.disabled = false;
										say( '<div class="notice notice-error inline"><p><?php echo esc_js( __( 'הבקשה נכשלה.', 'kivun' ) ); ?></p></div>' );
									} );
							};

							document.querySelectorAll( '.kivun-mercaz-vocab' ).forEach( function ( btn ) {
								btn.addEventListener( 'click', function () {
									var b = new URLSearchParams();
									b.append( 'action', 'kivun_mercaz_vocab' );
									b.append( 'taxonomy', btn.dataset.taxonomy );
									call( btn, b, function ( d ) {
										var theirs = ( d.theirs || [] );
										var ours = ( d.ours || [] );

										// Beside each value of ours that they will not
										// take, their list to choose from. Which of their
										// words it means is a judgement — two of ours can
										// mean one of theirs, and some mean none — so the
										// choice is made here by somebody who knows, not
										// guessed by matching letters.
										var options = theirs.map( function ( n ) {
											return '<option value="' + esc( n ) + '">' + esc( n ) + '</option>';
										} ).join( '' );

										var mine = ours.length
											? ours.map( function ( t ) {
												if ( t.matches ) {
													return '<li>✓ ' + esc( t.name )
														+ ' <span style="opacity:.6">(' + t.jobs + ' <?php echo esc_js( __( 'משרות', 'kivun' ) ); ?>)</span></li>';
												}

												return '<li style="margin-bottom:.5em">✗ ' + esc( t.name )
													+ ' <span style="opacity:.6">(' + t.jobs + ' <?php echo esc_js( __( 'משרות', 'kivun' ) ); ?>)</span><br>'
													+ '<select class="kivun-adopt-pick" data-term="' + t.id + '">'
													+ '<option value=""><?php echo esc_js( __( 'בחרו את הערך המקביל אצלם…', 'kivun' ) ); ?></option>'
													+ options
													+ '</select> '
													+ '<button type="button" class="button button-small kivun-adopt" data-term="' + t.id + '" data-taxonomy="' + esc( btn.dataset.taxonomy ) + '" data-nonce="' + esc( btn.dataset.nonce ) + '"><?php echo esc_js( __( 'אמץ', 'kivun' ) ); ?></button>'
													+ '</li>';
											} ).join( '' )
											: '<li><em><?php echo esc_js( __( 'אין ערכים אצלנו', 'kivun' ) ); ?></em></li>';

										var hers = theirs.length
											? theirs.map( function ( n ) { return '<li>' + esc( n ) + '</li>'; } ).join( '' )
											: '<li><em><?php echo esc_js( __( 'הרשימה שלהם ריקה', 'kivun' ) ); ?></em></li>';

										say(
											'<div class="notice notice-info inline" style="padding:8px 12px">'
											+ '<p style="margin:.3em 0"><strong>' + esc( btn.dataset.taxonomy ) + '</strong></p>'
											+ '<div style="display:flex;gap:30px;flex-wrap:wrap">'
											+ '<div><p style="margin:.3em 0"><strong><?php echo esc_js( __( 'אצלנו', 'kivun' ) ); ?></strong></p><ul style="margin:0">' + mine + '</ul></div>'
											+ '<div><p style="margin:.3em 0"><strong><?php echo esc_js( __( 'אצלם', 'kivun' ) ); ?></strong></p><ul style="margin:0">' + hers + '</ul></div>'
											+ '</div></div>'
										);
									} );
								} );
							} );

							// Adopting is a write, so it reports what it did and then
							// re-reads the list rather than redrawing from what this
							// page happened to believe a moment ago.
							box.addEventListener( 'click', function ( e ) {
								var go = e.target.closest( '.kivun-adopt' );
								if ( ! go ) { return; }

								var pick = box.querySelector( '.kivun-adopt-pick[data-term="' + go.dataset.term + '"]' );
								if ( ! pick || ! pick.value ) {
									window.alert( '<?php echo esc_js( __( 'בחרו קודם ערך מהרשימה שלהם.', 'kivun' ) ); ?>' );
									return;
								}

								var b = new URLSearchParams();
								b.append( 'action', 'kivun_mercaz_adopt' );
								b.append( 'taxonomy', go.dataset.taxonomy );
								b.append( 'term_id', go.dataset.term );
								b.append( 'name', pick.value );

								call( go, b, function ( d ) {
									say( '<div class="notice notice-success inline"><p>' + esc( d.message ) + '</p></div>' );
									var again = document.querySelector( '.kivun-mercaz-vocab[data-taxonomy="' + go.dataset.taxonomy + '"]' );
									if ( again ) { window.setTimeout( function () { again.click(); }, 700 ); }
								} );
							} );

							var syncBtn = document.querySelector( '.kivun-mercaz-sync' );
							if ( syncBtn ) {
								syncBtn.addEventListener( 'click', function () {
									var b = new URLSearchParams();
									b.append( 'action', 'kivun_mercaz_sync_vocab' );
									call( syncBtn, b, function ( d ) {
										say( '<div class="notice notice-success inline"><p>' + esc( d.message ) + '</p></div>' );
									} );
								} );
							}

							var testBtn = document.querySelector( '.kivun-mercaz-test' );
							if ( testBtn ) {
								testBtn.addEventListener( 'click', function () {
									var b = new URLSearchParams();
									b.append( 'action', 'kivun_mercaz_test' );
									call( testBtn, b, function ( d ) {
										say( '<div class="notice notice-success inline"><p><strong>' + esc( d.message ) + '</strong><br>' + esc( d.note ) + '</p></div>' );
									} );
								} );
							}

						} () );
						</script>
					</td>
				</tr>

				<tr>
					<th colspan="2" style="padding-top:20px"><h2 style="margin:0"><?php esc_html_e( 'וובהוק משרות ל-CRM', 'kivun' ); ?></h2>
					<p class="description" style="font-weight:400"><?php esc_html_e( 'בכל פעם שמשרה מתפרסמת באתר, נשלחת בקשת POST אחת בפורמט JSON לכתובת שה-CRM נותן. השליחה רצה ברקע ולא מעכבת את השמירה, וכישלון מנוסה שוב אוטומטית.', 'kivun' ); ?></p></th>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'כתובת הוובהוק', 'kivun' ); ?></th>
					<td>
						<input type="url" name="crm_webhook_url" value="<?php echo esc_attr( $o( 'crm_webhook_url' ) ); ?>" class="large-text" dir="ltr" placeholder="https://crm.example.com/hooks/kivun-jobs">
						<p class="description"><?php esc_html_e( 'הכתובת שקיבלתם מה-CRM. השאירו ריק כדי לכבות את השליחה לגמרי.', 'kivun' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'סוד לחתימה', 'kivun' ); ?></th>
					<td>
						<input type="password" name="crm_webhook_secret" value="<?php echo esc_attr( $o( 'crm_webhook_secret' ) ); ?>" class="regular-text" dir="ltr" autocomplete="off">
						<p class="description">
							<?php esc_html_e( 'כשממולא, כל בקשה נחתמת ב-HMAC-SHA256 ונשלחת בכותרת X-Kivun-Signature, כדי שה-CRM יוכל לוודא שהבקשה באמת הגיעה מכאן. מוסרים אותו ל-CRM בערוץ נפרד — לא בתוך הבקשה.', 'kivun' ); ?>
						</p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'כותרות נוספות', 'kivun' ); ?></th>
					<td>
						<textarea name="crm_webhook_headers" rows="3" class="large-text" dir="ltr" placeholder="Authorization: Bearer xxxxx&#10;X-Tenant-Id: 42"><?php echo esc_textarea( $o( 'crm_webhook_headers' ) ); ?></textarea>
						<p class="description"><?php esc_html_e( 'שורה לכל כותרת, בפורמט "שם: ערך". כאן מזינים את אמצעי ההזדהות שה-CRM דורש (טוקן, מפתח API וכדומה). השאירו ריק אם אין.', 'kivun' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'אילו אירועים', 'kivun' ); ?></th>
					<td>
						<label>
							<input type="checkbox" name="crm_webhook_updates" value="1" <?php checked( (bool) $o( 'crm_webhook_updates', true ) ); ?>>
							<?php esc_html_e( 'לשלוח גם עדכון של משרה שכבר מפורסמת (job.updated)', 'kivun' ); ?>
						</label>
						<p class="description"><?php esc_html_e( 'פרסום (job.published) וירידה מהאתר (job.closed) נשלחים תמיד.', 'kivun' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'בדיקה ותיעוד', 'kivun' ); ?></th>
					<td>
						<button type="button" class="button kivun-crm-test" data-nonce="<?php echo esc_attr( wp_create_nonce( 'kivun_crm' ) ); ?>">
							<?php esc_html_e( 'שליחת בקשת בדיקה', 'kivun' ); ?>
						</button>
						<a class="button" style="margin-inline-start:6px" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=kivun_crm_docs' ), 'kivun_crm_docs' ) ); ?>">
							<?php esc_html_e( 'הורדת תיעוד ל-CRM (JSON)', 'kivun' ); ?>
						</a>
						<p class="description"><?php esc_html_e( 'הבדיקה שולחת משרה אמיתית מסומנת test: true. קובץ התיעוד נוצר מהקוד עצמו, כך שהדוגמה שבו היא בדיוק מה שיישלח — אפשר להעביר אותו כמו שהוא למפתחי ה-CRM. שמרו את ההגדרות לפני הבדיקה.', 'kivun' ); ?></p>
						<div class="kivun-crm-result" style="margin-top:10px"></div>
						<?php $kivun_crm_last = get_option( 'kivun_crm_last', array() ); ?>
						<?php if ( is_array( $kivun_crm_last ) && ! empty( $kivun_crm_last['time'] ) ) : ?>
							<p class="description" style="background:#f6f7f7;border:1px solid #dcdcde;border-radius:6px;padding:8px 10px">
								<strong><?php esc_html_e( 'שליחה אחרונה:', 'kivun' ); ?></strong>
								<?php echo esc_html( (string) $kivun_crm_last['time'] ); ?>
								— <code><?php echo esc_html( (string) ( $kivun_crm_last['event'] ?? '' ) ); ?></code>
								— <span style="color:<?php echo empty( $kivun_crm_last['ok'] ) ? '#b32d2e' : '#008a20'; ?>"><?php echo esc_html( (string) ( $kivun_crm_last['detail'] ?? '' ) ); ?></span>
							</p>
						<?php endif; ?>
						<script>
						( function () {
							var btn = document.querySelector( '.kivun-crm-test' );
							var box = document.querySelector( '.kivun-crm-result' );
							if ( ! btn || ! box ) { return; }

							var esc = function ( t ) {
								var d = document.createElement( 'div' );
								d.textContent = String( t == null ? '' : t );
								return d.innerHTML;
							};

							btn.addEventListener( 'click', function () {
								btn.disabled = true;
								box.innerHTML = '<em><?php echo esc_js( __( 'שולח…', 'kivun' ) ); ?></em>';

								var body = new URLSearchParams();
								body.append( 'action', 'kivun_crm_test' );
								body.append( 'nonce', btn.dataset.nonce );

								fetch( ajaxurl, { method: 'POST', credentials: 'same-origin', body: body } )
									.then( function ( r ) { return r.json(); } )
									.then( function ( res ) {
										btn.disabled = false;
										if ( ! res.success ) {
											box.innerHTML = '<div class="notice notice-error inline"><p>' + esc( res.data && res.data.message ) + '</p></div>';
											return;
										}
										box.innerHTML = '<div class="notice notice-success inline"><p><strong>' + esc( res.data.message ) + '</strong><br>' + esc( res.data.note ) + '</p></div>';
									} )
									.catch( function () {
										btn.disabled = false;
										box.innerHTML = '<div class="notice notice-error inline"><p><?php echo esc_js( __( 'הבקשה נכשלה.', 'kivun' ) ); ?></p></div>';
									} );
							} );
						} () );
						</script>
					</td>
				</tr>

				<tr>
					<th colspan="2" style="padding-top:20px"><h2 style="margin:0"><?php esc_html_e( 'יצירת תמונות AI (תמונה ראשית)', 'kivun' ); ?></h2>
					<p class="description" style="font-weight:400"><?php esc_html_e( 'מאפשר כפתור "צור תמונה עם AI" בטופס פרסום התוכן. המפתח נשמר בשרת בלבד ואינו נחשף בפרונט.', 'kivun' ); ?></p></th>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'OpenAI API Key', 'kivun' ); ?></th>
					<td>
						<input type="password" name="openai_api_key" value="<?php echo esc_attr( $o( 'openai_api_key' ) ); ?>" class="regular-text" autocomplete="off" placeholder="sk-...">
						<p class="description">
							<?php
							echo wp_kses_post(
								sprintf(
									/* translators: %s: link to the OpenAI API keys page. */
									__( 'רכישת/יצירת מפתח כאן: <a href="%s" target="_blank" rel="noopener">platform.openai.com</a>', 'kivun' ),
									esc_url( 'https://platform.openai.com/api-keys' )
								)
							);
							?>
							<br>
							<?php esc_html_e( 'יצירת תמונה עולה כסף לפי המודל והאיכות (בקירוב 4–17 סנט לתמונה). יש לטעון קרדיטים בחשבון ה-OpenAI.', 'kivun' ); ?>
						</p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'מודל', 'kivun' ); ?></th>
					<td>
						<?php $kivun_model = Kivun_AI_Image::model(); ?>
						<select name="ai_image_model">
							<option value="gpt-image-2" <?php selected( $kivun_model, 'gpt-image-2' ); ?>><?php esc_html_e( 'gpt-image-2 (מומלץ)', 'kivun' ); ?></option>
							<option value="gpt-image-1.5" <?php selected( $kivun_model, 'gpt-image-1.5' ); ?>><?php esc_html_e( 'gpt-image-1.5 (OpenAI מפסיקה אותו ב-1/12/2026)', 'kivun' ); ?></option>
							<option value="dall-e-3" <?php selected( $kivun_model, 'dall-e-3' ); ?>><?php esc_html_e( 'dall-e-3', 'kivun' ); ?></option>
						</select>
						<p class="description"><?php esc_html_e( 'אם המודל שנבחר כבר לא קיים ב-OpenAI, התמונה נוצרת אוטומטית במודל הבא ברשימה. gpt-image-1 הופסק ב-23/10/2026.', 'kivun' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'איכות', 'kivun' ); ?></th>
					<td>
						<select name="ai_image_quality">
							<option value="low" <?php selected( $o( 'ai_image_quality', 'medium' ), 'low' ); ?>><?php esc_html_e( 'נמוכה (זול)', 'kivun' ); ?></option>
							<option value="medium" <?php selected( $o( 'ai_image_quality', 'medium' ), 'medium' ); ?>><?php esc_html_e( 'בינונית (מומלץ)', 'kivun' ); ?></option>
							<option value="high" <?php selected( $o( 'ai_image_quality', 'medium' ), 'high' ); ?>><?php esc_html_e( 'גבוהה (יקר)', 'kivun' ); ?></option>
						</select>
						<p class="description">
							<?php esc_html_e( 'ב-dall-e-3: בינונית=standard, גבוהה=HD.', 'kivun' ); ?>
						</p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'גודל התמונה באתר', 'kivun' ); ?></th>
					<td>
						<?php
						$kivun_img_w = (int) $o( 'ai_image_width', Kivun_AI_Image::DEFAULT_WIDTH );
						$kivun_img_h = (int) $o( 'ai_image_height', Kivun_AI_Image::DEFAULT_HEIGHT );
						?>
						<label>
							<?php esc_html_e( 'רוחב', 'kivun' ); ?>
							<input type="number" name="ai_image_width" value="<?php echo esc_attr( (string) ( $kivun_img_w ? $kivun_img_w : Kivun_AI_Image::DEFAULT_WIDTH ) ); ?>" min="<?php echo esc_attr( (string) Kivun_AI_Image::MIN_EDGE ); ?>" max="<?php echo esc_attr( (string) Kivun_AI_Image::MAX_EDGE ); ?>" step="10" class="small-text">
						</label>
						&times;
						<label>
							<?php esc_html_e( 'גובה', 'kivun' ); ?>
							<input type="number" name="ai_image_height" value="<?php echo esc_attr( (string) ( $kivun_img_h ? $kivun_img_h : Kivun_AI_Image::DEFAULT_HEIGHT ) ); ?>" min="<?php echo esc_attr( (string) Kivun_AI_Image::MIN_EDGE ); ?>" max="<?php echo esc_attr( (string) Kivun_AI_Image::MAX_EDGE ); ?>" step="10" class="small-text">
						</label>
						<?php esc_html_e( 'פיקסלים', 'kivun' ); ?>
						<p class="description">
							<?php
							printf(
								/* translators: 1: default width, 2: default height. */
								esc_html__( 'ברירת המחדל %1$d×%2$d — רצועה רחבה. התמונה בעמוד תוכן מוצגת ביחס שלה, כך שתמונה מרובעת יותר תופסת חלק גדול מהמסך לפני שמגיעים לטקסט.', 'kivun' ),
								(int) Kivun_AI_Image::DEFAULT_WIDTH,
								(int) Kivun_AI_Image::DEFAULT_HEIGHT
							);
							?>
							<br>
							<?php esc_html_e( 'כל תמונה נחתכת אוטומטית מהמרכז ליחס הזה ונדחסת לכל היותר 300KB.', 'kivun' ); ?>
						</p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Cloudflare Turnstile — Site Key', 'kivun' ); ?></th>
					<td>
						<input type="text" name="turnstile_site_key" value="<?php echo esc_attr( $o( 'turnstile_site_key' ) ); ?>" class="regular-text" autocomplete="off">
						<p class="description"><?php esc_html_e( 'מפתח אתר מ-Cloudflare Turnstile. כשממולא, תופיע הגנת CAPTCHA בטופס הגשת המועמדות.', 'kivun' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Cloudflare Turnstile — Secret Key', 'kivun' ); ?></th>
					<td>
						<input type="password" name="turnstile_secret_key" value="<?php echo esc_attr( $o( 'turnstile_secret_key' ) ); ?>" class="regular-text" autocomplete="off">
						<p class="description"><?php esc_html_e( 'מפתח סודי לאימות בצד השרת. נשמר פרטית ולא נחשף בפרונטאנד.', 'kivun' ); ?></p>
					</td>
				</tr>
			</table>

			<?php submit_button( 'שמור הגדרות' ); ?>
		</form>
		<?php
	}
}
