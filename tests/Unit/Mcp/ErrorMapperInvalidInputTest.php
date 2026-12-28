<?php
/**
 * Pure helper contracts for the reviewed invalid-input MCP result envelope.
 *
 * @package XNetVN\AgentHubWP
 */

declare(strict_types=1);

namespace XNetVN\AgentHubWP\Tests\Unit\Mcp;

use PHPUnit\Framework\TestCase;
use XNetVN\AgentHubWP\Mcp\ErrorMapper;

/** Keeps the reviewed invalid-input envelope exact and narrowly detected. */
final class ErrorMapperInvalidInputTest extends TestCase {
	/** Canonical fixture ability. */
	private const TOOL = 'xnetvn/bulk-update-posts';
	/** Fixed reviewed invalid-input text. */
	private const TEXT = 'invalid_params: The tool arguments are invalid.';

	/** The reviewed envelope carries one fixed text block and no structured content. */
	public function test_invalid_input_envelope_is_the_reviewed_sanitized_result(): void {
		self::assertSame(
			array(
				'content' => array(
					array(
						'type' => 'text',
						'text' => self::TEXT,
					),
				),
				'isError' => true,
			),
			ErrorMapper::invalid_input()
		);
	}

	/** Adapter validation results match only the requested canonical ability name. */
	public function test_adapter_invalid_input_matches_only_requested_canonical_name(): void {
		$matching = array(
			'content' => array(
				array(
					'type' => 'text',
					'text' => 'Ability "' . self::TOOL . '" has invalid input. Reason: input[ids] must contain at most 50 items.',
				),
			),
			'isError' => true,
		);
		self::assertTrue( ErrorMapper::is_adapter_invalid_input( $matching, self::TOOL ) );
		$without_reason                       = $matching;
		$without_reason['content'][0]['text'] = 'Ability "' . self::TOOL . '" has invalid input.';
		self::assertTrue( ErrorMapper::is_adapter_invalid_input( $without_reason, self::TOOL ) );
		$projected               = $matching;
		$projected['resultType'] = 'complete';
		$projected['_meta']      = array( 'io.modelcontextprotocol/serverInfo' => array( 'name' => 'test' ) );
		self::assertTrue( ErrorMapper::is_adapter_invalid_input( $projected, self::TOOL ) );
		self::assertFalse( ErrorMapper::is_adapter_invalid_input( $matching, 'xnetvn/get-post' ) );
		self::assertFalse( ErrorMapper::is_adapter_invalid_input( $matching, self::TOOL . '-extra' ) );
		self::assertFalse( ErrorMapper::is_adapter_invalid_input( $matching, '' ) );
		$extended                       = $matching;
		$extended['content'][0]['text'] = 'Ability "' . self::TOOL . '-extra" has invalid input. Reason: input[id] is not of type integer.';
		self::assertFalse( ErrorMapper::is_adapter_invalid_input( $extended, self::TOOL ) );
	}

	/** Non-matching wire shapes never qualify as adapter validation results. */
	public function test_adapter_invalid_input_rejects_unrelated_or_extended_results(): void {
		$matching = array(
			'content' => array(
				array(
					'type' => 'text',
					'text' => 'Ability "' . self::TOOL . '" has invalid input. Reason: input[ids] must contain at most 50 items.',
				),
			),
			'isError' => true,
		);
		self::assertFalse( ErrorMapper::is_adapter_invalid_input( 'not-an-array', self::TOOL ) );
		self::assertFalse( ErrorMapper::is_adapter_invalid_input( null, self::TOOL ) );
		self::assertFalse( ErrorMapper::is_adapter_invalid_input( ErrorMapper::unavailable(), self::TOOL ) );
		$structured                      = $matching;
		$structured['structuredContent'] = array();
		self::assertFalse( ErrorMapper::is_adapter_invalid_input( $structured, self::TOOL ) );
		$not_error            = $matching;
		$not_error['isError'] = false;
		self::assertFalse( ErrorMapper::is_adapter_invalid_input( $not_error, self::TOOL ) );
		$integer_error            = $matching;
		$integer_error['isError'] = 1;
		self::assertFalse( ErrorMapper::is_adapter_invalid_input( $integer_error, self::TOOL ) );
		$missing_error = $matching;
		unset( $missing_error['isError'] );
		self::assertFalse( ErrorMapper::is_adapter_invalid_input( $missing_error, self::TOOL ) );
		$other                       = $matching;
		$other['content'][0]['text'] = 'Provider failure.';
		self::assertFalse( ErrorMapper::is_adapter_invalid_input( $other, self::TOOL ) );
		$no_content = $matching;
		unset( $no_content['content'] );
		self::assertFalse( ErrorMapper::is_adapter_invalid_input( $no_content, self::TOOL ) );
		$empty_content            = $matching;
		$empty_content['content'] = array();
		self::assertFalse( ErrorMapper::is_adapter_invalid_input( $empty_content, self::TOOL ) );
		$two_blocks              = $matching;
		$two_blocks['content'][] = array(
			'type' => 'text',
			'text' => self::TEXT,
		);
		self::assertFalse( ErrorMapper::is_adapter_invalid_input( $two_blocks, self::TOOL ) );
		$image                       = $matching;
		$image['content'][0]['type'] = 'image';
		self::assertFalse( ErrorMapper::is_adapter_invalid_input( $image, self::TOOL ) );
		$integer_text                       = $matching;
		$integer_text['content'][0]['text'] = 42;
		self::assertFalse( ErrorMapper::is_adapter_invalid_input( $integer_text, self::TOOL ) );
		$not_block               = $matching;
		$not_block['content'][0] = 'text';
		self::assertFalse( ErrorMapper::is_adapter_invalid_input( $not_block, self::TOOL ) );
	}

	/** The audit classifier accepts only the exact reviewed invalid-input envelope. */
	public function test_reviewed_invalid_input_result_detection_is_exact(): void {
		$envelope = ErrorMapper::invalid_input();
		self::assertTrue( ErrorMapper::is_invalid_input_result( $envelope ) );
		self::assertFalse( ErrorMapper::is_invalid_input_result( null ) );
		self::assertFalse( ErrorMapper::is_invalid_input_result( 'not-an-array' ) );
		self::assertFalse( ErrorMapper::is_invalid_input_result( ErrorMapper::unavailable() ) );
		self::assertFalse( ErrorMapper::is_invalid_input_result( array_merge( $envelope, array( 'resultType' => 'complete' ) ) ) );
		self::assertFalse( ErrorMapper::is_invalid_input_result( array_merge( $envelope, array( 'structuredContent' => array() ) ) ) );
		$not_error            = $envelope;
		$not_error['isError'] = false;
		self::assertFalse( ErrorMapper::is_invalid_input_result( $not_error ) );
		$other                       = $envelope;
		$other['content'][0]['text'] = 'Provider failure.';
		self::assertFalse( ErrorMapper::is_invalid_input_result( $other ) );
		$extra              = $envelope;
		$extra['content'][] = array(
			'type' => 'text',
			'text' => self::TEXT,
		);
		self::assertFalse( ErrorMapper::is_invalid_input_result( $extra ) );
	}
}
