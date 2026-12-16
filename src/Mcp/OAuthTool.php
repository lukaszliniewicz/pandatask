<?php
/**
 * SDK-supported Tool extension for OAuth discovery metadata.
 *
 * @package Pandatask
 */

namespace Pandatask\Mcp;

use Mcp\Schema\Tool;

/** Publishes base scopes without claiming conditional authorization. */
final class OAuthTool extends Tool {
	/**
	 * Base delegation scopes.
	 *
	 * @var string[]
	 */
	private array $scopes;

	/**
	 * Preserve the SDK's validated definition and wire serialization.
	 *
	 * @param Tool     $tool Validated SDK tool.
	 * @param string[] $scopes Base scopes.
	 */
	public function __construct( Tool $tool, array $scopes ) {
		parent::__construct(
			$tool->name,
			$tool->title,
			// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- SDK API property.
			$tool->inputSchema,
			$tool->description,
			$tool->annotations,
			$tool->icons,
			$tool->meta,
			// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- SDK API property.
			$tool->outputSchema
		);
		$this->scopes = $scopes;
	}

	/**
	 * Return the SDK definition plus OAuth declaration.
	 *
	 * @return array<string,mixed>
	 */
	public function jsonSerialize(): array {
		$data                             = parent::jsonSerialize();
		$data['securitySchemes']          = array(
			array(
				'type'   => 'oauth2',
				'scopes' => $this->scopes,
			),
		);
		$data['_meta']['securitySchemes'] = $data['securitySchemes'];
		return $data;
	}
}
