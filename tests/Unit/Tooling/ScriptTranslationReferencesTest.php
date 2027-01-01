<?php
/**
 * The shipped POT must let a translation reach the enqueued admin script.
 *
 * @package XNetVN\AgentHubWP
 */

declare(strict_types=1);

namespace XNetVN\AgentHubWP\Tests\Unit\Tooling;

use PHPUnit\Framework\TestCase;

/**
 * WordPress loads script translations by the md5 of the enqueued file, so every
 * string of an admin source must also reference the built bundle.
 */
final class ScriptTranslationReferencesTest extends TestCase {

	/** Every entry that references an admin source also references the bundle. */
	public function test_admin_source_strings_reference_the_enqueued_bundle(): void {
		$pot     = (string) file_get_contents( dirname( __DIR__, 3 ) . '/languages/xnetvn-agent-hub-wp.pot' ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- Read the shipped template.
		$sources = 0;
		$missing = array();
		foreach ( explode( "\n\n", $pot ) as $entry ) {
			preg_match_all( '/^#: (.+)$/m', $entry, $lines );
			$references = implode( ' ', $lines[1] );
			if ( false === strpos( $references, 'resources/admin/' ) ) {
				continue;
			}
			++$sources;
			if ( false === strpos( $references, 'assets/admin/index.js' ) ) {
				preg_match( '/^msgid (.+)$/m', $entry, $id );
				$missing[] = $id[1] ?? $references;
			}
		}
		self::assertGreaterThan( 0, $sources, 'the template holds admin script strings' );
		self::assertSame( array(), $missing, 'strings that no script translation file would carry to the screens' );
	}
}
