<?php
/**
 * Strict users tool schemas.
 *
 * @package XNetVN\AgentHubWP
 */

declare(strict_types=1);

namespace XNetVN\AgentHubWP\Abilities\Packs\Users;

use XNetVN\AgentHubWP\Abilities\Packs\Content\ContentSchemas as C;
use XNetVN\AgentHubWP\Abilities\SchemaFactory as S;

/** Keeps tool contracts independent of user execution. */
final class UserSchemas {
	/**
	 * User meta with a reviewed key bound.
	 *
	 * @return array<string,mixed>
	 */
	public static function user_meta(): array {
		return array(
			'type'          => 'object',
			'maxProperties' => 20,
		);
	}

	/**
	 * Narrowing field list for the user DTO.
	 *
	 * @return array<string,mixed>
	 */
	public static function user_fields(): array {
		return array(
			'type'        => 'array',
			'items'       => C::choices( array( 'id', 'name', 'slug', 'link', 'roles', 'registered_date', 'description', 'url', 'username', 'email', 'first_name', 'last_name', 'nickname', 'locale', 'meta' ) ),
			'uniqueItems' => true,
			'maxItems'    => 15,
		);
	}

	/**
	 * Typed user projection.
	 *
	 * @return array<string,mixed>
	 */
	public static function user(): array {
		return S::object(
			array(
				'id'              => C::integer(),
				'name'            => C::text( 500 ),
				'slug'            => C::text( 100 ),
				'link'            => C::text(),
				'roles'           => array(
					'type'  => 'array',
					'items' => C::text( 64 ),
				),
				'registered_date' => C::text( 40 ),
				'description'     => C::text( 5000 ),
				'url'             => C::text( 500 ),
				'username'        => C::text( 60 ),
				'email'           => C::text( 100 ),
				'first_name'      => C::text( 100 ),
				'last_name'       => C::text( 100 ),
				'nickname'        => C::text( 100 ),
				'locale'          => C::text( 20 ),
				'meta'            => self::user_meta(),
			),
			array( 'id' ),
			true
		);
	}

	/**
	 * Schema for each reviewed tool.
	 *
	 * @param string $name Tool suffix.
	 * @return array<string,mixed>
	 */
	public static function input( string $name ): array {
		switch ( $name ) {
			case 'get-my-profile':
				return S::object( array( 'fields' => self::user_fields() ) );
			default:
				return S::object( array() );
		}
	}

	/**
	 * Reviewed output by operation.
	 *
	 * @param string $name Tool suffix.
	 * @return array<string,mixed>
	 */
	public static function output( string $name ): array {
		switch ( $name ) {
			case 'get-my-profile':
				return self::user();
			default:
				return self::user();
		}
	}
}
