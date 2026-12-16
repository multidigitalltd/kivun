<?php
/**
 * UTM campaigns and their tracking links.
 *
 * Kivun_Utm captures utm_* parameters on arrival and folds them into each
 * lead's "source" column. This is the other half: building the tagged links,
 * and reporting how many leads each one produced.
 *
 * A campaign is a container — one promotion, one event — and holds many links
 * beneath it, typically one per publisher pushing it. That way the campaign
 * total and the per-publisher breakdown come from the same place.
 *
 * @package Kivun
 */

defined( 'ABSPATH' ) || exit;

/**
 * Creates, stores and reports on UTM campaigns and their links.
 */
class Kivun_Campaigns {

	/**
	 * Register the AJAX handlers.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_action( 'wp_ajax_kivun_save_campaign', array( __CLASS__, 'ajax_save_campaign' ) );
		add_action( 'wp_ajax_kivun_delete_campaign', array( __CLASS__, 'ajax_delete_campaign' ) );
		add_action( 'wp_ajax_kivun_save_campaign_link', array( __CLASS__, 'ajax_save_link' ) );
		add_action( 'wp_ajax_kivun_delete_campaign_link', array( __CLASS__, 'ajax_delete_link' ) );
		add_action( 'wp_ajax_kivun_campaign_whatsapp', array( __CLASS__, 'ajax_whatsapp' ) );
		add_action( 'wp_ajax_kivun_archive_campaign', array( __CLASS__, 'ajax_archive' ) );
		add_action( 'wp_ajax_kivun_save_link_whatsapp', array( __CLASS__, 'ajax_save_whatsapp' ) );
	}

	/**
	 * Who may build and see campaigns. Campaign data is marketing reporting
	 * rather than personal data, but it sits beside the leads, so it follows
	 * the same bar as the leads CRM.
	 *
	 * @return bool
	 */
	public static function can_manage(): bool {
		return Kivun_Content_Creator::can_manage_leads();
	}

	/**
	 * Common utm_source values, offered as suggestions so the same channel is
	 * not recorded three different ways ("Facebook" / "facebook" / "FB"),
	 * which would split one campaign across three rows in every report.
	 *
	 * @return array<string,string>
	 */
	public static function sources(): array {
		return array(
			'facebook'   => 'Facebook',
			'instagram'  => 'Instagram',
			'google'     => 'Google',
			'whatsapp'   => 'WhatsApp',
			'newsletter' => __( 'ניוזלטר', 'kivun' ),
			'sms'        => 'SMS',
			'telegram'   => 'Telegram',
			'linkedin'   => 'LinkedIn',
			'youtube'    => 'YouTube',
			'print'      => __( 'פרסום מודפס', 'kivun' ),
			'partner'    => __( 'שותף / ארגון', 'kivun' ),
		);
	}

	/**
	 * Common utm_medium values.
	 *
	 * @return array<string,string>
	 */
	public static function mediums(): array {
		return array(
			'cpc'      => __( 'קמפיין ממומן (cpc)', 'kivun' ),
			'organic'  => __( 'אורגני', 'kivun' ),
			'social'   => __( 'רשתות חברתיות', 'kivun' ),
			'email'    => __( 'אימייל', 'kivun' ),
			'sms'      => 'SMS',
			'banner'   => __( 'באנר', 'kivun' ),
			'referral' => __( 'הפניה מאתר אחר', 'kivun' ),
			'qr'       => __( 'קוד QR', 'kivun' ),
		);
	}

	/**
	 * Build a tagged URL. Existing query parameters on the target are kept and
	 * any utm_* already present is replaced, so re-tagging a link is safe.
	 *
	 * @param string               $target The destination URL.
	 * @param array<string,string> $utm    The utm_* values (unprefixed keys).
	 * @return string
	 */
	public static function build_url( string $target, array $utm ): string {
		$args = array();
		foreach ( array( 'source', 'medium', 'campaign', 'term', 'content' ) as $key ) {
			if ( ! empty( $utm[ $key ] ) ) {
				$args[ 'utm_' . $key ] = rawurlencode( $utm[ $key ] );
			}
		}
		if ( ! $args ) {
			return $target;
		}

		$target = remove_query_arg( array( 'utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content' ), $target );
		return add_query_arg( $args, $target );
	}

	/**
	 * Normalise a UTM value: lower-case, spaces to hyphens, no stray
	 * punctuation. Analytics tools treat "Summer 26" and "summer-26" as two
	 * campaigns, so the value is cleaned before it is ever stored.
	 *
	 * @param string $raw Raw value.
	 * @return string
	 */
	public static function clean_value( string $raw ): string {
		$raw = sanitize_text_field( $raw );
		$raw = str_replace( array( ' ', '_' ), '-', trim( $raw ) );
		// Hebrew is valid in a URL, so only strip characters that break parsing.
		$raw = preg_replace( '/[^\p{L}\p{N}\-\.]+/u', '', $raw );
		$raw = preg_replace( '/-{2,}/', '-', (string) $raw );
		return mb_strtolower( trim( (string) $raw, '-' ) );
	}

	/**
	 * A stored link's arrival label — the exact string Kivun_Utm writes into a
	 * lead's source column when someone arrives through it.
	 *
	 * @param array<string,string> $utm Source, medium, campaign and content.
	 * @return string
	 */
	public static function utm_label( array $utm ): string {
		$parts = array();
		foreach ( array( 'source', 'medium', 'campaign', 'content' ) as $key ) {
			if ( ! empty( $utm[ $key ] ) ) {
				$parts[] = $utm[ $key ];
			}
		}
		return implode( ' / ', $parts );
	}

	/**
	 * Reduce a promo to the plain text WhatsApp actually sends.
	 *
	 * This is the sanitizer for the message, in place of
	 * sanitize_textarea_field(), which cannot be used on a promo: it deletes
	 * every percent-encoded sequence it finds, and the tracked link is full of
	 * them whenever the campaign is named in Hebrew. It would turn
	 * "utm_campaign=%D7%A7%D7%95%D7%A8%D7%A1" into "utm_campaign=", quietly
	 * stripping the attribution out of the one link the message exists to
	 * carry.
	 *
	 * Markup is removed in both its forms — a tag that arrives entity-encoded
	 * is a tag. That step is skipped unless something actually looks like one,
	 * so a promo merely mentioning a "<" is left exactly as it was written.
	 *
	 * @param string $text The submitted or stored message.
	 * @return string
	 */
	public static function clean_promo( string $text ): string {
		if ( preg_match( '#</?[a-z][^>]*>|&lt;/?[a-z]#i', $text ) ) {
			$text = Kivun_AI_Content::plain_text( $text, true );
		}

		// Control characters, but not the newlines the message is shaped by.
		$text = (string) preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $text );

		return trim( $text );
	}

	/**
	 * A destination only has to be a real http(s) address. wp_http_validate_url()
	 * is deliberately not used: it vets URLs for outbound server requests and
	 * rejects private hosts and non-standard ports, which are perfectly valid
	 * destinations for a marketing link.
	 *
	 * @param string $target The URL to check.
	 * @return bool
	 */
	private static function valid_target( string $target ): bool {
		$parsed = wp_parse_url( $target );
		return (bool) $target
			&& ! empty( $parsed['host'] )
			&& in_array( strtolower( $parsed['scheme'] ?? '' ), array( 'http', 'https' ), true );
	}

	/**
	 * Shared guard for every campaign write.
	 *
	 * @return void
	 */
	private static function guard(): void {
		check_ajax_referer( 'kivun_nonce', 'nonce' );

		if ( ! self::can_manage() ) {
			wp_send_json_error( array( 'message' => __( 'אין לך הרשאה לנהל קמפיינים.', 'kivun' ) ) );
		}
	}

	// ── Campaigns ─────────────────────────────────────────────────────────────.

	/**
	 * Create or update a campaign — the container the links hang from.
	 *
	 * @return void
	 */
	public static function ajax_save_campaign(): void {
		self::guard();
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- self::guard() verifies the nonce.

		$id     = absint( wp_unslash( $_POST['id'] ?? 0 ) );
		$name   = sanitize_text_field( wp_unslash( $_POST['label'] ?? '' ) );
		$slug   = self::clean_value( sanitize_text_field( wp_unslash( $_POST['utm_campaign'] ?? '' ) ) );
		$target = esc_url_raw( wp_unslash( $_POST['target_url'] ?? '' ) );
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		if ( '' === $slug ) {
			$slug = self::clean_value( $name );
		}
		if ( '' === $name ) {
			$name = $slug;
		}

		if ( '' === $slug ) {
			wp_send_json_error( array( 'message' => __( 'יש לתת שם לקמפיין.', 'kivun' ) ) );
		}
		if ( ! self::valid_target( $target ) ) {
			wp_send_json_error( array( 'message' => __( 'יש לבחור יעד תקין לקמפיין (כתובת מלאה שמתחילה ב-http/https).', 'kivun' ) ) );
		}

		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$exists = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM {$wpdb->prefix}kivun_campaigns WHERE utm_campaign = %s AND id <> %d",
				$slug,
				$id
			)
		);
		if ( $exists ) {
			wp_send_json_error( array( 'message' => __( 'כבר קיים קמפיין בשם הזה.', 'kivun' ) ) );
		}

		if ( $id ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$current = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}kivun_campaigns WHERE id = %d", $id ) );
			if ( ! $current ) {
				wp_send_json_error( array( 'message' => __( 'הקמפיין לא נמצא.', 'kivun' ) ) );
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$ok = $wpdb->update(
				$wpdb->prefix . 'kivun_campaigns',
				array(
					'label'        => $name,
					'target_url'   => $target,
					'utm_campaign' => $slug,
				),
				array( 'id' => $id ),
				array( '%s', '%s', '%s' ),
				array( '%d' )
			);

			if ( false === $ok ) {
				wp_send_json_error( array( 'message' => __( 'עדכון הקמפיין נכשל.', 'kivun' ) ) );
			}

			// The identifier is part of every link built under the campaign, so
			// renaming it rewrites them all — otherwise the links keep pointing
			// at a campaign name that no longer exists.
			if ( (string) $current->utm_campaign !== $slug ) {
				self::rebuild_links( $id, $slug );
			}

			wp_send_json_success(
				array(
					'message' => __( 'הקמפיין עודכן.', 'kivun' ),
					'id'      => $id,
					'label'   => $name,
				)
			);
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$ok = $wpdb->insert(
			$wpdb->prefix . 'kivun_campaigns',
			array(
				'label'        => $name,
				'target_url'   => $target,
				'final_url'    => '',
				'utm_source'   => '',
				'utm_medium'   => '',
				'utm_campaign' => $slug,
				'utm_term'     => '',
				'utm_content'  => '',
				'created_by'   => get_current_user_id(),
			),
			array( '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d' )
		);

		if ( false === $ok ) {
			wp_send_json_error( array( 'message' => __( 'שמירת הקמפיין נכשלה.', 'kivun' ) ) );
		}
		$new_id = (int) $wpdb->insert_id;

		// The publishers ticked in the form, one link each, made with the
		// campaign — the reason the list exists.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- self::guard() verifies the nonce; cast to ids in posted_ids().
		$picked  = Kivun_Publishers::posted_ids( wp_unslash( $_POST['publishers'] ?? array() ) );
		$message = __( 'הקמפיין נוצר.', 'kivun' );
		$warning = '';
		if ( $picked ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$created = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}kivun_campaigns WHERE id = %d", $new_id ) );
			if ( $created ) {
				$result   = Kivun_Publishers::add_to_campaign( $created, $picked );
				$message .= ' ' . Kivun_Publishers::report( $result );
				$warning  = Kivun_Publishers::warning( $result );
			}
		}

		// The newspapers ticked in the form, each given a free number for a
		// month — for whoever may manage the numbers; the rest never see them.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- self::guard() verifies the nonce; cast to ids in posted_ids().
		$papers = Kivun_Newspapers::posted_ids( wp_unslash( $_POST['newspapers'] ?? array() ) );
		if ( $papers && Kivun_Newspapers::can_manage() ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$created = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}kivun_campaigns WHERE id = %d", $new_id ) );
			if ( $created ) {
				// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- self::guard() verifies the nonce; checked as a date in posted_start().
				$starts   = Kivun_Newspapers::posted_start( wp_unslash( $_POST['papers_from'] ?? '' ) );
				$result   = Kivun_Newspapers::add_to_campaign( $created, $papers, $starts );
				$message .= ' ' . Kivun_Newspapers::report( $result );
				$warning  = trim( $warning . ' ' . Kivun_Newspapers::warning( $result ) );
			}
		}

		// The id and the name go back so a caller that created this campaign
		// mid-task — assigning a phone number, say — can select it and carry
		// on, instead of reloading and losing what it had half filled in.
		wp_send_json_success(
			array(
				'message' => trim( $message ),
				'warning' => $warning,
				'id'      => $new_id,
				'label'   => $name,
			)
		);
	}

	/**
	 * Rewrite every link under a campaign after its identifier changed.
	 *
	 * @param int    $campaign_id The campaign.
	 * @param string $slug        The new utm_campaign value.
	 * @return void
	 */
	private static function rebuild_links( int $campaign_id, string $slug ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$links = $wpdb->get_results(
			$wpdb->prepare( "SELECT * FROM {$wpdb->prefix}kivun_campaign_links WHERE campaign_id = %d", $campaign_id )
		);

		foreach ( (array) $links as $link ) {
			$utm = array(
				'source'   => (string) $link->utm_source,
				'medium'   => (string) $link->utm_medium,
				'campaign' => $slug,
				'term'     => (string) $link->utm_term,
				'content'  => (string) $link->utm_content,
			);

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->update(
				$wpdb->prefix . 'kivun_campaign_links',
				array(
					'final_url' => self::build_url( (string) $link->target_url, $utm ),
					'utm_label' => self::utm_label( $utm ),
				),
				array( 'id' => (int) $link->id ),
				array( '%s', '%s' ),
				array( '%d' )
			);
		}
	}

	/**
	 * Delete a campaign and the links under it. The leads they produced are
	 * untouched — they carry their own source label.
	 *
	 * @return void
	 */
	public static function ajax_delete_campaign(): void {
		self::guard();
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- self::guard() verifies the nonce.

		$id = absint( wp_unslash( $_POST['id'] ?? 0 ) );
		if ( ! $id ) {
			wp_send_json_error();
		}

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete( $wpdb->prefix . 'kivun_campaign_links', array( 'campaign_id' => $id ), array( '%d' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete( $wpdb->prefix . 'kivun_campaigns', array( 'id' => $id ), array( '%d' ) );

		wp_send_json_success();
	}

	// ── Links ─────────────────────────────────────────────────────────────────.

	/**
	 * Add a tracking link to a campaign, or update an existing one.
	 *
	 * @return void
	 */
	public static function ajax_save_link(): void {
		self::guard();
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- self::guard() verifies the nonce.

		$id          = absint( wp_unslash( $_POST['id'] ?? 0 ) );
		$campaign_id = absint( wp_unslash( $_POST['campaign_id'] ?? 0 ) );

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$campaign = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}kivun_campaigns WHERE id = %d", $campaign_id ) );
		if ( ! $campaign ) {
			wp_send_json_error( array( 'message' => __( 'הקמפיין לא נמצא.', 'kivun' ) ) );
		}

		$label = sanitize_text_field( wp_unslash( $_POST['label'] ?? '' ) );
		// clean_promo() is the sanitizer here; sanitize_textarea_field() would
		// strip the percent-encoding out of the tracked link.
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized by clean_promo().
		$whatsapp = self::clean_promo( (string) wp_unslash( $_POST['whatsapp'] ?? '' ) );
		$target   = esc_url_raw( wp_unslash( $_POST['target_url'] ?? '' ) );
		// What the short link should be called. Blank is the normal case —
		// a code is generated rather than demanded.
		$wanted_slug = sanitize_text_field( wp_unslash( $_POST['slug'] ?? '' ) );
		// The short address the WhatsApp message was written around, where
		// one was generated for it. Carried rather than rebuilt: see below.
		$wa_short = esc_url_raw( wp_unslash( $_POST['wa_short'] ?? '' ) );
		if ( ! self::valid_target( $target ) ) {
			$target = (string) $campaign->target_url;
		}

		$utm = array(
			'source'   => self::clean_value( sanitize_text_field( wp_unslash( $_POST['utm_source'] ?? '' ) ) ),
			'medium'   => self::clean_value( sanitize_text_field( wp_unslash( $_POST['utm_medium'] ?? '' ) ) ),
			'campaign' => (string) $campaign->utm_campaign,
			'term'     => self::clean_value( sanitize_text_field( wp_unslash( $_POST['utm_term'] ?? '' ) ) ),
			'content'  => self::clean_value( sanitize_text_field( wp_unslash( $_POST['utm_content'] ?? '' ) ) ),
		);

		if ( '' === $utm['source'] ) {
			wp_send_json_error( array( 'message' => __( 'יש להזין מקור לקישור.', 'kivun' ) ) );
		}
		if ( ! self::valid_target( $target ) ) {
			wp_send_json_error( array( 'message' => __( 'יש לבחור יעד תקין לקישור.', 'kivun' ) ) );
		}

		// Two links in one campaign that resolve to the same arrival label are
		// indistinguishable in the leads table — their counts would merge.
		$utm_label = self::utm_label( $utm );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$clash = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM {$wpdb->prefix}kivun_campaign_links WHERE campaign_id = %d AND utm_label = %s AND id <> %d",
				$campaign_id,
				$utm_label,
				$id
			)
		);
		if ( $clash ) {
			wp_send_json_error(
				array(
					'message' => __( 'כבר קיים קישור זהה בקמפיין. הוסיפו "מזהה פרסום" כדי להבדיל ביניהם.', 'kivun' ),
				)
			);
		}

		$data = array(
			'campaign_id' => $campaign_id,
			'label'       => '' !== $label ? $label : $utm['source'],
			'target_url'  => $target,
			'final_url'   => self::build_url( $target, $utm ),
			'utm_source'  => $utm['source'],
			'utm_medium'  => $utm['medium'],
			'utm_term'    => $utm['term'],
			'utm_content' => $utm['content'],
			'utm_label'   => $utm_label,
			'whatsapp'    => $whatsapp,
			// Settled here rather than at display time: the code is what gets
			// shared, and a link whose code changed between two viewings of
			// the same screen would be a link somebody already sent out.
			'slug'        => Kivun_Short_Links::slug_for_save( $wanted_slug, $id ),
		);

		// The promo message is written before the link is saved, so it was
		// built around the long URL. Copying that message is how these links
		// are actually shared — which would have left the whole feature
		// doing nothing where it matters most. The long address is swapped
		// for the short one here, in the copy that gets stored.
		$data['whatsapp'] = self::shorten_in_text(
			$whatsapp,
			Kivun_Short_Links::url_for( $data['slug'] ),
			array(
				$data['final_url'],
				$id ? self::final_url_of( $id ) : '',
				// And the short address the message was actually written
				// around, where the save settled on a different code —
				// somebody else took it in between. Left alone, the message
				// would send its readers to that other person's link.
				//
				// The address itself, as the generator returned it, rather
				// than one rebuilt from the code: /go/sale rebuilt from a
				// save that resolved to /go/sale-2 is a prefix of it, and
				// replacing a prefix inside the full address yields
				// /go/sale-2-2, which is nobody's link at all.
				$wa_short,
			)
		);

		// One message for the whole campaign (see spread_promo()). Left
		// empty, the link takes the campaign's; written or pasted here, it
		// becomes the campaign's, with any other publisher's address in it
		// made this link's own.
		$short   = Kivun_Short_Links::url_for( $data['slug'] );
		$address = '' !== $short ? $short : $data['final_url'];
		if ( '' === trim( $data['whatsapp'] ) ) {
			$source = self::campaign_promo_source( $campaign_id, $id );
			if ( $source ) {
				$data['whatsapp'] = self::promo_for( $source, $address );
			}
		} else {
			$data['whatsapp'] = self::adopt_promo( $data['whatsapp'], $address, self::sibling_links( $campaign_id, $id ) );
		}

		$format = array( '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s' );

		if ( $id ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$ok = $wpdb->update(
				$wpdb->prefix . 'kivun_campaign_links',
				$data,
				array(
					'id'          => $id,
					'campaign_id' => $campaign_id,
				),
				$format,
				array( '%d', '%d' )
			);

			if ( false === $ok ) {
				wp_send_json_error( array( 'message' => __( 'עדכון הקישור נכשל.', 'kivun' ) ) );
			}

			self::spread_promo( $id );
			wp_send_json_success( array( 'message' => __( 'הקישור עודכן.', 'kivun' ) ) );
		}

		$data['created_by'] = get_current_user_id();
		$format[]           = '%d';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$ok = $wpdb->insert( $wpdb->prefix . 'kivun_campaign_links', $data, $format );

		if ( false === $ok ) {
			wp_send_json_error( array( 'message' => __( 'שמירת הקישור נכשלה.', 'kivun' ) ) );
		}

		self::spread_promo( (int) $wpdb->insert_id );

		// A publisher added by hand, kept on the fixed list for the next
		// campaign — unless it was only for this one.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- self::guard() verifies the nonce.
		if ( ! empty( $_POST['remember'] ) ) {
			Kivun_Publishers::remember(
				$data['label'],
				array(
					'source'  => $utm['source'],
					'medium'  => $utm['medium'],
					'content' => $utm['content'],
				)
			);
		}
		wp_send_json_success( array( 'message' => __( 'הקישור נוסף.', 'kivun' ) ) );
	}

	/**
	 * Add one publisher to a campaign: a link built from the campaign and the
	 * publisher's details, as a link saved from the form would be.
	 *
	 * For the publishers picked from the fixed list (Kivun_Publishers), so a
	 * campaign is given its usual publishers with a tick each rather than a
	 * form filled in again for every one. The link goes to the campaign's own
	 * destination, gets a short code of its own and the campaign's message
	 * with its address in it. A publisher whose link is already in the
	 * campaign is not added twice — two links with one arrival label could
	 * not be told apart in the leads.
	 *
	 * @param object               $campaign The campaign row.
	 * @param string               $label    The publisher's name.
	 * @param array<string,string> $fields   source, medium, content.
	 * @return int|\WP_Error The new link's id.
	 */
	public static function add_link( $campaign, string $label, array $fields ) {
		global $wpdb;

		$utm = array(
			'source'   => self::clean_value( (string) ( $fields['source'] ?? '' ) ),
			'medium'   => self::clean_value( (string) ( $fields['medium'] ?? '' ) ),
			'campaign' => (string) $campaign->utm_campaign,
			'term'     => '',
			'content'  => self::clean_value( (string) ( $fields['content'] ?? '' ) ),
		);
		if ( '' === $utm['source'] ) {
			return new \WP_Error( 'kivun_no_source', __( 'למפרסם אין מקור.', 'kivun' ) );
		}

		$target = (string) $campaign->target_url;
		if ( ! self::valid_target( $target ) ) {
			return new \WP_Error( 'kivun_no_target', __( 'לקמפיין אין יעד תקין.', 'kivun' ) );
		}

		$utm_label = self::utm_label( $utm );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$clash = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM {$wpdb->prefix}kivun_campaign_links WHERE campaign_id = %d AND utm_label = %s",
				(int) $campaign->id,
				$utm_label
			)
		);
		if ( $clash ) {
			return new \WP_Error( 'kivun_link_exists', __( 'המפרסם כבר בקמפיין.', 'kivun' ) );
		}

		$final = self::build_url( $target, $utm );
		// The column holds 700 characters, and Hebrew grows six-fold once
		// encoded into the address. Refused here, with a reason a person can
		// act on, rather than by the database with none.
		if ( mb_strlen( $final ) > 700 ) {
			return new \WP_Error( 'kivun_link_too_long', __( 'הכתובת המלאה ארוכה מדי. כדאי לקצר את מזהה הפרסום.', 'kivun' ) );
		}

		$slug     = Kivun_Short_Links::slug_for_save( '', 0 );
		$short    = Kivun_Short_Links::url_for( $slug );
		$source   = self::campaign_promo_source( (int) $campaign->id );
		$whatsapp = $source ? self::promo_for( $source, '' !== $short ? $short : $final ) : '';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$ok = $wpdb->insert(
			$wpdb->prefix . 'kivun_campaign_links',
			array(
				'campaign_id' => (int) $campaign->id,
				'label'       => '' !== trim( $label ) ? $label : $utm['source'],
				'target_url'  => $target,
				'final_url'   => $final,
				'utm_source'  => $utm['source'],
				'utm_medium'  => $utm['medium'],
				'utm_term'    => '',
				'utm_content' => $utm['content'],
				'utm_label'   => $utm_label,
				'whatsapp'    => $whatsapp,
				'slug'        => $slug,
				'created_by'  => get_current_user_id(),
			),
			array( '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d' )
		);
		if ( false === $ok ) {
			return new \WP_Error( 'kivun_link_failed', __( 'שמירת הקישור נכשלה.', 'kivun' ) );
		}

		return (int) $wpdb->insert_id;
	}

	/**
	 * Put the short link into a message written around the long one.
	 *
	 * Only exact addresses are swapped — the one just built, and the one the
	 * link had before an edit changed its parameters. Nothing is guessed at
	 * by pattern: a message is somebody's own writing, and a regular
	 * expression loose enough to catch a URL it had not been given is loose
	 * enough to eat a sentence.
	 *
	 * @param string            $text  The message.
	 * @param string            $short The short link, or '' when there is none.
	 * @param array<int,string> $long  Addresses to replace.
	 * @return string
	 */
	public static function shorten_in_text( string $text, string $short, array $long ): string {
		if ( '' === trim( $text ) || '' === trim( $short ) ) {
			return $text;
		}

		foreach ( array_unique( array_filter( array_map( 'trim', $long ) ) ) as $address ) {
			$text = str_replace( $address, $short, $text );
		}

		return $text;
	}

	/**
	 * The full address a link had before this save.
	 *
	 * @param int $id The link.
	 * @return string
	 */
	private static function final_url_of( int $id ): string {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (string) $wpdb->get_var(
			$wpdb->prepare( "SELECT final_url FROM {$wpdb->prefix}kivun_campaign_links WHERE id = %d", $id )
		);
	}

	/**
	 * Save just the WhatsApp message of one link.
	 *
	 * Rewording a promo is the most frequent change of all, and it changes
	 * nothing about the link itself — so it is saved on its own rather than by
	 * resubmitting the whole link and rebuilding its URL.
	 *
	 * @return void
	 */
	public static function ajax_save_whatsapp(): void {
		self::guard();

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- self::guard() verifies the nonce.
		$id = absint( wp_unslash( $_POST['id'] ?? 0 ) );
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized by clean_promo().
		$text = self::clean_promo( (string) wp_unslash( $_POST['whatsapp'] ?? '' ) );
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$link = $id ? $wpdb->get_row( $wpdb->prepare( "SELECT id, campaign_id, slug, final_url FROM {$wpdb->prefix}kivun_campaign_links WHERE id = %d", $id ) ) : null;
		if ( ! $link ) {
			wp_send_json_error( array( 'message' => __( 'הקישור לא נמצא.', 'kivun' ) ) );
		}

		// Rewording a promo is the most frequent change there is, and the
		// reworded copy is built around the long URL just as the first one
		// was — so the swap happens here too, not only on the full save.
		$text = self::shorten_in_text(
			$text,
			Kivun_Short_Links::url_for( Kivun_Short_Links::slug_of( $id ) ),
			array( self::final_url_of( $id ) )
		);
		// A message pasted from another publisher's row carries their
		// address; here it is this link's.
		$text = self::adopt_promo( $text, self::link_address( $link ), self::sibling_links( (int) $link->campaign_id, $id ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$ok = $wpdb->update(
			$wpdb->prefix . 'kivun_campaign_links',
			array( 'whatsapp' => $text ),
			array( 'id' => $id ),
			array( '%s' ),
			array( '%d' )
		);

		if ( false === $ok ) {
			wp_send_json_error( array( 'message' => __( 'שמירת ההודעה נכשלה.', 'kivun' ) ) );
		}

		// The campaign's message, so every publisher's copy changes with it.
		// Sent back, so the other rows on the screen show it without a reload.
		$messages = self::spread_promo( $id );
		$others   = count( $messages ) - 1;

		wp_send_json_success(
			array(
				'message'  => self::spread_note( '' !== trim( $text ) ? $others : 0 ),
				'messages' => $messages,
			)
		);
	}

	/**
	 * What a save from a publisher's row says it did.
	 *
	 * @param int $others How many other links of the campaign took the message.
	 * @return string
	 */
	private static function spread_note( int $others ): string {
		if ( $others <= 0 ) {
			return __( 'ההודעה נשמרה.', 'kivun' );
		}
		if ( 1 === $others ) {
			return __( 'ההודעה נשמרה, ועודכנה גם אצל המפרסם הנוסף בקמפיין.', 'kivun' );
		}
		/* translators: %d: how many other links of the campaign took the message. */
		return sprintf( __( 'ההודעה נשמרה, ועודכנה גם אצל %d המפרסמים הנוספים בקמפיין.', 'kivun' ), $others );
	}

	/**
	 * Delete a single tracking link.
	 *
	 * @return void
	 */
	public static function ajax_delete_link(): void {
		self::guard();
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- self::guard() verifies the nonce.

		$id = absint( wp_unslash( $_POST['id'] ?? 0 ) );
		if ( ! $id ) {
			wp_send_json_error();
		}

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete( $wpdb->prefix . 'kivun_campaign_links', array( 'id' => $id ), array( '%d' ) );

		wp_send_json_success();
	}

	// ── One message for the whole campaign ────────────────────────────────────.
	//
	// The client's rule: every publisher of a campaign sends the same message.
	// The words are the campaign's; the one thing that differs from link to
	// link is the address in them, which has to be the publisher's own or the
	// campaign cannot tell who sent whom. So each link still stores its own
	// copy — the one its copy and share buttons send — and the copies are
	// kept the same, each with its own address:
	//
	// - a new link takes the message of the first link that has one;
	// - a message changed on any link is written to all of them.

	/**
	 * Every address a link is shared under: its short link and its full
	 * tagged URL. A message may carry either, depending on when it was made.
	 *
	 * @param object $link A link row (slug, final_url).
	 * @return array<int,string>
	 */
	private static function link_addresses( $link ): array {
		return array_values(
			array_filter(
				array(
					Kivun_Short_Links::url_for( (string) ( $link->slug ?? '' ) ),
					(string) ( $link->final_url ?? '' ),
				)
			)
		);
	}

	/**
	 * The address a link's message carries: its short link, or the full URL
	 * where it has no short code.
	 *
	 * @param object $link A link row (slug, final_url).
	 * @return string
	 */
	private static function link_address( $link ): string {
		$short = Kivun_Short_Links::url_for( (string) ( $link->slug ?? '' ) );
		return '' !== $short ? $short : (string) ( $link->final_url ?? '' );
	}

	/**
	 * Put one address where others are, in a message.
	 *
	 * Whole addresses only. A short code can be another's with something
	 * added — /go/sale and /go/sale-2 are two publishers of one campaign
	 * whenever the first code was taken — and a plain replace of the first
	 * inside the second would make a third address belonging to nobody. An
	 * address followed by more of a URL is left alone; one followed by the
	 * full stop that ends a sentence is still replaced.
	 *
	 * @param string            $text The message.
	 * @param array<int,string> $from Addresses to replace.
	 * @param string            $to   The address to put in their place.
	 * @return string
	 */
	public static function swap_address( string $text, array $from, string $to ): string {
		if ( '' === trim( $to ) ) {
			return $text;
		}

		foreach ( array_unique( array_filter( array_map( 'trim', $from ) ) ) as $address ) {
			if ( $address === $to ) {
				continue;
			}
			$text = (string) preg_replace_callback(
				'@' . preg_quote( $address, '@' ) . '(?![\w\-/~%?=&#+])(?!\.\w)@',
				static function () use ( $to ): string {
					return $to;
				},
				$text
			);
		}
		return $text;
	}

	/**
	 * The campaign's message: the one on its first link to have one.
	 *
	 * @param int $campaign_id The campaign.
	 * @param int $except      A link not to take it from — the one being saved.
	 * @return object|null The link carrying it (id, slug, final_url, whatsapp).
	 */
	public static function campaign_promo_source( int $campaign_id, int $except = 0 ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT id, slug, final_url, whatsapp FROM {$wpdb->prefix}kivun_campaign_links
				 WHERE campaign_id = %d AND id <> %d AND TRIM( COALESCE( whatsapp, '' ) ) <> ''
				 ORDER BY id ASC LIMIT 1",
				$campaign_id,
				$except
			)
		);
		return $row ? $row : null;
	}

	/**
	 * The campaign's message as one link sends it: the same words, that
	 * link's address in place of the address it was taken with.
	 *
	 * @param object $source  The link the message is on (slug, final_url, whatsapp).
	 * @param string $address The address it should carry instead.
	 * @return string
	 */
	public static function promo_for( $source, string $address ): string {
		return self::swap_address( self::clean_promo( (string) $source->whatsapp ), self::link_addresses( $source ), $address );
	}

	/**
	 * The other links of a link's campaign.
	 *
	 * @param int $campaign_id The campaign.
	 * @param int $except      The link itself.
	 * @return array<int,object> Rows of id, slug, final_url, whatsapp.
	 */
	private static function sibling_links( int $campaign_id, int $except ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, slug, final_url, whatsapp FROM {$wpdb->prefix}kivun_campaign_links WHERE campaign_id = %d AND id <> %d ORDER BY id ASC",
				$campaign_id,
				$except
			)
		);
	}

	/**
	 * A message pasted from another publisher of the campaign, made this
	 * link's own: any of their addresses in it becomes this link's.
	 *
	 * @param string            $text     The message.
	 * @param string            $address  This link's address.
	 * @param array<int,object> $siblings The campaign's other links.
	 * @return string
	 */
	private static function adopt_promo( string $text, string $address, array $siblings ): string {
		foreach ( $siblings as $sibling ) {
			$text = self::swap_address( $text, self::link_addresses( $sibling ), $address );
		}
		return $text;
	}

	/**
	 * Write one link's message to every other link of its campaign, each
	 * with its own address in it.
	 *
	 * An empty message is not spread: clearing one link's box is not a
	 * reason to empty everybody else's.
	 *
	 * @param int $link_id The link whose message is now the campaign's.
	 * @return array<int,string> Link id => the message it carries now, this one included.
	 */
	public static function spread_promo( int $link_id ): array {
		global $wpdb;
		$table = $wpdb->prefix . 'kivun_campaign_links';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$link = $wpdb->get_row( $wpdb->prepare( "SELECT id, campaign_id, slug, final_url, whatsapp FROM {$wpdb->prefix}kivun_campaign_links WHERE id = %d", $link_id ) );
		if ( ! $link ) {
			return array();
		}

		$text = (string) $link->whatsapp;
		$out  = array( (int) $link->id => $text );
		if ( '' === trim( $text ) ) {
			return $out;
		}

		foreach ( self::sibling_links( (int) $link->campaign_id, (int) $link->id ) as $sibling ) {
			$copy = self::swap_address( $text, self::link_addresses( $link ), self::link_address( $sibling ) );
			if ( $copy !== (string) $sibling->whatsapp ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->update( $table, array( 'whatsapp' => $copy ), array( 'id' => (int) $sibling->id ), array( '%s' ), array( '%d' ) );
			}
			$out[ (int) $sibling->id ] = $copy;
		}

		return $out;
	}

	/**
	 * Bring every campaign to one message: its first link's.
	 *
	 * For campaigns made before the rule, whose links were each given a
	 * message of their own. Run once, on the upgrade.
	 *
	 * @return void
	 */
	public static function unify_promos(): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$ids = $wpdb->get_col(
			"SELECT MIN( id ) FROM {$wpdb->prefix}kivun_campaign_links
			 WHERE TRIM( COALESCE( whatsapp, '' ) ) <> '' GROUP BY campaign_id"
		);
		foreach ( array_map( 'absint', (array) $ids ) as $first ) {
			self::spread_promo( $first );
		}
	}

	// ── WhatsApp promo per link ───────────────────────────────────────────────.

	/**
	 * The content fields behind a campaign's destination.
	 *
	 * The campaign points at a page, and that page is usually one of ours, so
	 * its own title and details are the material a promo should be written
	 * from. When the destination is not a local post — an external page, say —
	 * only the campaign name is known, and the promo is written from that.
	 *
	 * @param object $campaign The campaign row.
	 * @return array<string,string>
	 */
	private static function target_fields( $campaign ): array {
		$fields = array(
			'type'     => '',
			'title'    => (string) $campaign->label,
			'short'    => '',
			'audience' => '',
			'duration' => '',
			'cost'     => '',
			'date'     => '',
			'location' => '',
		);

		$post_id = url_to_postid( (string) $campaign->target_url );
		if ( ! $post_id ) {
			return $fields;
		}

		$type_keys = array(
			'kivun_workshop' => 'landing',
			'kivun_course'   => 'course',
			'kivun_session'  => 'session',
			'kivun_event'    => 'event',
		);
		$post_type = (string) get_post_type( $post_id );

		$meta = static function ( $key ) use ( $post_id ) {
			return (string) get_post_meta( $post_id, $key, true );
		};

		$fields['type']  = $type_keys[ $post_type ] ?? '';
		$fields['title'] = get_the_title( $post_id );

		// Each type keeps the same information under its own keys, so the first
		// one that holds a value is the one this post uses.
		foreach ( array(
			'short'    => array( '_kivun_lp_short', '_kivun_session_short', '_kivun_event_short' ),
			'audience' => array( '_kivun_target_audience', '_kivun_ws_audience', '_kivun_session_audience', '_kivun_event_audience' ),
			'duration' => array( '_kivun_duration', '_kivun_ws_duration', '_kivun_session_duration' ),
			'cost'     => array( '_kivun_price', '_kivun_lp_cost', '_kivun_session_cost', '_kivun_event_cost' ),
			'date'     => array( '_kivun_schedule', '_kivun_ws_date', '_kivun_session_date', '_kivun_event_time' ),
			'location' => array( '_kivun_session_location', '_kivun_ws_location', '_kivun_event_location' ),
		) as $field => $keys ) {
			foreach ( $keys as $key ) {
				$value = $meta( $key );
				if ( '' !== trim( $value ) ) {
					$fields[ $field ] = $value;
					break;
				}
			}
		}

		if ( '' === trim( $fields['short'] ) ) {
			$fields['short'] = (string) get_the_excerpt( $post_id );
		}

		// These come straight out of rich-text fields and hold markup. A promo
		// is plain text — WhatsApp has no tags — and the markup does more than
		// show through: handed to the model as if it were prose, it comes back
		// imitated, so the message it writes is wrapped in tags of its own.
		foreach ( $fields as $key => $value ) {
			if ( 'type' !== $key ) {
				$fields[ $key ] = Kivun_AI_Content::plain_text( (string) $value );
			}
		}

		return $fields;
	}

	/**
	 * Draft a WhatsApp promo carrying one link's own tracked URL.
	 *
	 * The point of writing it here rather than in the content editor is the
	 * link: a promo sent by one publisher has to carry that publisher's URL, or
	 * every message leads to the same untagged page and the campaign cannot
	 * tell them apart.
	 *
	 * @return void
	 */
	public static function ajax_whatsapp(): void {
		self::guard();
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- self::guard() verifies the nonce.

		$campaign_id = absint( wp_unslash( $_POST['campaign_id'] ?? 0 ) );

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$campaign = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}kivun_campaigns WHERE id = %d", $campaign_id ) );
		if ( ! $campaign ) {
			wp_send_json_error( array( 'message' => __( 'הקמפיין לא נמצא.', 'kivun' ) ) );
		}

		$target = esc_url_raw( wp_unslash( $_POST['target_url'] ?? '' ) );
		if ( ! self::valid_target( $target ) ) {
			$target = (string) $campaign->target_url;
		}

		$utm     = array(
			'source'   => self::clean_value( sanitize_text_field( wp_unslash( $_POST['utm_source'] ?? '' ) ) ),
			'medium'   => self::clean_value( sanitize_text_field( wp_unslash( $_POST['utm_medium'] ?? '' ) ) ),
			'campaign' => (string) $campaign->utm_campaign,
			'content'  => self::clean_value( sanitize_text_field( wp_unslash( $_POST['utm_content'] ?? '' ) ) ),
		);
		$link_id = absint( wp_unslash( $_POST['link_id'] ?? 0 ) );
		// The code the form is showing — the same value its save sends.
		$wanted_slug = sanitize_text_field( wp_unslash( $_POST['slug'] ?? '' ) );
		// A new message asked for over the one in the box, which on save
		// becomes every publisher's.
		$fresh = ! empty( $_POST['fresh'] );
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		if ( '' === $utm['source'] ) {
			wp_send_json_error( array( 'message' => __( 'יש להזין מקור לפני יצירת ההודעה, כדי שהקישור יהיה מסומן.', 'kivun' ) ) );
		}

		$fields = self::target_fields( $campaign );

		// Written around the short link rather than the long one.
		//
		// The message is the thing that gets sent, and a tracked URL is three
		// lines of percent-encoded Hebrew in it — which is what the short
		// links were built for. Swapping it in at save time, as this used to
		// rely on, came too late: what the writer reads, approves and often
		// copies straight out of the box is this text, here.
		//
		// The code is settled the same way the save settles it, from the same
		// value the form sends — and then sent back, so the form can put it
		// in its field and the save stores the very code the message names.
		//
		// Without that, a link from before the short codes existed has none
		// to keep and none typed, so this would draw one at random for the
		// message and the save would draw a second one for the row. Every
		// one of those messages would have pointed at a code belonging to
		// nobody, and the only sign would be the person who clicked it.
		$slug          = Kivun_Short_Links::slug_for_save( $wanted_slug, $link_id );
		$short         = Kivun_Short_Links::url_for( $slug );
		$fields['url'] = '' !== $short ? $short : self::build_url( $target, $utm );

		// The campaign already has a message: this publisher gets the same
		// one, with their own address in it, rather than a new wording of
		// its own. A new one only when it is asked for over what is there.
		$source = $fresh ? null : self::campaign_promo_source( $campaign_id, $link_id );
		if ( $source ) {
			wp_send_json_success(
				array(
					'text'   => self::promo_for( $source, $fields['url'] ),
					'url'    => $fields['url'],
					'slug'   => $slug,
					'source' => 'campaign',
					'notice' => __( 'זו ההודעה של הקמפיין, עם הקישור של המפרסם הזה — אותה הודעה אצל כל המפרסמים.', 'kivun' ),
				)
			);
		}

		if ( '' === trim( (string) Kivun_Admin_Settings::get( 'openai_api_key', '' ) ) ) {
			wp_send_json_success(
				array(
					'text'   => Kivun_AI_Content::whatsapp_template( $fields ),
					'url'    => $fields['url'],
					'slug'   => $slug,
					'source' => 'template',
				)
			);
		}

		$text = Kivun_AI_Content::generate_whatsapp( $fields );
		if ( is_wp_error( $text ) ) {
			// A failed call should still leave something usable in the box.
			wp_send_json_success(
				array(
					'text'   => Kivun_AI_Content::whatsapp_template( $fields ),
					'url'    => $fields['url'],
					'slug'   => $slug,
					'source' => 'template',
					'notice' => $text->get_error_message(),
				)
			);
		}

		wp_send_json_success(
			array(
				'text'   => $text,
				'url'    => $fields['url'],
				'slug'   => $slug,
				'source' => 'ai',
			)
		);
	}

	// ── Reporting ─────────────────────────────────────────────────────────────.

	/**
	 * All campaigns, the ones in use first and newest first within each.
	 *
	 * Archived ones come back too, at the end: the screen shows them in a
	 * section of their own rather than hiding them, and everything that
	 * reports on a campaign reports on all of them.
	 *
	 * @return array<int,object>
	 */
	public static function all(): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return $wpdb->get_results(
			"SELECT * FROM {$wpdb->prefix}kivun_campaigns ORDER BY archived ASC, created_at DESC, id DESC"
		);
	}

	/**
	 * Whether a campaign row has been put away.
	 *
	 * @param object $campaign The row.
	 * @return bool
	 */
	public static function is_archived( $campaign ): bool {
		return ! empty( $campaign->archived );
	}

	/**
	 * AJAX: put a campaign away, or bring it back.
	 *
	 * Listing only. The campaign's links keep redirecting, its short codes
	 * keep working, and every lead that arrives through one keeps counting
	 * against it — those are matched on the UTM values a visitor carries,
	 * which know nothing about this flag. A campaign whose links are out in
	 * the world cannot be switched off by tidying the screen, and should
	 * not be.
	 *
	 * @return void
	 */
	public static function ajax_archive(): void {
		self::guard();

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- self::guard() verifies the nonce.
		$id       = absint( wp_unslash( $_POST['id'] ?? 0 ) );
		$archived = ! empty( $_POST['archived'] ) ? 1 : 0;
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		if ( ! $id ) {
			wp_send_json_error( array( 'message' => __( 'הקמפיין לא נמצא.', 'kivun' ) ) );
		}

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$ok = $wpdb->update(
			$wpdb->prefix . 'kivun_campaigns',
			array( 'archived' => $archived ),
			array( 'id' => $id ),
			array( '%d' ),
			array( '%d' )
		);

		if ( false === $ok ) {
			wp_send_json_error( array( 'message' => __( 'הפעולה נכשלה. נסו שוב.', 'kivun' ) ) );
		}

		wp_send_json_success(
			array(
				'message' => $archived
					? __( 'הקמפיין הועבר לארכיון.', 'kivun' )
					: __( 'הקמפיין הוחזר.', 'kivun' ),
			)
		);
	}

	/**
	 * Every link, grouped by the campaign it belongs to.
	 *
	 * @return array<int,array<int,object>>
	 */
	public static function links_by_campaign(): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results( "SELECT * FROM {$wpdb->prefix}kivun_campaign_links ORDER BY id ASC" );

		$out = array();
		foreach ( $rows as $row ) {
			// Cleaned here rather than at each place that shows it. A promo
			// saved by an earlier release still holds its markup, and a reader
			// that forgets to strip it is how it reached the screen before.
			$row->whatsapp                    = self::clean_promo( (string) $row->whatsapp );
			$out[ (int) $row->campaign_id ][] = $row;
		}
		return $out;
	}

	/**
	 * How many leads arrived through each link.
	 *
	 * Leads now record their utm_* values in columns of their own, so a link is
	 * matched on the values themselves — campaign, source, medium and content —
	 * rather than on the rendered "a / b / c" label they used to be compared
	 * by. That label dropped empty values, so its parts could not be told
	 * apart with certainty, and it changed whenever a link was edited.
	 *
	 * Leads captured before those columns existed are still matched the old
	 * way, on the label at the end of their source text.
	 *
	 * @param string $from Optional Y-m-d, counting leads from this day on.
	 * @param string $to   Optional Y-m-d, counting leads up to and including it.
	 * @return array<int,int> Lead count keyed by link id.
	 */
	public static function link_lead_counts( string $from = '', string $to = '' ): array {
		global $wpdb;

		// The dates belong in the join rather than a WHERE: a link with no
		// leads in the period has to stay in the result with a zero, and a
		// WHERE on the lead's date would drop the row with it.
		$period = '';
		$args   = array();
		if ( '' !== $from ) {
			$period .= ' AND r.created_at >= %s';
			$args[]  = $from . ' 00:00:00';
		}
		if ( '' !== $to ) {
			$period .= ' AND r.created_at <= %s';
			$args[]  = $to . ' 23:59:59';
		}

		$sql = "SELECT l.id AS link_id, COUNT(r.id) AS total
			 FROM {$wpdb->prefix}kivun_campaign_links l
			 INNER JOIN {$wpdb->prefix}kivun_campaigns c ON c.id = l.campaign_id
			 LEFT JOIN {$wpdb->prefix}kivun_registrations r ON (
			     (
			       r.utm_campaign <> ''
			       AND r.utm_campaign = c.utm_campaign
			       AND r.utm_source   = l.utm_source
			       AND r.utm_medium   = l.utm_medium
			       AND r.utm_content  = l.utm_content
			     )
			     OR (
			       r.utm_campaign = ''
			       AND l.utm_label <> ''
			       AND r.source LIKE CONCAT('%UTM: ', l.utm_label)
			     )
			 ){$period}
			 GROUP BY l.id";

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		$rows = $wpdb->get_results( $args ? $wpdb->prepare( $sql, $args ) : $sql );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

		$counts = array();
		foreach ( (array) $rows as $row ) {
			$counts[ (int) $row->link_id ] = (int) $row->total;
		}
		return $counts;
	}

	/**
	 * How many tracked calls each campaign brought.
	 *
	 * A number, from a table whose rows hold the caller's own phone number.
	 * The count is a campaign's result and belongs beside its enquiries;
	 * the rows behind it belong to the people who dialled, and stay in the
	 * call log where the permission to read them lives.
	 *
	 * @param string $from Optional Y-m-d, counting calls from this day on.
	 * @param string $to   Optional Y-m-d, up to and including it.
	 * @return array<int,int> Call count keyed by campaign id.
	 */
	public static function campaign_call_counts( string $from = '', string $to = '' ): array {
		global $wpdb;

		$period = '';
		$args   = array();
		if ( '' !== $from ) {
			$period .= ' AND k.started_at >= %s';
			$args[]  = $from . ' 00:00:00';
		}
		if ( '' !== $to ) {
			$period .= ' AND k.started_at <= %s';
			$args[]  = $to . ' 23:59:59';
		}

		// The dates sit in the join for the same reason they do on the lead
		// count: a campaign with no calls in the period keeps its row and
		// reports zero, rather than dropping out of the report entirely.
		$sql = "SELECT a.campaign_id, COUNT( k.id ) AS total
			 FROM {$wpdb->prefix}kivun_phone_assignments a
			 LEFT JOIN {$wpdb->prefix}kivun_calls k ON k.assignment_id = a.id{$period}
			 WHERE a.campaign_id > 0
			 GROUP BY a.campaign_id";

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		$rows = $wpdb->get_results( $args ? $wpdb->prepare( $sql, $args ) : $sql );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

		$counts = array();
		foreach ( (array) $rows as $row ) {
			$counts[ (int) $row->campaign_id ] = (int) $row->total;
		}

		return $counts;
	}

	/**
	 * How many leads a campaign brought in total, counted on the campaign
	 * itself rather than by summing its links.
	 *
	 * The two can differ, and the difference is worth seeing: a lead that
	 * arrived tagged with the campaign but through a link that was since
	 * edited or deleted belongs to the campaign and to no row under it. Summing
	 * the rows alone would quietly lose it.
	 *
	 * @return array<int,int> Lead count keyed by campaign id.
	 */
	public static function campaign_lead_counts(): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			"SELECT c.id AS campaign_id, COUNT(r.id) AS total
			 FROM {$wpdb->prefix}kivun_campaigns c
			 LEFT JOIN {$wpdb->prefix}kivun_registrations r
			   ON r.utm_campaign <> '' AND r.utm_campaign = c.utm_campaign
			 GROUP BY c.id"
		);

		$counts = array();
		foreach ( (array) $rows as $row ) {
			$counts[ (int) $row->campaign_id ] = (int) $row->total;
		}
		return $counts;
	}
}
