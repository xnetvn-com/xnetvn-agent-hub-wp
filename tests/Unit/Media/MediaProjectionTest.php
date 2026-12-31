<?php
/**
 * Distinguish unavailable attachment-parent data from explicit detachment.
 *
 * @package XNetVN\AgentHubWP
 */

declare(strict_types=1);
namespace XNetVN\AgentHubWP\Tests\Unit\Media;

use PHPUnit\Framework\TestCase;
use XNetVN\AgentHubWP\Abilities\Packs\Media\MediaProjection;
use XNetVN\AgentHubWP\Support\Json;

/** Core null is an explicit unattached value; a missing field is unknown. */
final class MediaProjectionTest extends TestCase {
	/** Projection must not fabricate a successful detached state. */
	public function test_missing_parent_is_not_zero(): void {
		$projection = new MediaProjection();
		$record     = array(
			'id'     => 1,
			'status' => 'inherit',
		);
		self::assertArrayNotHasKey( 'post', $projection->project( $record ) );
		$record['post'] = null;
		self::assertSame( 0, $projection->project( $record )['post'] );
		$record['post'] = 12;
		self::assertSame( 12, $projection->project( $record )['post'] );
	}

	/** Core sends an empty object for an attachment without stored metadata. */
	public function test_missing_metadata_becomes_an_empty_object(): void {
		$result = ( new MediaProjection() )->project(
			array(
				'id'            => 1,
				'status'        => 'inherit',
				'media_details' => new \stdClass(),
			)
		);
		self::assertSame( '{"id":1,"status":"inherit","media_details":{"sizes":{}}}', Json::encode( $result ) );
	}

	/** Stored metadata still passes only the reviewed fields. */
	public function test_stored_metadata_keeps_only_reviewed_fields(): void {
		$result = ( new MediaProjection() )->project(
			array(
				'id'            => 1,
				'status'        => 'inherit',
				'media_details' => array(
					'width'      => 10,
					'height'     => 20,
					'file'       => '2026/12/a.png',
					'image_meta' => array( 'camera' => 'x' ),
					'sizes'      => array(
						'thumbnail' => array(
							'file'       => 'a-1x1.png',
							'width'      => 1,
							'height'     => 1,
							'mime_type'  => 'image/png',
							'source_url' => 'https://example.test/a-1x1.png',
						),
					),
				),
			)
		);
		self::assertSame( '{"id":1,"status":"inherit","media_details":{"width":10,"height":20,"file":"2026/12/a.png","sizes":{"thumbnail":{"width":1,"height":1,"mime_type":"image/png","source_url":"https://example.test/a-1x1.png"}}}}', Json::encode( $result ) );
	}
}
