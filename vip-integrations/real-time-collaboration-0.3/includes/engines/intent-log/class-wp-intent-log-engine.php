<?php
/**
 * WP_Intent_Log_Engine class
 *
 * @package gutenberg
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'WP_Intent_Log_Engine' ) ) {

	/**
	 * The intent-log sync engine: a server-sequenced log of typed intents
	 * with server-side rebase, per-intent verdicts, and an escalation
	 * lane — the server half of the engine whose client core lives in
	 * `src/engines/intent-log/` and is specified in
	 * `src/engines/intent-log/SPEC.md`.
	 *
	 * Wire protocol over the transport's typed updates:
	 *
	 * - `snapshot` (server → client): JSON `{ doc }` — the genesis document,
	 *   stored as the room's first row when the room initializes from post
	 *   content. Clients bootstrap from it and treat its position as seq 0.
	 * - `intent` (client → server → clients): JSON intent envelope. Clients
	 *   send authored intents; the server plans them (WP_Intent_Log_Planner),
	 *   stores ACCEPTED intents with their transformed payloads, and relays
	 *   those rows to every client (including the author, who needs the
	 *   authoritative transformed form). The engine log = intent rows in
	 *   storage order; an intent's `baseSeq` counts intent rows. Each
	 *   stored intent row carries `seq`, the room's position after it
	 *   (the first edit of a room has 1), stamped by the server. A tab
	 *   checks it and starts the room over when a number is missing.
	 *   A tab sends one group of edits and waits for the answer before
	 *   it sends the next. An edit sent too early is refused as
	 *   `stale-base` (see drop_repeats()). A tab may mark one of its own
	 *   edits with `heldByTab: { reason, clashSeq }`, when the edit clashes
	 *   with a row the tab already received. The server stores a marked
	 *   edit as a review item and does not combine it.
	 * - `held` (server → clients): JSON `{ intent, authorTabId, reason }` —
	 *   an held intent held for review (the proposal lane).
	 * - `discarded` (server → clients): JSON `{ intentId, reason }` — a discarded
	 *   verdict marker, persisted so redelivered intents settle
	 *   identically (exactly-once semantics over at-least-once transports).
	 *
	 * Ingest responds with a per-intent `verdicts` array through the
	 * transport (applied / held / discarded), which is the client's ack.
	 *
	 * Attribution: `authorTabId` is stamped server-side as
	 * `u{user_id}c{client_id}` — the user half is authenticated, the client
	 * half is bound by the transport's client-id ownership check, and the
	 * per-tab client id preserves the planner's one-session-per-actor
	 * authoring model. Client-sent authorTabId values are ignored.
	 *
	 * Compaction: a checkpoint snapshot row is appended once
	 * `wp_rtc_intent_log_checkpoint_interval` intent rows (default 500)
	 * accumulate since the previous checkpoint; history below the previous
	 * checkpoint is then trimmed and recorded as the room floor. Clients
	 * whose cursor falls below the floor bootstrap again from the retained
	 * checkpoint snapshot, and unresolved proposals below the trim are
	 * re-appended so review work survives (see maybe_checkpoint()). The
	 * rows between the previous checkpoint and the newest one stay stored,
	 * and load_room() keeps them in the history, so an edit made just
	 * before a checkpoint is still combined after it.
	 *
	 * Genesis/materialization map a block's inner HTML onto the engine's
	 * `content` field plus the `_wrapper` internal attr (the Phase 2a
	 * model); since client-authored save markup landed, the client
	 * bridge keeps BOTH save-accurate (wrapper refresh + save-derived
	 * content for non-rich-text blocks), so sourced-attribute edits
	 * survive materialization.
	 *
	 * @since 7.2.0
	 * @access private
	 */
	class WP_Intent_Log_Engine implements WP_RTC_Engine {
		/**
		 * Engine slug.
		 *
		 * @since 7.2.0
		 * @var string
		 */
		const SLUG = 'intent-log';

		/**
		 * Engine protocol version. Version 4 replaced the three text edits
		 * (`insert_text`, `delete_text`, `replace_text`) with one,
		 * `edit_text`, whose payload is a list of Delta steps. Version 5
		 * renamed row types, fields and verdicts (`held`, `discarded`,
		 * `decided`, `authorTabId`, `seenVersion`, `set_text`), made a
		 * format change a step of `edit_text`, and removed `format_text`.
		 * Version 6 moved the title, the excerpt and the text meta keys a
		 * plugin names out of the properties and into text fields of the
		 * document itself (`entity`), which `edit_text` changes.
		 *
		 * A room remembers the number it was written with (see
		 * PROTOCOL_META_KEY). A room written with a lower number is started
		 * over from the saved post when it is loaded (see load_room()).
		 *
		 * @since 7.2.0
		 * @var int
		 */
		const PROTOCOL_VERSION = 6;

		/**
		 * Room-meta key that holds the protocol version a room was written
		 * with. It is stamped when the room's first document is stored,
		 * beside the engine lineage, and goes away with the room when the
		 * room is reset.
		 *
		 * @since 0.0.3
		 * @var string
		 */
		const PROTOCOL_META_KEY = 'intent_log_protocol';

		/**
		 * The edit types of earlier protocols. No tab may send them, and a
		 * stored row of one of these types marks a room this version cannot
		 * read.
		 *
		 * @since 0.0.3
		 * @var string[]
		 */
		const REMOVED_EDIT_TYPES = array( 'insert_text', 'delete_text', 'replace_text', 'format_text' );

		/**
		 * The most parts one edit from a tab may have (see
		 * is_usable_payload_parts()). An edit gets one more part for each
		 * split of its text that it had not seen.
		 *
		 * @since 0.0.3
		 * @var int
		 */
		const MAX_PAYLOAD_PARTS = 64;

		/**
		 * Update type: client-authored intent (stored transformed; when the
		 * transform moved it, `payloadAsSent` keeps the payload as sent).
		 *
		 * @since 7.2.0
		 * @var string
		 */
		const UPDATE_TYPE_INTENT = 'intent';

		/**
		 * Update type: room genesis snapshot.
		 *
		 * @since 7.2.0
		 * @var string
		 */
		const UPDATE_TYPE_SNAPSHOT = 'snapshot';

		/**
		 * Update type: an held intent held for review (the proposal lane).
		 *
		 * @since 7.2.0
		 * @var string
		 */
		const UPDATE_TYPE_HELD = 'held';

		/**
		 * Update type: persisted discarded-verdict marker.
		 *
		 * @since 7.2.0
		 * @var string
		 */
		const UPDATE_TYPE_DISCARDED = 'discarded';

		/**
		 * Update type: a proposal's terminal state (client-sendable).
		 * `{ heldEditId, decision: restored|dismissed }`, server-stamped
		 * with `decidedBy` and `time`. Idempotent by heldEditId.
		 *
		 * @since 7.2.0
		 * @var string
		 */
		const UPDATE_TYPE_DECIDED = 'decided';

		/**
		 * Client-sent only, never stored: cancels intents that are still
		 * queued (the pre-settle undo lane). All-or-nothing per cancel
		 * row: if
		 * ANY target already settled, nothing cancels and the cancel acks
		 * `cancel-too-late` (the client resurrects the unit from the
		 * accepted rows). Confirmed cancellations settle each target as a
		 * `discarded`/`canceled` marker row, so redeliveries stay idempotent.
		 */
		const UPDATE_TYPE_CANCEL = 'cancel';

		/**
		 * Escalation reason for intents whose payload carries markup the
		 * authoring user may not publish (per `wp_kses_post`): the intent is
		 * held for review instead of applied, and only a user with
		 * `unfiltered_html` can meaningfully restore it (a restore re-authors
		 * the content as ordinary intents under the RESTORER's capability, so
		 * an unprivileged restore simply re-holds).
		 *
		 * @since 7.2.0
		 * @var string
		 */
		const HOLD_REQUIRES_APPROVAL = 'requires-approval';

		/**
		 * Storage backend.
		 *
		 * @since 7.2.0
		 * @var WP_RTC_Storage
		 */
		private WP_RTC_Storage $storage;

		/**
		 * Loaded room state, keyed by room. Each entry remembers the id of
		 * the room's newest stored row at the time it was loaded (its
		 * `cursor`), and load_room() uses the entry only while that row is
		 * still the newest. Row ids only grow and are never used twice, so
		 * a write or a reset by another process always shows.
		 *
		 * @since 7.2.0
		 * @var array<string, array>
		 */
		private array $room_state = array();

		/**
		 * Per-request debug info stash, keyed by room (ingest fills it,
		 * get_updates_since attaches it as the `_debug` envelope when the
		 * request opted in).
		 *
		 * @since 7.2.0
		 * @var array<string, array>
		 */
		private array $debug_stash = array();

		/**
		 * The newest position of a room after this request's commit, keyed
		 * by room. The read half of the same request sends it as `seq`.
		 *
		 * @since 0.0.3
		 * @var array<string, int>
		 */
		private array $head_seq_stash = array();

		/**
		 * Constructor.
		 *
		 * @since 7.2.0
		 *
		 * @param WP_RTC_Storage $storage Storage backend.
		 */
		public function __construct( WP_RTC_Storage $storage ) {
			$this->storage = $storage;
		}

		/**
		 * Returns the engine slug.
		 *
		 * @since 7.2.0
		 *
		 * @return string Engine slug.
		 */
		public function get_slug(): string {
			return self::SLUG;
		}

		/**
		 * Returns the engine protocol version.
		 *
		 * @since 7.2.0
		 *
		 * @return int Protocol version.
		 */
		public function get_protocol_version(): int {
			return self::PROTOCOL_VERSION;
		}

		/**
		 * Returns the update types this engine accepts on the route. Clients
		 * may only SEND `intent`; the rest are server-emitted (enforced in
		 * handle_updates).
		 *
		 * @since 7.2.0
		 *
		 * @return string[] Accepted update types.
		 */
		public function get_update_types(): array {
			return array(
				self::UPDATE_TYPE_INTENT,
				self::UPDATE_TYPE_SNAPSHOT,
				self::UPDATE_TYPE_HELD,
				self::UPDATE_TYPE_DISCARDED,
				self::UPDATE_TYPE_DECIDED,
				self::UPDATE_TYPE_CANCEL,
			);
		}

		/**
		 * The server-stamped actor id for a request.
		 *
		 * @since 7.2.0
		 *
		 * @param int $client_id Transport client id.
		 * @return string Actor id.
		 */
		public static function author_tab_id( int $client_id ): string {
			return 'u' . get_current_user_id() . 'c' . $client_id;
		}

		/**
		 * Tokens for locks this instance currently holds, by room.
		 *
		 * @since 0.5.0
		 *
		 * @var array<string, string>
		 */
		private $room_lock_tokens = array();

		/**
		 * Acquires the per-room ingest lock (Core-style options-row lock;
		 * see WP_RTC_Room_Lock for why not GET_LOCK).
		 *
		 * @since 7.2.0
		 *
		 * @param string $room Room identifier.
		 * @return true|WP_Error True when held, retryable error otherwise.
		 */
		private function acquire_room_lock( string $room ) {
			// 5s budget; a plan is milliseconds, so contention clears fast.
			$token = WP_RTC_Room_Lock::acquire( $this->room_lock_name( $room ), 5.0 );
			if ( is_wp_error( $token ) ) {
				// Budget exhausted: the client retries on its normal poll
				// cadence.
				return $token;
			}
			$this->room_lock_tokens[ $room ] = $token;

			return true;
		}

		/**
		 * Releases the per-room ingest lock.
		 *
		 * @since 7.2.0
		 *
		 * @param string $room Room identifier.
		 */
		private function release_room_lock( string $room ): void {
			WP_RTC_Room_Lock::release(
				$this->room_lock_name( $room ),
				(string) ( $this->room_lock_tokens[ $room ] ?? '' )
			);
			unset( $this->room_lock_tokens[ $room ] );
		}

		/**
		 * The lock option name for a room, table-prefixed for isolation and
		 * hashed to a bounded length.
		 *
		 * @since 7.2.0
		 *
		 * @global wpdb $wpdb WordPress database abstraction object.
		 *
		 * @param string $room Room identifier.
		 * @return string Lock name.
		 */
		private function room_lock_name( string $room ): string {
			return WP_RTC_Room_Lock::name_for_room( $room );
		}

		/**
		 * Ingests a batch of intent updates from one client.
		 *
		 * @since 7.2.0
		 *
		 * @param string $room      Room identifier.
		 * @param int    $client_id Client identifier.
		 * @param int    $cursor    Client transport cursor (unused; intents
		 *                          carry their own baseSeq).
		 * @param array  $updates   Typed updates.
		 * @param array  $context   Transport context.
		 * @return array|WP_Error array( 'verdicts' => array ) or error.
		 */
		public function handle_updates( string $room, int $client_id, int $cursor, array $updates, array $context ) {
			if ( array() === $updates ) {
				return array( 'verdicts' => null );
			}

			/*
			 * Serialize ingest per room: the whole design rests on a single
			 * server-assigned total order, and load→plan→commit is not
			 * atomic. Two concurrent pollers planning against the same log
			 * length would commit transformed payloads with conflicting
			 * bases and diverge every replica. The lock is per-room, so
			 * rooms never contend with each other.
			 */
			$lock_started = microtime( true );
			$lock         = $this->acquire_room_lock( $room );
			$lock_wait_ms = round( ( microtime( true ) - $lock_started ) * 1000, 1 );
			if ( is_wp_error( $lock ) ) {
				// phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Query Monitor's debug hook.
				do_action( 'qm/debug', "wp-rtc: ingest lock timeout for {$room} after {$lock_wait_ms}ms" );
				return $lock;
			}
			try {
				return $this->handle_updates_in_one_batch( $room, $client_id, $updates, $context, $lock_wait_ms );
			} finally {
				$this->release_room_lock( $room );
			}
		}

		/**
		 * Runs the commit so that the rows of one request are stored
		 * together or not at all, where the storage can do that. A commit
		 * is many writes: one per edit, plus markers, review items and a
		 * snapshot. A failure in the middle must not leave half of them
		 * stored, because the sender tries the whole request again.
		 *
		 * @since 0.0.3
		 *
		 * @param string $room         Room identifier.
		 * @param int    $client_id    Client identifier.
		 * @param array  $updates      Typed updates.
		 * @param array  $context      Transport context.
		 * @param float  $lock_wait_ms Time spent acquiring the ingest lock.
		 * @return array|WP_Error array( 'verdicts' => array ) or error.
		 * @throws Throwable Whatever the commit raises, after the batch
		 *                   was thrown away.
		 */
		private function handle_updates_in_one_batch( string $room, int $client_id, array $updates, array $context, float $lock_wait_ms ) {
			if ( ! $this->storage_has_batches( $room ) || ! $this->storage->begin_batch() ) {
				return $this->handle_updates_locked( $room, $client_id, $updates, $context, $lock_wait_ms );
			}

			try {
				$result = $this->handle_updates_locked( $room, $client_id, $updates, $context, $lock_wait_ms );
			} catch ( Throwable $error ) {
				$this->storage->rollback_batch();
				unset( $this->room_state[ $room ] );
				throw $error;
			}

			if ( is_wp_error( $result ) ) {
				$this->storage->rollback_batch();
				unset( $this->room_state[ $room ] );
				return $result;
			}
			if ( ! $this->storage->commit_batch() ) {
				unset( $this->room_state[ $room ] );
				return new WP_Error(
					'rest_sync_storage_error',
					__( 'Failed to store sync update.', 'real-time-collaboration' ),
					array( 'status' => 500 )
				);
			}

			return $result;
		}

		/**
		 * Whether a commit to this room runs as one batch of writes.
		 *
		 * @since 0.0.3
		 *
		 * @param string $room Room identifier.
		 * @return bool Whether the storage offers batches and they are on.
		 */
		private function storage_has_batches( string $room ): bool {
			if (
				! method_exists( $this->storage, 'begin_batch' ) ||
				! method_exists( $this->storage, 'commit_batch' ) ||
				! method_exists( $this->storage, 'rollback_batch' )
			) {
				return false;
			}

			/**
			 * Filters whether the rows of one request are stored in one
			 * database transaction. Return false where the connection
			 * already runs inside a transaction of its own, because
			 * starting one ends the other. The plugin's own PHPUnit
			 * suite does that: WordPress runs each test in a transaction.
			 *
			 * @since 0.0.3
			 *
			 * @param bool   $enabled Default true.
			 * @param string $room    Room identifier.
			 */
			return (bool) apply_filters( 'wp_rtc_commit_in_transaction', true, $room );
		}

		/**
		 * The body of handle_updates(), run under the per-room ingest lock.
		 *
		 * @since 7.2.0
		 *
		 * @param string $room         Room identifier.
		 * @param int    $client_id    Client identifier.
		 * @param array  $updates      Typed updates.
		 * @param array  $context      Transport context (debug opt-in).
		 * @param float  $lock_wait_ms Time spent acquiring the ingest lock.
		 * @return array|WP_Error array( 'verdicts' => array ) or error.
		 */
		private function handle_updates_locked( string $room, int $client_id, array $updates, array $context = array(), float $lock_wait_ms = 0 ) {
			$state = $this->load_room( $room );
			if ( is_wp_error( $state ) ) {
				return $state;
			}

			$author_tab_id = self::author_tab_id( $client_id );
			$base_seq      = (int) ( $state['base_seq'] ?? 0 );
			$head_seq      = $base_seq + count( $state['log'] );

			// 1. Read the rows. A bad row is refused here, by itself.
			$decoded = self::decode_updates( $updates, $author_tab_id, $head_seq );
			if ( $decoded['refused'] > 0 ) {
				// phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Query Monitor's debug hook.
				do_action( 'qm/debug', "wp-rtc: {$decoded['refused']} malformed row(s) refused in {$room}" );
			}
			$stored = $this->store_refusals( $room, $client_id, $decoded['refusals'], $state );
			if ( is_wp_error( $stored ) ) {
				return $stored;
			}

			// 2. Cancellations of edits that have no verdict yet.
			$cancel_verdicts = $this->apply_cancels( $room, $client_id, $decoded['cancels'], $state );
			if ( is_wp_error( $cancel_verdicts ) ) {
				return $cancel_verdicts;
			}

			// 3. Drop repeats, edits based below the stored history, edits
			// sent before the answer to the sender's earlier ones, and edits
			// whose set-aside mark cannot be taken. A script save is not made
			// on top of the script's own earlier edits, so its edits are
			// combined with every row after their position, also rows by the
			// same actor.
			$stale         = array();
			$bad_marks     = array();
			$one_at_a_time = WP_Intent_Log_Base_Seq_Preflight::WRITER_CLIENT_ID !== $client_id;
			$units         = self::drop_repeats( $decoded['intents'], $state, $base_seq, $one_at_a_time, $stale, $bad_marks );
			$stored        = $this->store_refusals( $room, $client_id, $bad_marks, $state );
			if ( is_wp_error( $stored ) ) {
				return $stored;
			}

			// 4. Hold protected markup for approval. Keep the original edits
			// for review, including earlier edits in the same request.
			$doc_at            = self::document_reader( $state );
			$proposal_context  = self::proposal_context_reader( $units, $head_seq, $doc_at );
			$filter_markup     = ! current_user_can( 'unfiltered_html' );
			$requires_approval = array();
			if ( $filter_markup ) {
				list( $units, $requires_approval ) = self::split_by_markup_policy( $units );
			}

			// 5. Plain fields are stored verbatim. Check each value after
			// merging, before storing any row. Removing a unit can change
			// the positions of later edits, so plan the remaining units again.
			do {
				$plan          = WP_Intent_Log_Planner::plan_batch( $units, $state['log'], $doc_at, $base_seq );
				$protected_ids = $filter_markup ? self::protected_plain_edits( $plan['rows'], $doc_at( $head_seq ) ) : array();
				if ( $protected_ids ) {
					list( $units, $held ) = self::split_by_markup_policy( $units, $protected_ids );
					$requires_approval    = array_merge( $requires_approval, $held );
				}
			} while ( $protected_ids );

			$stored = $this->hold_for_approval( $room, $client_id, $requires_approval, $head_seq, $proposal_context, $state );
			if ( is_wp_error( $stored ) ) {
				return $stored;
			}

			// 6. Store the result.
			$told_by_row = array();
			$stored      = $this->store_plan( $room, $client_id, $plan, $head_seq, $proposal_context, $state, $told_by_row );
			if ( is_wp_error( $stored ) ) {
				return $stored;
			}

			// 7. Growth bound: append a compaction checkpoint (and trim
			// behind the previous one) once the retained window is large
			// enough.
			$accepted_count = 0;
			foreach ( $plan['rows'] as $row ) {
				if ( null !== $row['accepted'] ) {
					++$accepted_count;
				}
			}
			$checkpointed = $this->maybe_checkpoint(
				$room,
				$client_id,
				$head_seq - $state['snapshot_seq'] + $accepted_count,
				$head_seq + $accepted_count,
				$plan['headDoc']
			);
			$this->note_commit( $room, $context, $lock_wait_ms, $state, $plan, $stale, $requires_approval, $head_seq + $accepted_count, $checkpointed );
			$this->head_seq_stash[ $room ] = $head_seq + $accepted_count;

			// 8. Review decisions, after the edits.
			$refused_decisions = $this->apply_decisions( $room, $client_id, $author_tab_id, $decoded['decisions'], $state );
			if ( is_wp_error( $refused_decisions ) ) {
				return $refused_decisions;
			}

			unset( $this->room_state[ $room ] ); // Rows changed.

			// 9. One answer per row, in the order the rows were sent, and
			// the ones among them that the sender's tab must be sent.
			$verdicts = self::build_answers( $decoded['answers'], $state, $stale, $cancel_verdicts, $refused_decisions );

			return array(
				'verdicts'            => $verdicts,
				'verdicts_for_sender' => self::answers_for_sender( $decoded['answers'], $verdicts, $told_by_row ),
			);
		}

		/**
		 * Stores the refusals of malformed edits.
		 *
		 * The refusal of a malformed edit is stored like any other
		 * verdict, so the same row sent again gets the same answer.
		 * Without the marker the answer could change: an edit refused
		 * because its base was past the end of the history would be
		 * applied once the history had grown.
		 *
		 * An edit refused as `stale-base` (further down) needs no
		 * marker. The start of the stored history only moves forward,
		 * and a row by the same sender stays in the history after the
		 * edit's position, so a repeat is refused again. A marker would
		 * also reach the author's tab before the answer does, and settle
		 * the edit there before the tab has recovered its text.
		 *
		 * @since 0.0.3
		 *
		 * @param string $room      Room identifier.
		 * @param int    $client_id Client identifier.
		 * @param array  $refusals  Edit id => refusal, from decode_updates().
		 * @param array  $state     Room state. Its verdicts are updated.
		 * @return true|WP_Error True, or a storage error.
		 */
		private function store_refusals( string $room, int $client_id, array $refusals, array &$state ) {
			foreach ( $refusals as $intent_id => $verdict ) {
				if ( isset( $state['settled'][ $intent_id ] ) ) {
					continue;
				}
				$stored = $this->add_row(
					$room,
					$client_id,
					self::UPDATE_TYPE_DISCARDED,
					array(
						'intentId' => $intent_id,
						'reason'   => $verdict['reason'],
					)
				);
				if ( ! $stored ) {
					return new WP_Error(
						'rest_sync_storage_error',
						__( 'Failed to store sync update.', 'real-time-collaboration' ),
						array( 'status' => 500 )
					);
				}
				$state['settled'][ $intent_id ] = $verdict;
			}

			return true;
		}

		/**
		 * Applies the cancellations of one request.
		 *
		 * Intent cancellations (the pre-settle undo lane).
		 * All-or-nothing per cancel row: if ANY target already settled
		 * (other than as canceled), nothing cancels and the cancel acks
		 * `cancel-too-late` — the client resurrects the unit from the
		 * accepted rows. Confirmed targets settle as discarded/`canceled`
		 * marker rows: idempotent against redelivery, dead against a
		 * late-arriving copy of the intent, and same-batch copies drop
		 * in the settled filter below.
		 *
		 * @since 0.0.3
		 *
		 * @param string $room      Room identifier.
		 * @param int    $client_id Client identifier.
		 * @param array  $cancels   Cancel rows, from decode_updates().
		 * @param array  $state     Room state. Its verdicts are updated.
		 * @return array|WP_Error Cancel id => answer, or a storage error.
		 */
		private function apply_cancels( string $room, int $client_id, array $cancels, array &$state ) {
			$cancel_verdicts = array();
			foreach ( $cancels as $cancel ) {
				$targets  = array_values( array_filter( $cancel['intentIds'], 'is_string' ) );
				$too_late = false;
				foreach ( $targets as $target_id ) {
					$prior = $state['settled'][ $target_id ] ?? null;
					if ( null !== $prior && 'canceled' !== ( $prior['reason'] ?? null ) ) {
						$too_late = true;
						break;
					}
				}
				if ( $too_late ) {
					$cancel_verdicts[ $cancel['cancelId'] ] = array(
						'status' => 'discarded',
						'reason' => 'cancel-too-late',
					);
					continue;
				}
				foreach ( $targets as $target_id ) {
					if ( isset( $state['settled'][ $target_id ] ) ) {
						continue; // Redelivered cancel: already confirmed.
					}
					$stored = $this->add_row(
						$room,
						$client_id,
						self::UPDATE_TYPE_DISCARDED,
						array(
							'intentId' => $target_id,
							'reason'   => 'canceled',
						)
					);
					if ( ! $stored ) {
						return new WP_Error(
							'rest_sync_storage_error',
							__( 'Failed to store sync update.', 'real-time-collaboration' ),
							array( 'status' => 500 )
						);
					}
					$state['settled'][ $target_id ] = array(
						'status' => 'discarded',
						'reason' => 'canceled',
					);
				}
				$cancel_verdicts[ $cancel['cancelId'] ] = array( 'status' => 'applied' );
				// phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Query Monitor's debug hook.
				do_action( 'qm/debug', 'wp-rtc: canceled ' . count( $targets ) . " queued intent(s) in {$room}" );
			}

			return $cancel_verdicts;
		}

		/**
		 * Groups the edits of one request into units and drops the ones
		 * that need no combining.
		 *
		 * Group first, then drop already-settled intents within units, so
		 * a redelivered prefix cannot fuse two distinct units (mirrors the
		 * JS engine's serverIngestBatch). The in-batch set extends the
		 * idempotency to duplicates WITHIN one request: the settled map
		 * is only populated after planning.
		 *
		 * Three kinds of fresh edit are refused here, without planning:
		 *
		 * - An edit made BELOW the start of the stored history (baseSeq <
		 *   base_seq). The rows it would be combined with were trimmed
		 *   away. It is refused as `stale-base`, and the tab works its
		 *   edit out again from what its editor shows.
		 * - An edit whose set-aside mark cannot be taken (see
		 *   WP_Intent_Log_Planner::is_valid_held_by_tab()). It is refused as
		 *   `invalid-payload`, and the refusal is stored.
		 * - An unmarked edit that names a position with a row of its own
		 *   sender after it. A tab sends one group, waits for the answer,
		 *   and only then sends the next, so this edit was sent too early
		 *   and its positions would count the sender's row twice. It is
		 *   refused as `stale-base`.
		 *
		 * @since 0.0.3
		 *
		 * @param array $intents       Usable edits, from decode_updates().
		 * @param array $state         Room state.
		 * @param int   $base_seq      Where the stored history starts.
		 * @param bool  $one_at_a_time Whether the sender is held to one
		 *                             group at a time. False for a script
		 *                             save.
		 * @param array $stale         Filled with edit id => `stale-base` refusal.
		 * @param array $bad_marks     Filled with edit id => `invalid-payload`
		 *                             refusal, for the commit to store.
		 * @return array[] The units left to combine.
		 */
		private static function drop_repeats( array $intents, array $state, int $base_seq, bool $one_at_a_time, array &$stale, array &$bad_marks ): array {
			$seen_in_batch = array();
			$units         = array();
			foreach ( WP_Intent_Log_Planner::group_units( $intents ) as $unit ) {
				$fresh = array();
				foreach ( $unit as $intent ) {
					$intent_id = $intent['intentId'];
					if ( isset( $state['settled'][ $intent_id ] ) || isset( $seen_in_batch[ $intent_id ] ) ) {
						continue;
					}
					$seen_in_batch[ $intent_id ] = true;
					if ( $intent['baseSeq'] < $base_seq ) {
						$stale[ $intent_id ] = array(
							'status' => 'discarded',
							'reason' => 'stale-base',
						);
						continue;
					}
					if ( isset( $intent['heldByTab'] ) ) {
						if ( ! WP_Intent_Log_Planner::is_valid_held_by_tab( $intent, $state['log'], $base_seq ) ) {
							$bad_marks[ $intent_id ] = array(
								'status' => 'discarded',
								'reason' => 'invalid-payload',
							);
							continue;
						}
					} elseif ( $one_at_a_time && WP_Intent_Log_Planner::follows_own_row( $intent, $state['log'], $base_seq ) ) {
						$stale[ $intent_id ] = array(
							'status' => 'discarded',
							'reason' => 'stale-base',
						);
						continue;
					}
					$fresh[] = $intent;
				}
				if ( count( $fresh ) > 0 ) {
					$units[] = $fresh;
				}
			}

			return $units;
		}

		/**
		 * Checks the complete plain value after each accepted edit. A
		 * deletion or a merge can form markup without inserting a tag.
		 * Later edits to the same field depend on the held text.
		 *
		 * @since 0.3.0
		 *
		 * @param array $rows Planned rows, in order.
		 * @param array $doc  Document before the batch.
		 * @return array Edit ids that require approval, as a set.
		 */
		private static function protected_plain_edits( array $rows, array $doc ): array {
			$protected_ids = array();
			$blocked       = array();
			foreach ( $rows as $row ) {
				$intent = $row['accepted'];
				if ( 'edit_text' !== ( $intent['type'] ?? null ) || 'applied' !== $row['verdict']['status'] ) {
					continue;
				}
				$payload = $intent['payload'];
				$name    = $payload['field'];
				if ( WP_Intent_Log_Document::ENTITY_ID !== $payload['syncId'] || 'plain' !== ( $doc['entity']['kinds'][ $name ] ?? null ) ) {
					continue;
				}

				if ( isset( $blocked[ $name ] ) ) {
					$protected_ids[ $intent['intentId'] ] = true;
					continue;
				}
				WP_Intent_Log_Text_Ops::apply( $doc['entity']['fields'][ $name ], $payload['ops'] );
				if ( self::fragment_requires_unfiltered_html( $doc['entity']['fields'][ $name ]['text'] ) ) {
					$protected_ids[ $intent['intentId'] ] = true;
					$blocked[ $name ]                     = true;
				}
			}
			return $protected_ids;
		}

		/**
		 * Holds a whole unit for approval when any member requires it.
		 *
		 * @since 0.0.3
		 *
		 * @param array[] $units         Units of edits.
		 * @param array   $protected_ids Edit ids that produced protected plain text.
		 * @return array{array[], array[]} Units to combine, units to hold.
		 */
		private static function split_by_markup_policy( array $units, array $protected_ids = array() ): array {
			$requires_approval = array();
			$kept              = array();
			foreach ( $units as $unit ) {
				foreach ( $unit as $intent ) {
					if ( isset( $protected_ids[ $intent['intentId'] ] ) || self::intent_requires_unfiltered_html( $intent ) ) {
						$requires_approval[] = $unit;
						continue 2;
					}
				}
				$kept[] = $unit;
			}

			return array( $kept, $requires_approval );
		}

		/**
		 * A function that gives the document at a position of a loaded
		 * room, replayed from the nearest document it already has.
		 *
		 * @since 0.0.3
		 *
		 * @param array $state Room state.
		 * @return callable Position => document.
		 */
		private static function document_reader( array $state ): callable {
			$base_seq  = (int) $state['base_seq'];
			$log       = $state['log'];
			$doc_cache = array(
				$base_seq              => $state['genesis'],
				$state['snapshot_seq'] => $state['snapshot_doc'],
			);
			return static function ( int $seq ) use ( $log, $base_seq, &$doc_cache ): array {
				if ( isset( $doc_cache[ $seq ] ) ) {
					return $doc_cache[ $seq ];
				}
				$nearest = $base_seq;
				foreach ( array_keys( $doc_cache ) as $key ) {
					if ( $key <= $seq && $key > $nearest ) {
						$nearest = $key;
					}
				}
				$doc               = WP_Intent_Log_Document::replay(
					$doc_cache[ $nearest ],
					array_slice( $log, $nearest - $base_seq, $seq - $nearest )
				);
				$doc_cache[ $seq ] = $doc;
				return $doc;
			};
		}

		/**
		 * Keeps the author's text and formats with a held edit. A reviewer
		 * may have joined after the server trimmed the author's base. The
		 * offsets include the author's earlier edits in this request.
		 *
		 * @since 0.3.0
		 *
		 * @param array    $units    Edits in authoring order.
		 * @param int      $head_seq Room position before these edits.
		 * @param callable $doc_at   Position => document.
		 * @return callable Edit => review context.
		 */
		private static function proposal_context_reader( array $units, int $head_seq, callable $doc_at ): callable {
			return static function ( array $intent ) use ( $units, $head_seq, $doc_at ): array {
				static $proposed = array();

				$context = array( 'excerpt' => self::proposal_excerpt( $doc_at( $head_seq ), $intent ) );
				$payload = $intent['payload'];
				if ( 'edit_text' !== $intent['type'] || WP_Intent_Log_Document::ENTITY_ID !== $payload['syncId'] ) {
					return $context;
				}

				// Replay each typing burst once, only for a field in review.
				$name = $payload['field'];
				$base = $intent['baseSeq'];
				if ( ! isset( $proposed[ $base ][ $name ] ) ) {
					$field = $doc_at( $base )['entity']['fields'][ $name ] ?? null;
					if ( null === $field ) {
						return $context;
					}
					foreach ( $units as $unit ) {
						foreach ( $unit as $edit ) {
							$part = $edit['payload'];
							if ( 'edit_text' !== $edit['type'] || WP_Intent_Log_Document::ENTITY_ID !== $part['syncId'] || $name !== $part['field'] ) {
								continue;
							}
							WP_Intent_Log_Text_Ops::apply( $field, $part['ops'] );
							$proposed[ $base ][ $name ][ $edit['intentId'] ] = $field;
						}
					}
				}
				$context['proposedField'] = $proposed[ $base ][ $name ][ $intent['intentId'] ];
				return $context;
			};
		}

		/**
		 * Stores the units held for approval as review items, in the same
		 * row shape as the planner's set-aside edits, so replay, retention
		 * and review decisions treat them alike.
		 *
		 * @since 0.0.3
		 *
		 * @param string   $room              Room identifier.
		 * @param int      $client_id         Client identifier.
		 * @param array[]  $requires_approval Units to hold.
		 * @param int      $head_seq          The newest position before this commit.
		 * @param callable $proposal_context  Edit => review context.
		 * @param array    $state             Room state. Updated.
		 * @return true|WP_Error True, or a storage error.
		 */
		private function hold_for_approval( string $room, int $client_id, array $requires_approval, int $head_seq, callable $proposal_context, array &$state ) {
			foreach ( $requires_approval as $unit ) {
				foreach ( $unit as $intent ) {
					$intent_id = $intent['intentId'];
					$stored    = $this->add_row(
						$room,
						$client_id,
						self::UPDATE_TYPE_HELD,
						array(
							'intent'      => $intent,
							'authorTabId' => $intent['authorTabId'],
							'reason'      => self::HOLD_REQUIRES_APPROVAL,
							'heldAtSeq'   => $head_seq,
							'heldAtTime'  => time(),
							'context'     => $proposal_context( $intent ),
						)
					);
					if ( ! $stored ) {
						return new WP_Error(
							'rest_sync_storage_error',
							__( 'Failed to store sync update.', 'real-time-collaboration' ),
							array( 'status' => 500 )
						);
					}
					$state['proposals_open'][ $intent_id ] = array(
						'reason'      => self::HOLD_REQUIRES_APPROVAL,
						'authorTabId' => $intent['authorTabId'],
					);
					$state['settled'][ $intent_id ]        = array(
						'status' => 'held',
						'reason' => self::HOLD_REQUIRES_APPROVAL,
					);
				}
			}

			return true;
		}

		/**
		 * Stores what the planner decided: accepted edits, set-aside edits
		 * and markers for the ones thrown away.
		 *
		 * @since 0.0.3
		 *
		 * @param string   $room             Room identifier.
		 * @param int      $client_id        Client identifier.
		 * @param array    $plan             The planner's result.
		 * @param int      $head_seq         The newest position before this commit.
		 * @param callable $proposal_context Edit => review context.
		 * @param array    $state            Room state. Updated.
		 * @param array    $told_by_row      Edit id => true for each edit whose
		 *                                   stored row tells its verdict in full.
		 *                                   Filled in.
		 * @return true|WP_Error True, or a storage error.
		 */
		private function store_plan( string $room, int $client_id, array $plan, int $head_seq, callable $proposal_context, array &$state, array &$told_by_row ) {
			$seq = $head_seq;
			foreach ( $plan['rows'] as $row ) {
				$intent_id = $row['intent']['intentId'];
				if ( null !== $row['accepted'] ) {
					$accepted = $row['accepted'];

					// The room's position after this edit, stored with it.
					// Nobody has to count rows to know where an edit sits.
					$accepted['seq'] = ++$seq;

					/*
					 * The row stores the transformed form (its coordinates
					 * hold at its log position). When the transform moved
					 * it, the row also keeps the payload as the author sent
					 * it: a set-aside edit by the same author is expressed
					 * against the author's own view, which held this one at
					 * its authored place, and the review lane rebuilds that
					 * view from the log (see intent-log-conflicts.ts).
					 */
					if ( $accepted['payload'] !== $row['intent']['payload'] || isset( $accepted['payloadParts'] ) ) {
						$accepted['payloadAsSent'] = $row['intent']['payload'];
					}
					$stored = $this->add_row( $room, $client_id, self::UPDATE_TYPE_INTENT, $accepted );
				} elseif ( null !== $row['proposal'] ) {
					/*
					 * Review context, captured while the document is at hand:
					 * offsets go stale the moment the log moves on, so the
					 * row carries a content excerpt of the target field for
					 * content-centric rendering (see PROPOSAL-REVIEW.md).
					 */
					$proposal               = $row['proposal'];
					$proposal['heldAtSeq']  = $head_seq;
					$proposal['heldAtTime'] = time();
					$proposal['context']    = $proposal_context( $row['intent'] );
					$stored                 = $this->add_row( $room, $client_id, self::UPDATE_TYPE_HELD, $proposal );
					// Same-request decisions can target it.
					$state['proposals_open'][ $intent_id ] = array(
						'reason'      => $proposal['reason'],
						'authorTabId' => $proposal['authorTabId'],
					);
				} else {
					$stored = true;
				}
				// Apply-time discards live in the log AND get a marker; pure
				// rebase discards get only the marker.
				if ( 'discarded' === $row['verdict']['status'] ) {
					$stored = $stored && $this->add_row(
						$room,
						$client_id,
						self::UPDATE_TYPE_DISCARDED,
						array(
							'intentId' => $intent_id,
							'reason'   => $row['verdict']['reason'],
						)
					);
				}
				if ( ! $stored ) {
					return new WP_Error(
						'rest_sync_storage_error',
						__( 'Failed to store sync update.', 'real-time-collaboration' ),
						array( 'status' => 500 )
					);
				}
				$state['settled'][ $intent_id ] = $row['verdict'];

				// What a tab reads from the row alone: an edit row is an
				// applied edit, a `held` row one set aside, and a
				// `discarded` row with no edit row one thrown away. An edit
				// that was stored and thrown away at once has an edit
				// row and a `discarded` row, and its verdict is still sent.
				if ( null !== $row['accepted'] ) {
					$row_tells = 'applied';
				} elseif ( null !== $row['proposal'] ) {
					$row_tells = 'held';
				} else {
					$row_tells = 'discarded';
				}
				if ( $row_tells === $row['verdict']['status'] ) {
					$told_by_row[ $intent_id ] = true;
				}
			}

			return true;
		}

		/**
		 * Reports what a commit did to Query Monitor, and keeps the
		 * numbers for the debug section of the answer when the tab asked
		 * for it (the read half of the same request attaches them).
		 *
		 * @since 0.0.3
		 *
		 * @param string  $room              Room identifier.
		 * @param array   $context           Transport context (debug opt-in).
		 * @param float   $lock_wait_ms      Time spent acquiring the lock.
		 * @param array   $state             Room state.
		 * @param array   $plan              The planner's result.
		 * @param array   $stale             Edits refused as `stale-base`.
		 * @param array[] $requires_approval Units held for approval.
		 * @param int     $new_head_seq      The newest position after this commit.
		 * @param bool    $checkpointed      Whether a checkpoint was written.
		 */
		private function note_commit( string $room, array $context, float $lock_wait_ms, array $state, array $plan, array $stale, array $requires_approval, int $new_head_seq, bool $checkpointed ): void {
			$plan_counts = array(
				'applied'   => 0,
				'held'      => 0,
				'discarded' => 0,
			);
			foreach ( $plan['rows'] as $row ) {
				$status = $row['verdict']['status'];
				if ( isset( $plan_counts[ $status ] ) ) {
					++$plan_counts[ $status ];
				}
			}
			$plan_counts['stale']    = count( $stale );
			$plan_counts['approval'] = array_sum( array_map( 'count', $requires_approval ) );
			if ( $plan_counts['held'] > 0 ) {
				// phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Query Monitor's debug hook.
				do_action( 'qm/debug', "wp-rtc: {$plan_counts['held']} intent(s) held for review in {$room}" );
			}
			if ( $plan_counts['approval'] > 0 ) {
				// phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Query Monitor's debug hook.
				do_action( 'qm/debug', "wp-rtc: {$plan_counts['approval']} intent(s) held for approval in {$room} (author lacks unfiltered_html)" );
			}
			if ( $plan_counts['stale'] > 0 ) {
				// phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Query Monitor's debug hook.
				do_action( 'qm/debug', "wp-rtc: {$plan_counts['stale']} stale-base intent(s) discarded in {$room} (client below retention horizon)" );
			}
			if ( ! empty( $context['debug'] ) ) {
				$this->debug_stash[ $room ] = array(
					'lock_wait_ms' => $lock_wait_ms,
					'window_rows'  => count( $state['log'] ),
					'head_seq'     => $new_head_seq,
					'plan'         => $plan_counts,
					'checkpoint'   => $checkpointed,
				);
			}
		}

		/**
		 * Applies the review decisions of one request.
		 *
		 * Decisions, after intents: close open proposals. Idempotent by
		 * heldEditId — a redelivered, concurrent, or trimmed-and-resolved
		 * (unknown) id acks as resolved without a new row; only a
		 * currently-open proposal appends one, and only when the sender
		 * may decide it (see may_decide()). A refused decision leaves
		 * the proposal open.
		 *
		 * @since 0.0.3
		 *
		 * @param string $room        Room identifier.
		 * @param int    $client_id   Client identifier.
		 * @param string $author_tab_id    The sender.
		 * @param array  $decisions Decision rows, from decode_updates().
		 * @param array  $state       Room state. Updated.
		 * @return array|WP_Error The places (in `$decisions`) of the
		 *                        refused decisions as keys, or a storage error.
		 */
		private function apply_decisions( string $room, int $client_id, string $author_tab_id, array $decisions, array &$state ) {
			$refused_decisions = array();
			foreach ( $decisions as $index => $decision ) {
				$held_edit_id = $decision['heldEditId'];
				if ( isset( $state['proposals_open'][ $held_edit_id ] ) && ! isset( $state['decided'][ $held_edit_id ] ) ) {
					if ( ! self::may_decide( $state['proposals_open'][ $held_edit_id ], $decision['decision'] ) ) {
						$refused_decisions[ $index ] = true;
						// phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Query Monitor's debug hook.
						do_action( 'qm/debug', "wp-rtc: refused a review decision in {$room} (the sender may not decide this item)" );
						continue;
					}
					$stored = $this->add_row(
						$room,
						$client_id,
						self::UPDATE_TYPE_DECIDED,
						array(
							'heldEditId'    => $held_edit_id,
							'decision'      => $decision['decision'],
							'decidedBy'     => $author_tab_id,
							'decidedAtTime' => time(),
						)
					);
					if ( ! $stored ) {
						return new WP_Error(
							'rest_sync_storage_error',
							__( 'Failed to store sync update.', 'real-time-collaboration' ),
							array( 'status' => 500 )
						);
					}
					$state['decided'][ $held_edit_id ] = true;
				}
			}

			return $refused_decisions;
		}

		/**
		 * Builds the answer: one verdict per row, in the order sent.
		 *
		 * @since 0.0.3
		 *
		 * @param array[] $answers             One entry per row, from decode_updates().
		 * @param array   $state               Room state after the commit.
		 * @param array   $stale               Edits refused as `stale-base`.
		 * @param array   $cancel_verdicts Cancel id => answer.
		 * @param array   $refused_decisions   Places of the refused decisions.
		 * @return array[] The verdicts.
		 */
		private static function build_answers( array $answers, array $state, array $stale, array $cancel_verdicts, array $refused_decisions ): array {
			$verdicts = array();
			foreach ( $answers as $answer ) {
				$id = $answer['id'];
				switch ( $answer['kind'] ) {
					case 'intent':
						$verdicts[] = array_merge(
							array( 'intentId' => $id ),
							$state['settled'][ $id ]
								?? $stale[ $id ]
								?? $answer['verdict']
								?? array( 'status' => 'unknown' )
						);
						break;
					case 'decision':
						if ( isset( $refused_decisions[ $answer['index'] ] ) ) {
							$verdicts[] = array(
								'intentId' => $id,
								'status'   => 'refused',
								'reason'   => 'not-allowed',
							);
							break;
						}
						$verdicts[] = array(
							'intentId' => $id,
							'status'   => 'decided',
						);
						break;
					case 'cancel':
						$verdicts[] = array_merge( array( 'intentId' => $id ), $cancel_verdicts[ $id ] );
						break;
					default:
						$verdicts[] = $answer['verdict'];
				}
			}

			return $verdicts;
		}

		/**
		 * The answers the sender's tab must be sent: every answer except
		 * the ones a row stored by this request tells in full.
		 *
		 * A tab receives the rows after its position with the answer, its
		 * own among them, and takes its own row as the verdict. Such a
		 * verdict is not sent a second time. An answer stays in the list
		 * when no row of this request carries it: an edit refused without
		 * a row (`stale-base`), an edit that was sent again and whose row
		 * was stored by an earlier request, a cancellation, a review
		 * decision, and an edit that was stored and thrown away at once.
		 *
		 * @since 0.2.0
		 *
		 * @param array[] $answers      One entry per row, from decode_updates().
		 * @param array[] $verdicts One verdict per row, from build_answers().
		 * @param array   $told_by_row  Edit id => true, from store_plan().
		 * @return array[] The verdicts to send.
		 */
		private static function answers_for_sender( array $answers, array $verdicts, array $told_by_row ): array {
			$verdicts_for_sender = array();
			foreach ( $answers as $index => $answer ) {
				if ( 'intent' === $answer['kind'] && isset( $told_by_row[ $answer['id'] ] ) ) {
					continue;
				}
				$verdicts_for_sender[] = $verdicts[ $index ];
			}

			return $verdicts_for_sender;
		}

		/**
		 * Reads the rows of one request and sorts them into edits, review
		 * decisions and cancellations.
		 *
		 * A row that cannot be used is refused by itself and never fails
		 * the request: one bad row (a client bug, or a hostile crafted
		 * row) must not keep the good edits beside it from being stored,
		 * which would leave their author sending them again forever.
		 *
		 * Every row gets one entry in `answers`, in the order sent, so
		 * the sender gets one answer per row. An entry is one of:
		 *
		 * - `intent`: an edit. Its verdict is known after the commit. A
		 *   malformed edit with a readable id carries its refusal as
		 *   `verdict`, used unless the id already has a stored verdict.
		 *   The first row with an id decides for that id: `refusals`
		 *   lists the ids whose first row was malformed, for the commit
		 *   to store, and a later good row with such an id is not used.
		 * - `decision` or `cancel`: a usable review decision or
		 *   cancellation, answered by the commit. A `decision` carries
		 *   its place in `decisions` as `index`.
		 * - `refused`: a complete refusal. A row with no readable id is
		 *   named by `row`, its place in the request counted from 0.
		 *
		 * @since 0.0.3
		 *
		 * @param array  $updates  Typed updates as sent.
		 * @param string $author_tab_id The sender, stamped on every edit.
		 * @param int    $head_seq The newest position in the room.
		 * @return array{intents: array[], decisions: array[], cancels: array[], answers: array[], refusals: array<string, array>, refused: int}
		 */
		private static function decode_updates( array $updates, string $author_tab_id, int $head_seq ): array {
			$intents   = array();
			$decisions = array();
			$cancels   = array();
			$answers   = array();
			$refusals  = array();
			$seen      = array();
			$refused   = 0;
			// The position the last edit of this request was made at.
			$last_base_seq = null;

			$refuse = static function ( int $row, ?string $id, string $reason ) use ( &$answers, &$refused ): void {
				$verdict = array(
					'status' => 'discarded',
					'reason' => $reason,
				);
				if ( null === $id ) {
					$verdict = array_merge( array( 'row' => $row ), $verdict );
				} else {
					$verdict = array_merge( array( 'intentId' => $id ), $verdict );
				}
				$answers[] = array(
					'kind'    => 'refused',
					'id'      => $id,
					'verdict' => $verdict,
				);
				++$refused;
			};

			foreach ( array_values( $updates ) as $row => $update ) {
				$type    = is_array( $update ) ? ( $update['type'] ?? null ) : null;
				$data    = is_array( $update ) ? ( $update['data'] ?? null ) : null;
				$decoded = is_string( $data ) ? json_decode( $data, true ) : null;
				$decoded = is_array( $decoded ) ? $decoded : array();

				if ( self::UPDATE_TYPE_DECIDED === $type ) {
					$held_edit_id = self::readable_id( $decoded, 'heldEditId' );
					if ( null === $held_edit_id || ! in_array( $decoded['decision'] ?? null, array( 'accepted', 'dismissed' ), true ) ) {
						$refuse( $row, $held_edit_id, 'invalid-payload' );
						continue;
					}
					$decisions[] = $decoded;
					$answers[]   = array(
						'kind'  => 'decision',
						'id'    => $held_edit_id,
						'index' => count( $decisions ) - 1,
					);
					continue;
				}

				if ( self::UPDATE_TYPE_CANCEL === $type ) {
					$cancel_id = self::readable_id( $decoded, 'cancelId' );
					if ( null === $cancel_id || ! is_array( $decoded['intentIds'] ?? null ) || array() === $decoded['intentIds'] ) {
						$refuse( $row, $cancel_id, 'invalid-payload' );
						continue;
					}
					$cancels[] = $decoded;
					$answers[] = array(
						'kind' => 'cancel',
						'id'   => $cancel_id,
					);
					continue;
				}

				if ( self::UPDATE_TYPE_INTENT !== $type ) {
					// A tab may send edits, cancellations and review
					// decisions. The other row types are the server's.
					$refuse( $row, null, 'invalid-type' );
					continue;
				}

				$intent = $decoded;

				// A tab states the position an edit was made at once, on
				// the first edit of a request, and again only where it
				// changes. An edit without one has the one before it.
				if ( is_int( $intent['baseSeq'] ?? null ) ) {
					$last_base_seq = $intent['baseSeq'];
				} elseif ( ! array_key_exists( 'baseSeq', $intent ) && null !== $last_base_seq ) {
					$intent['baseSeq'] = $last_base_seq;
				}

				$intent_id = self::readable_id( $intent, 'intentId' );
				if ( null === $intent_id ) {
					$refuse( $row, null, 'invalid-payload' );
					continue;
				}

				// The fields the server writes itself are never taken from
				// a tab. A set-aside mark is, when it has the right shape.
				// Whether the row it names can be used is checked against
				// the history, in drop_repeats().
				$envelope_ok = ( ! array_key_exists( 'payloadParts', $intent ) || self::is_usable_payload_parts( $intent ) ) &&
					! array_key_exists( 'payloadAsSent', $intent ) &&
					! array_key_exists( 'absorbedLength', $intent ) &&
					( ! array_key_exists( 'heldByTab', $intent ) || WP_Intent_Log_Planner::is_held_by_tab_mark( $intent['heldByTab'] ) ) &&
					is_int( $intent['baseSeq'] ?? null ) && $intent['baseSeq'] >= 0 &&
					$intent['baseSeq'] <= $head_seq &&
					is_string( $intent['type'] ?? null ) &&
					is_array( $intent['payload'] ?? null ) &&
					( null === ( $intent['txnId'] ?? null ) || is_string( $intent['txnId'] ) );
				// Payloads reach typed planner/document code: validate the
				// full vocabulary schema up front so a malformed intent
				// discards cleanly instead of fataling mid-plan.
				$usable = $envelope_ok;
				// The planner checks the id and the type of an inserted
				// block and of each child. The rest of the body is checked
				// here, and first: the planner's check walks the children
				// and expects them to be a list.
				if ( $usable && 'insert_block' === $intent['type'] ) {
					$usable = self::is_usable_block_body( $intent['payload']['block'] ?? null );
				}
				$usable = $usable && WP_Intent_Log_Planner::is_valid_payload( $intent['type'], $intent['payload'] );
				if ( ! $usable ) {
					$verdict = array(
						'status' => 'discarded',
						'reason' => 'invalid-payload',
					);
					if ( ! isset( $seen[ $intent_id ] ) ) {
						$refusals[ $intent_id ] = $verdict;
					}
					$seen[ $intent_id ] = true;
					$answers[]          = array(
						'kind'    => 'intent',
						'id'      => $intent_id,
						'verdict' => $verdict,
					);
					++$refused;
					continue;
				}

				$seen[ $intent_id ] = true;
				$answers[]          = array(
					'kind'    => 'intent',
					'id'      => $intent_id,
					'verdict' => $refusals[ $intent_id ] ?? null,
				);
				if ( isset( $refusals[ $intent_id ] ) ) {
					// An earlier row of this request already refused the id.
					continue;
				}

				// Attribution is a server-side fact: stamp, never trust.
				// So is the position, which the commit stamps on storing.
				unset( $intent['seq'] );
				$intent['authorTabId'] = $author_tab_id;
				$intent['txnId']       = $intent['txnId'] ?? null;
				$intents[]             = $intent;
			}

			return array(
				'intents'   => $intents,
				'decisions' => $decisions,
				'cancels'   => $cancels,
				'answers'   => $answers,
				'refusals'  => $refusals,
				'refused'   => $refused,
			);
		}

		/**
		 * Whether the parts a tab sent with an edit can be used.
		 *
		 * A tab adjusts the edits it has not sent around the rows it
		 * receives. When someone else splits the block, an edit of its
		 * text gets one part per block (`payloadParts`), and the tab sends
		 * it that way. Only a text edit can have parts. Each part must be
		 * a valid payload of a text edit.
		 *
		 * @since 0.0.3
		 *
		 * @param array $intent The decoded edit.
		 * @return bool Whether the parts are usable.
		 */
		private static function is_usable_payload_parts( array $intent ): bool {
			$type    = $intent['type'] ?? null;
			$parts   = $intent['payloadParts'];
			$payload = $intent['payload'] ?? null;
			if (
				'edit_text' !== $type ||
				! is_array( $payload ) ||
				// Only blocks can split. A post field always has one target.
				WP_Intent_Log_Document::ENTITY_ID === ( $payload['syncId'] ?? null ) ||
				! is_array( $parts ) ||
				array_values( $parts ) !== $parts ||
				count( $parts ) < 2 ||
				count( $parts ) > self::MAX_PAYLOAD_PARTS
			) {
				return false;
			}
			foreach ( $parts as $part ) {
				if ( ! is_array( $part ) || ! WP_Intent_Log_Planner::is_valid_payload( $type, $part ) || WP_Intent_Log_Document::ENTITY_ID === $part['syncId'] ) {
					return false;
				}
			}
			return true;
		}

		/**
		 * Whether the current user may decide an open review item.
		 *
		 * An ordinary merge item is open to everyone who can edit the
		 * post, which the transport has already checked. An edit held
		 * because its author may not publish its markup is different:
		 * approving it publishes that markup, so only a user with
		 * `unfiltered_html` may approve it. Dismissing it throws the held
		 * edit away, which its author may also do.
		 *
		 * @since 0.0.3
		 *
		 * @param array  $proposal   The open item: `reason` and `authorTabId`.
		 * @param string $decision `restored` (approve) or `dismissed`.
		 * @return bool Whether the decision is allowed.
		 */
		private static function may_decide( array $proposal, string $decision ): bool {
			if ( self::HOLD_REQUIRES_APPROVAL !== $proposal['reason'] ) {
				return true;
			}
			if ( current_user_can( 'unfiltered_html' ) ) {
				return true;
			}

			// The actor id is `u{user id}c{client id}`, stamped by the server.
			$is_author = 0 === strpos( (string) $proposal['authorTabId'], 'u' . get_current_user_id() . 'c' );

			return 'dismissed' === $decision && $is_author;
		}

		/**
		 * Whether the body of an inserted block has the types the document
		 * code expects: text that is a string, formats that are a list of
		 * ranges, attributes that are a map, and children built the same
		 * way. A body of another shape would be stored as sent and then
		 * raise a PHP error whenever the room is read.
		 *
		 * The planner checks the id and the block type, of the block and
		 * of each child (see `is_valid_payload()`). This check runs before
		 * it, so it makes no assumption about either.
		 *
		 * @since 0.0.3
		 *
		 * @param mixed $block The block as sent.
		 * @return bool Whether the body can be stored.
		 */
		private static function is_usable_block_body( $block ): bool {
			if ( ! is_array( $block ) ) {
				return false;
			}
			foreach ( array( 'attrs', 'attrVersions', 'fields', 'children' ) as $key ) {
				if ( array_key_exists( $key, $block ) && ! is_array( $block[ $key ] ) ) {
					return false;
				}
			}
			foreach ( $block['attrVersions'] ?? array() as $version ) {
				if ( ! is_int( $version ) || $version < 0 ) {
					return false;
				}
			}
			if ( null !== ( $block['syncParent'] ?? null ) && ! is_string( $block['syncParent'] ) ) {
				return false;
			}

			// Text and formats may sit on the block itself, as a short form
			// of the `content` field.
			if ( ! self::is_usable_field( $block ) ) {
				return false;
			}
			foreach ( $block['fields'] ?? array() as $name => $field ) {
				if ( ! is_string( $name ) || '' === $name || ! is_array( $field ) || ! self::is_usable_field( $field ) ) {
					return false;
				}
			}
			foreach ( $block['children'] ?? array() as $child ) {
				if ( ! self::is_usable_block_body( $child ) ) {
					return false;
				}
			}

			return true;
		}

		/**
		 * Whether `text` and `formats`, where present, are a string and a
		 * list of `{ start, end, format }` ranges.
		 *
		 * @since 0.0.3
		 *
		 * @param array $field A field of an inserted block, or the block
		 *                     itself for the short form.
		 * @return bool Whether both have the expected types.
		 */
		private static function is_usable_field( array $field ): bool {
			if ( array_key_exists( 'text', $field ) && ! is_string( $field['text'] ) ) {
				return false;
			}
			if ( ! array_key_exists( 'formats', $field ) ) {
				return true;
			}
			if ( ! is_array( $field['formats'] ) ) {
				return false;
			}
			foreach ( $field['formats'] as $range ) {
				if (
					! is_array( $range ) ||
					! is_int( $range['start'] ?? null ) || $range['start'] < 0 ||
					! is_int( $range['end'] ?? null ) || $range['end'] < $range['start'] ||
					! is_string( $range['format'] ?? null ) || '' === $range['format']
				) {
					return false;
				}
			}

			return true;
		}

		/**
		 * Whether a list of stored rows holds an edit with no `seq`: the
		 * mark of a room written before edits carried their position. A
		 * text search, so a tab's first read of a long room stays cheap.
		 *
		 * @since 0.0.3
		 *
		 * @param array[] $rows Stored rows (`type`, `data`).
		 * @return bool Whether such an edit is among them.
		 */
		private static function has_unnumbered_edit( array $rows ): bool {
			foreach ( $rows as $row ) {
				if ( self::UPDATE_TYPE_INTENT === ( $row['type'] ?? null ) && false === strpos( (string) ( $row['data'] ?? '' ), '"seq":' ) ) {
					return true;
				}
			}

			return false;
		}

		/**
		 * Whether a room that holds rows was written with a lower protocol
		 * version than this one, or with none on record.
		 *
		 * The number is kept in room meta (PROTOCOL_META_KEY), stamped when
		 * the room's first document is stored. A storage that keeps no room
		 * meta cannot tell, and its rooms are read as they are.
		 *
		 * @since 0.0.3
		 *
		 * @param string  $room Room identifier.
		 * @param array[] $rows The room's stored rows, or the first of them.
		 * @return bool Whether the room must start over.
		 */
		private function is_older_protocol_room( string $room, array $rows ): bool {
			if ( array() === $rows || ! method_exists( $this->storage, 'get_room_meta' ) ) {
				return false;
			}
			$written_with = $this->storage->get_room_meta( $room, self::PROTOCOL_META_KEY );

			return ! is_int( $written_with ) || $written_with < self::PROTOCOL_VERSION;
		}

		/**
		 * The id a row carries under a key, when it is a non-empty string.
		 *
		 * @since 0.0.3
		 *
		 * @param array  $decoded The row's decoded data.
		 * @param string $key     The key that holds the id.
		 * @return string|null The id, or null when there is none to read.
		 */
		private static function readable_id( array $decoded, string $key ): ?string {
			$id = $decoded[ $key ] ?? null;

			return is_string( $id ) && '' !== $id ? $id : null;
		}

		/**
		 * Whether an HTML fragment carries markup the kses post filter would
		 * alter — content a user without `unfiltered_html` could not have
		 * authored through a normal filtered save.
		 *
		 * @since 7.2.0
		 *
		 * @param string $html Fragment.
		 * @return bool True when protected.
		 */
		private static function fragment_requires_unfiltered_html( string $html ): bool {
			return wp_kses_post( $html ) !== $html;
		}

		/**
		 * Whether a rich-text span format id would emit protected markup.
		 *
		 * Object formats (`obj|{"html":…}`) re-emit their HTML verbatim, so
		 * the embedded fragment is checked directly. Element formats are run
		 * through the codec's own serializer so the exact emitted bytes are
		 * what kses judges. Malformed ids are protected: never trust what
		 * cannot be fully understood.
		 *
		 * @since 7.2.0
		 *
		 * @param string $format Span format id.
		 * @return bool True when protected.
		 */
		private static function format_requires_unfiltered_html( string $format ): bool {
			$pipe = strpos( $format, '|' );
			$tag  = false === $pipe ? $format : substr( $format, 0, $pipe );
			if ( 'obj' === $tag ) {
				$args = json_decode( substr( $format, $pipe + 1 ), true );
				if ( ! is_array( $args ) || ! is_string( $args['html'] ?? null ) ) {
					return true;
				}
				return self::fragment_requires_unfiltered_html( $args['html'] );
			}
			$decoded = WP_Intent_Log_Rich_Text::decode_format( $format );
			if (
				null === $decoded ||
				! is_array( $decoded['attrs'] ) ||
				! preg_match( '/^[a-z][a-z0-9-]*$/', $decoded['tag'] )
			) {
				return true;
			}
			foreach ( $decoded['attrs'] as $name => $value ) {
				if ( ! is_string( $name ) || ! is_string( $value ) ) {
					return true;
				}
			}
			$html = WP_Intent_Log_Rich_Text::field_to_html(
				array(
					'text'    => 'x',
					'formats' => array(
						array(
							'start'  => 0,
							'end'    => 1,
							'format' => $format,
						),
					),
				)
			);
			return self::fragment_requires_unfiltered_html( $html );
		}

		/**
		 * Whether a `_wrapper` internal attr would emit protected markup.
		 * materialize() rebuilds the wrapper's open/close fragments VERBATIM
		 * around the field content, so they are judged as a fragment.
		 *
		 * @since 7.2.0
		 *
		 * @param mixed $wrapper The _wrapper attr value.
		 * @return bool True when protected.
		 */
		private static function wrapper_requires_unfiltered_html( $wrapper ): bool {
			if ( ! is_array( $wrapper ) ) {
				return true;
			}
			$open  = $wrapper['open'] ?? '';
			$close = $wrapper['close'] ?? '';
			if ( ! is_string( $open ) || ! is_string( $close ) ) {
				return true;
			}
			return self::fragment_requires_unfiltered_html( $open . 'x' . $close );
		}

		/**
		 * Whether an attribute value carries protected markup in any string
		 * leaf (recursively).
		 *
		 * Attribute strings are NOT merely comment-JSON: blocks whose save()
		 * emits an attribute as raw markup (core/html `content` being the
		 * canonical case — it has no html/rich-text source, so it rides the
		 * attr lane, not the codec field lane) round-trip attr strings
		 * straight into post_content on the next privileged save.
		 *
		 * @since 7.2.0
		 *
		 * @param mixed $value Attribute value.
		 * @return bool True when protected.
		 */
		private static function attr_value_requires_unfiltered_html( $value ): bool {
			if ( is_string( $value ) ) {
				return self::fragment_requires_unfiltered_html( $value );
			}
			if ( is_array( $value ) ) {
				foreach ( $value as $item ) {
					if ( self::attr_value_requires_unfiltered_html( $item ) ) {
						return true;
					}
				}
			}
			// Numbers, booleans, and null carry no markup.
			return false;
		}

		/**
		 * Whether a block spec carries markup its author may not publish
		 * without `unfiltered_html`.
		 *
		 * Judges the `_wrapper` internal attr, every other attr's string
		 * leaves, the block-level and per-field format spans, and recurses
		 * into child block specs.
		 *
		 * @since 7.2.0
		 *
		 * @param array $block Block spec (make_block() shape).
		 * @return bool True when the spec requires `unfiltered_html`.
		 */
		private static function block_spec_requires_unfiltered_html( array $block ): bool {
			/*
			 * Attributes: the _wrapper internal attr re-emits as raw markup
			 * on materialize; every OTHER attr's string leaves are judged
			 * too, because blocks like core/html render an attr as raw
			 * markup client-side (see attr_value_requires_unfiltered_html).
			 */
			$attrs = is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array();
			foreach ( $attrs as $key => $value ) {
				$protected = '_wrapper' === $key
					? self::wrapper_requires_unfiltered_html( $value )
					: self::attr_value_requires_unfiltered_html( $value );
				if ( $protected ) {
					return true;
				}
			}
			// make_block() also accepts block-level text/formats shorthand
			// (they become the content field); judge both shapes.
			$span_lists = array( $block['formats'] ?? array() );
			foreach ( $block['fields'] ?? array() as $field ) {
				$span_lists[] = is_array( $field ) ? ( $field['formats'] ?? array() ) : array();
			}
			foreach ( $span_lists as $spans ) {
				foreach ( $spans as $span ) {
					$format = is_array( $span ) ? ( $span['format'] ?? null ) : null;
					if ( ! is_string( $format ) || self::format_requires_unfiltered_html( $format ) ) {
						return true;
					}
				}
			}
			foreach ( $block['children'] ?? array() as $child ) {
				if ( self::block_spec_requires_unfiltered_html( $child ) ) {
					return true;
				}
			}
			return false;
		}

		/**
		 * Whether applying this intent would introduce markup its author may
		 * not publish without `unfiltered_html`.
		 *
		 * Markup-bearing payload surfaces: edit_text (the format ids of its
		 * steps, see text_edit_requires_unfiltered_html()), insert_block
		 * (the block spec's field
		 * formats, plus every attr's string leaves), set_attr (string
		 * leaves; blocks like core/html render an attr as raw markup), and
		 * set_property (string values — title and excerpt are kses-filtered
		 * at save for authors without the capability, so markup kses would
		 * rewrite must not relay to peers unreviewed). Plain text payloads
		 * (field text) are entity-encoded by the serializer and are always
		 * safe.
		 *
		 * @since 7.2.0
		 *
		 * @param array $intent Validated intent envelope.
		 * @return bool True when the intent requires the capability.
		 */
		public static function intent_requires_unfiltered_html( array $intent ): bool {
			$payload = $intent['payload'];
			switch ( $intent['type'] ) {
				case 'edit_text':
					// An edit that a split divided is applied part by part.
					foreach ( WP_Intent_Log_Document::payload_part_intents( $intent ) as $part ) {
						if ( self::text_edit_requires_unfiltered_html( $part['payload']['ops'] ) ) {
							return true;
						}
					}
					return false;
				case 'insert_block':
					return self::block_spec_requires_unfiltered_html( $payload['block'] );
				case 'set_attr':
					// _wrapper re-emits as raw markup on materialize; other
					// attrs can be rendered raw by the block's own save()
					// (core/html) — judge their string leaves.
					return '_wrapper' === $payload['key']
						? self::wrapper_requires_unfiltered_html( $payload['value'] )
						: self::attr_value_requires_unfiltered_html( $payload['value'] );
				case 'set_property':
					// String values judged like attr string leaves; numbers,
					// booleans, and null carry no markup.
					return self::attr_value_requires_unfiltered_html( $payload['value'] );
				default:
					return false;
			}
		}

		/**
		 * Whether the steps of a text edit carry markup their author may
		 * not publish without `unfiltered_html`.
		 *
		 * A format on any step is judged, a keep and an insert alike, and
		 * in BOTH directions. Turning a protected format on is the obvious
		 * case. Turning one off is held too: an author's change to
		 * protected markup arrives as an off and an on (a custom HTML block
		 * edit, for example), and letting the off half apply would strip
		 * the approved markup out of the document while the on half waits.
		 * Holding both keeps the block at its approved content until
		 * review. Typing inside protected markup is therefore held too,
		 * because the typed text carries the protected format.
		 *
		 *     // Held when `$link` is a protected format.
		 *     array( array( 'retain' => 3 ), array( 'insert' => 'x', 'attributes' => array( $link => true ) ) )
		 *     array( array( 'retain' => 3, 'attributes' => array( $link => null ) ) )
		 *
		 * @since 0.2.0
		 *
		 * @param array $ops The steps of the edit.
		 * @return bool True when the steps require the capability.
		 */
		private static function text_edit_requires_unfiltered_html( array $ops ): bool {
			foreach ( $ops as $op ) {
				if ( ! array_key_exists( 'attributes', $op ) || ! is_array( $op['attributes'] ) ) {
					continue;
				}
				// A value can be null (format off), so read the names.
				foreach ( array_keys( $op['attributes'] ) as $name ) {
					if ( self::format_requires_unfiltered_html( (string) $name ) ) {
						return true;
					}
				}
			}
			return false;
		}

		/**
		 * A short plain-text excerpt of an held intent's target field,
		 * for content-centric review rendering.
		 *
		 * @since 7.2.0
		 *
		 * @param array $doc    Document at settlement.
		 * @param array $intent The held intent (transformed form).
		 * @return string Excerpt (possibly empty).
		 */
		private static function proposal_excerpt( array $doc, array $intent ): string {
			$payload = $intent['payload'];
			$sync_id = $payload['syncId'] ?? $payload['survivorId'] ?? null;
			if ( ! is_string( $sync_id ) ) {
				return '';
			}
			$block = WP_Intent_Log_Document::get_block( $doc, $sync_id );
			if ( null === $block ) {
				return '';
			}
			$field = $payload['field'] ?? 'content';
			$text  = $block['fields'][ $field ]['text'] ?? '';
			return WP_Intent_Log_Document::text_slice( $text, 0, 80 );
		}

		/**
		 * Appends a compaction checkpoint and trims history behind the
		 * PREVIOUS checkpoint once the retained window reaches the interval.
		 *
		 * Retention invariant: rows from the previous checkpoint onward are
		 * always kept, so any client within one full checkpoint interval of
		 * the head resumes normally. Older clients hit the floor and receive
		 * the retained checkpoint as a reset snapshot. Held rows that
		 * would fall behind the floor are re-appended first — held work
		 * held for review must survive compaction.
		 *
		 * Requires the storage to expose per-room metadata (the post-meta
		 * storage does); silently skips checkpointing otherwise.
		 *
		 * @since 7.2.0
		 *
		 * @param string $room               Room identifier.
		 * @param int    $client_id          Requesting client id (row attribution).
		 * @param int    $window_intent_rows Intent rows since the newest
		 *                                   stored snapshot, after this commit.
		 * @param int    $head_seq           Engine seq at the new head.
		 * @param array  $head_doc           Document at the new head.
		 * @return bool Whether a checkpoint was appended.
		 */
		private function maybe_checkpoint( string $room, int $client_id, int $window_intent_rows, int $head_seq, array $head_doc ): bool {
			if ( ! method_exists( $this->storage, 'get_room_meta' ) || ! method_exists( $this->storage, 'set_room_meta' ) ) {
				return false;
			}

			/**
			 * Filters the intent-log checkpoint interval: a compaction
			 * checkpoint is appended once this many intent rows accumulate
			 * since the previous one.
			 *
			 * The default is sized for LIVE authoring frames, not just
			 * storage: the one-sided transform needs the priors between a
			 * client's observed frame and the head, and the trim keeps only
			 * rows from the PREVIOUS checkpoint onward. Two collaborators
			 * typing concurrently burn ~2 rows per keystroke (per-keystroke
			 * transports deliver them as fast), and an observed frame only
			 * advances past a peer's rows when the editor renders a push —
			 * which waits out the typing burst. At 100, two typists crossed
			 * the floor after ~48 keystrokes each and the burst tails discarded
			 * as stale-base (found by the real-websocket e2e lane). Intent
			 * rows are small JSON, so a 500-row interval (≤1000 retained
			 * rows) stays a modest, bounded tail.
			 *
			 * @since 7.2.0
			 *
			 * @param int    $interval Interval in intent rows.
			 * @param string $room     Room identifier.
			 */
			$interval = (int) apply_filters( 'wp_rtc_intent_log_checkpoint_interval', 500, $room );
			if ( $interval < 1 || $window_intent_rows < $interval ) {
				return false;
			}

			$previous = $this->storage->get_room_meta( $room, 'intent_log_checkpoint' );

			// UNRESOLVED held work held below the future floor
			// survives by re-appending it above the new checkpoint's
			// predecessor; resolved pairs age out with the trim (the
			// retention rule — see PROPOSAL-REVIEW.md).
			if ( is_array( $previous ) && isset( $previous['cursor'] ) ) {
				$rows           = $this->storage->get_updates_after_cursor( $room, 0 );
				$below          = array();
				$resolved_ids   = array();
				$found_previous = false;
				foreach ( $rows as $row ) {
					$decoded = json_decode( $row['data'], true );
					if ( is_array( $decoded ) && self::UPDATE_TYPE_DECIDED === $row['type'] && isset( $decoded['heldEditId'] ) ) {
						$resolved_ids[ $decoded['heldEditId'] ] = true;
					}
				}
				foreach ( $rows as $row ) {
					$decoded = json_decode( $row['data'], true );
					if ( ! is_array( $decoded ) ) {
						continue;
					}
					if (
						self::UPDATE_TYPE_SNAPSHOT === $row['type'] &&
						! empty( $decoded['checkpoint'] ) &&
						(int) ( $decoded['seq'] ?? -1 ) === (int) ( $previous['seq'] ?? -2 )
					) {
						$found_previous = true;
						break;
					}
					if (
						self::UPDATE_TYPE_HELD === $row['type'] &&
						! isset( $resolved_ids[ $decoded['intent']['intentId'] ?? '' ] )
					) {
						$below[] = $decoded;
					}
				}
				if ( $found_previous ) {
					foreach ( $below as $proposal ) {
						$this->add_row( $room, 0, self::UPDATE_TYPE_HELD, $proposal );
					}
				}
			}

			$stored = $this->add_row(
				$room,
				$client_id,
				self::UPDATE_TYPE_SNAPSHOT,
				array(
					'doc'        => $head_doc,
					'seq'        => $head_seq,
					'checkpoint' => true,
				)
			);
			if ( ! $stored ) {
				return false; // Non-fatal: the next commit retries.
			}
			// The checkpoint row's own transport cursor: the storage writes
			// postmeta directly, so the connection's last insert id IS the
			// row's meta_id (the storage's cached get_cursor() is stale
			// until the next read).
			global $wpdb;
			$cursor = (int) $wpdb->insert_id;
			if ( $cursor <= 0 ) {
				return true;
			}
			// phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Query Monitor's debug hook.
			do_action( 'qm/debug', "wp-rtc: checkpoint at seq {$head_seq} for {$room}" );
			$this->storage->set_room_meta(
				$room,
				'intent_log_checkpoint',
				array(
					'seq'    => $head_seq,
					'cursor' => $cursor,
				)
			);

			if ( is_array( $previous ) && isset( $previous['cursor'] ) ) {
				// Trim everything BELOW the previous checkpoint row (it
				// stays: it is the reset bootstrap for stale cursors) and
				// record the floor for the read path.
				$this->storage->remove_updates_before_cursor( $room, (int) $previous['cursor'] );
				$this->storage->set_room_meta( $room, 'intent_log_floor', (int) $previous['cursor'] );
				// phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Query Monitor's debug hook.
				do_action( 'qm/debug', "wp-rtc: trimmed history below cursor {$previous['cursor']} for {$room}" );
			}
			return true;
		}

		/**
		 * Returns rows after the cursor for a catching-up client.
		 *
		 * Unlike the relay engine, a client's OWN rows are not filtered out:
		 * the author needs the authoritative transformed form of its accepted
		 * intents in its local log copy for prediction parity.
		 *
		 * @since 7.2.0
		 *
		 * @param string $room      Room identifier.
		 * @param int    $client_id Client identifier.
		 * @param int    $cursor    Return rows after this cursor.
		 * @param array  $context   Transport context.
		 * @return array Room response data.
		 */
		public function get_updates_since( string $room, int $client_id, int $cursor, array $context ): array {
			/*
			 * Compaction floor: a cursor below the trimmed history cannot be
			 * caught up row-by-row (its missing rows are gone). Serve from
			 * the retained checkpoint row instead — the client receives it
			 * as a reset snapshot and re-bootstraps.
			 */
			if ( $cursor > 0 && method_exists( $this->storage, 'get_room_meta' ) ) {
				$floor = $this->storage->get_room_meta( $room, 'intent_log_floor' );
				if ( is_numeric( $floor ) && $cursor < (int) $floor ) {
					$cursor = (int) $floor - 1;
				}
			}

			$rows = $this->storage->get_updates_after_cursor( $room, $cursor );

			/*
			 * A room that holds no row at all has no first document yet.
			 * Build it, so the first tab receives the snapshot. The check
			 * comes after the read on purpose: the storage only knows the
			 * room's newest row once it has read, and a long-lived process
			 * may hold a position from before another process reset the
			 * room. A room that holds rows needs nothing more than the
			 * rows, so an ordinary poll never rebuilds the room's state.
			 */
			if (
				0 === $this->storage->get_cursor( $room ) ||
				( 0 === $cursor && ( self::has_unnumbered_edit( $rows ) || $this->is_older_protocol_room( $room, $rows ) ) )
			) {
				// The second case is a room written by an older protocol
				// version: before edits carried their position, or before
				// the room remembered its version. Loading it resets it
				// (see load_room()), so a tab that opens the post never
				// receives rows it cannot read.
				$this->load_room( $room );
				$rows = $this->storage->get_updates_after_cursor( $room, $cursor );
			}

			$typed_updates = array();
			foreach ( $rows as $row ) {
				$typed_updates[] = array(
					'data' => $row['data'],
					'type' => $row['type'],
				);
			}

			$response = array(
				'lastRowId'      => $this->storage->get_cursor( $room ),
				'room'           => $room,
				'should_compact' => false,
				'total_updates'  => $this->storage->get_update_count( $room ),
				'updates'        => $typed_updates,
			);

			// The room's newest position, when this request committed. The
			// tab compares it with the rows it has, to notice a missing one.
			if ( isset( $this->head_seq_stash[ $room ] ) ) {
				$response['headSeq'] = $this->head_seq_stash[ $room ];
				unset( $this->head_seq_stash[ $room ] );
			}

			// The debug envelope: engine facts from this request's ingest
			// half (the stash) plus read-side counts. Attached only when
			// the request opted in AND the site allows it (transport gate).
			if ( ! empty( $context['debug'] ) ) {
				$response['_debug'] = array_merge(
					$this->debug_stash[ $room ] ?? array(),
					array(
						'rows_returned' => count( $typed_updates ),
						'total_rows'    => $response['total_updates'],
					)
				);
				unset( $this->debug_stash[ $room ] );
			}

			return $response;
		}

		/**
		 * The engine document at an absolute log seq — the machine-writer
		 * preflight's diff base.
		 *
		 * @since 0.5.0
		 *
		 * @param string $room Room identifier.
		 * @param int    $seq  Absolute log seq.
		 * @return array|null Engine document, or null when the room is
		 *                    uninitialized or the seq is outside the
		 *                    retained window (below the floor / past head).
		 */
		public function document_at( string $room, int $seq ) {
			$state = $this->load_room( $room );
			if ( is_wp_error( $state ) || ! is_array( $state['genesis'] ?? null ) ) {
				return null;
			}
			$base_seq = (int) ( $state['base_seq'] ?? 0 );
			$head_seq = $base_seq + count( $state['log'] );
			if ( $seq < $base_seq || $seq > $head_seq ) {
				return null;
			}

			return self::document_at_seq( $state, $seq );
		}

		/**
		 * The document at a position inside a loaded room's history,
		 * replayed from the nearest stored snapshot at or before it.
		 *
		 * @since 0.0.3
		 *
		 * @param array $state Room state from load_room().
		 * @param int   $seq   A position from `base_seq` to the head.
		 * @return array Engine document.
		 */
		private static function document_at_seq( array $state, int $seq ): array {
			$from_seq = (int) $state['base_seq'];
			$from_doc = $state['genesis'];
			if ( $seq >= $state['snapshot_seq'] ) {
				$from_seq = (int) $state['snapshot_seq'];
				$from_doc = $state['snapshot_doc'];
			}

			return WP_Intent_Log_Document::replay(
				$from_doc,
				array_slice( $state['log'], $from_seq - (int) $state['base_seq'], $seq - $from_seq )
			);
		}

		/**
		 * The room's current head seq, or null pre-genesis.
		 *
		 * @since 0.5.0
		 *
		 * @param string $room Room identifier.
		 * @return int|null Head seq.
		 */
		public function head_seq( string $room ): ?int {
			$state = $this->load_room( $room );
			if ( is_wp_error( $state ) || ! is_array( $state['genesis'] ?? null ) ) {
				return null;
			}

			return (int) ( $state['base_seq'] ?? 0 ) + count( $state['log'] );
		}

		/**
		 * Materializes the room's document as serialized post content by
		 * replaying the accepted log over the genesis snapshot.
		 *
		 * @param string $room Room identifier.
		 * @return string|null Serialized block content, or null when the
		 *                     room cannot be loaded.
		 */
		public function materialize( string $room ): ?string {
			$state = $this->load_room( $room );
			if ( is_wp_error( $state ) ) {
				return null;
			}
			$doc = self::document_at_seq( $state, (int) $state['base_seq'] + count( $state['log'] ) );

			return self::serialize_document( $doc );
		}

		/**
		 * The room's newest document as post content, with the position it
		 * is at. Both come from one read of the room, so they belong
		 * together: a writer that changes this content and names this
		 * position as its base is compared with exactly what it read.
		 *
		 * @since 0.0.3
		 *
		 * @param string $room Room identifier.
		 * @return array{seq: int, content: string}|null The position and the
		 *               content, or null when the room cannot be loaded.
		 */
		public function head_content( string $room ): ?array {
			$state = $this->load_room( $room );
			if ( is_wp_error( $state ) || ! is_array( $state['genesis'] ?? null ) ) {
				return null;
			}
			$seq = (int) $state['base_seq'] + count( $state['log'] );

			return array(
				'seq'     => $seq,
				'content' => self::serialize_document( self::document_at_seq( $state, $seq ) ),
			);
		}

		/**
		 * Writes an engine document as serialized block content.
		 *
		 * @since 0.0.3
		 *
		 * @param array $doc Engine document.
		 * @return string Serialized block content.
		 */
		private static function serialize_document( array $doc ): string {
			$serialized = array();
			foreach ( $doc['root'] as $block ) {
				$serialized[] = serialize_block( self::to_serializable_block( $block ) );
			}

			return implode( "\n\n", $serialized );
		}

		/**
		 * Loads (and lazily initializes) a room's engine state from storage.
		 *
		 * @since 7.2.0
		 *
		 * @param string $room Room identifier.
		 * @return array|WP_Error array( 'genesis', 'log', 'settled' ).
		 */
		private function load_room( string $room ) {
			$kept = $this->room_state[ $room ] ?? null;
			if ( null !== $kept ) {
				/*
				 * Use the kept copy only while the row it was loaded at is
				 * still the room's newest. Another process may have written
				 * or reset the room since: a polling request beside the
				 * WebSocket daemon, a script save, or a tab that left.
				 */
				$newer = $this->storage->get_updates_after_cursor( $room, $kept['cursor'] );
				if ( array() === $newer && $this->storage->get_cursor( $room ) === $kept['cursor'] ) {
					return $kept;
				}
				unset( $this->room_state[ $room ] );
			}

			$rows           = $this->storage->get_updates_after_cursor( $room, 0 );
			$cursor         = $this->storage->get_cursor( $room );
			$genesis        = null;
			$log            = array();
			$settled        = array();
			$proposals_open = array();
			$resolved       = array();
			$base_seq       = 0;
			$snapshot_seq   = 0;
			$snapshot_doc   = null;
			$outdated       = false;

			foreach ( $rows as $row ) {
				$decoded = json_decode( $row['data'], true );
				if ( ! is_array( $decoded ) ) {
					continue;
				}
				switch ( $row['type'] ) {
					case self::UPDATE_TYPE_SNAPSHOT:
						$is_checkpoint = ! empty( $decoded['checkpoint'] );
						$seq           = $is_checkpoint ? (int) ( $decoded['seq'] ?? 0 ) : 0;
						if ( null === $genesis ) {
							/*
							 * The oldest stored snapshot is where the history
							 * starts: the room's first document, or the
							 * oldest checkpoint the trim kept. A second first
							 * document from a racing initializer is ignored,
							 * the same way on every server.
							 */
							$genesis      = $decoded['doc'];
							$base_seq     = $seq;
							$snapshot_seq = $seq;
							$snapshot_doc = $genesis;
						} elseif ( $is_checkpoint && $seq === $base_seq + count( $log ) ) {
							/*
							 * A later checkpoint. The edits before it stay in
							 * the history, with their verdicts, for as long
							 * as their rows are stored: an edit that was on
							 * its way when the checkpoint was written is
							 * still combined, and a repeat still gets its
							 * first verdict. The checkpoint only saves
							 * replaying those edits to reach the newest
							 * document.
							 */
							$snapshot_seq = $seq;
							$snapshot_doc = $decoded['doc'];
						} elseif ( $is_checkpoint ) {
							// The rows before it do not add up to its
							// position, so nothing before it can be used.
							$genesis      = $decoded['doc'];
							$base_seq     = $seq;
							$snapshot_seq = $seq;
							$snapshot_doc = $genesis;
							$log          = array();
							$settled      = array();
						}
						break;
					case self::UPDATE_TYPE_INTENT:
						// An edit with no position, or of a type this version
						// no longer has, was written by an older version.
						if ( ! is_int( $decoded['seq'] ?? null ) || in_array( $decoded['type'] ?? null, self::REMOVED_EDIT_TYPES, true ) ) {
							$outdated = true;
						}
						$log[]                           = $decoded;
						$settled[ $decoded['intentId'] ] = array( 'status' => 'applied' );
						break;
					case self::UPDATE_TYPE_HELD:
						$settled[ $decoded['intent']['intentId'] ]        = array(
							'status' => 'held',
							'reason' => $decoded['reason'],
						);
						$proposals_open[ $decoded['intent']['intentId'] ] = array(
							'reason'      => $decoded['reason'],
							'authorTabId' => $decoded['authorTabId'] ?? '',
						);
						break;
					case self::UPDATE_TYPE_DECIDED:
						unset( $proposals_open[ $decoded['heldEditId'] ] );
						$resolved[ $decoded['heldEditId'] ] = true;
						break;
					case self::UPDATE_TYPE_DISCARDED:
						// Overrides an intent row's 'applied': apply-time
						// discards are in the log but settled as discarded.
						$settled[ $decoded['intentId'] ] = array(
							'status' => 'discarded',
							'reason' => $decoded['reason'],
						);
						break;
				}
			}

			/*
			 * A room written by an older protocol version cannot be read by
			 * today's code, and there is no conversion. Replaying its rows
			 * would skip the edits this version does not know and build a
			 * wrong document without any error. Such a room holds an edit
			 * with no position, an edit of a removed type, or it carries a
			 * lower protocol number or none.
			 *
			 * The room is reset: emptied here, under the lock, and given a
			 * new first document from the saved post just below. Edits in
			 * it that were never saved are lost, and so are its open review
			 * items.
			 */
			if ( ! $outdated ) {
				$outdated = $this->is_older_protocol_room( $room, $rows );
			}
			if ( $outdated && method_exists( $this->storage, 'reset_room' ) ) {
				if ( isset( $this->room_lock_tokens[ $room ] ) ) {
					$this->storage->reset_room( $room );
					// phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Query Monitor's debug hook.
					do_action( 'qm/debug', "wp-rtc: reset room {$room} (written by an older protocol version)" );
				}
				$genesis        = null;
				$log            = array();
				$settled        = array();
				$proposals_open = array();
				$resolved       = array();
				$base_seq       = 0;
				$snapshot_seq   = 0;
			}

			$created = false;
			if ( null === $genesis && ! isset( $this->room_lock_tokens[ $room ] ) ) {
				/*
				 * The room has no first document, and this is not a commit
				 * (a commit holds the lock already). A read is the usual
				 * first caller. Take the lock and look again: two readers
				 * that both find the room empty must not both store a
				 * first document, and a reset must not run in between.
				 */
				$lock = $this->acquire_room_lock( $room );
				if ( is_wp_error( $lock ) ) {
					return $lock;
				}
				try {
					return $this->load_room( $room );
				} finally {
					$this->release_room_lock( $room );
				}
			}
			if ( null === $genesis ) {
				$genesis = $this->initialize_room( $room );
				if ( is_wp_error( $genesis ) ) {
					return $genesis;
				}
				$snapshot_doc = $genesis;
				$created      = true;
			}

			$state = array(
				'genesis'        => $genesis,
				'log'            => $log,
				'settled'        => $settled,
				// Review lifecycle: open proposals (escalations minus
				// decisions), each with its reason and author, and
				// resolved ids, for decision validation.
				'proposals_open' => $proposals_open,
				'decided'        => $resolved,
				// Engine seq of the oldest stored snapshot (0, or that
				// checkpoint's seq): log[i] is engine seq base_seq + i.
				'base_seq'       => $base_seq,
				// The newest stored snapshot, a shortcut to recent
				// documents. Equal to the genesis when there is only one.
				'snapshot_seq'   => $snapshot_seq,
				'snapshot_doc'   => $snapshot_doc,
				// The id of the room's newest row when this was loaded.
				'cursor'         => $cursor,
			);

			// A first document that was only just stored is not kept: its
			// row id is not known here, so the next use loads the room.
			if ( ! $created ) {
				$this->room_state[ $room ] = $state;
			}

			return $state;
		}

		/**
		 * Entity property registers seeded into a post room's genesis.
		 *
		 * Delegates to the shared genesis-props helper so every engine
		 * seeds the identical REST-shaped property set (scalar whitelist
		 * gated on post-type supports, taxonomies by rest_base, registered
		 * post meta as `meta.<key>`).
		 *
		 * @since 7.2.0
		 *
		 * @param WP_Post $post The room's post.
		 * @return array Property name => raw scalar value.
		 */
		private static function genesis_props( WP_Post $post ): array {
			return WP_RTC_Post_Genesis_Props::for_post( $post );
		}

		/**
		 * The post's text fields for the room's first document: the
		 * properties that merge letter by letter (the title, the excerpt,
		 * a text meta key a plugin named), each as a text field.
		 *
		 * They are kept apart from the other properties, which are
		 * replaced as a whole.
		 *
		 * @since 0.3.0
		 *
		 * @param WP_Post $post  The room's post.
		 * @param array   $props The post's properties.
		 * @return array `fields` ( name => field ) and `kinds` ( name =>
		 *               `rich` or `plain` ).
		 */
		private static function genesis_entity_text( WP_Post $post, array $props ): array {
			$kinds  = WP_RTC_Post_Genesis_Props::text_fields( $post, $props );
			$fields = array();

			foreach ( $kinds as $name => $kind ) {
				if ( WP_RTC_Post_Genesis_Props::TEXT_KIND_RICH === $kind ) {
					$fields[ $name ] = WP_Intent_Log_Rich_Text::html_to_field( $props[ $name ] );
				} else {
					// A text field in the browser holds a line break as
					// one letter.
					$fields[ $name ] = array(
						'text'    => str_replace( "\r\n", "\n", $props[ $name ] ),
						'formats' => array(),
					);
				}
			}

			return array(
				'fields' => $fields,
				'kinds'  => $kinds,
			);
		}

		/**
		 * Builds and stores the room's genesis snapshot.
		 *
		 * For a single post-type entity room, genesis derives from the post's
		 * current content: parsed blocks map onto the engine document, block
		 * identity comes from `metadata.syncId` when present and a
		 * deterministic genesis id otherwise. Other room kinds start empty.
		 *
		 * @since 7.2.0
		 *
		 * @param string $room Room identifier.
		 * @return array|WP_Error Genesis document.
		 */
		private function initialize_room( string $room ) {
			$parsed  = WP_RTC_Config::parse_room( $room );
			$genesis = array( 'root' => array() );

			if ( null !== $parsed && 'postType' === $parsed['entity_kind'] && ! empty( $parsed['object_id'] ) ) {
				$post = get_post( (int) $parsed['object_id'] );
				if ( $post instanceof WP_Post ) {
					$specs = '' === $post->post_content
						? array()
						: self::blocks_to_specs(
							parse_blocks( $post->post_content ),
							(int) $post->ID,
							array()
						);
					// Entity properties are per-name registers on the
					// document; genesis seeds them from the post so a
					// joining client sees the current values.
					$props   = self::genesis_props( $post );
					$entity  = self::genesis_entity_text( $post, $props );
					$genesis = WP_Intent_Log_Document::create_document(
						$specs,
						array_diff_key( $props, $entity['fields'] ),
						$entity
					);
				}
			}

			/*
			 * The room remembers the protocol version it is written with,
			 * so a later version can tell that it cannot read the rows (see
			 * load_room()). The number is stored before the first row: a
			 * room that holds rows always has its number.
			 */
			if (
				method_exists( $this->storage, 'set_room_meta' ) &&
				! $this->storage->set_room_meta( $room, self::PROTOCOL_META_KEY, self::PROTOCOL_VERSION )
			) {
				return new WP_Error(
					'rest_sync_storage_error',
					__( 'Failed to store the room genesis snapshot.', 'real-time-collaboration' ),
					array( 'status' => 500 )
				);
			}

			if ( ! $this->add_row( $room, 0, self::UPDATE_TYPE_SNAPSHOT, array( 'doc' => $genesis ) ) ) {
				return new WP_Error(
					'rest_sync_storage_error',
					__( 'Failed to store the room genesis snapshot.', 'real-time-collaboration' ),
					array( 'status' => 500 )
				);
			}

			/*
			 * The genesis snapshot is the room's FIRST stored row, so it must
			 * stamp the engine lineage: the transport only stamps lineage on
			 * client-supplied updates, and a room whose first write is this
			 * server-initiated genesis would otherwise pass the lineage check
			 * (null) after a site-level engine flip — letting another engine
			 * append rows into a room already containing intent-log rows.
			 */
			$this->storage->set_room_engine( $room, $this->get_slug() );

			return $genesis;
		}

		/**
		 * Maps parsed blocks onto engine block specs.
		 *
		 * @since 7.2.0
		 *
		 * @param array $blocks  Output of parse_blocks().
		 * @param int   $post_id Post ID (genesis id input).
		 * @param array $path    Block path within the post.
		 * @return array Block specs for WP_Intent_Log_Document.
		 */
		public static function blocks_to_specs( array $blocks, int $post_id, array $path ): array {
			$specs = array();
			$index = 0;
			foreach ( $blocks as $block ) {
				if ( empty( $block['blockName'] ) ) {
					/*
					 * Null-name fragments: whitespace between blocks is
					 * noise, but a run with real content is CLASSIC
					 * content — the editor models it as core/freeform, and
					 * dropping it here would erase it from the shared
					 * document (and from every collaborator's editor).
					 * Freeform content is arbitrary multi-fragment HTML, so
					 * no wrapper stripping: the full run goes through the
					 * codec.
					 */
					$text = trim( $block['innerHTML'] );
					if ( '' === $text ) {
						continue;
					}
					$specs[] = array(
						'syncId'    => WP_Intent_Log_Planner::genesis_sync_id( $post_id, 0, array_merge( $path, array( $index ) ) ),
						'blockType' => 'core/freeform',
						'attrs'     => array(),
						'fields'    => array(
							'content' => WP_Intent_Log_Rich_Text::html_to_field( $text ),
						),
						'children'  => array(),
					);
					++$index;
					continue;
				}
				$block_path = array_merge( $path, array( $index ) );
				$attrs      = is_array( $block['attrs'] ) ? $block['attrs'] : array();

				$sync_id = $attrs['metadata']['syncId'] ?? null;
				if ( ! WP_Intent_Log_Document::is_block_id( $sync_id ) ) {
					$sync_id = WP_Intent_Log_Planner::genesis_sync_id( $post_id, 0, $block_path );
				}
				if ( isset( $attrs['metadata']['syncId'] ) ) {
					unset( $attrs['metadata']['syncId'] );
					if ( array() === $attrs['metadata'] ) {
						unset( $attrs['metadata'] );
					}
				}

				/*
				 * The editor's `content` attribute is the INNER HTML of a
				 * block's single wrapper element ('<p>Hi</p>' → 'Hi'), and
				 * the client bridge captures in that form — then through the
				 * rich-text codec into plain text + format spans (THE text
				 * coordinate space). Genesis must store the same form or
				 * every text offset disagrees between client and server.
				 * The stripped wrapper is kept in an internal `_wrapper`
				 * attr (excluded from client capture) so materialize() can
				 * rebuild the full markup.
				 */
				$text    = trim( $block['innerHTML'] );
				$wrapper = null;
				if ( preg_match( '/^<([a-zA-Z][a-zA-Z0-9-]*)(\s[^>]*)?>(.*)<\/\1>$/s', $text, $matches ) ) {
					$wrapper = array(
						'open'  => '<' . $matches[1] . ( $matches[2] ?? '' ) . '>',
						'close' => '</' . $matches[1] . '>',
					);
					$text    = $matches[3];
				}
				if ( null !== $wrapper ) {
					$attrs['_wrapper'] = $wrapper;
				}

				$specs[] = array(
					'syncId'    => $sync_id,
					'blockType' => $block['blockName'],
					'attrs'     => $attrs,
					'fields'    => array(
						'content' => WP_Intent_Log_Rich_Text::html_to_field( $text ),
					),
					'children'  => self::blocks_to_specs( $block['innerBlocks'], $post_id, $block_path ),
				);
				++$index;
			}

			return $specs;
		}

		/**
		 * Maps an engine block back to a serialize_block()-compatible array.
		 *
		 * @since 7.2.0
		 *
		 * @param array $block Engine block.
		 * @return array WP_Block_Parser_Block-shaped array.
		 */
		private static function to_serializable_block( array $block ): array {
			// Classic content serializes BARE (null block name → no comment
			// delimiters, so no attrs and no persisted identity either —
			// freeform ids re-derive deterministically from genesis paths).
			if ( 'core/freeform' === $block['blockType'] ) {
				$text = WP_Intent_Log_Rich_Text::field_to_html(
					$block['fields']['content'] ?? array(
						'text'    => '',
						'formats' => array(),
					)
				);
				return array(
					'blockName'    => null,
					'attrs'        => array(),
					'innerBlocks'  => array(),
					'innerHTML'    => $text,
					'innerContent' => '' === $text ? array() : array( $text ),
				);
			}
			$attrs   = $block['attrs'];
			$wrapper = $attrs['_wrapper'] ?? null;
			unset( $attrs['_wrapper'] );
			$attrs['metadata']           = is_array( $attrs['metadata'] ?? null ) ? $attrs['metadata'] : array();
			$attrs['metadata']['syncId'] = $block['syncId'];

			$inner_blocks = array_map( array( __CLASS__, 'to_serializable_block' ), $block['children'] );
			$text         = WP_Intent_Log_Rich_Text::field_to_html(
				$block['fields']['content'] ?? array(
					'text'    => '',
					'formats' => array(),
				)
			);

			/*
			 * innerContent is an ORDERED interleave of HTML fragments and one
			 * null per inner block AT ITS POSITION. A container's wrapper must
			 * therefore split into an OPEN fragment before the child slots and
			 * a CLOSE fragment after them — concatenating open+close into one
			 * fragment serialized every child OUTSIDE its wrapper element, and
			 * the block validator rejected the materialized markup on the next
			 * parse (invalid-content recovery blocks after reload; found by
			 * the fuzzer's nested-group + save + reload lane).
			 */
			$open_fragment  = $text;
			$close_fragment = '';
			if ( is_array( $wrapper ) ) {
				$open_fragment  = ( $wrapper['open'] ?? '' ) . $text;
				$close_fragment = (string) ( $wrapper['close'] ?? '' );
			}
			$inner_content = array();
			if ( count( $inner_blocks ) > 0 ) {
				if ( '' !== $open_fragment ) {
					$inner_content[] = $open_fragment;
				}
				foreach ( $inner_blocks as $unused ) {
					$inner_content[] = null;
				}
				if ( '' !== $close_fragment ) {
					$inner_content[] = $close_fragment;
				}
			} else {
				$whole = $open_fragment . $close_fragment;
				if ( '' !== $whole ) {
					$inner_content[] = $whole;
				}
			}

			return array(
				'blockName'    => $block['blockType'],
				'attrs'        => $attrs,
				'innerBlocks'  => $inner_blocks,
				'innerHTML'    => $open_fragment . $close_fragment,
				'innerContent' => $inner_content,
			);
		}

		/**
		 * Stores one typed row for a room.
		 *
		 * @since 7.2.0
		 *
		 * @param string $room      Room identifier.
		 * @param int    $client_id Originating client id (0 = server).
		 * @param string $type      Row type.
		 * @param array  $payload   JSON-serializable payload.
		 * @return bool Whether the row was stored.
		 */
		private function add_row( string $room, int $client_id, string $type, array $payload ): bool {
			return $this->storage->add_update(
				$room,
				array(
					'client_id' => $client_id,
					'data'      => wp_json_encode( $payload ),
					'type'      => $type,
				)
			);
		}
	}
}
