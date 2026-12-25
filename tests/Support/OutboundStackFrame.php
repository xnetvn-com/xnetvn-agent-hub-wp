<?php
/**
 * Outbound-request stack frame token normalization.
 *
 * @package XNetVN\AgentHubWP
 */

declare(strict_types=1);

namespace XNetVN\AgentHubWP\Tests\Support;

/** Normalizes debug_backtrace function tokens across PHP versions. */
final class OutboundStackFrame {
	/**
	 * Normalize a function token; closure names become their defining scope.
	 *
	 * PHP 8.2 and 8.3 name a closure as `Ns\{closure}` while PHP 8.4 and newer
	 * name it `{closure:Ns\C::m():line}`. Both normalize to `Class::{closure}`
	 * from the frame's defining-scope class field; every other name stays
	 * verbatim, including named methods and plain functions.
	 *
	 * @param array<string,mixed> $frame Backtrace frame.
	 * @return string Normalized function token.
	 */
	public static function function_token( array $frame ): string {
		$function = isset( $frame['function'] ) && is_string( $frame['function'] ) ? $frame['function'] : '';
		if ( str_contains( $function, '{closure' ) ) {
			$class = isset( $frame['class'] ) && is_string( $frame['class'] ) ? $frame['class'] : '';
			return $class . '::{closure}';
		}
		return $function;
	}
}
