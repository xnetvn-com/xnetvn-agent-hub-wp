<?php
/**
 * Confirmed option read tests.
 *
 * @package XNetVN\AgentHubWP
 */

declare(strict_types=1);

namespace XNetVN\AgentHubWP\Tests\Unit\Persistence;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use XNetVN\AgentHubWP\Persistence\StorageException;
use XNetVN\AgentHubWP\Persistence\StoredOption;

/** Uses no service or WordPress bootstrap. */
final class StoredOptionTest extends TestCase {
	/**
	 * Previous global database binding.
	 *
	 * @var mixed
	 */
	private mixed $previous_wpdb = null;

	/** Initialize isolated WordPress substitutes and the shared database stub. */
	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		$this->previous_wpdb = $GLOBALS['wpdb'] ?? null;
		require_once dirname( __DIR__, 2 ) . '/Support/WpdbStub.php';
	}

	/** Remove every function substitute and restore the global database binding. */
	protected function tearDown(): void {
		if ( null === $this->previous_wpdb ) {
			unset( $GLOBALS['wpdb'] );
		} else {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restores the test-only binding.
			$GLOBALS['wpdb'] = $this->previous_wpdb;
		}
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Build a local database double extending the shared stub.
	 *
	 * @return object
	 */
	private function database(): object {
		$database = new class() extends \wpdb {
			/**
			 * Controlled COUNT(*) result.
			 *
			 * @var string|null
			 */
			public ?string $count_result = '0';

			/**
			 * Number of confirmation queries issued.
			 *
			 * @var int
			 */
			public int $confirmation_queries = 0;

			/**
			 * Current error suppression state.
			 *
			 * @var bool
			 */
			public bool $suppression_active = false;

			/**
			 * Number of suppress_errors() calls.
			 *
			 * @var int
			 */
			public int $suppression_calls = 0;

			/**
			 * Return a nonempty fixture statement for the bound template.
			 *
			 * @param string $query SQL template.
			 * @param mixed  ...$args Bound values.
			 * @return string
			 */
			public function prepare( string $query, mixed ...$args ): string {
				unset( $args );
				return '' === $query ? '' : $query;
			}

			/**
			 * Return the configured count result and record the call.
			 *
			 * @param string|null $query Query text.
			 * @return string|null
			 */
			public function get_var( ?string $query = null ): ?string {
				unset( $query );
				++$this->confirmation_queries;
				return $this->count_result;
			}

			/**
			 * Record error suppression changes and return the previous state.
			 *
			 * @param bool $suppress Requested state.
			 * @return bool
			 */
			public function suppress_errors( bool $suppress = true ): bool {
				++$this->suppression_calls;
				$previous                 = $this->suppression_active;
				$this->suppression_active = $suppress;
				return $previous;
			}
		};
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Test-only database double for the option reader.
		$GLOBALS['wpdb'] = $database;
		return $database;
	}

	/** A present value is returned unchanged without any confirmation query. */
	public function test_present_value_needs_no_confirmation(): void {
		$database = $this->database();
		$value    = null;
		$calls    = 0;
		Functions\when( 'get_option' )->alias(
			static function () use ( &$value, &$calls ): mixed {
				++$calls;
				return $value;
			}
		);
		foreach ( array( array( 'stored' => true ), false, 0, '' ) as $present ) {
			$value = $present;
			self::assertSame( $present, StoredOption::read( 'xnetvn_test_option', 'absent' ) );
		}
		self::assertSame( 4, $calls );
		self::assertSame( 0, $database->confirmation_queries, 'no confirmation query runs for a present value' );
		self::assertSame( 0, $database->suppression_calls, 'no error suppression runs for a present value' );
	}

	/** A confirmed zero count returns the given default and restores error suppression. */
	public function test_confirmed_absence_returns_the_given_default(): void {
		$database               = $this->database();
		$database->count_result = '0';
		$requests               = array();
		Functions\when( 'get_option' )->alias(
			static function ( string $name, mixed $fallback = false ) use ( &$requests ): mixed {
				$requests[] = array( $name, $fallback );
				return $fallback;
			}
		);
		$absent = array( 'absent' => true );
		self::assertSame( $absent, StoredOption::read( 'xnetvn_test_option', $absent ) );
		self::assertSame( 1, $database->confirmation_queries );
		self::assertSame( 2, $database->suppression_calls );
		self::assertFalse( $database->suppression_active, 'error suppression is restored' );
		self::assertSame( 'xnetvn_test_option', $requests[0][0] );
		self::assertInstanceOf( \stdClass::class, $requests[0][1] );
		$database->suppression_active = true;
		self::assertSame( $absent, StoredOption::read( 'xnetvn_test_option', $absent ) );
		self::assertTrue( $database->suppression_active, 'previous suppression state is restored' );
	}

	/** A missing or unknown count answer is refused and leaves the option cache as it is. */
	public function test_missing_answer_is_refused(): void {
		$database               = $this->database();
		$database->count_result = null;
		Functions\when( 'get_option' )->alias(
			static function ( string $name, mixed $fallback = false ): mixed {
				unset( $name );
				return $fallback;
			}
		);
		Functions\expect( 'wp_cache_set' )->never();
		$exception = null;
		try {
			StoredOption::read( 'xnetvn_test_option', 'absent' );
		} catch ( StorageException $caught ) {
			$exception = $caught;
		}
		self::assertInstanceOf( StorageException::class, $exception );
		self::assertSame( 'Stored option is unavailable.', $exception->getMessage() );
		self::assertSame( 1, $database->confirmation_queries );
	}

	/** A reported database error is refused even when the count answer looks like zero. */
	public function test_reported_error_is_refused(): void {
		$database               = $this->database();
		$database->count_result = '0';
		$database->last_error   = 'fixture database error';
		Functions\when( 'get_option' )->alias(
			static function ( string $name, mixed $fallback = false ): mixed {
				unset( $name );
				return $fallback;
			}
		);
		Functions\expect( 'wp_cache_set' )->never();
		$this->expectException( StorageException::class );
		$this->expectExceptionMessage( 'Stored option is unavailable.' );
		StoredOption::read( 'xnetvn_test_option', 'absent' );
	}

	/** A clean existing-row confirmation removes only this name from notoptions and reads again. */
	public function test_existing_row_is_read_again(): void {
		$database               = $this->database();
		$database->count_result = '1';
		$stored                 = array( 'tier_ceiling' => 'read' );
		$reads                  = 0;
		$defaults               = array();
		Functions\when( 'get_option' )->alias(
			static function ( string $name, mixed $fallback = false ) use ( $stored, &$reads, &$defaults ): mixed {
				unset( $name );
				++$reads;
				$defaults[] = $fallback;
				return 1 === $reads ? $fallback : $stored;
			}
		);
		Functions\expect( 'wp_cache_get' )->once()->with( 'notoptions', 'options' )->andReturn(
			array(
				'other_option'       => true,
				'xnetvn_test_option' => true,
			)
		);
		Functions\expect( 'wp_cache_set' )->once()->with( 'notoptions', array( 'other_option' => true ), 'options' );
		self::assertSame( $stored, StoredOption::read( 'xnetvn_test_option', 'absent' ) );
		self::assertSame( 2, $reads );
		self::assertSame( 1, $database->confirmation_queries );
		self::assertInstanceOf( \stdClass::class, $defaults[0] );
		self::assertSame( $defaults[0], $defaults[1], 'the second read reuses the same missing sentinel' );
	}

	/** A row that still reads as missing after the cache repair is refused. */
	public function test_row_that_stays_unavailable_is_refused(): void {
		$database               = $this->database();
		$database->count_result = '1';
		Functions\when( 'get_option' )->alias(
			static function ( string $name, mixed $fallback = false ): mixed {
				unset( $name );
				return $fallback;
			}
		);
		Functions\when( 'wp_cache_get' )->justReturn( array( 'xnetvn_test_option' => true ) );
		Functions\expect( 'wp_cache_set' )->once()->with( 'notoptions', array(), 'options' );
		$exception = null;
		try {
			StoredOption::read( 'xnetvn_test_option', 'absent' );
		} catch ( StorageException $caught ) {
			$exception = $caught;
		}
		self::assertInstanceOf( StorageException::class, $exception );
		self::assertSame( 'Stored option is unavailable.', $exception->getMessage() );
	}
}
