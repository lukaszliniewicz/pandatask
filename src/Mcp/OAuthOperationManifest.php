<?php
/**
 * App-owned OAuth operation and selector contract.
 *
 * @package Pandatask
 */

declare(strict_types=1);

namespace Pandatask\Mcp;

/** Resolves delegation ceilings without replacing canonical application policies. */
final class OAuthOperationManifest {

	/**
	 * Frozen, packaged manifest data.
	 *
	 * @var array<string,mixed>
	 */
	private array $data;

	/**
	 * Loads the app-owned contract. It does not enable OAuth authentication.
	 *
	 * @throws \LogicException When the packaged contract is inconsistent.
	 */
	public function __construct() {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Packaged local JSON only; no URL or caller-selected path.
		$data = json_decode( file_get_contents( __DIR__ . '/oauth-operation-manifest.v1.json' ), true, 512, JSON_THROW_ON_ERROR );
		if ( ! is_array( $data ) || 1 !== ( $data['version'] ?? null ) || 'pandatask' !== ( $data['resource'] ?? null )
			|| ! is_array( $data['operations'] ?? null ) || ! is_array( $data['scopes'] ?? null )
			|| array() === $data['scopes'] || ! is_array( $data['initial_scopes'] ?? null ) || array() === $data['initial_scopes']
			|| array_diff( $data['initial_scopes'], $data['scopes'] )
			|| count( $data['initial_scopes'] ) !== count( array_unique( $data['initial_scopes'] ) ) ) {
			throw new \LogicException( 'Invalid packaged OAuth operation contract.' );
		}
		$catalog       = new Catalog();
		$profile_names = array();
		foreach ( array( 'core', 'full', 'admin' ) as $profile ) {
			$profile_names[ $profile ] = array_column( $catalog->tools( $profile ), 'name' );
		}
		$names = $profile_names['admin'];
		if ( count( $names ) !== count( $data['operations'] )
			|| array_diff( $names, array_keys( $data['operations'] ) ) ) {
			throw new \LogicException( 'OAuth operation contract does not match the catalog.' );
		}
		foreach ( $data['operations'] as $name => $definition ) {
			if ( ! is_array( $definition ) || ! is_array( $definition['base_scopes'] ?? null )
				|| ! is_array( $definition['conditional_scopes'] ?? null ) || ! is_array( $definition['profiles'] ?? null )
				|| ! in_array( $definition['resolver'] ?? null, array( 'none', 'board_or_admin', 'assignments', 'batch_actions', 'include_content', 'note_scope', 'publish_assets' ), true )
				|| array_diff( array_merge( $definition['base_scopes'], $definition['conditional_scopes'] ), $data['scopes'] ) ) {
				throw new \LogicException( 'Invalid OAuth operation declaration.' );
			}
			$expected_profiles = array();
			foreach ( array( 'core', 'full', 'admin' ) as $profile ) {
				if ( in_array( $name, $profile_names[ $profile ], true ) ) {
					$expected_profiles[] = $profile;
				}
			}
			if ( $definition['profiles'] !== $expected_profiles ) {
				throw new \LogicException( 'OAuth operation profiles do not match discovery.' );
			}
		}
		foreach ( $catalog->tools( 'admin' ) as $tool ) {
			if ( 'batch_execute' === $tool['name'] ) {
				$declared_actions = array();
				foreach ( $tool['inputSchema']['properties']['actions']['items']['oneOf'] as $action ) {
					$declared_actions[] = $action['properties']['action']['const'];
				}
				sort( $declared_actions, SORT_STRING );
				$expected_actions = $data['batch_actions'] ?? null;
				if ( $declared_actions !== $expected_actions ) {
					throw new \LogicException( 'OAuth batch selectors do not match the catalog.' );
				}
			}
		}
		$this->data = $data;
	}

	/**
	 * Return the complete registered scope vocabulary.
	 *
	 * @return string[]
	 */
	public function scopes(): array {
		return $this->data['scopes'];
	}

	/**
	 * Return the initial consent scopes.
	 *
	 * @return string[]
	 */
	public function initial_scopes(): array {
		return $this->data['initial_scopes'];
	}

	/**
	 * Return immutable copies of all packaged operation declarations.
	 *
	 * @return array<string,array{base_scopes:string[],conditional_scopes:string[],profiles:string[],resolver:string}>
	 */
	public function operations(): array {
		return $this->data['operations'];
	}

	/**
	 * Returns the explicit packaged operation declaration.
	 *
	 * @param string $name Catalog tool name.
	 * @return array<string,mixed> Operation declaration.
	 * @throws \InvalidArgumentException When the tool is unregistered.
	 */
	public function definition( string $name ): array {
		if ( ! isset( $this->data['operations'][ $name ] ) ) {
			throw new \InvalidArgumentException( 'Unregistered OAuth operation.' );
		}
		return $this->data['operations'][ $name ];
	}

	/**
	 * Resolves all scopes before the normalized handler input is executed.
	 *
	 * @param string              $name Tool name.
	 * @param array<string,mixed> $input The same catalog-validated input used by the handler.
	 * @param string              $profile Configured tool profile, not a user role.
	 * @return string[] Exact required scope set.
	 * @throws \InvalidArgumentException For an unknown profile or invalid selector.
	 * @throws \LogicException For a broken packaged contract.
	 */
	public function required_scopes( string $name, array $input, string $profile ): array {
		$definition = $this->definition( $name );
		if ( ! in_array( $profile, $definition['profiles'], true ) ) {
			throw new \InvalidArgumentException( 'Operation is unavailable in this profile.' );
		}
		$additional = match ( $definition['resolver'] ) {
			'none'            => array(),
			'assignments'     => $this->contains_assignments( $input ) ? array( 'pandatask.sharing.write' ) : array(),
			'batch_actions'   => $this->batch_scopes( $input ),
			'board_or_admin'  => $this->directory_scopes( $input ),
			'include_content' => $this->boolean_input( $input, 'include_content', false ) ? array( 'pandatask.files.read' ) : array(),
			'publish_assets'  => $this->boolean_input( $input, 'include_assets', true ) ? array( 'pandatask.files.read' ) : array(),
			'note_scope'      => $this->note_scope( $input ),
			default           => throw new \LogicException( 'Unregistered OAuth selector resolver.' ),
		};
		if ( array_diff( $additional, $definition['conditional_scopes'] ) ) {
			throw new \LogicException( 'OAuth selector exceeded its declared scope vocabulary.' );
		}
		$scopes = array_values( array_unique( array_merge( $definition['base_scopes'], $additional ) ) );
		sort( $scopes, SORT_STRING );
		return $scopes;
	}

	/**
	 * Mirrors the canonical directory permission selector, including sanitize_key
	 * and PHP's false value for "0". Raw nonempty text alone is insufficient.
	 *
	 * @param array<string,mixed> $input Normalized tool input.
	 * @return string[] Additional scope set.
	 * @throws \InvalidArgumentException For a malformed selector.
	 */
	private function directory_scopes( array $input ): array {
		$board = $input['board_name'] ?? '';
		if ( ! is_string( $board ) ) {
			throw new \InvalidArgumentException( 'Invalid directory board selector.' );
		}
		return sanitize_key( $board ) ? array() : array( 'pandatask.admin' );
	}

	/**
	 * Reads an already-normalized explicit boolean.
	 *
	 * @param array<string,mixed> $input Normalized tool input.
	 * @param string              $name Field name.
	 * @param bool                $fallback Absent-field default shared with the catalog.
	 * @return bool Field value.
	 * @throws \InvalidArgumentException For a malformed selector.
	 */
	private function boolean_input( array $input, string $name, bool $fallback ): bool {
		if ( ! array_key_exists( $name, $input ) ) {
			return $fallback;
		}
		if ( ! is_bool( $input[ $name ] ) ) {
			throw new \InvalidArgumentException( 'OAuth selector must be a normalized boolean.' );
		}
		return $input[ $name ];
	}

	/**
	 * Resolves private versus board note creation.
	 *
	 * @param array<string,mixed> $input Normalized input.
	 * @return string[] Additional scopes.
	 * @throws \InvalidArgumentException For an unknown scope.
	 */
	private function note_scope( array $input ): array {
		return match ( $input['scope'] ?? 'private' ) {
			'private' => array(),
			'board'   => array( 'pandatask.sharing.write' ),
			default   => throw new \InvalidArgumentException( 'Invalid note audience selector.' ),
		};
	}

	/**
	 * Validates every batch selector before any handler can run.
	 *
	 * @param array<string,mixed> $input Normalized batch input.
	 * @return string[] Additional scopes.
	 * @throws \InvalidArgumentException For an empty or undeclared batch action.
	 */
	private function batch_scopes( array $input ): array {
		$actions = $input['actions'] ?? null;
		if ( ! is_array( $actions ) || ! array_is_list( $actions ) || ! $actions || count( $actions ) > 100 ) {
			throw new \InvalidArgumentException( 'Invalid OAuth batch action set.' );
		}
		foreach ( $actions as $action ) {
			if ( ! is_array( $action ) || ! in_array( $action['action'] ?? null, $this->data['batch_actions'], true ) ) {
				throw new \InvalidArgumentException( 'Unregistered OAuth batch selector.' );
			}
		}
		return $this->contains_assignments( $input ) ? array( 'pandatask.sharing.write' ) : array();
	}

	/**
	 * Detects role changes inside the supported composite workflow structures.
	 *
	 * @param array<mixed> $input Normalized object/list.
	 * @param int          $depth Recursion guard; JSON inputs cannot contain cycles.
	 * @return bool Whether any assignment intent is present, including an empty set.
	 * @throws \InvalidArgumentException When the selector structure is too deep.
	 */
	private function contains_assignments( array $input, int $depth = 0 ): bool {
		if ( $depth > 16 ) {
			throw new \InvalidArgumentException( 'OAuth selector nesting exceeds the supported limit.' );
		}
		if ( array_key_exists( 'assigned_persons', $input ) || array_key_exists( 'supervisor_persons', $input ) ) {
			return true;
		}
		foreach ( $input as $value ) {
			if ( is_array( $value ) && $this->contains_assignments( $value, $depth + 1 ) ) {
				return true;
			}
		}
		return false;
	}
}
