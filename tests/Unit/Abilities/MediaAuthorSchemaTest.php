<?php
/**
 * Media author schema contracts.
 *
 * @package XNetVN\AgentHubWP
 */

declare(strict_types=1);

namespace XNetVN\AgentHubWP\Tests\Unit\Abilities;

use PHPUnit\Framework\TestCase;
use XNetVN\AgentHubWP\Abilities\Packs\Content\ContentSchemas;
use XNetVN\AgentHubWP\Abilities\Packs\Media\MediaSchemas;

/** No media write lets a caller choose another author. */
final class MediaAuthorSchemaTest extends TestCase {

	/** Media tools inspected by this contract. */
	private const ALL_TOOLS = array( 'list-media', 'get-media', 'update-media', 'upload-media-from-url', 'upload-media-from-data', 'delete-media', 'get-media-upload-limits' );

	/** The update schema never exposes an author. */
	public function test_update_schema_never_exposes_author(): void {
		$schema     = MediaSchemas::input( 'update-media' );
		$properties = (array) ( $schema['properties'] ?? array() );
		self::assertSame( 'object', $schema['type'] );
		self::assertFalse( $schema['additionalProperties'] );
		self::assertArrayNotHasKey( 'author', $properties );
		self::assertSame( array( 'id', 'title', 'alt_text', 'caption', 'description', 'post' ), array_keys( $properties ) );
	}

	/** Editable attachment metadata has no author. */
	public function test_changes_never_expose_author(): void {
		$changes = MediaSchemas::changes();
		self::assertArrayNotHasKey( 'author', $changes );
		self::assertArrayNotHasKey( 'post_author', $changes );
		self::assertSame( array( 'title', 'alt_text', 'caption', 'description', 'post' ), array_keys( $changes ) );
	}

	/** The read-side author filter is a filter list, not a write field. */
	public function test_read_author_filter_stays_an_array_filter(): void {
		$filter = MediaSchemas::input( 'list-media' )['properties']['author'];
		self::assertSame( 'array', $filter['type'] );
		self::assertSame( ContentSchemas::integer(), $filter['items'] );
	}

	/** Every media input object stays strict and no write carries an author. */
	public function test_no_write_input_carries_an_author(): void {
		foreach ( self::ALL_TOOLS as $name ) {
			$schema = MediaSchemas::input( $name );
			self::assertSame( 'object', $schema['type'], $name );
			self::assertFalse( $schema['additionalProperties'], $name );
			if ( 'list-media' === $name ) {
				continue;
			}
			self::assertArrayNotHasKey( 'author', (array) ( $schema['properties'] ?? array() ), $name );
		}
	}
}
