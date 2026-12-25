<?php
/**
 * Confirmed reads of the plugin's own non-autoloaded options.
 *
 * @package XNetVN\AgentHubWP
 */

declare(strict_types=1);

namespace XNetVN\AgentHubWP\Persistence;

/** Treats an option as missing only after the database confirms that no row exists. */
final class StoredOption {
	/**
	 * Read one option, confirming absence with the database before returning a default.
	 *
	 * @param string $name   Option name.
	 * @param mixed  $absent Value returned only when the database confirms no row exists.
	 * @return mixed Stored value or the confirmed-absent value.
	 * @throws StorageException For an unavailable option read.
	 */
	public static function read( string $name, mixed $absent ): mixed {
		$missing = new \stdClass();
		$value   = get_option( $name, $missing );
		if ( $value !== $missing ) {
			return $value;
		}
		global $wpdb;
		$previous = $wpdb->suppress_errors( true );
		try {
			$sql = PreparedSql::make( $wpdb, 'SELECT COUNT(*) FROM %i WHERE option_name = %s', array( $wpdb->options, $name ) );
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- PreparedSql::make() binds every value with $wpdb->prepare().
			$count = $wpdb->get_var( $sql );
		} finally {
			$wpdb->suppress_errors( $previous );
		}
		if ( '0' === $count && '' === $wpdb->last_error ) {
			return $absent;
		}
		if ( '1' === $count && '' === $wpdb->last_error ) {
			$notoptions = wp_cache_get( 'notoptions', 'options' );
			$notoptions = is_array( $notoptions ) ? $notoptions : array();
			unset( $notoptions[ $name ] );
			wp_cache_set( 'notoptions', $notoptions, 'options' );
			$value = get_option( $name, $missing );
			if ( $value !== $missing ) {
				return $value;
			}
		}
		throw new StorageException( 'Stored option is unavailable.' );
	}
}
