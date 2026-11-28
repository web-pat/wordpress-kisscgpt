<?php
/** Durable, non-autoloaded job records with bounded retention. @package DirectOpenAIArticleGenerator */

namespace DOAG;

defined( 'ABSPATH' ) || exit;

final class Job_Store {

	public const CLEANUP_HOOK = 'doag_cleanup_job';
	public const SWEEP_STATE  = 'doag_cleanup_cursor';

	/**
	 * Independent of the cron option: a consumed one-shot cannot be our only way to find old briefs.
	 * Freeze each scan's upper bound so steady new submissions cannot starve retries of older rows.
	 */
	public static function maybe_sweep(): void {
		global $wpdb;
		$state = get_option( self::SWEEP_STATE, array() );
		if ( ( $state['after'] ?? 0 ) > time() ) {
			return;
		}
		$cursor = (int) ( $state['cursor'] ?? 0 );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Bounded keyset scan of plugin-owned, non-autoloaded options.
		$end  = (int) ( $state['end'] ?? $wpdb->get_var( "SELECT MAX(option_id) FROM {$wpdb->options}" ) );
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT option_id, option_name FROM {$wpdb->options} WHERE option_id > %d AND option_id <= %d AND (option_name LIKE %s OR option_name LIKE %s) ORDER BY option_id LIMIT 10",
				$cursor,
				$end,
				$wpdb->esc_like( 'doag_job_' ) . '%',
				$wpdb->esc_like( 'doag_user_job_' ) . '%'
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery
		if ( $wpdb->last_error ) {
			return;
		}
		$next = array( 'after' => time() + 10 * MINUTE_IN_SECONDS );
		if ( 10 === count( $rows ) ) {
			$next = array(
				'after'  => time() + MINUTE_IN_SECONDS,
				'cursor' => (int) end( $rows )->option_id,
				'end'    => $end,
			);
		}
		update_option( self::SWEEP_STATE, $next, false );
		foreach ( $rows as $row ) {
			$id = str_starts_with( $row->option_name, 'doag_job_' ) ? substr( $row->option_name, 9 ) : get_option( $row->option_name );
			if ( is_string( $id ) && wp_is_uuid( $id, 4 ) ) {
				self::cleanup( $id );
			}
		}
	}

	public static function create( string $id, array $job ): bool {
		// Arrange cleanup before publishing the record to a concurrent worker.
		$scheduled = wp_schedule_single_event( $job['created'] + 30 * MINUTE_IN_SECONDS, self::CLEANUP_HOOK, array( $id ), true );
		if ( ( is_wp_error( $scheduled ) || ! $scheduled ) && ! wp_next_scheduled( self::CLEANUP_HOOK, array( $id ) ) ) {
			return false;
		}
		return self::insert( 'doag_job_' . $id, $job );
	}

	private static function insert( string $name, $value ): bool {
		global $wpdb;
		// add_option() can overwrite a concurrent insert; adoption must never reset a running job.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Insert-only semantics require the unique option_name index.
		$inserted = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $name, maybe_serialize( $value ) ) );
		wp_cache_delete( $name, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		return 1 === $inserted;
	}

	public static function remember_user( int $user_id, string $id ): void {
		$user_key = 'doag_user_job_' . $user_id;
		// Legacy adoption must not replace a newer job's pointer.
		if ( self::insert( $user_key, $id ) || get_option( $user_key ) === $id ) {
			delete_transient( $user_key );
		}
	}

	public static function get( string $id ): ?array {
		$job = get_option( 'doag_job_' . $id );
		if ( ! is_array( $job ) ) {
			// Adopt outstanding jobs from versions that used transient-only storage.
			$job = get_transient( 'doag_job_' . $id );
			if ( ! is_array( $job ) ) {
				return null;
			}
			if ( $job['created'] + 30 * MINUTE_IN_SECONDS <= time() ) {
				delete_transient( 'doag_job_' . $id );
				return null;
			}
			if ( ! self::create( $id, $job ) ) {
				// Another request may have adopted and even claimed the same legacy job.
				$job = get_option( 'doag_job_' . $id );
				if ( ! is_array( $job ) ) {
					return null; // Never call the API without a durable record.
				}
			}
			$user_key = 'doag_user_job_' . $job['user_id'];
			if ( get_transient( $user_key ) === $id && ! get_option( $user_key ) ) {
				self::remember_user( $job['user_id'], $id );
			}
			delete_transient( 'doag_job_' . $id );
		}
		if ( $job['created'] + 30 * MINUTE_IN_SECONDS <= time() ) {
			self::cleanup( $id );
			return null;
		}
		return $job;
	}

	public static function associated_post( string $guid ): ?int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Recover after an interrupted post insert, even when metadata was never written.
		$post_id = $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE guid = %s AND post_type = 'post' LIMIT 1", $guid ) );
		return $wpdb->last_error ? null : (int) $post_id;
	}

	public static function transition( string $id, array $job, array $next ): bool {
		global $wpdb;
		$name = 'doag_job_' . $id;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- A stale worker must neither overwrite nor resurrect a job.
		$claimed = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", maybe_serialize( $next ), $name, maybe_serialize( $job ) ) );
		wp_cache_delete( $name, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		return 1 === $claimed;
	}

	private static function remove_option( string $name, ?string $expected = null ): bool {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Confirm removal independently of the object cache; never remove a newer pointer.
		$deleted = null === $expected
			? $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s", $name ) )
			: $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", $name, $expected ) );
		wp_cache_delete( $name, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		if ( 0 !== $deleted ) {
			return 1 === $deleted;
		}
		$current = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery
		return ! $wpdb->last_error && ( null === $current || ( null !== $expected && $expected !== $current ) );
	}

	public static function delete( string $id ): bool {
		global $wpdb;
		$name = 'doag_job_' . $id;
		$job  = get_option( $name );
		if ( ! self::remove_option( $name ) ) {
			self::retry_cleanup( $id );
			return false;
		}
		if ( is_array( $job ) ) {
			$keys = array( 'doag_user_job_' . $job['user_id'] );
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Retry pointer cleanup after the brief was already removed.
			$keys = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s AND option_value = %s", $wpdb->esc_like( 'doag_user_job_' ) . '%', $id ) );
			if ( $wpdb->last_error ) {
				self::retry_cleanup( $id );
				return false;
			}
		}
		foreach ( $keys as $user_key ) {
			if ( ! self::remove_option( $user_key, $id ) ) {
				self::retry_cleanup( $id );
				return false;
			}
			if ( get_transient( $user_key ) === $id ) {
				delete_transient( $user_key );
			}
		}
		delete_transient( 'doag_job_' . $id );
		wp_clear_scheduled_hook( self::CLEANUP_HOOK, array( $id ) );
		wp_clear_scheduled_hook( Background_Generator::HOOK, array( $id ) );
		return true;
	}

	private static function retry_cleanup( string $id ): void {
		if ( ! wp_next_scheduled( self::CLEANUP_HOOK, array( $id ) ) ) {
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::CLEANUP_HOOK, array( $id ) );
		}
	}

	public static function cleanup( string $id ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- A failed read or stale negative cache entry is not evidence of deletion.
		$value = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", 'doag_job_' . $id ) );
		if ( $wpdb->last_error ) {
			self::retry_cleanup( $id );
			return;
		}
		$job = maybe_unserialize( $value );
		if ( ( null === $value || ( is_array( $job ) && $job['created'] + 30 * MINUTE_IN_SECONDS <= time() ) ) && self::delete( $id ) ) {
			Generation_Lock::release( Generation_Lock::QUEUE, $id );
		}
	}
}
