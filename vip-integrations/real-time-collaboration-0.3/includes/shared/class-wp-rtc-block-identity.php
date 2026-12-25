<?php
/**
 * WP_RTC_Block_Identity class
 *
 * @package gutenberg
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'WP_RTC_Block_Identity' ) ) {

	/**
	 * The shared block-identity scheme: every block carries a durable
	 * `metadata.syncId`, and the blocks of a saved post get ids that any
	 * minter can compute on its own.
	 *
	 * Kept apart from the engine, so that any engine whose blocks carry a
	 * syncId can use it. The editor does not compute these ids. It
	 * receives them with the room's first document. The frozen vectors in
	 * `sync-id.json` are the contract (replayed through
	 * `WP_Intent_Log_Planner::genesis_sync_id`, which delegates here).
	 *
	 * @since 0.0.3
	 * @access private
	 */
	class WP_RTC_Block_Identity {

		/**
		 * Deterministic genesis syncId:
		 * base64url( sha256( "postId:revisionId:path.join('.')" )[0..16) ).
		 *
		 * @since 0.0.3
		 *
		 * @param int   $post_id     Post ID.
		 * @param int   $revision_id Revision ID.
		 * @param int[] $path        Block path (child indices from the root).
		 * @return string 22-character base64url syncId.
		 */
		public static function genesis_sync_id( int $post_id, int $revision_id, array $path ): string {
			$input  = $post_id . ':' . $revision_id . ':' . implode( '.', $path );
			$digest = substr( hash( 'sha256', $input, true ), 0, 16 );

			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Derives the base64url syncId from a binary digest.
			return rtrim( strtr( base64_encode( $digest ), '+/', '-_' ), '=' );
		}
	}
}
