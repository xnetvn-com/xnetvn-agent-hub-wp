<?php
/**
 * Regression coverage for STDIO refusal normalization and audit attribution.
 *
 * @package XNetVN\AgentHubWP
 */

declare(strict_types=1);

namespace XNetVN\AgentHubWP\Tests\Integration;

use WP_UnitTestCase;
use XNetVN\AgentHubWP\Abilities\DefinitionFactory;
use XNetVN\AgentHubWP\Abilities\OutputPipeline;
use XNetVN\AgentHubWP\Abilities\Registry;
use XNetVN\AgentHubWP\Audit\AuditLogger;
use XNetVN\AgentHubWP\Contracts\AbilitySpec;
use XNetVN\AgentHubWP\Contracts\AuditRepository;
use XNetVN\AgentHubWP\Contracts\RequestContext;
use XNetVN\AgentHubWP\Domain\AuthContext;
use XNetVN\AgentHubWP\Domain\RateLimitResult;
use XNetVN\AgentHubWP\Domain\RiskTier;
use XNetVN\AgentHubWP\Mcp\ServerGateway;
use XNetVN\AgentHubWP\Persistence\Migrator;
use XNetVN\AgentHubWP\Persistence\WpdbAuditRepository;
use XNetVN\AgentHubWP\Policy\Policy;
use XNetVN\AgentHubWP\Tests\Support\FrozenClock;
use XNetVN\AgentHubWP\Tests\Support\MemorySettings;

/** Proves refused STDIO tool calls match the unknown-tool envelope and audit once per call. */
final class StdioRefusalAuditRegressionTest extends WP_UnitTestCase {
	/** Canonical refused fixture ability. */
	private const REFUSED_ABILITY = 'xnetvn/create-post';
	/** Wire name of the refused fixture ability. */
	private const REFUSED_TOOL = 'xnetvn-create-post';
	/** Canonical allowed fixture ability. */
	private const ALLOWED_ABILITY = 'xnetvn/get-site-info';
	/** Wire name of the allowed fixture ability. */
	private const ALLOWED_TOOL = 'xnetvn-get-site-info';
	/** Unregistered baseline wire name. */
	private const UNKNOWN_TOOL = 'xnetvn-never-registered';
	/**
	 * Fixed clock for repeatable audit rows.
	 *
	 * @var FrozenClock
	 */
	private FrozenClock $clock;
	/**
	 * Audit persistence under test.
	 *
	 * @var WpdbAuditRepository
	 */
	private WpdbAuditRepository $audit;
	/**
	 * Global plugin hook callbacks removed during set_up and restored in tear_down.
	 *
	 * @var array<int,array{0:string,1:array{0:object,1:string},2:int,3:int}>
	 */
	private array $saved_hooks = array();
	/**
	 * Test logger hooks removed in tear_down.
	 *
	 * @var array<int,array{0:string,1:array{0:object,1:string},2:int,3:int}>
	 */
	private array $test_logger_hooks = array();
	/**
	 * Test gateway filters removed in tear_down.
	 *
	 * @var array<int,array{0:string,1:array{0:object,1:string},2:int,3:int}>
	 */
	private array $test_gateway_hooks = array();

	/** Prepare the isolated audit table, actor, and global hook isolation. */
	public function set_up(): void {
		parent::set_up();
		global $wpdb;
		$this->clock = new FrozenClock( 1791158400 );
		( new Migrator( $wpdb, $this->clock ) )->migrate();
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $wpdb->prefix . 'xnetvn_agent_hub_wp_audit' ) );
		$this->audit = new WpdbAuditRepository( $wpdb );
		$editor_id   = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $editor_id );
		$this->isolate_global_hooks();
	}

	/** Remove test hooks, restore global hooks, and let wp-phpunit roll back. */
	public function tear_down(): void {
		try {
			foreach ( array_merge( $this->test_logger_hooks, $this->test_gateway_hooks ) as $tuple ) {
				remove_action( $tuple[0], $tuple[1], $tuple[2] );
			}
			foreach ( $this->saved_hooks as $tuple ) {
				add_filter( $tuple[0], $tuple[1], $tuple[2], $tuple[3] );
			}
			$this->test_logger_hooks  = array();
			$this->test_gateway_hooks = array();
			$this->saved_hooks        = array();
		} finally {
			parent::tear_down();
		}
	}

	/** Policy refusals, an interleaved allowed call, and an unknown tool share one session. */
	public function test_shared_stdio_session_matches_unknown_tool_and_audits_each_refusal_once(): void {
		$fixture = $this->fixture();
		$gateway = $fixture['gateway'];
		$logger  = $fixture['logger'];
		$this->initialize_session( $gateway );
		self::assertSame( 0, $this->audit_count(), 'No audit rows are written before flush.' );
		$invalid = array(
			'title'          => array( 'nested' => true ),
			'bogus_argument' => true,
		);
		$out1    = $gateway->handle_stdio_line( $this->call_line( 11, self::REFUSED_TOOL, $invalid ) );
		$out2    = $gateway->handle_stdio_line( $this->call_line( 12, self::REFUSED_TOOL, $invalid ) );
		$allowed = $gateway->handle_stdio_line( $this->call_line( 13, self::ALLOWED_TOOL, new \stdClass() ) );
		$out3    = $gateway->handle_stdio_line( $this->call_line( 14, self::REFUSED_TOOL, $invalid ) );
		$unknown = $gateway->handle_stdio_line( $this->call_line( 15, self::UNKNOWN_TOOL, new \stdClass() ) );
		$this->assert_refused_envelope( $out1, 11, self::REFUSED_TOOL, $unknown, self::UNKNOWN_TOOL );
		$this->assert_refused_envelope( $out2, 12, self::REFUSED_TOOL, $unknown, self::UNKNOWN_TOOL );
		$this->assert_refused_envelope( $out3, 14, self::REFUSED_TOOL, $unknown, self::UNKNOWN_TOOL );
		$allowed_data = json_decode( $allowed, true, 32, JSON_THROW_ON_ERROR );
		self::assertIsArray( $allowed_data );
		self::assertArrayHasKey( 'result', $allowed_data );
		self::assertArrayNotHasKey( 'error', $allowed_data );
		self::assertEmpty( $allowed_data['result']['isError'] ?? false );
		self::assertSame( 0, $this->audit_count(), 'STDIO audit rows stay buffered until one flush.' );
		$logger->flush();
		$rows = $this->audit_rows();
		self::assertCount( 4, $rows );
		$denied = array_values( array_filter( $rows, static fn( array $row ): bool => 'denied' === $row['outcome'] ) );
		self::assertCount( 3, $denied );
		$refused_rows = array_values( array_filter( $rows, static fn( array $row ): bool => self::REFUSED_ABILITY === $row['ability'] ) );
		self::assertCount( 3, $refused_rows );
		foreach ( $refused_rows as $row ) {
			self::assertSame( 'denied', $row['outcome'] );
			$keys = json_decode( (string) $row['arg_keys'], true, 32, JSON_THROW_ON_ERROR );
			self::assertIsArray( $keys );
			self::assertSame( array( 'bogus_argument', 'title' ), $keys );
		}
		$allowed_rows = array_values( array_filter( $rows, static fn( array $row ): bool => self::ALLOWED_ABILITY === $row['ability'] ) );
		self::assertCount( 1, $allowed_rows );
		self::assertSame( 'success', $allowed_rows[0]['outcome'] );
		$allowed_keys = json_decode( (string) $allowed_rows[0]['arg_keys'], true, 32, JSON_THROW_ON_ERROR );
		self::assertIsArray( $allowed_keys );
		self::assertNotContains( 'title', $allowed_keys );
		self::assertNotContains( 'bogus_argument', $allowed_keys );
		foreach ( $rows as $row ) {
			self::assertSame( 'stdio', $row['transport'] );
		}
	}

	/** Four consecutive refusals on one shared session produce exactly four audit rows. */
	public function test_consecutive_stdio_refusals_each_audited_once(): void {
		$fixture = $this->fixture();
		$gateway = $fixture['gateway'];
		$logger  = $fixture['logger'];
		$this->initialize_session( $gateway );
		$invalid = array(
			'title'          => array( 'nested' => true ),
			'bogus_argument' => true,
		);
		$outputs = array();
		for ( $index = 0; $index < 4; $index++ ) {
			$outputs[] = $gateway->handle_stdio_line( $this->call_line( 21 + $index, self::REFUSED_TOOL, $invalid ) );
		}
		$unknown = $gateway->handle_stdio_line( $this->call_line( 25, self::UNKNOWN_TOOL, new \stdClass() ) );
		foreach ( $outputs as $index => $output ) {
			$this->assert_refused_envelope( $output, 21 + $index, self::REFUSED_TOOL, $unknown, self::UNKNOWN_TOOL );
		}
		self::assertSame( 0, $this->audit_count(), 'No synchronous INSERT runs before flush.' );
		$logger->flush();
		$rows        = $this->audit_rows();
		$request_ids = array();
		self::assertCount( 4, $rows );
		foreach ( $rows as $row ) {
			self::assertSame( 'denied', $row['outcome'] );
			self::assertSame( self::REFUSED_ABILITY, $row['ability'] );
			self::assertSame( 'stdio', $row['transport'] );
			$request_ids[ $row['request_id'] ] = true;
		}
		self::assertCount( 4, $request_ids, 'Each STDIO call receives a fresh correlation id.' );
	}

	/** A full STDIO batch persists before the next message arrives, leaving the tail to flush. */
	public function test_stdio_audit_crosses_batch_boundary(): void {
		$fixture     = $this->fixture();
		$gateway     = $fixture['gateway'];
		$logger      = $fixture['logger'];
		$unavailable = 0;
		$listener    = static function () use ( &$unavailable ): void {
			++$unavailable;
		};
		add_action( 'xnetvn_agent_hub_wp_audit_unavailable', $listener );
		try {
			$this->initialize_session( $gateway );
			$invalid = array(
				'title'          => array( 'nested' => true ),
				'bogus_argument' => true,
			);
			for ( $index = 0; $index < 1001; $index++ ) {
				$gateway->handle_stdio_line( $this->call_line( 101 + $index, self::REFUSED_TOOL, $invalid ) );
			}
			self::assertSame( 1000, $this->audit_count(), 'A full STDIO batch persists before the next message is processed.' );
			$logger->flush();
			$rows        = $this->audit_rows();
			$request_ids = array();
			self::assertCount( 1001, $rows );
			foreach ( $rows as $row ) {
				self::assertSame( 'denied', $row['outcome'] );
				self::assertSame( self::REFUSED_ABILITY, $row['ability'] );
				self::assertSame( 'stdio', $row['transport'] );
				$request_ids[ $row['request_id'] ] = true;
			}
			self::assertCount( 1001, $request_ids, 'Every STDIO refusal keeps a distinct correlation id.' );
			self::assertSame( 0, $unavailable, 'Healthy rollover persistence never signals audit_unavailable.' );
			$logger->flush();
			self::assertSame( 1001, $this->audit_count(), 'A second flush writes no duplicate rows.' );
			self::assertSame( 0, $unavailable );
		} finally {
			remove_action( 'xnetvn_agent_hub_wp_audit_unavailable', $listener );
		}
	}

	/** Counting persistence proves exact STDIO rollover timelines at every boundary. */
	public function test_stdio_rollover_matrix_persists_each_event_once(): void {
		$this->assert_stdio_rollover( 999, array() );
		$this->assert_stdio_rollover( 1000, array() );
		$this->assert_stdio_rollover( 1001, array() );
		$this->assert_stdio_rollover( 2001, array() );
		$this->assert_stdio_rollover( 1001, array( 998, 999, 1000 ) );
		$this->assert_stdio_rollover( 2001, array( 998, 999, 1000, 1998, 1999, 2000 ) );
	}

	/** Allowed calls sharing a full STDIO batch survive alongside refusals across rollover. */
	public function test_stdio_gateway_mixed_boundary_keeps_allowed_and_refused_rows(): void {
		$fixture     = $this->fixture();
		$gateway     = $fixture['gateway'];
		$logger      = $fixture['logger'];
		$unavailable = 0;
		$listener    = static function () use ( &$unavailable ): void {
			++$unavailable;
		};
		add_action( 'xnetvn_agent_hub_wp_audit_unavailable', $listener );
		try {
			$this->initialize_session( $gateway );
			$refused_args = array(
				'title'          => 'submitted title value',
				'bogus_argument' => true,
			);
			$refused_out  = '';
			for ( $position = 1; $position <= 1001; $position++ ) {
				if ( 999 === $position || 1000 === $position ) {
					$allowed = $gateway->handle_stdio_line( $this->call_line( 1000 + $position, self::ALLOWED_TOOL, new \stdClass() ) );
					$decoded = json_decode( $allowed, true, 32, JSON_THROW_ON_ERROR );
					self::assertIsArray( $decoded );
					self::assertArrayHasKey( 'result', $decoded );
					self::assertArrayNotHasKey( 'error', $decoded );
					continue;
				}
				$refused_out = $gateway->handle_stdio_line( $this->call_line( 1000 + $position, self::REFUSED_TOOL, $refused_args ) );
			}
			$refused_data = json_decode( $refused_out, true, 32, JSON_THROW_ON_ERROR );
			self::assertIsArray( $refused_data );
			self::assertSame( -32602, $refused_data['error']['code'] );
			self::assertSame( 'Tool not found: ' . self::REFUSED_TOOL, $refused_data['error']['message'] );
			self::assertSame( 1000, $this->audit_count(), 'The full mixed STDIO batch persists before call 1,001.' );
			$logger->flush();
			$rows        = $this->audit_rows();
			$request_ids = array();
			$denied      = 0;
			$success     = 0;
			self::assertCount( 1001, $rows );
			foreach ( $rows as $row ) {
				self::assertSame( 'stdio', $row['transport'] );
				$request_ids[ $row['request_id'] ] = true;
				if ( 'denied' === $row['outcome'] ) {
					++$denied;
					self::assertSame( self::REFUSED_ABILITY, $row['ability'] );
					$keys = json_decode( (string) $row['arg_keys'], true, 32, JSON_THROW_ON_ERROR );
					self::assertIsArray( $keys );
					self::assertSame( array( 'bogus_argument', 'title' ), $keys );
					self::assertStringNotContainsString( 'submitted title value', (string) $row['arg_keys'] );
				} elseif ( 'success' === $row['outcome'] ) {
					++$success;
					self::assertSame( self::ALLOWED_ABILITY, $row['ability'] );
				} else {
					self::fail( 'Unexpected STDIO audit outcome.' );
				}
			}
			self::assertSame( 999, $denied );
			self::assertSame( 2, $success );
			self::assertCount( 1001, $request_ids );
			self::assertSame( 0, $unavailable );
		} finally {
			remove_action( 'xnetvn_agent_hub_wp_audit_unavailable', $listener );
		}
	}

	/** Preparation persists a full STDIO batch even when no audited event follows. */
	public function test_stdio_full_batch_rolls_over_on_prepare_without_next_event(): void {
		$settings    = new MemorySettings(
			array(
				'enabled'      => true,
				'tier_ceiling' => 'read',
				'anonymize_ip' => true,
			)
		);
		$request     = $this->request_context( 'stdio' );
		$repository  = $this->counting_repository();
		$logger      = new AuditLogger( $repository, $request, $settings, $this->clock );
		$unavailable = 0;
		$listener    = static function () use ( &$unavailable ): void {
			++$unavailable;
		};
		add_action( 'xnetvn_agent_hub_wp_audit_unavailable', $listener );
		try {
			for ( $index = 0; $index < 1000; $index++ ) {
				$logger->prepare_stdio_call();
				$logger->stdio_denied( self::REFUSED_ABILITY, array( 'title' ) );
			}
			self::assertSame( array(), $repository->batches, 'A full buffer waits until the next preparation.' );
			$logger->prepare_stdio_call();
			self::assertSame( array( 1000 ), $repository->batches, 'Preparation persists a full batch before any following event.' );
			$logger->flush();
			self::assertSame( array( 1000 ), $repository->batches, 'An empty buffer adds no shutdown INSERT.' );
			self::assertCount( 1000, $repository->rows );
			self::assertSame( 0, $unavailable );
			$logger->flush();
			self::assertSame( array( 1000 ), $repository->batches );
			self::assertCount( 1000, $repository->rows );
			self::assertSame( 0, $unavailable );
		} finally {
			remove_action( 'xnetvn_agent_hub_wp_audit_unavailable', $listener );
		}
	}

	/** Direct append rolls over a full buffer without losing same-message deduplication. */
	public function test_stdio_direct_append_rolls_over_and_keeps_deduplication(): void {
		$settings    = new MemorySettings(
			array(
				'enabled'      => true,
				'tier_ceiling' => 'read',
				'anonymize_ip' => true,
			)
		);
		$request     = $this->request_context( 'stdio' );
		$repository  = $this->counting_repository();
		$logger      = new AuditLogger( $repository, $request, $settings, $this->clock );
		$unavailable = 0;
		$listener    = static function () use ( &$unavailable ): void {
			++$unavailable;
		};
		add_action( 'xnetvn_agent_hub_wp_audit_unavailable', $listener );
		try {
			for ( $index = 0; $index < 1000; $index++ ) {
				$logger->prepare_stdio_call();
				$logger->stdio_denied( self::REFUSED_ABILITY, array( 'title' ) );
			}
			self::assertSame( array(), $repository->batches );
			$logger->denied( self::REFUSED_ABILITY, array( 'title' ) );
			self::assertSame( array( 1000 ), $repository->batches, 'Direct append rolls over the full buffer before adding the next event.' );
			$logger->stdio_denied( self::REFUSED_ABILITY, array( 'title' ) );
			$logger->flush();
			self::assertSame( array( 1000, 1 ), $repository->batches );
			self::assertCount( 1001, $repository->rows, 'Same-message stdio_denied adds no duplicate after direct overflow.' );
			foreach ( $repository->rows as $row ) {
				self::assertSame( 'denied', $row['outcome'] );
				self::assertSame( self::REFUSED_ABILITY, $row['ability'] );
			}
			self::assertSame( 0, $unavailable );
			$logger->flush();
			self::assertSame( array( 1000, 1 ), $repository->batches );
			self::assertCount( 1001, $repository->rows );
			self::assertSame( 0, $unavailable );
		} finally {
			remove_action( 'xnetvn_agent_hub_wp_audit_unavailable', $listener );
		}
	}

	/** A failed STDIO rollover write signals once and is not retried on later flushes. */
	public function test_stdio_rollover_write_failure_signals_once_and_does_not_retry(): void {
		$settings    = new MemorySettings(
			array(
				'enabled'      => true,
				'tier_ceiling' => 'read',
				'anonymize_ip' => true,
			)
		);
		$request     = $this->request_context( 'stdio' );
		$repository  = $this->counting_repository( true );
		$logger      = new AuditLogger( $repository, $request, $settings, $this->clock );
		$unavailable = 0;
		$listener    = static function () use ( &$unavailable ): void {
			++$unavailable;
		};
		add_action( 'xnetvn_agent_hub_wp_audit_unavailable', $listener );
		try {
			for ( $index = 0; $index < 1000; $index++ ) {
				$logger->prepare_stdio_call();
				$logger->stdio_denied( self::REFUSED_ABILITY, array( 'title' ) );
			}
			self::assertSame( array(), $repository->attempts );
			$logger->prepare_stdio_call();
			self::assertSame( array( 1000 ), $repository->attempts, 'The rollover batch is attempted once.' );
			self::assertSame( array(), $repository->batches );
			self::assertCount( 0, $repository->rows );
			self::assertSame( 1, $unavailable, 'A failed rollover write signals audit_unavailable once.' );
			$logger->stdio_denied( self::REFUSED_ABILITY, array( 'title' ) );
			$logger->flush();
			self::assertSame( array( 1000, 1 ), $repository->attempts, 'The failed batch is not retried.' );
			self::assertSame( array( 1 ), $repository->batches );
			self::assertCount( 1, $repository->rows );
			self::assertSame( 1, $unavailable );
			$logger->flush();
			self::assertSame( array( 1000, 1 ), $repository->attempts );
			self::assertSame( array( 1 ), $repository->batches );
			self::assertCount( 1, $repository->rows );
			self::assertSame( 1, $unavailable, 'A second flush does not retry the failed rollover or signal again.' );
		} finally {
			remove_action( 'xnetvn_agent_hub_wp_audit_unavailable', $listener );
		}
	}

	/** Deeply nested policy-refused arguments still normalize and audit once. */
	public function test_deeply_nested_refused_arguments_are_normalized_and_audited_once(): void {
		$fixture   = $this->fixture();
		$gateway   = $fixture['gateway'];
		$logger    = $fixture['logger'];
		$arguments = array( 'title' => 'x' );
		for ( $index = 0; $index < 39; $index++ ) {
			$arguments = array( 'n' . $index => $arguments );
		}
		$this->initialize_session( $gateway );
		$output  = $gateway->handle_stdio_line( $this->call_line( 31, self::REFUSED_TOOL, $arguments ) );
		$unknown = $gateway->handle_stdio_line( $this->call_line( 32, self::UNKNOWN_TOOL, new \stdClass() ) );
		$this->assert_refused_envelope( $output, 31, self::REFUSED_TOOL, $unknown, self::UNKNOWN_TOOL );
		self::assertSame( 0, $this->audit_count(), 'No synchronous INSERT runs before flush.' );
		$logger->flush();
		$rows = $this->audit_rows();
		self::assertCount( 1, $rows );
		self::assertSame( 'denied', $rows[0]['outcome'] );
		self::assertSame( self::REFUSED_ABILITY, $rows[0]['ability'] );
		self::assertSame( 'stdio', $rows[0]['transport'] );
	}

	/** Edge shapes keep refusal normalization and never misclassify unknown or malformed calls. */
	public function test_edge_shapes_keep_refusal_normalization_and_never_audit_unknown_tools(): void {
		$fixture = $this->fixture();
		$gateway = $fixture['gateway'];
		$logger  = $fixture['logger'];
		$this->initialize_session( $gateway );
		$empty_output = $gateway->handle_stdio_line( $this->call_line( 41, self::REFUSED_TOOL, new \stdClass() ) );
		$missing      = $gateway->handle_stdio_line(
			(string) wp_json_encode(
				array(
					'jsonrpc' => '2.0',
					'id'      => 42,
					'method'  => 'tools/call',
					'params'  => array( 'name' => self::REFUSED_TOOL ),
				)
			)
		);
		$malformed    = $gateway->handle_stdio_line(
			(string) wp_json_encode(
				array(
					'jsonrpc' => '2.0',
					'id'      => 43,
					'method'  => 'tools/call',
					'params'  => array(
						'name'      => 123,
						'arguments' => array(),
					),
				)
			)
		);
		$unknown      = $gateway->handle_stdio_line( $this->call_line( 44, self::UNKNOWN_TOOL, new \stdClass() ) );
		$this->assert_refused_envelope( $empty_output, 41, self::REFUSED_TOOL, $unknown, self::UNKNOWN_TOOL );
		$this->assert_refused_envelope( $missing, 42, self::REFUSED_TOOL, $unknown, self::UNKNOWN_TOOL );
		$malformed_data = json_decode( $malformed, true, 32, JSON_THROW_ON_ERROR );
		self::assertIsArray( $malformed_data );
		self::assertArrayHasKey( 'error', $malformed_data );
		self::assertIsArray( $malformed_data['error'] );
		$unknown_data = json_decode( $unknown, true, 32, JSON_THROW_ON_ERROR );
		self::assertIsArray( $unknown_data );
		self::assertSame( -32602, $unknown_data['error']['code'] );
		self::assertSame( 'Tool not found: ' . self::UNKNOWN_TOOL, $unknown_data['error']['message'] );
		$notification = $gateway->handle_stdio_line(
			(string) wp_json_encode(
				array(
					'jsonrpc' => '2.0',
					'method'  => 'notifications/cancelled',
					'params'  => new \stdClass(),
				)
			)
		);
		self::assertSame( '', $notification, 'Notifications never produce STDOUT output.' );
		self::assertSame( 0, $this->audit_count(), 'No synchronous INSERT runs before flush.' );
		$logger->flush();
		$rows = $this->audit_rows();
		self::assertCount( 2, $rows );
		foreach ( $rows as $row ) {
			self::assertSame( 'denied', $row['outcome'] );
			self::assertSame( self::REFUSED_ABILITY, $row['ability'] );
			self::assertSame( 'stdio', $row['transport'] );
		}
	}

	/** Malformed JSON and non-object roots return protocol errors without audit rows. */
	public function test_malformed_json_lines_return_protocol_errors_without_audit(): void {
		$fixture   = $this->fixture();
		$gateway   = $fixture['gateway'];
		$logger    = $fixture['logger'];
		$malformed = json_decode( $gateway->handle_stdio_line( '{"jsonrpc":' ), true, 32, JSON_THROW_ON_ERROR );
		self::assertIsArray( $malformed );
		self::assertSame( -32700, $malformed['error']['code'] );
		$non_object = json_decode( $gateway->handle_stdio_line( '[]' ), true, 32, JSON_THROW_ON_ERROR );
		self::assertIsArray( $non_object );
		self::assertSame( -32600, $non_object['error']['code'] );
		self::assertSame( 0, $this->audit_count(), 'Protocol errors are not written to the audit table.' );
		$logger->flush();
		self::assertSame( 0, $this->audit_count() );
	}

	/** Non-STDIO transports keep the boundary and audit-state hooks inert. */
	public function test_non_stdio_transport_keeps_boundary_inert(): void {
		$settings = new MemorySettings(
			array(
				'enabled'      => true,
				'tier_ceiling' => 'read',
			)
		);
		$request  = $this->request_context( 'http' );
		$registry = new Registry( new Policy( $settings ), $request, new OutputPipeline( $settings ) );
		$gateway  = new ServerGateway( $registry, $request, $settings, static fn(): ?string => '0.7.4' );
		$logger   = new AuditLogger( $this->audit, $request, $settings, $this->clock, $registry );
		self::assertSame( '', $gateway->handle_stdio_line( '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{}}' ) );
		$logger->prepare_stdio_call();
		$logger->stdio_denied( self::REFUSED_ABILITY, array( 'title' ) );
		$logger->flush();
		self::assertSame( 0, $this->audit_count() );
	}

	/**
	 * Build the shared STDIO fixture and register only this test's logger/gateway hooks.
	 *
	 * @return array{settings:MemorySettings,request:RequestContext,registry:Registry,gateway:ServerGateway,logger:AuditLogger}
	 */
	private function fixture(): array {
		$settings = new MemorySettings(
			array(
				'enabled'      => true,
				'tier_ceiling' => 'read',
				'anonymize_ip' => true,
			)
		);
		$request  = $this->request_context( 'stdio' );
		$registry = new Registry( new Policy( $settings ), $request, new OutputPipeline( $settings ) );
		$factory  = new DefinitionFactory();
		$refused  = $factory->create(
			array(
				'name'          => self::REFUSED_ABILITY,
				'label'         => 'Fixture write operation',
				'description'   => 'Fixture write operation used to verify STDIO policy refusal audit handling.',
				'tier'          => RiskTier::Write,
				'toolset'       => 'content',
				'visibilityCap' => 'read',
				'inputSchema'   => array(
					'type'                 => 'object',
					'properties'           => array( 'title' => array( 'type' => 'string' ) ),
					'additionalProperties' => false,
				),
				'outputSchema'  => array(
					'type'                 => 'object',
					'properties'           => array( 'id' => array( 'type' => 'integer' ) ),
					'additionalProperties' => false,
				),
				'annotations'   => array(
					'readonly'    => false,
					'destructive' => false,
					'idempotent'  => false,
				),
				'handler'       => static fn(): array => array( 'id' => 1 ),
				'example'       => array( 'id' => 1 ),
			)
		);
		$allowed  = $factory->create(
			array(
				'name'          => self::ALLOWED_ABILITY,
				'label'         => 'Fixture read operation',
				'description'   => 'Fixture read operation used to verify allowed STDIO tool passthrough behavior.',
				'tier'          => RiskTier::Read,
				'toolset'       => 'system',
				'visibilityCap' => 'read',
				'inputSchema'   => array(
					'type'                 => 'object',
					'properties'           => array(),
					'additionalProperties' => false,
				),
				'outputSchema'  => array(
					'type'                 => 'object',
					'properties'           => array( 'ok' => array( 'type' => 'boolean' ) ),
					'additionalProperties' => false,
				),
				'annotations'   => array(
					'readonly'    => true,
					'destructive' => false,
					'idempotent'  => true,
				),
				'handler'       => static fn(): array => array( 'ok' => true ),
				'example'       => array( 'ok' => true ),
			)
		);
		$registry->add( $refused );
		$registry->add( $allowed );
		self::assertFalse( $registry->allowed( $refused ) );
		self::assertTrue( $registry->allowed( $allowed ) );
		self::assertSame( self::REFUSED_TOOL, $refused->tool_name() );
		self::assertSame( self::ALLOWED_TOOL, $allowed->tool_name() );
		$gateway = new ServerGateway( $registry, $request, $settings, static fn(): ?string => '0.7.4' );
		$adapter = $this->adapter_double( $registry, $refused, $allowed );
		$gateway->create( $adapter );
		self::assertTrue( $gateway->ready() );
		$logger = new AuditLogger( $this->audit, $request, $settings, $this->clock, $registry );
		$logger->register();
		$this->test_logger_hooks = array(
			array( 'xnetvn_agent_hub_wp_tool_started', array( $logger, 'started' ), 10, 2 ),
			array( 'xnetvn_agent_hub_wp_tool_finished', array( $logger, 'finished' ), 10, 2 ),
			array( 'xnetvn_agent_hub_wp_tool_denied', array( $logger, 'denied' ), 10, 2 ),
			array( 'xnetvn_agent_hub_wp_auth_failed', array( $logger, 'auth_failed' ), 10, 2 ),
			array( 'shutdown', array( $logger, 'flush' ), 100, 1 ),
			array( 'rest_pre_dispatch', array( $logger, 'prepare' ), 40, 3 ),
			array( 'rest_post_dispatch', array( $logger, 'observe' ), 90, 3 ),
			array( 'xnetvn_agent_hub_wp_stdio_call_prepare', array( $logger, 'prepare_stdio_call' ), 10, 0 ),
			array( 'xnetvn_agent_hub_wp_stdio_tool_refused', array( $logger, 'stdio_denied' ), 10, 2 ),
		);
		add_filter( 'mcp_adapter_pre_tool_call', array( $gateway, 'pre_call' ), 10, 4 );
		add_filter( 'mcp_adapter_tool_call_result', array( $gateway, 'tool_result' ), 10, 5 );
		$this->test_gateway_hooks = array(
			array( 'mcp_adapter_pre_tool_call', array( $gateway, 'pre_call' ), 10, 4 ),
			array( 'mcp_adapter_tool_call_result', array( $gateway, 'tool_result' ), 10, 5 ),
		);
		return array(
			'settings' => $settings,
			'request'  => $request,
			'registry' => $registry,
			'gateway'  => $gateway,
			'logger'   => $logger,
		);
	}

	/**
	 * Build a RequestContext double for the given transport.
	 *
	 * @param string $transport Transport name.
	 * @return RequestContext
	 */
	private function request_context( string $transport ): RequestContext {
		return new class( $transport ) implements RequestContext {
			/**
			 * Transport under test.
			 *
			 * @var string
			 */
			private string $transport;
			/**
			 * Bind the transport under test.
			 *
			 * @param string $transport Transport name.
			 */
			public function __construct( string $transport ) {
				$this->transport = $transport;
			}
			/**
			 * No delegated identity in this fixture.
			 *
			 * @return AuthContext|null
			 */
			public function current(): ?AuthContext {
				return null;
			}
			/**
			 * Report the transport under test.
			 *
			 * @return string
			 */
			public function transport(): string {
				return $this->transport;
			}
			/**
			 * No measured budget in this fixture.
			 *
			 * @return RateLimitResult|null
			 */
			public function rate_budget(): ?RateLimitResult {
				return null;
			}
		};
	}

	/**
	 * Build an adapter double that creates the real adapter server with two tools.
	 *
	 * @param Registry    $registry Registry.
	 * @param AbilitySpec $refused  Refused definition.
	 * @param AbilitySpec $allowed  Allowed definition.
	 * @return object
	 */
	private function adapter_double( Registry $registry, AbilitySpec $refused, AbilitySpec $allowed ): object {
		// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Adapter permission callbacks receive normalized input.
		$refused_permission = static fn( $arguments ): bool => $registry->allowed( $refused );
		// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Adapter tool handlers receive normalized input.
		$refused_handler = static fn( $arguments ): array => array( 'id' => 1 );
		// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Adapter permission callbacks receive normalized input.
		$allowed_permission = static fn( $arguments ): bool => $registry->allowed( $allowed );
		// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Adapter tool handlers receive normalized input.
		$allowed_handler = static fn( $arguments ): array => array( 'ok' => true );
		return new class( $refused, $allowed, $refused_permission, $refused_handler, $allowed_permission, $allowed_handler ) {
			/**
			 * Created adapter server.
			 *
			 * @var object|null
			 */
			public $server = null;
			/**
			 * Refused definition.
			 *
			 * @var AbilitySpec
			 */
			private AbilitySpec $refused;
			/**
			 * Allowed definition.
			 *
			 * @var AbilitySpec
			 */
			private AbilitySpec $allowed;
			/**
			 * Refused tool permission callback.
			 *
			 * @var \Closure
			 */
			private \Closure $refused_permission;
			/**
			 * Refused tool handler.
			 *
			 * @var \Closure
			 */
			private \Closure $refused_handler;
			/**
			 * Allowed tool permission callback.
			 *
			 * @var \Closure
			 */
			private \Closure $allowed_permission;
			/**
			 * Allowed tool handler.
			 *
			 * @var \Closure
			 */
			private \Closure $allowed_handler;
			/**
			 * Bind fixture definitions and callbacks.
			 *
			 * @param AbilitySpec $refused            Refused definition.
			 * @param AbilitySpec $allowed            Allowed definition.
			 * @param \Closure    $refused_permission Refused permission callback.
			 * @param \Closure    $refused_handler    Refused handler.
			 * @param \Closure    $allowed_permission Allowed permission callback.
			 * @param \Closure    $allowed_handler    Allowed handler.
			 */
			public function __construct(
				AbilitySpec $refused,
				AbilitySpec $allowed,
				\Closure $refused_permission,
				\Closure $refused_handler,
				\Closure $allowed_permission,
				\Closure $allowed_handler
			) {
				$this->refused            = $refused;
				$this->allowed            = $allowed;
				$this->refused_permission = $refused_permission;
				$this->refused_handler    = $refused_handler;
				$this->allowed_permission = $allowed_permission;
				$this->allowed_handler    = $allowed_handler;
			}
			/**
			 * Build the real adapter server with two fixture tools.
			 *
			 * @param mixed ...$args Server create arguments.
			 * @return self
			 * @throws \RuntimeException When the adapter tool fixture cannot be created.
			 */
			public function create_server( mixed ...$args ): self {
				$refused_tool = \WP\MCP\Domain\Tools\McpTool::fromArray(
					array(
						'name'        => $this->refused->tool_name(),
						'inputSchema' => array(
							'type'                 => 'object',
							'additionalProperties' => true,
						),
						'permission'  => $this->refused_permission,
						'handler'     => $this->refused_handler,
					)
				);
				if ( is_wp_error( $refused_tool ) ) {
					throw new \RuntimeException( 'The refused adapter tool fixture is invalid.' );
				}
				$allowed_tool = \WP\MCP\Domain\Tools\McpTool::fromArray(
					array(
						'name'        => $this->allowed->tool_name(),
						'inputSchema' => array(
							'type'                 => 'object',
							'additionalProperties' => true,
						),
						'permission'  => $this->allowed_permission,
						'handler'     => $this->allowed_handler,
					)
				);
				if ( is_wp_error( $allowed_tool ) ) {
					throw new \RuntimeException( 'The allowed adapter tool fixture is invalid.' );
				}
				$args[9]      = array( $refused_tool, $allowed_tool );
				$server_class = 'WP\\MCP\\Core\\McpServer';
				$this->server = new $server_class( ...$args );
				return $this;
			}
			/**
			 * Return the created server for its own id.
			 *
			 * @param string $id Server id.
			 * @return object|null
			 */
			public function get_server( string $id ): ?object {
				return null !== $this->server && $this->server->get_server_id() === $id ? $this->server : null;
			}
		};
	}

	/**
	 * Send the protocol initialize messages once on a shared gateway.
	 *
	 * @param ServerGateway $gateway Shared gateway.
	 */
	private function initialize_session( ServerGateway $gateway ): void {
		$init_output = $gateway->handle_stdio_line(
			(string) wp_json_encode(
				array(
					'jsonrpc' => '2.0',
					'id'      => 1,
					'method'  => 'initialize',
					'params'  => array(
						'protocolVersion' => '2025-11-25',
						'capabilities'    => new \stdClass(),
						'clientInfo'      => array(
							'name'    => 'stdio-regression',
							'version' => '1.0',
						),
					),
				)
			)
		);
		self::assertNotSame( '', $init_output );
		$decoded = json_decode( $init_output, true, 32, JSON_THROW_ON_ERROR );
		self::assertIsArray( $decoded );
		self::assertArrayHasKey( 'result', $decoded );
		self::assertArrayNotHasKey( 'error', $decoded );
		$notification = $gateway->handle_stdio_line(
			(string) wp_json_encode(
				array(
					'jsonrpc' => '2.0',
					'method'  => 'notifications/initialized',
					'params'  => new \stdClass(),
				)
			)
		);
		self::assertSame( '', $notification );
	}

	/**
	 * Encode one STDIO tools/call message line.
	 *
	 * @param int    $id        Request id.
	 * @param string $tool_name Wire tool name.
	 * @param mixed  $arguments Tool arguments.
	 * @return string
	 */
	private function call_line( int $id, string $tool_name, mixed $arguments ): string {
		$line = wp_json_encode(
			array(
				'jsonrpc' => '2.0',
				'id'      => $id,
				'method'  => 'tools/call',
				'params'  => array(
					'name'      => $tool_name,
					'arguments' => $arguments,
				),
			)
		);
		self::assertIsString( $line );
		return $line;
	}

	/**
	 * Assert a refused STDIO response matches the unknown-tool envelope with no leak.
	 *
	 * @param string $output       Refused response JSON.
	 * @param int    $id           Request id.
	 * @param string $tool_name    Requested tool name.
	 * @param string $unknown      Unknown-tool response JSON.
	 * @param string $unknown_tool Unknown baseline tool name.
	 */
	private function assert_refused_envelope( string $output, int $id, string $tool_name, string $unknown, string $unknown_tool ): void {
		self::assertStringNotContainsString( 'invalid input', $output );
		self::assertStringNotContainsString( 'is not of type', $output );
		self::assertStringNotContainsString( 'Ability', $output );
		self::assertStringNotContainsString( 'The tool is unavailable.', $output );
		$data = json_decode( $output, true, 32, JSON_THROW_ON_ERROR );
		self::assertIsArray( $data );
		self::assertArrayNotHasKey( 'result', $data );
		self::assertArrayHasKey( 'error', $data );
		self::assertIsArray( $data['error'] );
		self::assertSame( -32602, $data['error']['code'] );
		self::assertSame( $id, $data['id'] );
		self::assertSame( 'Tool not found: ' . $tool_name, $data['error']['message'] );
		$unknown_data = json_decode( $unknown, true, 32, JSON_THROW_ON_ERROR );
		self::assertIsArray( $unknown_data );
		self::assertArrayHasKey( 'error', $unknown_data );
		self::assertIsArray( $unknown_data['error'] );
		$refused_canonical = array(
			'kind'    => 'error',
			'code'    => $data['error']['code'],
			'message' => str_replace( $tool_name, '<tool>', (string) $data['error']['message'] ),
		);
		$unknown_canonical = array(
			'kind'    => 'error',
			'code'    => $unknown_data['error']['code'],
			'message' => str_replace( $unknown_tool, '<tool>', (string) $unknown_data['error']['message'] ),
		);
		self::assertSame( $unknown_canonical, $refused_canonical );
		self::assertSame( 'Tool not found: <tool>', $refused_canonical['message'] );
	}

	/**
	 * Drive one logger-level STDIO session and assert rollover timelines and rows.
	 *
	 * @param int            $count           Audited call count.
	 * @param array<int,int> $allowed_indices Zero-based event indices that are allowed calls.
	 */
	private function assert_stdio_rollover( int $count, array $allowed_indices ): void {
		$settings    = new MemorySettings(
			array(
				'enabled'      => true,
				'tier_ceiling' => 'read',
				'anonymize_ip' => true,
			)
		);
		$request     = $this->request_context( 'stdio' );
		$repository  = $this->counting_repository();
		$logger      = new AuditLogger( $repository, $request, $settings, $this->clock );
		$unavailable = 0;
		$listener    = static function () use ( &$unavailable ): void {
			++$unavailable;
		};
		add_action( 'xnetvn_agent_hub_wp_audit_unavailable', $listener );
		try {
			for ( $index = 0; $index < $count; $index++ ) {
				$logger->prepare_stdio_call();
				$expected_persisted = array_fill( 0, intdiv( $index, 1000 ), 1000 );
				self::assertSame( $expected_persisted, $repository->batches, 'A full STDIO batch persists before the next event is recorded.' );
				if ( in_array( $index, $allowed_indices, true ) ) {
					$logger->finished( self::ALLOWED_ABILITY, 'success' );
				} else {
					$logger->stdio_denied( self::REFUSED_ABILITY, array( 'title' ) );
				}
			}
			$rollovers       = intdiv( $count - 1, 1000 );
			$expected_before = array_fill( 0, $rollovers, 1000 );
			$expected_tail   = $count - ( 1000 * $rollovers );
			self::assertSame( $expected_before, $repository->batches, 'No partial batch is inserted before flush.' );
			$logger->flush();
			self::assertSame( array_merge( $expected_before, array( $expected_tail ) ), $repository->batches, 'Flush persists the remaining tail once.' );
			self::assertSame( $repository->batches, $repository->attempts, 'Healthy persistence attempts each batch exactly once.' );
			self::assertCount( $count, $repository->rows );
			$request_ids  = array();
			$denied_rows  = 0;
			$success_rows = 0;
			foreach ( $repository->rows as $row ) {
				self::assertSame( 'stdio', $row['transport'] );
				self::assertMatchesRegularExpression( '/\A[a-f0-9]{16}\z/', (string) $row['request_id'] );
				$request_ids[ (string) $row['request_id'] ] = true;
				self::assertIsArray( $row['arg_keys'] );
				if ( 'denied' === $row['outcome'] ) {
					++$denied_rows;
					self::assertSame( self::REFUSED_ABILITY, $row['ability'] );
					self::assertSame( array( 'title' ), $row['arg_keys'] );
				} elseif ( 'success' === $row['outcome'] ) {
					++$success_rows;
					self::assertSame( self::ALLOWED_ABILITY, $row['ability'] );
					self::assertSame( array(), $row['arg_keys'] );
				} else {
					self::fail( 'Unexpected STDIO audit outcome.' );
				}
			}
			$allowed_count = count( $allowed_indices );
			self::assertSame( $allowed_count, $success_rows );
			self::assertSame( $count - $allowed_count, $denied_rows );
			self::assertCount( $count, $request_ids );
			foreach ( $repository->batches as $size ) {
				self::assertGreaterThanOrEqual( 1, $size );
				self::assertLessThanOrEqual( 1000, $size );
			}
			self::assertSame( 0, $unavailable, 'Healthy STDIO rollover never emits audit_unavailable.' );
			$batch_count = count( $repository->batches );
			$attempts    = $repository->attempts;
			$row_count   = count( $repository->rows );
			$logger->flush();
			self::assertCount( $batch_count, $repository->batches, 'A second flush writes no new batch.' );
			self::assertSame( $attempts, $repository->attempts, 'A second flush attempts no new write.' );
			self::assertCount( $row_count, $repository->rows, 'A second flush writes no new row.' );
			self::assertSame( 0, $unavailable );
		} finally {
			remove_action( 'xnetvn_agent_hub_wp_audit_unavailable', $listener );
		}
	}

	/**
	 * Build an AuditRepository double that records every attempted and successful batch.
	 *
	 * @param bool $fail_first Whether the first insertion throws.
	 * @return AuditRepository
	 */
	private function counting_repository( bool $fail_first = false ): AuditRepository {
		return new class( $fail_first ) implements AuditRepository {
			/**
			 * Recorded successful batch sizes.
			 *
			 * @var array<int,int>
			 */
			public array $batches = array();
			/**
			 * Recorded successful rows.
			 *
			 * @var array<int,array<string,mixed>>
			 */
			public array $rows = array();
			/**
			 * Recorded attempted batch sizes.
			 *
			 * @var array<int,int>
			 */
			public array $attempts = array();
			/**
			 * Number of insertion attempts.
			 *
			 * @var int
			 */
			public int $insert_calls = 0;
			/**
			 * Whether the first insertion throws.
			 *
			 * @var bool
			 */
			private bool $fail_first;
			/**
			 * Bind the failure mode.
			 *
			 * @param bool $fail_first Whether the first insertion throws.
			 */
			public function __construct( bool $fail_first = false ) {
				$this->fail_first = $fail_first;
			}
			/**
			 * Record one batch without touching a database.
			 *
			 * @param array<array<string,mixed>> $events Events.
			 * @return int
			 * @throws \RuntimeException When configured to fail the first insertion.
			 */
			public function insert_batch( array $events ): int {
				$this->attempts[] = count( $events );
				++$this->insert_calls;
				if ( $this->fail_first && 1 === $this->insert_calls ) {
					throw new \RuntimeException( 'Simulated storage failure.' );
				}
				$this->batches[] = count( $events );
				foreach ( $events as $event ) {
					$this->rows[] = $event;
				}
				return count( $events );
			}
			/**
			 * Return an empty page.
			 *
			 * @param array<string,mixed> $filter Filters.
			 * @param int                 $page Page.
			 * @return array{items:array<array<string,mixed>>,total:int,page:int,per_page:int}
			 */
			public function query( array $filter = array(), int $page = 1 ): array {
				return array(
					'items'    => array(),
					'total'    => 0,
					'page'     => $page,
					'per_page' => 20,
				);
			}
			/**
			 * Delete nothing.
			 *
			 * @param string $cutoff UTC cutoff.
			 * @param int    $limit Maximum rows.
			 * @return int
			 */
			public function purge_older_than( string $cutoff, int $limit ): int {
				return 0;
			}
		};
	}

	/** Remove global plugin logger/gateway callbacks so only this test instance records. */
	private function isolate_global_hooks(): void {
		$audit_hooks = array(
			'xnetvn_agent_hub_wp_tool_started',
			'xnetvn_agent_hub_wp_tool_finished',
			'xnetvn_agent_hub_wp_tool_denied',
			'xnetvn_agent_hub_wp_auth_failed',
			'shutdown',
			'xnetvn_agent_hub_wp_stdio_call_prepare',
			'xnetvn_agent_hub_wp_stdio_tool_refused',
		);
		foreach ( $audit_hooks as $hook ) {
			foreach ( $this->hook_callbacks( $hook ) as $tuple ) {
				if ( isset( $tuple[1][0] ) && $tuple[1][0] instanceof AuditLogger ) {
					remove_action( $tuple[0], $tuple[1], $tuple[2] );
					$this->saved_hooks[] = $tuple;
				}
			}
		}
		foreach ( array( 'mcp_adapter_pre_tool_call', 'mcp_adapter_tool_call_result' ) as $hook ) {
			foreach ( $this->hook_callbacks( $hook ) as $tuple ) {
				if ( isset( $tuple[1][0] ) && $tuple[1][0] instanceof ServerGateway ) {
					remove_filter( $tuple[0], $tuple[1], $tuple[2] );
					$this->saved_hooks[] = $tuple;
				}
			}
		}
	}

	/**
	 * Snapshot one hook's callbacks without holding references to modified arrays.
	 *
	 * @param string $hook Hook name.
	 * @return array<int,array{0:string,1:array{0:object,1:string},2:int,3:int}>
	 */
	private function hook_callbacks( string $hook ): array {
		global $wp_filter;
		$result = array();
		if ( ! isset( $wp_filter[ $hook ] ) || ! is_object( $wp_filter[ $hook ] ) ) {
			return $result;
		}
		$hook_object = $wp_filter[ $hook ];
		if ( ! isset( $hook_object->callbacks ) || ! is_array( $hook_object->callbacks ) ) {
			return $result;
		}
		$entries_by_priority = $hook_object->callbacks;
		foreach ( $entries_by_priority as $priority => $entries ) {
			if ( ! is_array( $entries ) ) {
				continue;
			}
			foreach ( $entries as $entry ) {
				if ( ! is_array( $entry ) || ! isset( $entry['function'] ) || ! is_array( $entry['function'] ) ) {
					continue;
				}
				$result[] = array(
					$hook,
					$entry['function'],
					(int) $priority,
					(int) ( $entry['accepted_args'] ?? 1 ),
				);
			}
		}
		return $result;
	}

	/** Count audit rows currently persisted. */
	private function audit_count(): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $wpdb->prefix . 'xnetvn_agent_hub_wp_audit' ) );
	}

	/**
	 * Read raw audit rows in insertion order.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private function audit_rows(): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY id ASC', $wpdb->prefix . 'xnetvn_agent_hub_wp_audit' ), ARRAY_A );
		self::assertIsArray( $rows );
		return $rows;
	}
}
