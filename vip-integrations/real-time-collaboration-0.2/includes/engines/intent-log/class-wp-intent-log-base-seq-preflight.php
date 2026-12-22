<?php
/**
 * Intent-log: a save that names the version it started from.
 *
 * @package WPRealTimeCollaboration
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'WP_Intent_Log_Base_Seq_Preflight' ) ) {
	/**
	 * Lets a writer that is not an editor tab (a server-side agent, a
	 * script, WP-CLI, a plugin) change a post that people have open,
	 * through an ordinary save.
	 *
	 * The writer reads the post as it is in the room now, unsaved edits
	 * included, and the position that content is at (`seq`). Over REST
	 * that is the `collaboration` field of the post, returned when the
	 * request names it in `_fields`. The writer changes the content and
	 * saves it with that position: the `base_seq` request parameter over
	 * REST, `intent_log_base_seq` for `wp_update_post()`.
	 *
	 * The save is compared with the document at that position, and the
	 * difference becomes ordinary edits (WP_Intent_Log_Document_Diff).
	 * They go through the engine like a tab's edits: they are combined
	 * with what other people did in the meantime, checked for markup the
	 * author may not publish, and held for review where they clash. The
	 * post is then saved with the combined result, so the post and the
	 * room hold the same content, and the open editors show the change.
	 *
	 * A clash never refuses the save: the edits that fit are applied and
	 * the others wait for a person. Only a position the room no longer
	 * keeps, or a room that belongs to another engine, refuses it.
	 *
	 * Blocks are matched by the `metadata.syncId` in each block comment,
	 * which the content the writer reads carries. A block without one is
	 * a new block.
	 */
	class WP_Intent_Log_Base_Seq_Preflight {

		/**
		 * Client id attributed to base-seq writers in room rows.
		 */
		const WRITER_CLIENT_ID = 2000000003;

		/**
		 * The REST field that holds the room's content and position.
		 */
		const REST_FIELD = 'collaboration';

		/**
		 * The post types whose REST routes take `base_seq`.
		 */
		const POST_TYPES = array( 'post', 'page' );

		/**
		 * Merged canonical awaiting the data filter, keyed by post ID.
		 *
		 * @var array<int, string>
		 */
		private static $merged_content = array();

		/**
		 * The last preflight rejection.
		 *
		 * @var WP_Error|null
		 */
		private static $last_error = null;

		/**
		 * Verdicts of the last preflighted save's intents.
		 *
		 * @var array|null
		 */
		private static $last_verdicts = null;

		/**
		 * The edits the last preflighted save became, and its post.
		 *
		 * @var array{post_id: int, edits: array}|null
		 */
		private static $last_edits = null;

		/**
		 * Hooks the preflight.
		 *
		 * @since 0.5.0
		 *
		 * @return void
		 */
		public static function register(): void {
			add_filter( 'wp_insert_post_empty_content', array( __CLASS__, 'preflight' ), 10, 2 );
			add_filter( 'wp_insert_post_data', array( __CLASS__, 'apply_merged_content' ), 10, 2 );
			add_action( 'wp_after_insert_post', array( __CLASS__, 'cleanup' ) );
			add_action( 'rest_api_init', array( __CLASS__, 'register_rest_field' ) );
			foreach ( self::POST_TYPES as $type ) {
				add_filter( "rest_pre_insert_{$type}", array( __CLASS__, 'map_rest_base_seq' ), 10, 2 );
			}
		}

		/**
		 * The last preflight rejection, or null.
		 *
		 * @since 0.5.0
		 *
		 * @return WP_Error|null Rejection reason.
		 */
		public static function last_error(): ?WP_Error {
			return self::$last_error;
		}

		/**
		 * Per-intent verdicts of the last preflighted save — how each
		 * of the writer's edits settled (applied / held / discarded).
		 *
		 * @since 0.5.0
		 *
		 * @return array|null Verdicts.
		 */
		public static function last_verdicts(): ?array {
			return self::$last_verdicts;
		}

		/**
		 * The edits the last preflighted save became: each with its
		 * `type`, `payload`, `status` and, where there is one, `reason`.
		 *
		 * @since 0.0.3
		 *
		 * @return array|null The edits, or null before any such save.
		 */
		public static function last_edits(): ?array {
			return null === self::$last_edits ? null : self::$last_edits['edits'];
		}

		/**
		 * Adds the `collaboration` field to the posts and pages routes.
		 *
		 * @since 0.0.3
		 *
		 * @return void
		 */
		public static function register_rest_field(): void {
			if ( ! wp_rtc_is_collaboration_enabled() ) {
				return;
			}

			register_rest_field(
				self::POST_TYPES,
				self::REST_FIELD,
				array(
					'get_callback' => array( __CLASS__, 'get_rest_field' ),
					'schema'       => array(
						'description' => __( 'The post as it is in its collaborative editing session: the content with unsaved edits, and the position it is at. Returned only when _fields names it.', 'real-time-collaboration' ),
						'type'        => array( 'object', 'null' ),
						'context'     => array( 'edit' ),
						'readonly'    => true,
						'properties'  => array(
							'seq'     => array( 'type' => 'integer' ),
							'content' => array( 'type' => 'string' ),
							'edits'   => array( 'type' => 'array' ),
						),
					),
				)
			);
		}

		/**
		 * The value of the `collaboration` field.
		 *
		 * Reading it loads the room, so it is worked out only for a
		 * request that names the field in `_fields`, never for an
		 * ordinary read of a post or a list of posts.
		 *
		 * @since 0.0.3
		 *
		 * @param array           $post    The prepared post.
		 * @param string          $field   The field's name.
		 * @param WP_REST_Request $request The request.
		 * @return array|null `seq` and `content`, and after a save with
		 *                    `base_seq` the `edits` it became. Null when
		 *                    the field was not asked for, the user may not
		 *                    edit the post, or the room is not intent-log's.
		 */
		public static function get_rest_field( $post, $field, $request ) {
			$post_id = (int) ( $post['id'] ?? 0 );
			if (
				! in_array( self::REST_FIELD, wp_parse_list( $request['_fields'] ?? array() ), true ) ||
				$post_id <= 0 ||
				! current_user_can( 'edit_post', $post_id )
			) {
				return null;
			}

			$room   = 'postType/' . get_post_type( $post_id ) . ':' . $post_id;
			$engine = self::engine_for( $room );
			$head   = is_wp_error( $engine ) ? null : $engine->head_content( $room );
			if ( null === $head ) {
				return null;
			}

			if (
				'GET' !== $request->get_method() &&
				null !== self::$last_edits &&
				$post_id === self::$last_edits['post_id']
			) {
				$head['edits'] = self::$last_edits['edits'];
			}

			return $head;
		}

		/**
		 * Maps a REST request's `base_seq` param onto the prepared post,
		 * and refuses the request when the save could not be merged.
		 *
		 * @since 0.5.0
		 *
		 * @param stdClass        $prepared Prepared post object.
		 * @param WP_REST_Request $request  Request.
		 * @return stdClass|WP_Error Prepared post, or why the save is refused.
		 */
		public static function map_rest_base_seq( $prepared, $request ) {
			$base_seq = $request['base_seq'] ?? null;
			if ( ! is_numeric( $base_seq ) || is_wp_error( $prepared ) ) {
				return $prepared;
			}

			// Refuse here, with a status and a reason. A refusal inside
			// the save itself reaches the caller as "content is empty".
			$post_id = (int) ( $prepared->ID ?? 0 );
			if ( $post_id > 0 && isset( $prepared->post_content ) ) {
				$room   = 'postType/' . get_post_type( $post_id ) . ':' . $post_id;
				$engine = self::engine_for( $room );
				if ( is_wp_error( $engine ) ) {
					return $engine;
				}
				if ( null === $engine->document_at( $room, (int) $base_seq ) ) {
					return self::stale_error();
				}
			}

			$prepared->intent_log_base_seq = (int) $base_seq;
			return $prepared;
		}

		/**
		 * Diffs and ingests a save carrying `intent_log_base_seq`.
		 *
		 * @since 0.5.0
		 *
		 * @param bool  $maybe_empty Whether the post is considered empty.
		 * @param array $postarr     Slashed, sanitized post data.
		 * @return bool True aborts the write.
		 */
		public static function preflight( $maybe_empty, $postarr ) {
			if ( $maybe_empty || ! is_array( $postarr ) || ! isset( $postarr['intent_log_base_seq'] ) || ! is_numeric( $postarr['intent_log_base_seq'] ) ) {
				return $maybe_empty;
			}
			$post_id = isset( $postarr['ID'] ) ? (int) $postarr['ID'] : 0;
			if ( $post_id <= 0 || ! interface_exists( 'WP_RTC_Storage' ) ) {
				return $maybe_empty;
			}

			self::$last_error    = null;
			self::$last_verdicts = null;
			self::$last_edits    = null;

			$post_type = isset( $postarr['post_type'] ) ? (string) $postarr['post_type'] : (string) get_post_type( $post_id );
			$room      = 'postType/' . $post_type . ':' . $post_id;

			$engine = self::engine_for( $room );
			if ( is_wp_error( $engine ) ) {
				self::$last_error = $engine;
				return true;
			}

			$base_seq = (int) $postarr['intent_log_base_seq'];
			$base_doc = $engine->document_at( $room, $base_seq );
			if ( null === $base_doc ) {
				self::$last_error = self::stale_error();
				return true;
			}

			$content = (string) wp_unslash( $postarr['post_content'] ?? '' );
			$blocks  = WP_Intent_Log_Document_Diff::name_new_blocks( parse_blocks( $content ) );
			$specs   = WP_Intent_Log_Engine::blocks_to_specs( $blocks, $post_id, array() );
			$intents = WP_Intent_Log_Document_Diff::to_intents( $base_doc, $specs );
			$edits   = array();

			if ( array() !== $intents ) {
				// A room's first write records which engine wrote it.
				$storage = wp_rtc_get_storage();
				if ( null === $storage->get_room_engine( $room ) ) {
					$storage->set_room_engine( $room, $engine->get_slug() );
				}

				// The same content saved again from the same position gets
				// the same ids, so a repeated request changes nothing.
				$batch   = md5( $content . '|' . $base_seq );
				$updates = array();
				foreach ( $intents as $index => $intent ) {
					$intent_id = 'ext-' . $batch . '-' . $index;
					$edits[]   = array(
						'intentId' => $intent_id,
						'type'     => $intent['type'],
						'payload'  => $intent['payload'],
					);
					$updates[] = array(
						'type' => WP_Intent_Log_Engine::UPDATE_TYPE_INTENT,
						'data' => wp_json_encode(
							array(
								'intentId' => $intent_id,
								'baseSeq'  => $base_seq,
								'type'     => $intent['type'],
								'payload'  => $intent['payload'],
							)
						),
					);
				}
				$result = $engine->handle_updates( $room, self::WRITER_CLIENT_ID, 0, $updates, array() );
				if ( is_wp_error( $result ) ) {
					self::$last_error = $result;
					return true;
				}
				self::$last_verdicts = $result['verdicts'];
				foreach ( is_array( $result['verdicts'] ) ? $result['verdicts'] : array() as $answer ) {
					foreach ( $edits as $index => $edit ) {
						if ( ( $answer['intentId'] ?? null ) === $edit['intentId'] ) {
							$edits[ $index ]['status'] = (string) ( $answer['status'] ?? 'unknown' );
							if ( isset( $answer['reason'] ) ) {
								$edits[ $index ]['reason'] = (string) $answer['reason'];
							}
						}
					}
				}
			}
			self::$last_edits = array(
				'post_id' => $post_id,
				'edits'   => $edits,
			);

			// The save lands as the merged canonical (identity metadata
			// included) — post and room stay convergent, and any held
			// collisions surface in the review lane rather than the post.
			$merged = $engine->materialize( $room );
			if ( is_string( $merged ) ) {
				self::$merged_content[ $post_id ] = $merged;
			}

			return $maybe_empty;
		}

		/**
		 * Replaces the content being saved with the merged canonical.
		 *
		 * @since 0.5.0
		 *
		 * @param array $data    Slashed post data about to be saved.
		 * @param array $postarr Raw post array.
		 * @return array Post data.
		 */
		public static function apply_merged_content( array $data, array $postarr ): array {
			$post_id = isset( $postarr['ID'] ) ? (int) $postarr['ID'] : 0;
			if ( $post_id > 0 && isset( self::$merged_content[ $post_id ] ) ) {
				$data['post_content'] = wp_slash( self::$merged_content[ $post_id ] );
				unset( self::$merged_content[ $post_id ] );
			}
			return $data;
		}

		/**
		 * Clears leftover per-request state after a save completes.
		 *
		 * @since 0.5.0
		 *
		 * @return void
		 */
		public static function cleanup(): void {
			self::$merged_content = array();
		}

		/**
		 * The refusal for a position the room no longer keeps.
		 *
		 * @return WP_Error The error.
		 */
		private static function stale_error(): WP_Error {
			return new WP_Error(
				'intent_log_base_seq_stale',
				__( 'The given base seq is outside the room\'s retained window. Re-read the post and retry against its current state.', 'real-time-collaboration' ),
				array( 'status' => 409 )
			);
		}

		/**
		 * The intent-log engine for a post's room, when the room is its.
		 *
		 * A room nobody has written to yet is intent-log's when the site
		 * resolves that engine for it: the room then starts from the
		 * saved post, as it does for the first editor tab.
		 *
		 * @param string $room Room identifier.
		 * @return WP_Intent_Log_Engine|WP_Error The engine, or why the
		 *                                       room cannot be used.
		 */
		private static function engine_for( string $room ) {
			$storage = wp_rtc_get_storage();
			$engine  = ( new WP_RTC_Engine_Registry( $storage ) )->get_engine_for_room( $room );
			// A read that does not create the room's storage, where the
			// storage has one.
			$lineage = method_exists( $storage, 'peek_room_engine' ) ? $storage->peek_room_engine( $room ) : $storage->get_room_engine( $room );
			if ( ! $engine instanceof WP_Intent_Log_Engine || ( null !== $lineage && $lineage !== $engine->get_slug() ) ) {
				return new WP_Error(
					'intent_log_base_seq_no_room',
					__( 'This post has no intent-log room to merge with.', 'real-time-collaboration' ),
					array( 'status' => 409 )
				);
			}

			return $engine;
		}
	}
}
