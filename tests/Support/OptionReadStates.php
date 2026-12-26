<?php
/**
 * Prepare unconfirmed option read states for integration tests.
 *
 * @package XNetVN\AgentHubWP
 */

declare(strict_types=1);

namespace XNetVN\AgentHubWP\Tests\Support;

/** Runs work while one stored option read is unconfirmed by the database. */
trait OptionReadStates {
	/**
	 * Prepare one read state for an existing non-autoloaded option row and run the callable.
	 *
	 * @param string   $state  Read state: first, all or cache.
	 * @param string   $option Option name.
	 * @param callable $work   Work to run while the state is prepared.
	 * @return mixed
	 * @throws \InvalidArgumentException For an unknown read state.
	 */
	protected function with_option_read_state( string $state, string $option, callable $work ): mixed {
		global $wpdb;
		if ( ! in_array( $state, array( 'first', 'all', 'cache' ), true ) ) {
			throw new \InvalidArgumentException( 'Unknown option read state.' );
		}
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT option_name, autoload FROM %i WHERE option_name = %s', $wpdb->options, $option ) );
		self::assertNotNull( $row, 'the option row is prepared' );
		self::assertSame( 'off', $row->autoload, 'the option row is not autoloaded' );
		foreach ( array( $option, 'alloptions', 'notoptions' ) as $key ) {
			wp_cache_delete( $key, 'options' );
		}
		if ( 'cache' === $state ) {
			wp_cache_set( 'notoptions', array( $option => true ), 'options' );
		}
		$replace_first_only = 'first' === $state;
		$replace_all        = 'all' === $state;
		$replaced           = false;
		$failure            = static function ( string $sql ) use ( $option, $replace_first_only, $replace_all, &$replaced ): string {
			if ( ! $replace_all && ! $replace_first_only ) {
				return $sql;
			}
			if ( $replace_first_only && $replaced ) {
				return $sql;
			}
			if ( 1 !== preg_match( '/^\s*SELECT\b/i', $sql ) || ! str_contains( $sql, $option ) ) {
				return $sql;
			}
			$replaced = true;
			return 'SELECT xnetvn_unconfirmed_read_fixture()';
		};
		$previous           = $wpdb->suppress_errors( true );
		add_filter( 'query', $failure );
		try {
			return $work();
		} finally {
			remove_filter( 'query', $failure );
			$wpdb->suppress_errors( $previous );
		}
	}
}
