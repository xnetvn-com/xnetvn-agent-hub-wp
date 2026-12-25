<?php
/**
 * Outbound-request stack token normalization tests.
 *
 * @package XNetVN\AgentHubWP
 */

declare(strict_types=1);

namespace XNetVN\AgentHubWP\Tests\Unit\Support;

use PHPUnit\Framework\TestCase;
use XNetVN\AgentHubWP\Tests\Support\OutboundStackFrame;

/** Closure tokens normalize identically on PHP 8.2 and PHP 8.4 backtrace shapes. */
final class OutboundStackFrameTest extends TestCase {
	/** Old and new closure names and arrow functions normalize to the same class token. */
	public function test_closure_tokens_by_php_version(): void {
		self::assertSame(
			'Ns\C::{closure}',
			OutboundStackFrame::function_token(
				array(
					'function' => 'Ns\{closure}',
					'class'    => 'Ns\C',
					'type'     => '::',
				)
			)
		);
		self::assertSame(
			'Ns\C::{closure}',
			OutboundStackFrame::function_token(
				array(
					'function' => '{closure:Ns\C::m():1}',
					'class'    => 'Ns\C',
					'type'     => '::',
				)
			)
		);
		self::assertSame(
			'Ns\C::{closure}',
			OutboundStackFrame::function_token(
				array(
					'function' => '{closure:Ns\C::arrow():7}',
					'class'    => 'Ns\C',
					'type'     => '::',
				)
			)
		);
		self::assertSame(
			'Ns\C::{closure}',
			OutboundStackFrame::function_token(
				array(
					'function' => 'Ns\{closure}',
					'class'    => 'Ns\C',
				)
			)
		);
	}

	/** Named methods and plain functions stay verbatim. */
	public function test_named_frames_stay_verbatim(): void {
		self::assertSame(
			'execute',
			OutboundStackFrame::function_token(
				array(
					'function' => 'execute',
					'class'    => 'Ns\C',
					'type'     => '->',
				)
			)
		);
		self::assertSame(
			'wp_safe_remote_get',
			OutboundStackFrame::function_token( array( 'function' => 'wp_safe_remote_get' ) )
		);
		self::assertSame( '', OutboundStackFrame::function_token( array() ) );
	}

	/** Both PHP closure shapes yield the AC-002 allowlist class tokens. */
	public function test_allowlist_tokens_are_version_independent(): void {
		$content_old = array(
			'function' => 'XNetVN\AgentHubWP\Abilities\Packs\Content\{closure}',
			'class'    => 'XNetVN\AgentHubWP\Abilities\Packs\Content\ContentPack',
		);
		$content_new = array(
			'function' => '{closure:XNetVN\AgentHubWP\Abilities\Packs\Content\ContentPack::definitions():125}',
			'class'    => 'XNetVN\AgentHubWP\Abilities\Packs\Content\ContentPack',
		);
		self::assertSame(
			'XNetVN\AgentHubWP\Abilities\Packs\Content\ContentPack::{closure}',
			OutboundStackFrame::function_token( $content_old )
		);
		self::assertSame(
			OutboundStackFrame::function_token( $content_old ),
			OutboundStackFrame::function_token( $content_new )
		);
		$registry_old = array(
			'function' => 'XNetVN\AgentHubWP\Abilities\{closure}',
			'class'    => 'XNetVN\AgentHubWP\Abilities\Registry',
		);
		$registry_new = array(
			'function' => '{closure:XNetVN\AgentHubWP\Abilities\Registry::invoke():342}',
			'class'    => 'XNetVN\AgentHubWP\Abilities\Registry',
		);
		self::assertSame(
			'XNetVN\AgentHubWP\Abilities\Registry::{closure}',
			OutboundStackFrame::function_token( $registry_old )
		);
		self::assertSame(
			OutboundStackFrame::function_token( $registry_old ),
			OutboundStackFrame::function_token( $registry_new )
		);
	}
}
