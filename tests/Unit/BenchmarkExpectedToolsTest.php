<?php
/**
 * Expected visible tool count derived from real policy decisions.
 *
 * @package XNetVN\AgentHubWP
 */

declare(strict_types=1);

namespace XNetVN\AgentHubWP\Tests\Unit;

use PHPUnit\Framework\TestCase;
use XNetVN\AgentHubWP\Tests\Support\BenchmarkExpectedTools;

/** Prevents a hardcoded benchmark tool count from drifting from key visibility. */
final class BenchmarkExpectedToolsTest extends TestCase {

	/**
	 * Build a normalized snapshot fixture.
	 *
	 * @param array<string,mixed>             $scope     Key scope fields.
	 * @param array<string,bool>              $caps      Capability map.
	 * @param array<string,mixed>             $setting   Site settings.
	 * @param array<int,array<string,string>> $abilities Ability descriptors.
	 * @return array<string,mixed>
	 */
	private function snapshot( array $scope = array(), array $caps = array(), array $setting = array(), array $abilities = array() ): array {
		return array(
			'key'          => array(
				'user_id' => 42,
				'scope'   => array_merge(
					array(
						'tier_max'      => 'read',
						'toolsets'      => array( 'content' ),
						'ability_allow' => array(),
						'ability_deny'  => array(),
					),
					$scope
				),
			),
			'settings'     => array_merge(
				array(
					'enabled'      => true,
					'tier_ceiling' => 'destructive',
				),
				$setting
			),
			'capabilities' => array_merge(
				array(
					'read'       => true,
					'edit_posts' => true,
				),
				$caps
			),
			'abilities'    => $abilities ? $abilities : array(
				array(
					'name'           => 'xnetvn/get-site-info',
					'tier'           => 'read',
					'toolset'        => 'system',
					'visibility_cap' => 'read',
				),
				array(
					'name'           => 'xnetvn/list-posts',
					'tier'           => 'read',
					'toolset'        => 'content',
					'visibility_cap' => 'read',
				),
				array(
					'name'           => 'xnetvn/get-post',
					'tier'           => 'read',
					'toolset'        => 'content',
					'visibility_cap' => 'read',
				),
				array(
					'name'           => 'xnetvn/create-post',
					'tier'           => 'write',
					'toolset'        => 'content',
					'visibility_cap' => 'edit_posts',
				),
				array(
					'name'           => 'xnetvn/get-my-profile',
					'tier'           => 'read',
					'toolset'        => 'users',
					'visibility_cap' => 'read',
				),
			),
		);
	}

	/** The scope constructor adds the system pack and the policy filters every other term. */
	public function test_system_toolset_is_added_and_policy_filters_visibility(): void {
		$snapshot = $this->snapshot();
		$this->assertSame( 3, BenchmarkExpectedTools::count( $snapshot ) );
		$this->assertSame( 'policy_effective_visibility', BenchmarkExpectedTools::source( $snapshot ) );
	}

	/** An explicit allowlist narrows the effective visibility set further. */
	public function test_ability_allowlist_narrows_visibility(): void {
		$snapshot = $this->snapshot( array( 'ability_allow' => array( 'xnetvn/list-posts' ) ) );
		$this->assertSame( 1, BenchmarkExpectedTools::count( $snapshot ) );
		$this->assertSame( 'policy_visibility_allow', BenchmarkExpectedTools::source( $snapshot ) );
	}

	/** A denylist, a missing capability and a restricted pack cannot be counted. */
	public function test_denylist_capability_and_toolset_denials_are_excluded(): void {
		$denied = $this->snapshot( array( 'ability_deny' => array( 'xnetvn/get-post' ) ) );
		$this->assertSame( 2, BenchmarkExpectedTools::count( $denied ) );
		$no_cap = $this->snapshot( array(), array( 'read' => false ) );
		$this->assertSame( 0, BenchmarkExpectedTools::count( $no_cap ) );
		$no_pack = $this->snapshot( array( 'toolsets' => array( 'media' ) ) );
		$this->assertSame( 1, BenchmarkExpectedTools::count( $no_pack ) );
	}

	/** Key tier, site ceiling and the disabled site decide visibility independently. */
	public function test_tier_ceiling_and_disabled_site_terms(): void {
		$write = $this->snapshot( array( 'tier_max' => 'write' ) );
		$this->assertSame( 4, BenchmarkExpectedTools::count( $write ) );
		$ceiling = $this->snapshot( array( 'tier_max' => 'write' ), array(), array( 'tier_ceiling' => 'read' ) );
		$this->assertSame( 3, BenchmarkExpectedTools::count( $ceiling ) );
		$disabled = $this->snapshot( array(), array(), array( 'enabled' => false ) );
		$this->assertSame( 0, BenchmarkExpectedTools::count( $disabled ) );
	}

	/** Malformed snapshots fail closed instead of producing a wrong count. */
	public function test_invalid_snapshots_are_rejected(): void {
		$valid = $this->snapshot();
		$cases = array(
			array(),
			array_merge( $valid, array( 'abilities' => 'none' ) ),
			array_merge( $valid, array( 'capabilities' => array( 'read' => 'yes' ) ) ),
			array_merge(
				$valid,
				array(
					'settings' => array(
						'enabled'      => true,
						'tier_ceiling' => 'root',
					),
				)
			),
			array_merge(
				$valid,
				array(
					'abilities' => array(
						array(
							'name'           => 'xnetvn/list-posts',
							'tier'           => 'read',
							'toolset'        => 'content',
							'visibility_cap' => '',
						),
					),
				)
			),
		);
		foreach ( $cases as $candidate ) {
			try {
				BenchmarkExpectedTools::count( $candidate );
				$this->fail( 'A malformed snapshot was accepted.' );
			} catch ( \InvalidArgumentException $exception ) {
				$this->assertSame( 'Invalid benchmark snapshot.', $exception->getMessage() );
			}
		}
	}
}
