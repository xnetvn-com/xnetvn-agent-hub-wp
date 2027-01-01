<?php
/**
 * Lab-only mu-plugin for cost-on-off.py: append queries, peak memory and server time
 * of a marked request to a log. Copied to mu-plugins for the run and removed
 * afterwards. Never ship it.
 *
 * @package XNetVN\AgentHubWP
 */

if ( 'local' === wp_get_environment_type() && isset( $_GET['xnetvn_cost'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only lab measurement.
	add_action(
		'shutdown',
		static function () {
			global $timestart;
			$line = implode(
				' ',
				array(
					preg_replace( '/[^a-z]/', '', (string) wp_unslash( $_GET['xnetvn_cost'] ) ), // phpcs:ignore WordPress.Security -- Reduced to letters.
					http_response_code(),
					get_num_queries(),
					memory_get_peak_usage(),
					round( 1000 * ( microtime( true ) - $timestart ), 3 ),
					class_exists( 'XNetVN\\AgentHubWP\\Plugin', false ) ? 1 : 0,
				)
			);
			file_put_contents( WP_CONTENT_DIR . '/xnetvn-cost.log', $line . "\n", FILE_APPEND ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- Lab log.
		},
		PHP_INT_MAX
	);
}
