<?php
/**
 * Reviewed lab core versions for the stability harness.
 *
 * @package XNetVN\AgentHubWP
 */

declare(strict_types=1);

namespace XNetVN\AgentHubWP\Tests\Support;

/** Single fail-closed source of approved lab core versions. */
final class LabCoreVersions {
	/**
	 * Return the reviewed manifest path.
	 *
	 * @return string Absolute manifest path.
	 */
	public static function manifest_path(): string {
		return dirname( __DIR__ ) . '/Fixtures/lab-core-versions.json';
	}

	/**
	 * Load approved versions, refusing a missing or malformed manifest.
	 *
	 * @param string|null $path Manifest path override for offline cases; null uses manifest_path().
	 * @return array<string,string>|null Approved site versions, or null when refused.
	 */
	public static function approved( ?string $path = null ): ?array {
		$file = null === $path ? self::manifest_path() : $path;
		if ( '' === $file || ! is_file( $file ) || ! is_readable( $file ) ) {
			return null;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read the owned reviewed manifest only.
		$raw = file_get_contents( $file );
		if ( false === $raw ) {
			return null;
		}
		$decoded = json_decode( $raw, true );
		if ( ! is_array( $decoded ) || array() === $decoded ) {
			return null;
		}
		foreach ( $decoded as $site => $version ) {
			if ( ! is_string( $site ) || '' === $site || ! is_string( $version ) || 1 !== preg_match( '/\A[0-9]+(?:\.[0-9]+){1,2}\z/', $version ) ) {
				return null;
			}
		}
		return $decoded;
	}

	/**
	 * Return the approved version for one site, or null when refused or unlisted.
	 *
	 * @param string      $site Site name.
	 * @param string|null $path Manifest path override; null uses manifest_path().
	 * @return string|null Approved version string.
	 */
	public static function approved_for( string $site, ?string $path = null ): ?string {
		$approved = self::approved( $path );
		return null === $approved ? null : ( $approved[ $site ] ?? null );
	}
}
