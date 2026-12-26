<?php
/**
 * Safe tool error payloads.
 *
 * @package XNetVN\AgentHubWP
 */

declare(strict_types=1);

namespace XNetVN\AgentHubWP\Mcp;

/** Does not include input values, internal errors or hidden tool identities. */
final class ErrorMapper {
	/**
	 * Produce one uniform unavailable execution result.
	 *
	 * @return array<string,mixed>
	 */
	public static function unavailable(): array {
		return array(
			'content' => array(
				array(
					'type' => 'text',
					'text' => 'The tool is unavailable.',
				),
			),
			'isError' => true,
		);
	}

	/**
	 * Produce one uniform reviewed invalid-input execution result.
	 *
	 * @return array<string,mixed>
	 */
	public static function invalid_input(): array {
		return array(
			'content' => array(
				array(
					'type' => 'text',
					'text' => 'invalid_params: The tool arguments are invalid.',
				),
			),
			'isError' => true,
		);
	}

	/**
	 * Match an adapter schema-validation result for one canonical ability.
	 *
	 * Relies on core's English `Ability "<name>" has invalid input.` message prefix.
	 *
	 * @param mixed  $result         Adapter tool result after JSON normalization.
	 * @param string $canonical_name Expected canonical ability name.
	 * @return bool
	 */
	public static function is_adapter_invalid_input( mixed $result, string $canonical_name ): bool {
		if ( '' === $canonical_name || ! is_array( $result ) || true !== ( $result['isError'] ?? null ) || array_key_exists( 'structuredContent', $result ) ) {
			return false;
		}
		$content = $result['content'] ?? null;
		if ( ! is_array( $content ) || 1 !== count( $content ) || ! isset( $content[0] ) || ! is_array( $content[0] ) ) {
			return false;
		}
		$block = $content[0];
		if ( 'text' !== ( $block['type'] ?? null ) || ! is_string( $block['text'] ?? null ) ) {
			return false;
		}
		return str_starts_with( $block['text'], 'Ability "' . $canonical_name . '" has invalid input.' );
	}

	/**
	 * Match only the exact reviewed invalid-input result envelope.
	 *
	 * @param mixed $result Tool result after JSON normalization.
	 * @return bool
	 */
	public static function is_invalid_input_result( mixed $result ): bool {
		return is_array( $result ) && self::invalid_input() === $result;
	}
}
