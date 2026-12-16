<?php
/**
 * The newspapers a campaign is advertised in, each given a tracking number.
 *
 * A campaign printed in three newspapers needs three numbers, one in each
 * ad, so a call says which newspaper it answers. Until now that meant
 * leaving the campaign for the phones tab, picking an unused number for
 * every newspaper by eye and typing in its dates. Here the newspapers are a
 * list: a campaign ticks the ones it is printed in, and each is given a
 * number from the pool that has nothing assigned for those dates — for a
 * month, after which the number is free again (the client's rule).
 *
 * The assignment made is the same row the phones tab makes by hand, so
 * calls are credited to it exactly as before. The newspaper's name is its
 * medium: the medium is what the call log and the phones report show and
 * filter by, and "which newspaper" is the question they are read for.
 *
 * @package Kivun
 */

defined( 'ABSPATH' ) || exit;

/**
 * The newspapers list, and giving its newspapers numbers in a campaign.
 */
class Kivun_Newspapers {

	/**
	 * How many numbers place() tries when another request takes the one it
	 * picked at the same moment.
	 */
	const PLACE_TRIES = 3;

	/**
	 * Register the AJAX handlers.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_action( 'wp_ajax_kivun_save_newspaper', array( __CLASS__, 'ajax_save' ) );
		add_action( 'wp_ajax_kivun_delete_newspaper', array( __CLASS__, 'ajax_delete' ) );
		add_action( 'wp_ajax_kivun_add_newspapers', array( __CLASS__, 'ajax_add_to_campaign' ) );
	}

	/**
	 * Who may give newspapers numbers: whoever manages the numbers.
	 *
	 * @return bool
	 */
	public static function can_manage(): bool {
		return Kivun_Phones::can_manage();
	}

	/**
	 * Every newspaper on the list, by name.
	 *
	 * @return array<int,object> Rows of id and label.
	 */
	public static function all(): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (array) $wpdb->get_results(
			"SELECT id, label FROM {$wpdb->prefix}kivun_newspapers ORDER BY label ASC, id ASC"
		);
	}

	/**
	 * A newspaper's name as typed: one line, single spaces — the way the
	 * phones tab cleans a medium, so the two are written alike.
	 *
	 * @param string $raw The typed name.
	 * @return string
	 */
	public static function clean( string $raw ): string {
		return trim( (string) preg_replace( '/\s+/u', ' ', sanitize_text_field( $raw ) ) );
	}

	/**
	 * The last day of the month a number is given for.
	 *
	 * A calendar month, ending the day before the same date next month:
	 * from 15/12 to 14/01, and on 15/01 the number is free. A start on a day
	 * next month does not have (31/01) ends with next month's last day less
	 * one, rather than spilling into the month after.
	 *
	 * @param string $starts Y-m-d.
	 * @return string Y-m-d.
	 */
	public static function month_end( string $starts ): string {
		$start = \DateTimeImmutable::createFromFormat( '!Y-m-d', $starts );
		if ( ! $start ) {
			return $starts;
		}
		$next = $start->modify( 'first day of next month' );
		$day  = min( (int) $start->format( 'j' ), (int) $next->format( 't' ) );
		return $next->setDate( (int) $next->format( 'Y' ), (int) $next->format( 'n' ), $day )->modify( '-1 day' )->format( 'Y-m-d' );
	}

	/**
	 * A number from the pool with nothing assigned between these dates.
	 *
	 * Of those, the one that has rested longest — never used first, then
	 * the one whose last period ended earliest. People keep calling an old
	 * ad's number for a while after it stops running, and a number given
	 * straight back out credits those calls to the next newspaper.
	 *
	 * @param string $starts Y-m-d.
	 * @param string $ends   Y-m-d.
	 * @return object|null Row of id and number, or null when every number is taken.
	 */
	public static function free_number( string $starts, string $ends ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT n.id, n.number,
				        ( SELECT MAX( COALESCE( u.ends_on, u.starts_on ) ) FROM {$wpdb->prefix}kivun_phone_assignments u WHERE u.number_id = n.id ) AS rested_since
				 FROM {$wpdb->prefix}kivun_phone_numbers n
				 WHERE n.is_active = 1
				   AND NOT EXISTS (
				       SELECT 1 FROM {$wpdb->prefix}kivun_phone_assignments a
				       WHERE a.number_id = n.id
				         AND a.starts_on <= %s
				         AND COALESCE( a.ends_on, '9999-12-31' ) >= %s
				   )
				 ORDER BY rested_since IS NOT NULL, rested_since ASC, n.number ASC
				 LIMIT 1",
				$ends,
				$starts
			)
		);
		return $row ? $row : null;
	}

	/**
	 * The newspapers of the list a campaign has a number for on a date, and
	 * until when — told by the medium of its assignments, so one given a
	 * number by hand in the phones tab counts too.
	 *
	 * Only a note beside the newspaper, not a lock: it can still be ticked
	 * for a later month, and add_to_campaign() skips it if the dates chosen
	 * overlap the number it has.
	 *
	 * @param array<int,object> $papers      The list.
	 * @param array<int,object> $assignments The campaign's assignments (media, starts_on, ends_on).
	 * @param string            $on          Y-m-d.
	 * @return array<int,string> Newspaper id => the last day of its number
	 *                           (Y-m-d), or '' when it has no end.
	 */
	public static function numbered_until( array $papers, array $assignments, string $on ): array {
		$live = array();
		foreach ( $assignments as $assignment ) {
			$ends  = (string) ( $assignment->ends_on ?? '' );
			$media = (string) $assignment->media;
			if ( (string) $assignment->starts_on > $on || ( '' !== $ends && $ends < $on ) ) {
				continue;
			}
			// Two live numbers: the one that runs longer says until when.
			if ( ! isset( $live[ $media ] ) || '' === $ends || ( '' !== $live[ $media ] && $ends > $live[ $media ] ) ) {
				$live[ $media ] = $ends;
			}
		}

		$until = array();
		foreach ( $papers as $paper ) {
			if ( isset( $live[ (string) $paper->label ] ) ) {
				$until[ (int) $paper->id ] = $live[ (string) $paper->label ];
			}
		}
		return $until;
	}

	/**
	 * The newspaper ids a request ticked, a list or joined by commas.
	 *
	 * @param mixed $raw The posted value.
	 * @return array<int,int>
	 */
	public static function posted_ids( $raw ): array {
		return Kivun_Publishers::posted_ids( $raw );
	}

	/**
	 * The start date a request asked for — today when it asked for none, or
	 * for something that is not a date.
	 *
	 * @param mixed $raw The posted value.
	 * @return string Y-m-d.
	 */
	public static function posted_start( $raw ): string {
		$raw    = trim( sanitize_text_field( (string) $raw ) );
		$parsed = \DateTimeImmutable::createFromFormat( '!Y-m-d', $raw );
		return ( $parsed && $parsed->format( 'Y-m-d' ) === $raw ) ? $raw : wp_date( 'Y-m-d' );
	}

	/**
	 * Give each newspaper a free number in a campaign, for a month from a date.
	 *
	 * @param object         $campaign The campaign row.
	 * @param array<int,int> $ids      Newspaper ids.
	 * @param string         $starts   Y-m-d.
	 * @return array{added:array<int,string>,skipped:array<int,string>,failed:array<int,string>}
	 *         "Newspaper — number" for each one given a number, names it had
	 *         one already, and names left without one, with the reason.
	 */
	public static function add_to_campaign( $campaign, array $ids, string $starts ): array {
		$out = array(
			'added'   => array(),
			'skipped' => array(),
			'failed'  => array(),
		);
		$ids = Kivun_Publishers::posted_ids( $ids );
		if ( ! $ids ) {
			return $out;
		}
		$ends = self::month_end( $starts );

		global $wpdb;
		$marks = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $marks is one placeholder per id.
		$papers = (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, label FROM {$wpdb->prefix}kivun_newspapers WHERE id IN ( {$marks} ) ORDER BY label ASC, id ASC", $ids ) );

		foreach ( $papers as $paper ) {
			$name = (string) $paper->label;

			// A number for this newspaper in this campaign already, in these
			// dates: a second would split its calls across two numbers.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$has = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT id FROM {$wpdb->prefix}kivun_phone_assignments
					 WHERE campaign_id = %d AND media = %s
					   AND starts_on <= %s AND COALESCE( ends_on, '9999-12-31' ) >= %s
					 LIMIT 1",
					(int) $campaign->id,
					$name,
					$ends,
					$starts
				)
			);
			if ( $has ) {
				$out['skipped'][] = $name;
				continue;
			}

			$placed = self::place( $campaign, $name, $starts, $ends );
			if ( is_string( $placed ) ) {
				$out['failed'][] = sprintf( '%s (%s)', $name, $placed );
			} elseif ( null === $placed ) {
				$out['skipped'][] = $name;
			} else {
				$out['added'][] = $name . ' — ' . (string) $placed->number;
			}
		}
		return $out;
	}

	/**
	 * Give one newspaper a free number, safe against a second request doing
	 * the same at the same moment.
	 *
	 * Picking a free number and saving it are two steps, and nothing in the
	 * table stops two periods on one number. So the period is saved first and
	 * checked after: when an earlier row (a lower id) holds the same number in
	 * these dates, this one is taken back and the next free number tried —
	 * the earlier request keeps it, whichever finishes first. An earlier row
	 * for the same newspaper in the campaign means a double submit: this one
	 * is taken back and the newspaper reported as having a number.
	 *
	 * @param object $campaign The campaign row.
	 * @param string $name     The newspaper.
	 * @param string $starts   Y-m-d.
	 * @param string $ends     Y-m-d.
	 * @return object|string|null The number row it got; null when the campaign
	 *                            turned out to have one; why not, otherwise.
	 */
	private static function place( $campaign, string $name, string $starts, string $ends ) {
		global $wpdb;

		for ( $try = 0; $try < self::PLACE_TRIES; $try++ ) {
			$number = self::free_number( $starts, $ends );
			if ( ! $number ) {
				return __( 'אין מספר פנוי בתאריכים האלה', 'kivun' );
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$ok = $wpdb->insert(
				$wpdb->prefix . 'kivun_phone_assignments',
				array(
					'number_id'   => (int) $number->id,
					'campaign_id' => (int) $campaign->id,
					'media'       => $name,
					'label'       => '',
					'starts_on'   => $starts,
					'ends_on'     => $ends,
					'created_by'  => get_current_user_id(),
				),
				array( '%d', '%d', '%s', '%s', '%s', '%s', '%d' )
			);
			if ( false === $ok ) {
				return __( 'שמירת השיוך נכשלה', 'kivun' );
			}
			$id = (int) $wpdb->insert_id;

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$twin = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT id FROM {$wpdb->prefix}kivun_phone_assignments
					 WHERE id < %d AND campaign_id = %d AND media = %s
					   AND starts_on <= %s AND COALESCE( ends_on, '9999-12-31' ) >= %s
					 LIMIT 1",
					$id,
					(int) $campaign->id,
					$name,
					$ends,
					$starts
				)
			);
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$clash = $twin ? null : $wpdb->get_var(
				$wpdb->prepare(
					"SELECT id FROM {$wpdb->prefix}kivun_phone_assignments
					 WHERE id < %d AND number_id = %d
					   AND starts_on <= %s AND COALESCE( ends_on, '9999-12-31' ) >= %s
					 LIMIT 1",
					$id,
					(int) $number->id,
					$ends,
					$starts
				)
			);
			if ( ! $twin && ! $clash ) {
				// Calls already in on these dates — a start set in the past —
				// are this newspaper's, as for a period saved by hand.
				Kivun_Phones::credit_calls( $id, (int) $number->id, $starts, $ends );
				return $number;
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->delete( $wpdb->prefix . 'kivun_phone_assignments', array( 'id' => $id ), array( '%d' ) );
			if ( $twin ) {
				return null;
			}
		}
		return __( 'המספרים נתפסו ברגע זה, כדאי לנסות שוב', 'kivun' );
	}

	/**
	 * What giving newspapers numbers says it did.
	 *
	 * @param array{added:array<int,string>,skipped:array<int,string>,failed?:array<int,string>} $result What add_to_campaign() did.
	 * @return string
	 */
	public static function report( array $result ): string {
		$parts = array();
		if ( $result['added'] ) {
			/* translators: %s: each newspaper with its number. */
			$parts[] = sprintf( __( 'מספרים לעיתונים: %s.', 'kivun' ), implode( ', ', $result['added'] ) );
		}
		if ( $result['skipped'] ) {
			/* translators: %s: newspaper names. */
			$parts[] = sprintf( __( 'כבר יש מספר בקמפיין: %s.', 'kivun' ), implode( ', ', $result['skipped'] ) );
		}
		$warning = self::warning( $result );
		if ( '' !== $warning ) {
			$parts[] = $warning;
		}
		return implode( ' ', $parts );
	}

	/**
	 * The newspapers left without a number, as a sentence — '' when none.
	 * Shown after the console reloads, like Kivun_Publishers::warning().
	 *
	 * @param array{failed?:array<int,string>} $result What add_to_campaign() did.
	 * @return string
	 */
	public static function warning( array $result ): string {
		if ( empty( $result['failed'] ) ) {
			return '';
		}
		/* translators: %s: newspaper names, each with the reason. */
		return sprintf( __( 'לא קיבלו מספר: %s. אפשר להוסיף מספרים בלשונית „טלפונים”.', 'kivun' ), implode( '; ', $result['failed'] ) );
	}

	/**
	 * Start the list from the media the phones tab has already been given,
	 * other than the general kinds it suggests ("עיתון", "רדיו"…), which
	 * name no outlet. Once, on the update that brings it (Kivun_Installer).
	 *
	 * @return int How many were added.
	 */
	public static function import_from_assignments(): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$media = (array) $wpdb->get_col( "SELECT DISTINCT media FROM {$wpdb->prefix}kivun_phone_assignments WHERE media <> ''" );

		$general = array_merge( Kivun_Phones::media(), array( __( 'אחר', 'kivun' ) ) );
		$known   = array();
		foreach ( self::all() as $paper ) {
			$known[ (string) $paper->label ] = true;
		}

		$added = 0;
		foreach ( $media as $raw ) {
			$name = self::clean( (string) $raw );
			// A key saved before the medium was free text reads as a general kind.
			if ( '' === $name || isset( $known[ $name ] ) || in_array( Kivun_Phones::media_label( $name ), $general, true ) ) {
				continue;
			}
			$known[ $name ] = true;
			if ( self::insert( $name, 0 ) ) {
				++$added;
			}
		}
		return $added;
	}

	/**
	 * The newspaper already on the list by this name, if any.
	 *
	 * @param string $name   Cleaned name.
	 * @param int    $except A newspaper not to count — the one being edited.
	 * @return int Its id, or 0.
	 */
	private static function find( string $name, int $except = 0 ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM {$wpdb->prefix}kivun_newspapers WHERE label = %s AND id <> %d",
				$name,
				$except
			)
		);
	}

	/**
	 * Write a newspaper to the list.
	 *
	 * @param string $name Cleaned name.
	 * @param int    $by   Who added it; 0 for the import.
	 * @return int Its id, or 0 when the row was not written.
	 */
	private static function insert( string $name, int $by ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$ok = $wpdb->insert(
			$wpdb->prefix . 'kivun_newspapers',
			array(
				'label'      => $name,
				'created_by' => $by,
			),
			array( '%s', '%d' )
		);
		return false === $ok ? 0 : (int) $wpdb->insert_id;
	}

	// ── AJAX ──────────────────────────────────────────────────────────────────.

	/**
	 * The same bar as the numbers themselves.
	 *
	 * @return void
	 */
	private static function guard(): void {
		check_ajax_referer( 'kivun_nonce', 'nonce' );

		if ( ! self::can_manage() ) {
			wp_send_json_error( array( 'message' => __( 'אין לך הרשאה לנהל מספרי מעקב.', 'kivun' ) ) );
		}
	}

	/**
	 * Add a newspaper to the list, or rename one.
	 *
	 * @return void
	 */
	public static function ajax_save(): void {
		self::guard();

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- self::guard() verifies the nonce.
		$id   = absint( wp_unslash( $_POST['id'] ?? 0 ) );
		$name = self::clean( (string) wp_unslash( $_POST['label'] ?? '' ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Cleaned in clean().
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		if ( '' === $name ) {
			wp_send_json_error( array( 'message' => __( 'יש להזין שם לעיתון.', 'kivun' ) ) );
		}
		if ( self::find( $name, $id ) ) {
			wp_send_json_error( array( 'message' => __( 'העיתון כבר ברשימה.', 'kivun' ) ) );
		}

		global $wpdb;
		if ( $id ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$ok = $wpdb->update( $wpdb->prefix . 'kivun_newspapers', array( 'label' => $name ), array( 'id' => $id ), array( '%s' ), array( '%d' ) );
			if ( false === $ok ) {
				wp_send_json_error( array( 'message' => __( 'עדכון העיתון נכשל.', 'kivun' ) ) );
			}
			wp_send_json_success( array( 'message' => __( 'העיתון עודכן. מספרים שכבר שויכו לא משתנים.', 'kivun' ) ) );
		}

		if ( ! self::insert( $name, get_current_user_id() ) ) {
			wp_send_json_error( array( 'message' => __( 'שמירת העיתון נכשלה.', 'kivun' ) ) );
		}
		wp_send_json_success( array( 'message' => __( 'העיתון נוסף לרשימה.', 'kivun' ) ) );
	}

	/**
	 * Take a newspaper off the list. Its numbers in campaigns stay.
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
		$wpdb->delete( $wpdb->prefix . 'kivun_newspapers', array( 'id' => $id ), array( '%d' ) );
		wp_send_json_success();
	}

	/**
	 * Give the newspapers ticked on a campaign numbers in it.
	 *
	 * @return void
	 */
	public static function ajax_add_to_campaign(): void {
		self::guard();

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- self::guard() verifies the nonce.
		$campaign_id = absint( wp_unslash( $_POST['campaign_id'] ?? 0 ) );
		$ids         = self::posted_ids( wp_unslash( $_POST['newspapers'] ?? array() ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Cast to ids in posted_ids().
		$starts      = self::posted_start( wp_unslash( $_POST['starts_on'] ?? '' ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Checked as a date in posted_start().
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$campaign = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}kivun_campaigns WHERE id = %d", $campaign_id ) );
		if ( ! $campaign ) {
			wp_send_json_error( array( 'message' => __( 'הקמפיין לא נמצא.', 'kivun' ) ) );
		}
		if ( ! $ids ) {
			wp_send_json_error( array( 'message' => __( 'לא סומן אף עיתון.', 'kivun' ) ) );
		}

		$result = self::add_to_campaign( $campaign, $ids, $starts );
		if ( ! $result['added'] ) {
			wp_send_json_error( array( 'message' => '' !== self::report( $result ) ? self::report( $result ) : __( 'לא שויך אף מספר.', 'kivun' ) ) );
		}
		wp_send_json_success(
			array(
				'message' => self::report( $result ),
				'warning' => self::warning( $result ),
			)
		);
	}
}
