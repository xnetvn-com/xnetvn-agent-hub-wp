<?php
/**
 * Field-keyed validation failure for stored settings.
 *
 * @package XNetVN\AgentHubWP
 */

declare(strict_types=1);
namespace XNetVN\AgentHubWP\Persistence;

/** Carries fixed, value-free validation messages keyed by setting name. */
final class SettingsValidationException extends \InvalidArgumentException {
	/**
	 * Fixed messages keyed by setting name.
	 *
	 * @var array<string,string>
	 */
	private array $params;

	/**
	 * Build a field-keyed validation failure.
	 *
	 * @param array<string,string> $params  Fixed validation messages keyed by setting name.
	 * @param string               $message Overall fixed failure message.
	 */
	public function __construct( array $params, string $message = 'Invalid settings.' ) {
		parent::__construct( $message );
		$this->params = $params;
	}

	/**
	 * Return the fixed messages keyed by setting name.
	 *
	 * @return array<string,string>
	 */
	public function params(): array {
		return $this->params;
	}
}
