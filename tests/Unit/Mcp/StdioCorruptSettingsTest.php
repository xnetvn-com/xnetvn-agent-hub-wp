<?php
/**
 * STDIO command behaviour while the stored settings cannot be read.
 *
 * @package XNetVN\AgentHubWP
 */

declare(strict_types=1);

namespace XNetVN\AgentHubWP\Tests\Unit\Mcp;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use XNetVN\AgentHubWP\Abilities\OutputPipeline;
use XNetVN\AgentHubWP\Abilities\Registry;
use XNetVN\AgentHubWP\Contracts\RequestContext;
use XNetVN\AgentHubWP\Contracts\SiteSettings;
use XNetVN\AgentHubWP\Domain\AuthContext;
use XNetVN\AgentHubWP\Domain\RateLimitResult;
use XNetVN\AgentHubWP\Mcp\ServerGateway;
use XNetVN\AgentHubWP\Persistence\WpSiteSettings;
use XNetVN\AgentHubWP\Policy\Policy;
use XNetVN\AgentHubWP\Tests\Support\MemorySettings;

// phpcs:disable Generic.Files.OneObjectStructurePerFile.MultipleFound -- Minimal WP-CLI and adapter substitutes for the isolated unit process.

/** Signals the process exit that WP-CLI performs after an error. */
final class StdioExitSignal extends \RuntimeException {
}

/** Records the WP-CLI calls made by the gateway. */
final class StdioCliDouble {
	/** Registered commands.
	 *
	 * @var array<int,array<int,mixed>>
	 */
	public static array $commands = array();
	/** Reported errors.
	 *
	 * @var array<int,string>
	 */
	public static array $errors = array();
	/** Whether an error raises the exit signal.
	 *
	 * @var bool
	 */
	public static bool $exits = false;

	/**
	 * Record one command registration.
	 *
	 * @param mixed ...$args Arguments.
	 */
	public static function add_command( mixed ...$args ): void {
		self::$commands[] = $args;
	}

	/**
	 * Record one error and optionally signal the exit.
	 *
	 * @param string $message Message.
	 * @throws StdioExitSignal When the exit is simulated.
	 */
	public static function error( string $message ): void {
		self::$errors[] = $message;
		if ( self::$exits ) {
			throw new StdioExitSignal( 'exit' );
		}
	}
}

/** Records calls that reach the adapter's own serve command. */
final class StdioAdapterCommandDouble {
	/** Received arguments.
	 *
	 * @var array<int,array<int,mixed>>
	 */
	public static array $calls = array();

	/**
	 * Record one serve call.
	 *
	 * @param mixed ...$args Arguments.
	 */
	public function serve( mixed ...$args ): void {
		self::$calls[] = $args;
	}
}

/** Reports that this plugin's server already exists. */
final class StdioAdapterDouble {
	/** Return the registry. */
	public static function instance(): self {
		return new self();
	}

	/**
	 * Return the owned server.
	 *
	 * @param string $id Requested server.
	 * @return object
	 */
	public function get_server( string $id ): object {
		unset( $id );
		return new class() {
			/** Return the owned server id. */
			public function get_server_id(): string {
				return ServerGateway::SERVER_ID;
			}
		};
	}
}

/** Unreadable settings never stop WP-CLI and never open an unwrapped session.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class StdioCorruptSettingsTest extends TestCase {
	/** Fixed refusal text. */
	private const MESSAGE = 'Agent Hub settings are unavailable, so the MCP server was not started. Repair the stored settings, then run this command again.';

	/** Install the WP-CLI and adapter substitutes in this process only. */
	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WP-CLI defines this process constant.
		define( 'WP_CLI', true );
		class_alias( StdioCliDouble::class, 'WP_CLI' );
		class_alias( StdioAdapterCommandDouble::class, 'WP\\MCP\\Cli\\McpCommand' );
		class_alias( StdioAdapterDouble::class, 'WP\\MCP\\Core\\McpAdapter' );
	}

	/** Remove every substitute function. */
	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Stored values that the settings reader rejects.
	 *
	 * @return array<string,array{mixed}>
	 */
	public static function corrupt_values(): array {
		return array(
			'not an array'  => array( 'broken' ),
			'unknown field' => array( array( 'not_a_setting' => true ) ),
			'wrong type'    => array( array( 'enabled' => 'yes' ) ),
		);
	}

	/**
	 * Startup survives, and the wrapper still replaces the adapter's own command.
	 *
	 * @dataProvider corrupt_values
	 * @param mixed $stored Stored option value.
	 */
	public function test_corrupt_settings_do_not_abort_boot_and_keep_the_wrapper( mixed $stored ): void {
		$gateway = $this->gateway( $this->corrupt( $stored ) );
		$gateway->wrap_stdio_command();
		$this->assert_wrapped_once( $gateway );
		self::assertSame( array(), StdioCliDouble::$errors );
	}

	/** Without a supported adapter there is no command to replace. */
	public function test_corrupt_settings_register_nothing_without_a_supported_adapter(): void {
		foreach ( array( null, '0.8.0' ) as $version ) {
			$this->gateway( $this->corrupt( 'broken' ), $version )->wrap_stdio_command();
		}
		self::assertSame( array(), StdioCliDouble::$commands );
	}

	/** Enabled settings register the wrapper. */
	public function test_enabled_settings_register_the_wrapper(): void {
		$gateway = $this->gateway( new MemorySettings( array( 'enabled' => true ) ) );
		$gateway->wrap_stdio_command();
		$this->assert_wrapped_once( $gateway );
	}

	/** Disabled settings leave the adapter's own command in place. */
	public function test_disabled_settings_register_nothing(): void {
		$this->gateway( new MemorySettings( array( 'enabled' => false ) ) )->wrap_stdio_command();
		self::assertSame( array(), StdioCliDouble::$commands );
	}

	/** An existing server is never served while its settings cannot be read. */
	public function test_serve_refuses_with_corrupt_settings_even_when_the_server_exists(): void {
		$this->gateway( $this->corrupt( 'broken' ) )->stdio_serve_command( array(), array( 'server' => ServerGateway::SERVER_ID ) );
		self::assertSame( array( self::MESSAGE ), StdioCliDouble::$errors );
		self::assertSame( array(), StdioAdapterCommandDouble::$calls );
	}

	/** The exit that WP-CLI signals is not swallowed. */
	public function test_serve_lets_the_exit_exception_through(): void {
		StdioCliDouble::$exits = true;
		$caught                = null;
		try {
			$this->gateway( $this->corrupt( 'broken' ) )->stdio_serve_command( array(), array( 'server' => ServerGateway::SERVER_ID ) );
		} catch ( \Throwable $error ) {
			$caught = $error;
		}
		self::assertInstanceOf( StdioExitSignal::class, $caught );
		self::assertSame( array(), StdioAdapterCommandDouble::$calls );
	}

	/** Other servers belong to the adapter and need no settings of this plugin. */
	public function test_serve_passes_other_or_missing_server_ids_on_without_a_settings_read(): void {
		$settings = new class() implements SiteSettings {
			/** Number of reads.
			 *
			 * @var int
			 */
			public int $reads = 0;

			/**
			 * Count one read.
			 *
			 * @param string $name Setting.
			 * @return mixed
			 */
			public function get( string $name ): mixed {
				unset( $name );
				++$this->reads;
				return true;
			}

			/**
			 * Count one full read.
			 *
			 * @return array<string,mixed>
			 */
			public function all(): array {
				++$this->reads;
				return array();
			}

			/**
			 * Accept no change.
			 *
			 * @param array<string,mixed> $changes Changes.
			 * @return array<string,mixed>
			 */
			public function update( array $changes ): array {
				return $changes;
			}
		};
		$gateway  = $this->gateway( $settings );
		$gateway->stdio_serve_command( array( 'extra' ), array( 'server' => 'other-server' ) );
		$gateway->stdio_serve_command( array(), array() );
		self::assertSame(
			array(
				array( array( 'extra' ), array( 'server' => 'other-server' ) ),
				array( array(), array() ),
			),
			StdioAdapterCommandDouble::$calls
		);
		self::assertSame( 0, $settings->reads );
	}

	/** Disabled settings still pass the call on unchanged. */
	public function test_serve_with_disabled_settings_behaves_as_before(): void {
		$options = array( 'server' => ServerGateway::SERVER_ID );
		$this->gateway( new MemorySettings( array( 'enabled' => false ) ) )->stdio_serve_command( array(), $options );
		self::assertSame( array( array( array(), $options ) ), StdioAdapterCommandDouble::$calls );
		self::assertSame( array(), StdioCliDouble::$errors );
	}

	/**
	 * Assert that exactly the serve command was replaced.
	 *
	 * @param ServerGateway $gateway Gateway.
	 */
	private function assert_wrapped_once( ServerGateway $gateway ): void {
		self::assertCount( 1, StdioCliDouble::$commands );
		self::assertSame( 'mcp-adapter serve', StdioCliDouble::$commands[0][0] );
		self::assertSame( array( $gateway, 'stdio_serve_command' ), StdioCliDouble::$commands[0][1] );
	}

	/**
	 * Build the real settings reader over one stored value.
	 *
	 * @param mixed $stored Stored option value.
	 * @return WpSiteSettings
	 */
	private function corrupt( mixed $stored ): WpSiteSettings {
		Functions\when( 'get_option' )->justReturn( $stored );
		return new WpSiteSettings();
	}

	/**
	 * Build a gateway on the STDIO transport.
	 *
	 * @param SiteSettings $settings Settings.
	 * @param string|null  $version  Adapter version.
	 * @return ServerGateway
	 */
	private function gateway( SiteSettings $settings, ?string $version = '0.7.4' ): ServerGateway {
		$request  = new class() implements RequestContext {
			/** Report no delegated actor. */
			public function current(): ?AuthContext {
				return null;
			}

			/** Report the STDIO transport. */
			public function transport(): string {
				return 'stdio';
			}

			/** Report no budget. */
			public function rate_budget(): ?RateLimitResult {
				return null;
			}
		};
		$registry = new Registry( new Policy( $settings ), $request, new OutputPipeline( $settings ) );
		return new ServerGateway( $registry, $request, $settings, static fn(): ?string => $version );
	}
}
