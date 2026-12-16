<?php

namespace Pandatask\Mcp;

use Mcp\Schema\Prompt;
use Mcp\Schema\ResourceDefinition;
use Mcp\Schema\ServerCapabilities;
use Mcp\Schema\Tool;
use Mcp\Server\Session\SessionStoreInterface;
use Mcp\Server\Wire\CachePolicy;

final class Server {
	/**
	 * Build the SDK catalog under the current identity boundary.
	 *
	 * @param RestClient            $client Fixed native dispatcher.
	 * @param SessionStoreInterface $sessions Protocol metadata store.
	 * @param ?ConnectAdapter       $adapter Optional delegation gate.
	 * @return \Mcp\Server Configured SDK server.
	 * @throws \LogicException For a catalog handler mismatch.
	 */
	public static function create( RestClient $client, SessionStoreInterface $sessions, ?ConnectAdapter $adapter = null ): \Mcp\Server {
        $catalog   = new Catalog();
        $direct    = new DirectTools( $client );
        $workflows = new WorkflowTools( $client );
		$notes     = new NoteTools( $client );
        $builder   = \Mcp\Server::builder()
            ->setServerInfo( 'pandatask', Config::VERSION, title: 'Pandatask' )
            ->setInstructions( $catalog->instructions() )
            ->setCapabilities( new ServerCapabilities() )
            ->setSession( $sessions, gcProbability: 0 )
            ->setPaginationLimit( 100 )
            ->setCachePolicy( CachePolicy::none() )
            ->withoutInputRequiredShim();
		$eligible  = $adapter?->discover( $client->config->toolProfile );
		$manifest  = null !== $adapter && $adapter->is_active() ? new OAuthOperationManifest() : null;
        foreach ( $catalog->tools( $client->config->toolProfile ) as $definition ) {
			if ( null !== $eligible && ! in_array( $definition['name'], $eligible, true ) ) {
				continue;
			}
			if ( ! $direct->supports( $definition['name'] ) && ! $workflows->supports( $definition['name'] ) && ! $notes->supports( $definition['name'] ) ) {
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Trusted catalog diagnostic, caught by the HTTP boundary and never rendered.
                throw new \LogicException( 'Missing native MCP handler: ' . $definition['name'] );
            }
			$tool = Tool::fromArray( $definition );
			if ( null !== $manifest ) {
				$tool = new OAuthTool( $tool, $manifest->definition( $definition['name'] )['base_scopes'] );
			}
			$builder->add( $tool, new ToolExecutor( $definition, $direct, $workflows, $notes, $adapter, $client->config->toolProfile ) );
        }
        foreach ( $catalog->resources() as $definition ) {
            $builder->add( ResourceDefinition::fromArray( $definition ), new Guidance( $definition['name'] ) );
        }
        foreach ( $catalog->prompts() as $definition ) {
            $builder->add( Prompt::fromArray( $definition ), new Guidance( $definition['name'] ) );
        }
        return $builder->build();
    }
}
