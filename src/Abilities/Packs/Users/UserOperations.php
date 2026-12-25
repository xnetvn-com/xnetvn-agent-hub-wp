<?php
/**
 * Reviewed profile read with core capability checks.
 *
 * @package XNetVN\AgentHubWP
 */

declare(strict_types=1);

namespace XNetVN\AgentHubWP\Abilities\Packs\Users;

use WP_Error;
use WP_User;
use XNetVN\AgentHubWP\Abilities\ReasonMapper as R;
use XNetVN\AgentHubWP\Abilities\RestBackedAbility;

/** User records and filters are untrusted data. */
final class UserOperations {
	/**
	 * Internal dispatcher.
	 *
	 * @var RestBackedAbility
	 */
	private RestBackedAbility $rest;
	/**
	 * Allowlisted output.
	 *
	 * @var UserProjection
	 */
	private UserProjection $projection;

	/** Bind pure infrastructure. */
	public function __construct() {
		$this->rest       = new RestBackedAbility();
		$this->projection = new UserProjection( static fn( int $id ): bool => current_user_can( 'edit_user', $id ) );
	}

	/**
	 * Run a reviewed operation after registry schema/policy validation.
	 *
	 * @param string              $name Reviewed operation.
	 * @param array<string,mixed> $args Arguments.
	 * @return mixed
	 */
	public function execute( string $name, array $args ): mixed {
		return match ( $name ) {
			'get-my-profile' => $this->get_my_profile( $args ),
			default => R::error( 'unsupported_operation' ),
		};
	}

	/**
	 * Read registered show_in_rest meta for one user.
	 *
	 * @param int $id Target.
	 * @return array<string,mixed>
	 */
	private function read_meta( int $id ): array {
		try {
			if ( ! function_exists( 'get_registered_meta_keys' ) ) {
				return array();
			}
			$registered = get_registered_meta_keys( 'user' );
			$out        = array();
			foreach ( $registered as $key => $def ) {
				if ( ! is_string( $key ) || str_starts_with( $key, '_' ) ) {
					continue;
				}
				if ( empty( $def['show_in_rest'] ) ) {
					continue;
				}
				$value = get_user_meta( $id, $key, true );
				if ( null === $value ) {
					continue;
				}
				$out[ $key ] = $value;
			}
			return $out;
		} catch ( \Throwable ) {
			return array();
		}
	}

	/**
	 * Project one user with privacy groups.
	 *
	 * @param WP_User       $user Target.
	 * @param array<string> $fields Requested fields.
	 * @return array<string,mixed>|WP_Error
	 */
	private function project_user( WP_User $user, array $fields ): array|WP_Error {
		$id     = (int) $user->ID;
		$record = UserProjection::record( $user );
		if ( in_array( 'meta', $fields, true ) || array() === $fields ) {
			$needs_meta = in_array( 'meta', $fields, true );
			if ( $needs_meta || array() === $fields ) {
				if ( ! current_user_can( 'edit_user', $id ) ) {
					if ( $needs_meta ) {
						return R::error( 'forbidden' );
					}
				} else {
					$record['meta'] = $this->read_meta( $id );
				}
			}
		}
		try {
			return $this->projection->project( $record, $fields );
		} catch ( \DomainException ) {
			return R::error( 'forbidden' );
		} catch ( \Throwable ) {
			return R::error( 'internal_error' );
		}
	}

	/**
	 * Read the key owner profile.
	 *
	 * @param array<string,mixed> $args Arguments.
	 * @return mixed
	 */
	private function get_my_profile( array $args ): mixed {
		$response = $this->rest->dispatch( 'GET', '/wp/v2/users/me', array( 'context' => 'edit' ) );
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$current = get_current_user_id();
		if ( $current < 1 ) {
			return R::error( 'not_found' );
		}
		$user = get_userdata( $current );
		if ( false === $user ) {
			return R::error( 'not_found' );
		}
		$fields = isset( $args['fields'] ) && is_array( $args['fields'] ) ? array_values( $args['fields'] ) : array();
		return $this->project_user( $user, $fields );
	}
}
