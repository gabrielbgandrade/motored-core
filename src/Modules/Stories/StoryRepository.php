<?php
/**
 * Persistence and cached storefront queries for Stories (motored_stories).
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\Stories;

use Motored\Core\Support\Cache;
use Motored\Core\Support\Db;

defined( 'ABSPATH' ) || exit;

// Table names come from Db::table(); scalar parameters use $wpdb->prepare().
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

/**
 * Stores and queries active/pending/rejected stories. Cache is never the source of truth
 * and is invalidated via Cache::bump() on every mutation.
 */
final class StoryRepository {

	public const CACHE_GROUP = 'motored_stories';
	public const CACHE_TTL   = 300;

	public const STATUS_PUBLISHED = 'published';
	public const STATUS_DRAFT     = 'draft';
	public const STATUS_PENDING   = 'pending';
	public const STATUS_REJECTED  = 'rejected';

	/**
	 * Table name.
	 */
	public static function table(): string {
		return Db::table( 'stories' );
	}

	/**
	 * Active, non-expired published stories ordered oldest-first within store-first grouping (like Instagram).
	 * Cached for CACHE_TTL seconds; also filters by current UTC time in PHP so an expired story disappears
	 * immediately even before the cache TTL expires.
	 *
	 * @return list<array<string,mixed>>
	 */
	public static function active(): array {
		$rows = Cache::remember(
			'active_list',
			static function (): array {
				global $wpdb;
				$table = self::table();
				$now   = gmdate( 'Y-m-d H:i:s' );
				$sql   = $wpdb->prepare(
					"SELECT id, user_id, author_name, author_type, media_type, attachment_id, file_path, poster_path, mime_type, file_size, duration_sec, mute_video, is_pinned, sort_order, never_expires, caption, product_id, overlay_id, overlay_pos, link_url, link_label, status, views_count, published_at, expires_at, created_at
					FROM {$table}
					WHERE status = %s AND ( never_expires = 1 OR ( expires_at IS NOT NULL AND expires_at > %s ) )
					ORDER BY is_pinned DESC, CASE WHEN author_type = 'store' THEN 0 ELSE 1 END ASC, sort_order ASC, published_at DESC, id DESC
					LIMIT 50",
					self::STATUS_PUBLISHED,
					$now
				);
				$res   = $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared above.
				return is_array( $res ) ? $res : array();
			},
			self::CACHE_TTL,
			self::CACHE_GROUP
		);

		if ( ! is_array( $rows ) ) {
			return array();
		}

		$now_ts = time();
		$live   = array();
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			if ( empty( $row['never_expires'] ) ) {
				$exp = isset( $row['expires_at'] ) && is_string( $row['expires_at'] ) ? strtotime( $row['expires_at'] . ' UTC' ) : false;
				if ( false === $exp || $exp <= $now_ts ) {
					continue;
				}
			}
			$live[] = $row;
		}
		return $live;
	}

	/**
	 * Inserts a new story row and returns its ID (0 on failure).
	 *
	 * @param array<string,mixed> $data Story fields.
	 */
	public static function insert( array $data ): int {
		global $wpdb;
		$now_gmt = gmdate( 'Y-m-d H:i:s' );
		$status  = isset( $data['status'] ) && in_array( $data['status'], array( self::STATUS_PUBLISHED, self::STATUS_DRAFT, self::STATUS_PENDING, self::STATUS_REJECTED ), true )
			? (string) $data['status']
			: self::STATUS_PUBLISHED;

		$never_expires = ! empty( $data['never_expires'] ) ? 1 : 0;
		$published_at  = self::STATUS_PUBLISHED === $status ? $now_gmt : null;
		$expires_at    = ( self::STATUS_PUBLISHED === $status && 0 === $never_expires )
			? gmdate( 'Y-m-d H:i:s', time() + ( Config::ttl_hours() * HOUR_IN_SECONDS ) )
			: null;

		$row = array(
			'user_id'       => isset( $data['user_id'] ) ? absint( $data['user_id'] ) : 0,
			'author_name'   => self::clip( sanitize_text_field( (string) ( $data['author_name'] ?? '' ) ), 120 ),
			'author_type'   => 'customer' === ( $data['author_type'] ?? '' ) ? 'customer' : 'store',
			'media_type'    => 'video' === ( $data['media_type'] ?? '' ) ? 'video' : 'image',
			'attachment_id' => isset( $data['attachment_id'] ) ? absint( $data['attachment_id'] ) : 0,
			'file_path'     => Storage::sanitize_relative( (string) ( $data['file_path'] ?? '' ) ),
			'poster_path'   => Storage::sanitize_relative( (string) ( $data['poster_path'] ?? '' ) ),
			'mime_type'     => self::clip( sanitize_text_field( (string) ( $data['mime_type'] ?? '' ) ), 64 ),
			'file_size'     => isset( $data['file_size'] ) ? max( 0, (int) $data['file_size'] ) : 0,
			'duration_sec'  => isset( $data['duration_sec'] ) ? max( 1, min( 60, (int) $data['duration_sec'] ) ) : Config::image_duration(),
			'mute_video'    => ! empty( $data['mute_video'] ) ? 1 : 0,
			'is_pinned'     => ! empty( $data['is_pinned'] ) ? 1 : 0,
			'sort_order'    => isset( $data['sort_order'] ) ? max( 0, (int) $data['sort_order'] ) : 0,
			'never_expires' => $never_expires,
			'caption'       => self::clip( sanitize_text_field( (string) ( $data['caption'] ?? '' ) ), 240 ),
			'product_id'    => isset( $data['product_id'] ) ? absint( $data['product_id'] ) : 0,
			'overlay_id'    => isset( $data['overlay_id'] ) ? absint( $data['overlay_id'] ) : 0,
			'overlay_pos'   => self::sanitize_pos( (string) ( $data['overlay_pos'] ?? 'bottom' ) ),
			'link_url'      => self::link( (string) ( $data['link_url'] ?? '' ) ),
			'link_label'    => self::clip( sanitize_text_field( (string) ( $data['link_label'] ?? '' ) ), 60 ),
			'status'        => $status,
			'views_count'   => 0,
			'published_at'  => $published_at,
			'expires_at'    => $expires_at,
			'created_at'    => $now_gmt,
		);

		$ok = $wpdb->insert(
			self::table(),
			$row,
			array( '%d', '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%d', '%d', '%d', '%d', '%d', '%d', '%s', '%d', '%d', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s' )
		);

		if ( false === $ok ) {
			return 0;
		}
		// The transient fallback can insert an option and replace wpdb's last insert ID.
		$story_id = (int) $wpdb->insert_id;
		self::flush_cache();
		return $story_id;
	}

	/**
	 * Finds one story by ID.
	 *
	 * @param int $id Story ID.
	 * @return array<string,mixed>|null
	 */
	public static function find( int $id ): ?array {
		if ( $id < 1 ) {
			return null;
		}
		global $wpdb;
		$table = self::table();
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Approves a pending/rejected story and starts its 24-hour clock from now.
	 *
	 * @param int $id Story ID.
	 */
	public static function approve( int $id ): bool {
		if ( $id < 1 ) {
			return false;
		}
		$story = self::find( $id );
		if ( null === $story ) {
			return false;
		}
		global $wpdb;
		$now_gmt       = gmdate( 'Y-m-d H:i:s' );
		$never_expires = ! empty( $story['never_expires'] );
		$exp_gmt       = $never_expires ? null : gmdate( 'Y-m-d H:i:s', time() + ( Config::ttl_hours() * HOUR_IN_SECONDS ) );
		$updated       = $wpdb->update(
			self::table(),
			array(
				'status'       => self::STATUS_PUBLISHED,
				'published_at' => $now_gmt,
				'expires_at'   => $exp_gmt,
			),
			array( 'id' => $id ),
			array( '%s', '%s', '%s' ),
			array( '%d' )
		);
		if ( false === $updated ) {
			return false;
		}
		self::flush_cache();
		return true;
	}

	/**
	 * Updates editable story metadata (before or after publishing) and optionally publishes/unpublishes it.
	 *
	 * @param int                 $id          Story ID.
	 * @param array<string,mixed> $data        Fields to update.
	 * @param bool                $publish_now Whether to transition status to published and start TTL (unless permanent).
	 */
	public static function update_details( int $id, array $data, bool $publish_now = false ): bool {
		if ( $id < 1 ) {
			return false;
		}
		$existing = self::find( $id );
		if ( null === $existing ) {
			return false;
		}

		global $wpdb;
		$is_pinned     = array_key_exists( 'is_pinned', $data ) ? ( ! empty( $data['is_pinned'] ) ? 1 : 0 ) : ( ! empty( $existing['is_pinned'] ) ? 1 : 0 );
		$never_expires = array_key_exists( 'never_expires', $data ) ? ( ! empty( $data['never_expires'] ) ? 1 : 0 ) : ( ! empty( $existing['never_expires'] ) ? 1 : 0 );

		$fields  = array(
			'author_name'   => self::clip( sanitize_text_field( (string) ( $data['author_name'] ?? $existing['author_name'] ?? '' ) ), 120 ),
			'duration_sec'  => isset( $data['duration_sec'] ) ? max( 1, min( 60, (int) $data['duration_sec'] ) ) : (int) ( $existing['duration_sec'] ?? Config::image_duration() ),
			'mute_video'    => array_key_exists( 'mute_video', $data ) ? ( ! empty( $data['mute_video'] ) ? 1 : 0 ) : ( ! empty( $existing['mute_video'] ) ? 1 : 0 ),
			'is_pinned'     => $is_pinned,
			'never_expires' => $never_expires,
			'caption'       => self::clip( sanitize_text_field( (string) ( $data['caption'] ?? $existing['caption'] ?? '' ) ), 240 ),
			'product_id'    => array_key_exists( 'product_id', $data ) ? absint( $data['product_id'] ) : (int) ( $existing['product_id'] ?? 0 ),
			'overlay_id'    => array_key_exists( 'overlay_id', $data ) ? absint( $data['overlay_id'] ) : (int) ( $existing['overlay_id'] ?? 0 ),
			'overlay_pos'   => self::sanitize_pos( (string) ( $data['overlay_pos'] ?? $existing['overlay_pos'] ?? 'bottom' ) ),
			'link_url'      => self::link( (string) ( $data['link_url'] ?? $existing['link_url'] ?? '' ) ),
			'link_label'    => self::clip( sanitize_text_field( (string) ( $data['link_label'] ?? $existing['link_label'] ?? '' ) ), 60 ),
		);
		$formats = array( '%s', '%d', '%d', '%d', '%d', '%s', '%d', '%d', '%s', '%s', '%s' );

		$current_status = (string) ( $existing['status'] ?? '' );
		$target_status  = self::target_status(
			$current_status,
			isset( $data['status'] ) && is_string( $data['status'] ) ? $data['status'] : '',
			$publish_now
		);
		$was_published  = self::STATUS_PUBLISHED === $current_status;
		$is_published   = self::STATUS_PUBLISHED === $target_status;

		if ( $current_status !== $target_status ) {
			$fields['status'] = $target_status;
			$formats[]        = '%s';
		}

		if ( $is_published ) {
			if ( ! $was_published || empty( $existing['published_at'] ) ) {
				$fields['published_at'] = gmdate( 'Y-m-d H:i:s' );
				$formats[]              = '%s';
			}
			if ( 1 === $never_expires ) {
				$fields['expires_at'] = null;
				$formats[]            = '%s';
			} elseif ( ! $was_published || ! empty( $existing['never_expires'] ) || empty( $existing['expires_at'] ) ) {
				$fields['expires_at'] = gmdate( 'Y-m-d H:i:s', time() + ( Config::ttl_hours() * HOUR_IN_SECONDS ) );
				$formats[]            = '%s';
			}
		} elseif ( 1 === $never_expires ) {
			$fields['expires_at'] = null;
			$formats[]            = '%s';
		}

		$updated = $wpdb->update( self::table(), $fields, array( 'id' => $id ), $formats, array( '%d' ) );
		if ( false === $updated ) {
			return false;
		}
		self::flush_cache();
		return true;
	}

	/**
	 * Toggles the pinned state of a story (pinned stories stay first on the storefront with a pin badge).
	 *
	 * @param int  $id     Story ID.
	 * @param bool $pinned Pin state.
	 */
	public static function set_pinned( int $id, bool $pinned ): bool {
		if ( $id < 1 ) {
			return false;
		}
		global $wpdb;
		$updated = $wpdb->update(
			self::table(),
			array( 'is_pinned' => $pinned ? 1 : 0 ),
			array( 'id' => $id ),
			array( '%d' ),
			array( '%d' )
		);
		if ( false === $updated ) {
			return false;
		}
		self::flush_cache();
		return true;
	}

	/**
	 * Persists sequential display order (`sort_order`) for a list of story IDs.
	 *
	 * @param array<int,int> $ordered_ids Story IDs in desired display order.
	 */
	public static function reorder( array $ordered_ids ): bool {
		$ids = array();
		foreach ( $ordered_ids as $raw ) {
			$id = absint( $raw );
			if ( $id > 0 && ! in_array( $id, $ids, true ) ) {
				$ids[] = $id;
			}
		}
		if ( array() === $ids ) {
			return false;
		}

		global $wpdb;
		$table = self::table();
		$pos   = 10;
		foreach ( $ids as $id ) {
			$wpdb->update(
				$table,
				array( 'sort_order' => $pos ),
				array( 'id' => $id ),
				array( '%d' ),
				array( '%d' )
			);
			$pos += 10;
		}
		self::flush_cache();
		return true;
	}

	/**
	 * Marks a story as rejected (hidden from storefront; files cleaned up on delete or purge).
	 *
	 * @param int $id Story ID.
	 */
	public static function reject( int $id ): bool {
		if ( $id < 1 ) {
			return false;
		}
		global $wpdb;
		$updated = $wpdb->update(
			self::table(),
			array( 'status' => self::STATUS_REJECTED ),
			array( 'id' => $id ),
			array( '%s' ),
			array( '%d' )
		);
		if ( false === $updated ) {
			return false;
		}
		self::flush_cache();
		return true;
	}

	/**
	 * Updates media paths/metadata after background FFmpeg optimization.
	 *
	 * @param int    $id          Story ID.
	 * @param string $file_path   Relative media path.
	 * @param string $poster_path Relative poster path.
	 * @param string $mime_type   MIME type.
	 * @param int    $file_size   File size in bytes.
	 */
	public static function update_media( int $id, string $file_path, string $poster_path, string $mime_type, int $file_size ): bool {
		if ( $id < 1 ) {
			return false;
		}
		global $wpdb;
		$updated = $wpdb->update(
			self::table(),
			array(
				'file_path'   => Storage::sanitize_relative( $file_path ),
				'poster_path' => Storage::sanitize_relative( $poster_path ),
				'mime_type'   => self::clip( sanitize_text_field( $mime_type ), 64 ),
				'file_size'   => max( 0, $file_size ),
			),
			array( 'id' => $id ),
			array( '%s', '%s', '%s', '%d' ),
			array( '%d' )
		);
		if ( false === $updated ) {
			return false;
		}
		self::flush_cache();
		return true;
	}

	/**
	 * Links an overlay block ID to a story and flushes storefront cache.
	 *
	 * @param int $id         Story ID.
	 * @param int $overlay_id Overlay post/block ID.
	 */
	public static function set_overlay( int $id, int $overlay_id ): bool {
		if ( $id < 1 ) {
			return false;
		}
		global $wpdb;
		$updated = $wpdb->update(
			self::table(),
			array( 'overlay_id' => max( 0, $overlay_id ) ),
			array( 'id' => $id ),
			array( '%d' ),
			array( '%d' )
		);
		if ( false === $updated ) {
			return false;
		}
		self::flush_cache();
		return true;
	}

	/**
	 * Permanently deletes a story's media files from disk AND removes its DB row.
	 *
	 * @param int $id Story ID.
	 */
	public static function delete( int $id ): bool {
		$story = self::find( $id );
		if ( null === $story ) {
			return false;
		}
		global $wpdb;
		// Row first: if the DELETE fails the files stay, so the story never points to missing media.
		$deleted = $wpdb->delete( self::table(), array( 'id' => $id ), array( '%d' ) );
		if ( false === $deleted || $deleted < 1 ) {
			return false;
		}
		Storage::delete_files( (string) ( $story['file_path'] ?? '' ), (string) ( $story['poster_path'] ?? '' ) );
		StoryPostType::delete_for_story( $id, (int) ( $story['overlay_id'] ?? 0 ) );
		self::flush_cache();
		/**
		 * Fires after a story and its files are permanently deleted (expiration or manual delete).
		 * Contract 1.25: lets the theme remove any legacy story-owned builder overlay block.
		 *
		 * @param int                 $id    Deleted story ID.
		 * @param array<string,mixed> $story Deleted story row.
		 */
		do_action( 'motored_story_deleted', $id, $story );
		return true;
	}

	/**
	 * Lists stories for the admin management screen.
	 *
	 * @param string $filter Filter tab: all|active|pending|rejected.
	 * @param int    $limit  Max rows.
	 * @return list<array<string,mixed>>
	 */
	public static function list_for_admin( string $filter = 'all', int $limit = 100 ): array {
		global $wpdb;
		$table = self::table();
		$limit = max( 1, min( 200, $limit ) );
		$now   = gmdate( 'Y-m-d H:i:s' );

		if ( 'active' === $filter ) {
			$sql = $wpdb->prepare(
				"SELECT * FROM {$table} WHERE status = %s AND ( never_expires = 1 OR ( expires_at IS NOT NULL AND expires_at > %s ) ) ORDER BY is_pinned DESC, sort_order ASC, published_at DESC, id DESC LIMIT %d",
				self::STATUS_PUBLISHED,
				$now,
				$limit
			);
		} elseif ( 'draft' === $filter ) {
			$sql = $wpdb->prepare(
				"SELECT * FROM {$table} WHERE status = %s ORDER BY sort_order ASC, id DESC LIMIT %d",
				self::STATUS_DRAFT,
				$limit
			);
		} elseif ( 'pending' === $filter ) {
			$sql = $wpdb->prepare(
				"SELECT * FROM {$table} WHERE status = %s ORDER BY id DESC LIMIT %d",
				self::STATUS_PENDING,
				$limit
			);
		} elseif ( 'rejected' === $filter ) {
			$sql = $wpdb->prepare(
				"SELECT * FROM {$table} WHERE status = %s ORDER BY id DESC LIMIT %d",
				self::STATUS_REJECTED,
				$limit
			);
		} else {
			$sql = $wpdb->prepare(
				"SELECT * FROM {$table} ORDER BY CASE WHEN status = 'pending' THEN 0 ELSE 1 END ASC, is_pinned DESC, sort_order ASC, published_at DESC, id DESC LIMIT %d",
				$limit
			);
		}

		$rows = $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared above.
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Returns counts for admin stats and pending badge.
	 *
	 * @return array{active:int,draft:int,pending:int,rejected:int,expired:int,views:int}
	 */
	public static function counts(): array {
		global $wpdb;
		$table = self::table();
		$now   = gmdate( 'Y-m-d H:i:s' );

		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT
					SUM( status = %s AND ( never_expires = 1 OR ( expires_at IS NOT NULL AND expires_at > %s ) ) ) AS active,
					SUM( CASE WHEN status = %s AND ( never_expires = 1 OR ( expires_at IS NOT NULL AND expires_at > %s ) ) THEN views_count ELSE 0 END ) AS views,
					SUM( status = %s AND never_expires = 0 AND ( expires_at IS NULL OR expires_at <= %s ) ) AS expired,
					SUM( status = %s ) AS draft,
					SUM( status = %s ) AS pending,
					SUM( status = %s ) AS rejected
				FROM {$table}",
				self::STATUS_PUBLISHED,
				$now,
				self::STATUS_PUBLISHED,
				$now,
				self::STATUS_PUBLISHED,
				$now,
				self::STATUS_DRAFT,
				self::STATUS_PENDING,
				self::STATUS_REJECTED
			),
			ARRAY_A
		);
		$row = is_array( $row ) ? $row : array();

		return array(
			'active'   => (int) ( $row['active'] ?? 0 ),
			'draft'    => (int) ( $row['draft'] ?? 0 ),
			'pending'  => (int) ( $row['pending'] ?? 0 ),
			'rejected' => (int) ( $row['rejected'] ?? 0 ),
			'expired'  => (int) ( $row['expired'] ?? 0 ),
			'views'    => (int) ( $row['views'] ?? 0 ),
		);
	}

	/**
	 * Number of customer stories waiting for moderation (admin menu badge and upload cap).
	 * Cached in the stories bucket, which every mutation bumps; the database stays the source of truth.
	 */
	public static function pending_count(): int {
		$count = Cache::remember(
			'pending_count',
			static function (): int {
				global $wpdb;
				$table = self::table();
				return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE status = %s", self::STATUS_PENDING ) );
			},
			self::CACHE_TTL,
			self::CACHE_GROUP
		);
		return is_numeric( $count ) ? (int) $count : 0;
	}

	/**
	 * Number of stories submitted by a user in the last 24 hours (rate limiting).
	 *
	 * @param int $user_id WordPress user ID.
	 */
	public static function count_recent_by_user( int $user_id ): int {
		if ( $user_id < 1 ) {
			return 0;
		}
		global $wpdb;
		$table = self::table();
		$since = gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS );
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$table} WHERE user_id = %d AND created_at >= %s",
				$user_id,
				$since
			)
		);
	}

	/**
	 * Fetches stories due for permanent deletion (expired published stories or stale pending/rejected > 7 days).
	 *
	 * @param int $limit Batch size.
	 * @return list<array<string,mixed>>
	 */
	public static function find_due_for_purge( int $limit = 100 ): array {
		global $wpdb;
		$table     = self::table();
		$now       = gmdate( 'Y-m-d H:i:s' );
		$stale_gmt = gmdate( 'Y-m-d H:i:s', time() - ( 7 * DAY_IN_SECONDS ) );
		$limit     = max( 1, min( 500, $limit ) );

		$sql = $wpdb->prepare(
			"SELECT id, file_path, poster_path
			FROM {$table}
			WHERE (status = %s AND never_expires = 0 AND expires_at IS NOT NULL AND expires_at <= %s)
			   OR (status IN (%s, %s) AND created_at <= %s)
			ORDER BY id ASC
			LIMIT %d",
			self::STATUS_PUBLISHED,
			$now,
			self::STATUS_PENDING,
			self::STATUS_REJECTED,
			$stale_gmt,
			$limit
		);

		$rows = $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared above.
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Status a story moves to on an edit (pure, unit tested). Publishing is explicit; an edit may only
	 * switch between published and draft. A customer story waiting for moderation (pending) or rejected
	 * keeps its status when an editor (e.g. a page builder sending "draft") saves it, so it never leaves
	 * the moderation queue by accident.
	 *
	 * @param string $current     Current status.
	 * @param string $requested   Requested status ('' = keep).
	 * @param bool   $publish_now Explicit publish.
	 */
	public static function target_status( string $current, string $requested, bool $publish_now ): string {
		if ( $publish_now ) {
			return self::STATUS_PUBLISHED;
		}
		if ( in_array( $current, array( self::STATUS_PENDING, self::STATUS_REJECTED ), true ) ) {
			return $current;
		}
		if ( in_array( $requested, array( self::STATUS_PUBLISHED, self::STATUS_DRAFT ), true ) ) {
			return $requested;
		}
		return '' !== $current ? $current : self::STATUS_DRAFT;
	}

	/**
	 * Adds one view to each published story in the list (one UPDATE for the batch).
	 * The storefront list cache is not flushed: view counts are shown only in wp-admin.
	 *
	 * @param array<int,mixed> $ids Story IDs.
	 */
	public static function add_views( array $ids ): int {
		$clean = array();
		foreach ( $ids as $raw ) {
			$id = is_numeric( $raw ) ? (int) $raw : 0;
			if ( $id > 0 && ! in_array( $id, $clean, true ) ) {
				$clean[] = $id;
			}
			if ( count( $clean ) >= 50 ) {
				break;
			}
		}
		if ( array() === $clean ) {
			return 0;
		}
		global $wpdb;
		$table = self::table();
		$marks = implode( ',', array_fill( 0, count( $clean ), '%d' ) );
		$args  = array_merge( array( self::STATUS_PUBLISHED ), $clean );
		// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Placeholders built from count($clean).
		$sql = $wpdb->prepare( "UPDATE {$table} SET views_count = views_count + 1 WHERE status = %s AND id IN ({$marks})", $args );
		$res = $wpdb->query( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared above.
		return is_numeric( $res ) ? (int) $res : 0;
	}

	/**
	 * Cuts a string to a number of characters without splitting a multibyte (UTF-8) character.
	 *
	 * @param string $value Text.
	 * @param int    $max   Max characters.
	 */
	public static function clip( string $value, int $max ): string {
		return function_exists( 'mb_substr' ) ? mb_substr( $value, 0, $max, 'UTF-8' ) : substr( $value, 0, $max );
	}

	/**
	 * Sanitized link URL, or '' when it does not fit the column (a cut URL would point somewhere else).
	 *
	 * @param string $url Raw URL.
	 */
	public static function link( string $url ): string {
		$clean = esc_url_raw( trim( $url ) );
		return strlen( $clean ) <= 500 ? $clean : '';
	}

	/**
	 * Normalizes overlay vertical alignment (`bottom` | `center` | `top`).
	 *
	 * @param string $pos Raw position.
	 */
	public static function sanitize_pos( string $pos ): string {
		return in_array( $pos, array( 'top', 'center', 'bottom' ), true ) ? $pos : 'bottom';
	}

	/**
	 * Invalidates cached storefront story lists.
	 */
	public static function flush_cache(): void {
		Cache::bump( self::CACHE_GROUP );
	}
}
