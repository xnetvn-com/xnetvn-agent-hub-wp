<?php
/**
 * Expiry rule for retained review comments.
 *
 * @package XNetVN\AgentHubWP
 */

declare(strict_types=1);

namespace XNetVN\AgentHubWP\Tests\E2E;

// phpcs:disable WordPress.WP.AlternativeFunctions -- Local journal files, no WordPress runtime.

use XNetVN\AgentHubWP\Support\Json;

/**
 * Decides which missing review comments WordPress may have removed from its
 * own trash. It reads run journals only and calls no WordPress function.
 */
final class CommentsReviewExpiry {

	/**
	 * Read every run journal of one site.
	 *
	 * @param string $site_dir Directory that holds the run directories.
	 * @return array<int,array{started_at:int|null,statuses:array<int,string>}>|null Null when any evidence is not trustworthy.
	 */
	public static function journals( string $site_dir ): ?array {
		$journals = array();
		$dirs     = glob( $site_dir . '/*', GLOB_ONLYDIR );
		foreach ( false === $dirs ? array() : $dirs as $dir ) {
			$file = $dir . '/journal.json';
			if ( is_link( $dir ) || is_link( $file ) ) {
				return null;
			}
			if ( ! is_file( $file ) ) {
				if ( is_file( $dir . '/ledger.json' ) ) {
					return null;
				}
				continue;
			}
			try {
				$data = Json::array( (string) file_get_contents( $file ) );
			} catch ( \Throwable ) {
				return null;
			}
			if ( ! is_array( $data['review'] ?? null ) ) {
				return null;
			}
			$statuses = array();
			foreach ( $data['review'] as $id => $row ) {
				$statuses[ (int) $id ] = (string) ( $row['status'] ?? '' );
			}
			$journals[] = array(
				'started_at' => self::started_at( (string) ( $data['started_at'] ?? '' ), basename( $dir ) ),
				'statuses'   => $statuses,
			);
		}
		return $journals;
	}

	/**
	 * Select the missing IDs whose trash retention period has passed.
	 *
	 * @param array<int>                                                            $missing    Known IDs that no longer exist.
	 * @param array<int,array{started_at:int|null,statuses:array<int,string>}>|null $journals   Result of journals().
	 * @param int                                                                   $trash_days Value of EMPTY_TRASH_DAYS.
	 * @param int                                                                   $now        Current Unix time.
	 * @return array<int>
	 */
	public static function expired( array $missing, ?array $journals, int $trash_days, int $now ): array {
		if ( null === $journals || $trash_days < 1 ) {
			return array();
		}
		$expired = array();
		foreach ( $missing as $id ) {
			$records = array_filter( $journals, static fn( array $journal ): bool => isset( $journal['statuses'][ $id ] ) );
			if ( in_array( null, array_column( $records, 'started_at' ), true ) ) {
				continue;
			}
			usort( $records, static fn( array $a, array $b ): int => $b['started_at'] <=> $a['started_at'] );
			$since = null;
			foreach ( $records as $record ) {
				if ( 'trash' !== $record['statuses'][ $id ] ) {
					break;
				}
				$since = $record['started_at'];
			}
			if ( null !== $since && $now - $since > $trash_days * 86400 ) {
				$expired[] = $id;
			}
		}
		return $expired;
	}

	/**
	 * Resolve the start time of one run from its journal or its default run ID.
	 *
	 * @param string $recorded Journal field, empty in older journals.
	 * @param string $run_id   Run directory name.
	 * @return int|null
	 */
	private static function started_at( string $recorded, string $run_id ): ?int {
		$format = '!Y-m-d\TH:i:s\Z';
		if ( '' === $recorded && 1 === preg_match( '/\Arun-(\d{8}T\d{6}Z)-\d+\z/', $run_id, $match ) ) {
			$format   = '!Ymd\THis\Z';
			$recorded = $match[1];
		}
		$date = \DateTimeImmutable::createFromFormat( $format, $recorded, new \DateTimeZone( 'UTC' ) );
		return false === $date ? null : $date->getTimestamp();
	}
}
