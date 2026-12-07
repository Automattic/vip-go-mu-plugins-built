<?php
/**
 * The queue of URLs waiting to be removed from Gist.ai.
 *
 * @package GistAnswers
 */

namespace GistAnswers\Plugin;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The queue of URLs waiting to be removed from Gist.ai: those of posts that stopped being eligible for ingestion
 * (trashed, deleted, unpublished, made private or password-protected).
 *
 * Each queued URL is its own row in a table of the site's own, so queuing or cancelling one removal is a single
 * atomic query, however many are queued, and two requests changing the queue at once can't undo each other's
 * changes. Removals are kept in a table, not in post meta, as the post may no longer exist.
 *
 * The table is created when the first URL is queued, rather than on activation, as plugins loaded from code (as on
 * WordPress VIP) are never activated.
 */
final class RemovalQueue {

	// The table's name, after the site's table prefix.
	private const TABLE = 'gist_answers_removals';

	// The version of the table that has been created on the site, if any. Stored per site, like the table.
	private const VERSION_OPTION = 'gist_answers_removals_db_version';

	// The current version of the table. CREATE TABLE IF NOT EXISTS doesn't change an existing table, so a change to its
	// columns needs this bumped, and dbDelta() (or an ALTER TABLE) in install().
	private const VERSION = 1;

	// Where version 1.0.17 queued removals, as one array of `url => array( 'after' => int, 'attempts' => int,
	// 'post_id' => int )`. Its entries are moved into the table when the table is created.
	private const LEGACY_OPTION = 'gist_answers_removal_queue';

	/**
	 * Get the name of the table of a site.
	 *
	 * @param int $blog_id Optional ID of the blog/site. Defaults to the current site.
	 *
	 * @return string The table name.
	 */
	public static function get_table_name( int $blog_id = 0 ): string {

		global $wpdb;

		return $wpdb->get_blog_prefix( 0 === $blog_id ? null : $blog_id ) . self::TABLE;
	}

	/**
	 * Queue a URL for removal, or, if it's already queued, queue it afresh: due at the given time, with no attempts.
	 *
	 * @param string $url          The URL.
	 * @param int    $post_id      The ID of the post it belonged to (which may be about to be deleted).
	 * @param int    $remove_after When the removal is due.
	 *
	 * @return bool True if the URL was queued, false if it couldn't be (e.g. the table couldn't be created).
	 */
	public static function add( string $url, int $post_id, int $remove_after ): bool {

		global $wpdb;

		if ( ! self::maybe_install( true ) ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own table, which isn't cached: the queue must be read and changed afresh, as WP-Cron and editors change it at the same time.
		$result = $wpdb->query(
			$wpdb->prepare(
				'INSERT INTO %i (url_hash, url, post_id, remove_after, attempts) VALUES (%s, %s, %d, %d, 0)
				ON DUPLICATE KEY UPDATE post_id = %d, remove_after = %d, attempts = 0',
				self::get_table_name(),
				self::hash( $url ),
				$url,
				$post_id,
				$remove_after,
				$post_id,
				$remove_after
			)
		);

		return false !== $result;
	}

	/**
	 * Take a URL out of the queue, if it's queued, e.g. because its post is eligible for ingestion again.
	 *
	 * @param string $url The URL.
	 *
	 * @return void
	 */
	public static function cancel( string $url ): void {

		global $wpdb;

		// This runs on every save of an eligible post, so it doesn't create the table if nothing has been queued yet.
		if ( ! self::maybe_install( false ) ) {
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- See add().
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE url_hash = %s', self::get_table_name(), self::hash( $url ) ) );
	}

	/**
	 * Get the earliest-due removals that are due by the given time.
	 *
	 * @param int $now   The time.
	 * @param int $limit The most removals to get.
	 *
	 * @return array<array{url: string, post_id: int, after: int, attempts: int}> The removals, earliest due first.
	 */
	public static function get_due( int $now, int $limit ): array {

		global $wpdb;

		if ( $limit < 1 || ! self::maybe_install( false ) ) {
			return array();
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- See add().
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT url, post_id, remove_after, attempts FROM %i WHERE remove_after <= %d ORDER BY remove_after LIMIT %d',
				self::get_table_name(),
				$now,
				$limit
			),
			ARRAY_A
		);

		return array_map(
			fn ( $row ) => array(
				'url'      => strval( $row['url'] ),
				'post_id'  => intval( $row['post_id'] ),
				'after'    => intval( $row['remove_after'] ),
				'attempts' => intval( $row['attempts'] ),
			),
			is_array( $rows ) ? $rows : array()
		);
	}

	/**
	 * Get when the earliest queued removal is due.
	 *
	 * @return int|null When the earliest queued removal is due, or null if nothing is queued.
	 */
	public static function get_next_due(): ?int {

		global $wpdb;

		if ( ! self::maybe_install( false ) ) {
			return null;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- See add().
		$next = $wpdb->get_var( $wpdb->prepare( 'SELECT MIN(remove_after) FROM %i', self::get_table_name() ) );

		return null === $next ? null : intval( $next );
	}

	/**
	 * Make a queued removal due at a new time, with a new attempt count, but only while it's still due when it was
	 * (so it wasn't cancelled, queued afresh, or claimed by another request meanwhile).
	 *
	 * @param string $url      The URL.
	 * @param int    $expected When the removal is due, as read.
	 * @param int    $after    When it's to be due.
	 * @param int    $attempts How many times it has been sent.
	 *
	 * @return bool True if the removal was changed, false otherwise.
	 */
	public static function move( string $url, int $expected, int $after, int $attempts ): bool {

		global $wpdb;

		if ( ! self::maybe_install( false ) ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- See add().
		$updated = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET remove_after = %d, attempts = %d WHERE url_hash = %s AND remove_after = %d',
				self::get_table_name(),
				$after,
				$attempts,
				self::hash( $url ),
				$expected
			)
		);

		return is_int( $updated ) && $updated > 0;
	}

	/**
	 * Take a removal out of the queue, but only while it's still due when it was (see move()).
	 *
	 * @param string $url      The URL.
	 * @param int    $expected When the removal is due, as read.
	 *
	 * @return bool True if the removal was taken out of the queue, false otherwise.
	 */
	public static function delete( string $url, int $expected ): bool {

		global $wpdb;

		if ( ! self::maybe_install( false ) ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- See add().
		$deleted = $wpdb->query(
			$wpdb->prepare(
				'DELETE FROM %i WHERE url_hash = %s AND remove_after = %d',
				self::get_table_name(),
				self::hash( $url ),
				$expected
			)
		);

		return is_int( $deleted ) && $deleted > 0;
	}

	/**
	 * Delete the current site's queue: its table, and the queue an earlier version left in an option.
	 *
	 * @return void
	 */
	public static function drop(): void {

		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Dropping the plugin's own table, as its data is being deleted.
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', self::get_table_name() ) );

		delete_option( self::VERSION_OPTION );
		delete_option( self::LEGACY_OPTION );
	}

	/**
	 * The `wpmu_drop_tables` filter: drop a site's table along with the site's other tables when the site is deleted.
	 *
	 * @param mixed $tables  The names of the tables to drop.
	 * @param mixed $blog_id The ID of the site being deleted.
	 *
	 * @return mixed The names of the tables to drop.
	 */
	public static function filter_tables_to_drop( mixed $tables, mixed $blog_id ): mixed {

		if ( is_array( $tables ) && intval( $blog_id ) > 0 ) {
			$tables[] = self::get_table_name( intval( $blog_id ) );
		}

		return $tables;
	}

	/**
	 * Make sure the current site's table exists, creating it if it doesn't (and moving into it the removals an earlier
	 * version queued) only when asked to, or when there are such removals to move.
	 *
	 * @param bool $create Whether to create the table if it doesn't exist.
	 *
	 * @return bool True if the table exists, false otherwise.
	 */
	private static function maybe_install( bool $create ): bool {

		if ( self::VERSION === intval( get_option( self::VERSION_OPTION, 0 ) ) ) {
			return true;
		}

		if ( ! $create && false === get_option( self::LEGACY_OPTION, false ) ) {
			return false;
		}

		return self::install();
	}

	/**
	 * Create the current site's table, and move into it the removals an earlier version queued in an option.
	 *
	 * Two requests may both do this at once: the table is only created if it doesn't exist, and a removal that's
	 * already in the table isn't replaced.
	 *
	 * @return bool True if the table was created (or already existed), false otherwise.
	 */
	private static function install(): bool {

		global $wpdb;

		// The URL is kept whole, but the key is its hash, as a URL can be longer than an index allows.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.NotPrepared -- Creating the plugin's own table, once per site; the charset clause is WordPress's own.
		$created = $wpdb->query(
			$wpdb->prepare(
				'CREATE TABLE IF NOT EXISTS %i (
					url_hash char(32) NOT NULL,
					url text NOT NULL,
					post_id bigint(20) unsigned NOT NULL DEFAULT 0,
					remove_after bigint(20) NOT NULL,
					attempts smallint(5) unsigned NOT NULL DEFAULT 0,
					PRIMARY KEY (url_hash),
					KEY remove_after (remove_after)
				) ' . $wpdb->get_charset_collate(),
				self::get_table_name()
			)
		);
		// phpcs:enable

		if ( false === $created ) {
			return false;
		}

		update_option( self::VERSION_OPTION, self::VERSION, true );

		$legacy = get_option( self::LEGACY_OPTION, false );

		if ( is_array( $legacy ) ) {

			foreach ( $legacy as $url => $entry ) {

				if ( ! is_string( $url ) || '' === $url || ! is_array( $entry ) ) {
					continue;
				}

				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- See add().
				$wpdb->query(
					$wpdb->prepare(
						'INSERT IGNORE INTO %i (url_hash, url, post_id, remove_after, attempts) VALUES (%s, %s, %d, %d, %d)',
						self::get_table_name(),
						self::hash( $url ),
						$url,
						intval( $entry['post_id'] ?? 0 ),
						intval( $entry['after'] ?? 0 ),
						intval( $entry['attempts'] ?? 0 )
					)
				);
			}
		}

		if ( false !== $legacy ) {
			delete_option( self::LEGACY_OPTION );
		}

		return true;
	}

	/**
	 * Get the key of a URL in the table.
	 *
	 * @param string $url The URL.
	 *
	 * @return string The key.
	 */
	private static function hash( string $url ): string {
		return md5( $url );
	}
}
