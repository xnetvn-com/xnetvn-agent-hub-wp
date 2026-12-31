<?php
/**
 * Expiry rule of the retained comments review suite.
 *
 * @package XNetVN\AgentHubWP
 */

declare(strict_types=1);

namespace XNetVN\AgentHubWP\Tests\Unit\E2E;

// phpcs:disable WordPress.WP.AlternativeFunctions -- Local journal files, no WordPress runtime.

use PHPUnit\Framework\TestCase;
use XNetVN\AgentHubWP\Tests\E2E\CommentsReviewExpiry;

/** Only a trashed comment past its retention period may be missing. */
final class CommentsReviewExpiryTest extends TestCase {

	/**
	 * Temporary site directory of one test.
	 *
	 * @var string
	 */
	private string $dir;

	/** Create an empty site directory. */
	protected function setUp(): void {
		$this->dir = sys_get_temp_dir() . '/cmt-expiry-' . bin2hex( random_bytes( 8 ) );
		mkdir( $this->dir, 0700 );
	}

	/** Remove the site directory. */
	protected function tearDown(): void {
		foreach ( (array) glob( $this->dir . '/*/*' ) as $file ) {
			unlink( (string) $file );
		}
		foreach ( (array) glob( $this->dir . '/*' ) as $run ) {
			rmdir( (string) $run );
		}
		rmdir( $this->dir );
	}

	/** U1. */
	public function test_trash_past_the_period_is_expired(): void {
		$this->journal( 'run-20261023T100000Z-1', 'trash' );
		self::assertSame( array( 21 ), $this->expired() );
	}

	/** U2. */
	public function test_later_runs_do_not_restart_the_period(): void {
		$this->journal( 'run-20261130T100000Z-1', 'trash' );
		$this->journal( 'run-20261220T100000Z-1', 'trash', '2026-12-20T10:00:00Z' );
		self::assertSame( array( 21 ), $this->expired() );
	}

	/** U3. */
	public function test_a_missing_comment_that_was_not_trash_is_a_loss(): void {
		$this->journal( 'run-20261023T100000Z-1', 'approved' );
		self::assertSame( array(), $this->expired() );
	}

	/** U4. */
	public function test_trash_inside_the_period_is_a_loss(): void {
		$this->journal( 'run-20261220T100000Z-1', 'trash' );
		self::assertSame( array(), $this->expired() );
	}

	/** U5. */
	public function test_a_restore_ends_the_trash_series(): void {
		$this->journal( 'run-20261023T100000Z-1', 'trash' );
		$this->journal( 'run-20261101T100000Z-1', 'approved' );
		self::assertSame( array(), $this->expired() );
		$this->journal( 'run-20261220T100000Z-1', 'trash' );
		self::assertSame( array(), $this->expired() );
	}

	/** U6. */
	public function test_an_id_without_a_journal_is_a_loss(): void {
		self::assertSame( array(), $this->expired() );
	}

	/** U7. */
	public function test_untrusted_evidence_expires_nothing(): void {
		$this->journal( 'run-20261023T100000Z-1', 'trash' );
		$this->write( 'run-20261024T100000Z-1', 'journal.json', '{' );
		self::assertSame( array(), $this->expired() );
		unlink( $this->dir . '/run-20261024T100000Z-1/journal.json' );
		$this->write( 'run-20261024T100000Z-1', 'ledger.json', '{}' );
		self::assertSame( array(), $this->expired() );
	}

	/** U8. */
	public function test_the_start_time_must_be_known(): void {
		$this->journal( 'run-custom', 'trash' );
		self::assertSame( array(), $this->expired() );
		$this->journal( 'run-custom', 'trash', '2026-10-23T10:00:00Z' );
		self::assertSame( array( 21 ), $this->expired() );
	}

	/** U9. */
	public function test_a_disabled_trash_expires_nothing(): void {
		$this->journal( 'run-20261023T100000Z-1', 'trash' );
		self::assertSame( array(), $this->expired( 0 ) );
	}

	/**
	 * Judge comment 21 as missing on 2026-12-31.
	 *
	 * @param int $trash_days Retention period.
	 * @return array<int>
	 */
	private function expired( int $trash_days = 30 ): array {
		return CommentsReviewExpiry::expired( array( 21 ), CommentsReviewExpiry::journals( $this->dir ), $trash_days, (int) gmmktime( 0, 0, 0, 12, 31, 2026 ) );
	}

	/**
	 * Write one journal that records comment 21.
	 *
	 * @param string $run        Run directory name.
	 * @param string $status     Recorded status.
	 * @param string $started_at Recorded start time, empty for older journals.
	 */
	private function journal( string $run, string $status, string $started_at = '' ): void {
		$data = array(
			'review' => array(
				'21' => array(
					'id'     => 21,
					'status' => $status,
				),
			),
		);
		if ( '' !== $started_at ) {
			$data['started_at'] = $started_at;
		}
		$this->write( $run, 'journal.json', (string) json_encode( $data ) );
	}

	/**
	 * Write one file of a run directory.
	 *
	 * @param string $run  Run directory name.
	 * @param string $name File name.
	 * @param string $body Content.
	 */
	private function write( string $run, string $name, string $body ): void {
		if ( ! is_dir( $this->dir . '/' . $run ) ) {
			mkdir( $this->dir . '/' . $run, 0700 );
		}
		file_put_contents( $this->dir . '/' . $run . '/' . $name, $body );
	}
}
