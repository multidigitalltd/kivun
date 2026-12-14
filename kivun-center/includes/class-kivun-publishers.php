<?php
/**
 * The fixed list of publishers a campaign is spread through.
 *
 * Most campaigns go out through the same people and places. Each was typed
 * in again under every campaign — name, source, medium, an id — and a typo
 * in any of them split one publisher across two rows of every report. The
 * list keeps them once: a campaign ticks the ones it wants, and each ticked
 * publisher becomes a link under it with everything filled in.
 *
 * A link copies what it needs when it is made. Editing or removing a
 * publisher here changes no link already made: those links have been sent
 * out, and their leads are counted by the details they were made with.
 *
 * @package Kivun
 */

defined( 'ABSPATH' ) || exit;

/**
 * The publishers list, and adding its publishers to a campaign.
 */
class Kivun_Publishers {

	/**
	 * Register the AJAX handlers.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_action( 'wp_ajax_kivun_save_publisher', array( __CLASS__, 'ajax_save' ) );
		add_action( 'wp_ajax_kivun_delete_publisher', array( __CLASS__, 'ajax_delete' ) );
		add_action( 'wp_ajax_kivun_add_publishers', array( __CLASS__, 'ajax_add_to_campaign' ) );
	}

	/**
	 * Every publisher on the list, by name.
	 *
	 * @return array<int,object> Rows of id, label, utm_source, utm_medium, utm_content.
	 */
	public static function all(): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (array) $wpdb->get_results(
			"SELECT id, label, utm_source, utm_medium, utm_content FROM {$wpdb->prefix}kivun_publishers ORDER BY label ASC, id ASC"
		);
	}

	/**
	 * A publisher's details as a campaign link wants them.
	 *
	 * @param object $publisher A row.
	 * @return array{source:string,medium:string,content:string}
	 */
	public static function fields( $publisher ): array {
		return array(
			'source'  => (string) $publisher->utm_source,
			'medium'  => (string) $publisher->utm_medium,
			'content' => (string) $publisher->utm_content,
		);
	}

	/**
	 * The arrival label a publisher's link would have in a campaign — the
	 * same string the campaign's links are told apart by.
	 *
	 * @param object $publisher A row.
	 * @param string $campaign  The campaign's utm_campaign.
	 * @return string
	 */
	public static function label_in( $publisher, string $campaign ): string {
		return Kivun_Campaigns::utm_label( self::fields( $publisher ) + array( 'campaign' => $campaign ) );
	}

	/**
	 * The publishers of the list already in a campaign.
	 *
	 * Told by the link's arrival label rather than by a mark on the link, so
	 * a publisher added by hand before the list existed — the same source,
	 * medium and id — counts as already there too.
	 *
	 * @param array<int,object> $publishers The list.
	 * @param object            $campaign   The campaign row.
	 * @param array<int,object> $links      Its links (utm_label).
	 * @return array<int,bool> Publisher id => true, for those in it.
	 */
	public static function in_campaign( array $publishers, $campaign, array $links ): array {
		$labels = array();
		foreach ( $links as $link ) {
			$labels[ (string) $link->utm_label ] = true;
		}

		$in = array();
		foreach ( $publishers as $publisher ) {
			if ( isset( $labels[ self::label_in( $publisher, (string) $campaign->utm_campaign ) ] ) ) {
				$in[ (int) $publisher->id ] = true;
			}
		}
		return $in;
	}

	/**
	 * The publisher ids a request ticked: a list, or the same ids joined by
	 * commas, which is how the console's forms send them.
	 *
	 * @param mixed $raw The posted value.
	 * @return array<int,int>
	 */
	public static function posted_ids( $raw ): array {
		$list = is_array( $raw ) ? $raw : explode( ',', (string) $raw );
		return array_values( array_unique( array_filter( array_map( 'absint', $list ) ) ) );
	}

	/**
	 * A publisher's details, read from a request and cleaned as a link's are.
	 *
	 * @param array<string,mixed> $input The posted values.
	 * @return array{label:string,source:string,medium:string,content:string}
	 */
	private static function read( array $input ): array {
		$out = array(
			'label'   => sanitize_text_field( (string) ( $input['label'] ?? '' ) ),
			'source'  => Kivun_Campaigns::clean_value( (string) ( $input['utm_source'] ?? '' ) ),
			'medium'  => Kivun_Campaigns::clean_value( (string) ( $input['utm_medium'] ?? '' ) ),
			'content' => Kivun_Campaigns::clean_value( (string) ( $input['utm_content'] ?? '' ) ),
		);
		if ( '' === trim( $out['label'] ) ) {
			$out['label'] = $out['source'];
		}
		return $out;
	}

	/**
	 * The publisher already on the list with these details, if any: one
	 * source, medium and id is one publisher, however it is named.
	 *
	 * @param array<string,string> $details source, medium, content.
	 * @param int                  $except  A publisher not to count — the one being edited.
	 * @return int Its id, or 0.
	 */
	private static function find( array $details, int $except = 0 ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM {$wpdb->prefix}kivun_publishers WHERE utm_source = %s AND utm_medium = %s AND utm_content = %s AND id <> %d",
				$details['source'],
				$details['medium'],
				$details['content'],
				$except
			)
		);
	}

	/**
	 * Keep a publisher on the list, unless it is there already.
	 *
	 * For one added to a campaign by hand with "save to the list" ticked.
	 *
	 * @param string               $label   Its name.
	 * @param array<string,string> $details source, medium, content — already cleaned.
	 * @return int Its id on the list.
	 */
	public static function remember( string $label, array $details ): int {
		$details = array(
			'source'  => (string) ( $details['source'] ?? '' ),
			'medium'  => (string) ( $details['medium'] ?? '' ),
			'content' => (string) ( $details['content'] ?? '' ),
		);
		if ( '' === $details['source'] ) {
			return 0;
		}

		$known = self::find( $details );
		if ( $known ) {
			return $known;
		}

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->insert(
			$wpdb->prefix . 'kivun_publishers',
			array(
				'label'       => '' !== trim( $label ) ? $label : $details['source'],
				'utm_source'  => $details['source'],
				'utm_medium'  => $details['medium'],
				'utm_content' => $details['content'],
				'created_by'  => get_current_user_id(),
			),
			array( '%s', '%s', '%s', '%s', '%d' )
		);
		return (int) $wpdb->insert_id;
	}

	/**
	 * Add publishers from the list to a campaign, one link each.
	 *
	 * @param object         $campaign The campaign row.
	 * @param array<int,int> $ids      Publisher ids.
	 * @return array{added:array<int,string>,skipped:array<int,string>} Names added, and names
	 *                                                                    already in the campaign.
	 */
	public static function add_to_campaign( $campaign, array $ids ): array {
		$out = array(
			'added'   => array(),
			'skipped' => array(),
		);
		$ids = array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) );
		if ( ! $ids ) {
			return $out;
		}

		global $wpdb;
		$marks = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $marks is one placeholder per id.
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, label, utm_source, utm_medium, utm_content FROM {$wpdb->prefix}kivun_publishers WHERE id IN ( {$marks} ) ORDER BY label ASC, id ASC", $ids ) );

		foreach ( $rows as $publisher ) {
			$made = Kivun_Campaigns::add_link( $campaign, (string) $publisher->label, self::fields( $publisher ) );
			if ( is_wp_error( $made ) ) {
				$out['skipped'][] = (string) $publisher->label;
				continue;
			}
			$out['added'][] = (string) $publisher->label;
		}
		return $out;
	}

	/**
	 * What adding publishers to a campaign says it did.
	 *
	 * @param array{added:array<int,string>,skipped:array<int,string>} $result What add_to_campaign() did.
	 * @return string
	 */
	public static function report( array $result ): string {
		$parts = array();
		$added = count( $result['added'] );
		if ( 1 === $added ) {
			$parts[] = __( 'מפרסם אחד נוסף לקמפיין.', 'kivun' );
		} elseif ( $added > 1 ) {
			/* translators: %d: how many publishers were added. */
			$parts[] = sprintf( __( '%d מפרסמים נוספו לקמפיין.', 'kivun' ), $added );
		}
		if ( $result['skipped'] ) {
			/* translators: %s: publisher names. */
			$parts[] = sprintf( __( 'כבר היו בקמפיין: %s.', 'kivun' ), implode( ', ', $result['skipped'] ) );
		}
		return implode( ' ', $parts );
	}

	// ── AJAX ──────────────────────────────────────────────────────────────────.

	/**
	 * The same bar as the campaigns themselves.
	 *
	 * @return void
	 */
	private static function guard(): void {
		check_ajax_referer( 'kivun_nonce', 'nonce' );

		if ( ! Kivun_Campaigns::can_manage() ) {
			wp_send_json_error( array( 'message' => __( 'אין לך הרשאה לנהל קמפיינים.', 'kivun' ) ) );
		}
	}

	/**
	 * Add a publisher to the list, or edit one.
	 *
	 * @return void
	 */
	public static function ajax_save(): void {
		self::guard();

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- self::guard() verifies the nonce.
		$id = absint( wp_unslash( $_POST['id'] ?? 0 ) );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce verified above; each value is cleaned in read().
		$details = self::read( (array) wp_unslash( $_POST ) );

		if ( '' === $details['source'] ) {
			wp_send_json_error( array( 'message' => __( 'יש להזין מקור למפרסם.', 'kivun' ) ) );
		}
		if ( self::find( $details, $id ) ) {
			wp_send_json_error( array( 'message' => __( 'כבר יש ברשימה מפרסם עם אותו מקור, מדיום ומזהה פרסום.', 'kivun' ) ) );
		}

		global $wpdb;
		$data   = array(
			'label'       => $details['label'],
			'utm_source'  => $details['source'],
			'utm_medium'  => $details['medium'],
			'utm_content' => $details['content'],
		);
		$format = array( '%s', '%s', '%s', '%s' );

		if ( $id ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$ok = $wpdb->update( $wpdb->prefix . 'kivun_publishers', $data, array( 'id' => $id ), $format, array( '%d' ) );
			if ( false === $ok ) {
				wp_send_json_error( array( 'message' => __( 'עדכון המפרסם נכשל.', 'kivun' ) ) );
			}
			wp_send_json_success( array( 'message' => __( 'המפרסם עודכן. קישורים שכבר נוצרו בקמפיינים לא משתנים.', 'kivun' ) ) );
		}

		$data['created_by'] = get_current_user_id();
		$format[]           = '%d';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$ok = $wpdb->insert( $wpdb->prefix . 'kivun_publishers', $data, $format );
		if ( false === $ok ) {
			wp_send_json_error( array( 'message' => __( 'שמירת המפרסם נכשלה.', 'kivun' ) ) );
		}
		wp_send_json_success( array( 'message' => __( 'המפרסם נוסף לרשימה.', 'kivun' ) ) );
	}

	/**
	 * Take a publisher off the list. Its links in campaigns stay.
	 *
	 * @return void
	 */
	public static function ajax_delete(): void {
		self::guard();

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- self::guard() verifies the nonce.
		$id = absint( wp_unslash( $_POST['id'] ?? 0 ) );
		if ( ! $id ) {
			wp_send_json_error();
		}

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete( $wpdb->prefix . 'kivun_publishers', array( 'id' => $id ), array( '%d' ) );
		wp_send_json_success();
	}

	/**
	 * Add the publishers ticked on a campaign to it.
	 *
	 * @return void
	 */
	public static function ajax_add_to_campaign(): void {
		self::guard();

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- self::guard() verifies the nonce.
		$campaign_id = absint( wp_unslash( $_POST['campaign_id'] ?? 0 ) );
		$ids         = self::posted_ids( wp_unslash( $_POST['publishers'] ?? array() ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Cast to ids in posted_ids().
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$campaign = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}kivun_campaigns WHERE id = %d", $campaign_id ) );
		if ( ! $campaign ) {
			wp_send_json_error( array( 'message' => __( 'הקמפיין לא נמצא.', 'kivun' ) ) );
		}
		if ( ! $ids ) {
			wp_send_json_error( array( 'message' => __( 'לא סומן אף מפרסם.', 'kivun' ) ) );
		}

		$result = self::add_to_campaign( $campaign, $ids );
		if ( ! $result['added'] ) {
			wp_send_json_error( array( 'message' => '' !== self::report( $result ) ? self::report( $result ) : __( 'לא נוסף אף מפרסם.', 'kivun' ) ) );
		}
		wp_send_json_success( array( 'message' => self::report( $result ) ) );
	}
}
