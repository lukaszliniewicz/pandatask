<?php
/**
 * Safe authorization failure for the native HTTP transport.
 *
 * @package Pandatask
 */

namespace Pandatask\Mcp;

/** Failure data contains fixed copy and a canonical challenge only. */
final class ConnectDenial extends \RuntimeException {
	/**
	 * Construct a transport-safe denial.
	 *
	 * @param int     $status HTTP status.
	 * @param ?string $challenge Canonical challenge.
	 */
	public function __construct( public readonly int $status, public readonly ?string $challenge = null ) {
		parent::__construct(
			503 === $status ? 'OAuth connections are temporarily unavailable.'
				: ( 401 === $status ? 'Authenticate to use Pandatask MCP.' : 'Additional authorization is required for this operation.' )
		);
	}
}
