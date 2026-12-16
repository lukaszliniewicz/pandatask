<?php

namespace Pandatask\Mcp;

use Mcp\Schema\Result\CallToolResult;
use Mcp\Server\ClientGateway;
use Mcp\Server\Handler\ToolHandlerInterface;

final class ToolExecutor implements ToolHandlerInterface {
    private array $definition;
    private DirectTools $direct;
	private WorkflowTools $workflows;
	/**
	 * Optional native note handler.
	 *
	 * @var ?NoteTools
	 */
	private ?NoteTools $notes;
	/**
	 * Optional delegation gate.
	 *
	 * @var ?ConnectAdapter
	 */
	private ?ConnectAdapter $adapter;
	/**
	 * App-owned discovery profile.
	 *
	 * @var string
	 */
	private string $profile;

	/**
	 * Construct the handler for one catalog tool.
	 *
	 * @param array           $definition Tool definition.
	 * @param DirectTools     $direct Direct handlers.
	 * @param WorkflowTools   $workflows Workflow handlers.
	 * @param ?NoteTools      $notes Note handlers.
	 * @param ?ConnectAdapter $adapter Optional delegation gate.
	 * @param string          $profile App-owned discovery profile.
	 */
	public function __construct( array $definition, DirectTools $direct, WorkflowTools $workflows, ?NoteTools $notes = null, ?ConnectAdapter $adapter = null, string $profile = 'core' ) {
        $this->definition = $definition;
        $this->direct     = $direct;
        $this->workflows  = $workflows;
		$this->notes      = $notes;
		$this->adapter    = $adapter;
		$this->profile    = $profile;
    }

    public function execute( array $arguments, ClientGateway $gateway ): mixed {
        $name = $this->definition['name'];
        try {
			$input = ToolInput::parse( $name, $arguments, $this->definition['inputSchema'] );
			$this->adapter?->admit( $name, $input, $this->profile );
			$handler = null !== $this->notes && $this->notes->supports( $name )
				? $this->notes
				: ( $this->workflows->supports( $name ) ? $this->workflows : $this->direct );
            $value   = $handler->execute( $name, $input, $arguments );
            $options = array( 'operation' => $name, 'input' => $input );
            if ( false === ( $this->definition['annotations']['readOnlyHint'] ?? true ) ) {
                $options['responseMode'] = $input['response_mode'] ?? 'minimal';
			} else {
				// Read results carry the untrusted-data note in the
				// envelope, so returned member text is framed as data.
				$options['userContent'] = true;
            }
            return CallToolResult::fromArray( ToolResult::success( $value, $options ) );
		} catch ( ConnectDenial $error ) {
			return CallToolResult::fromArray( $this->adapter->tool_error( $error ) );
        } catch ( ApiException | WorkflowException | \InvalidArgumentException $error ) {
            return CallToolResult::fromArray( ToolResult::error( $error ) );
        } catch ( \Throwable $error ) {
            // Do not log arguments, note content, credentials, or arbitrary exception messages.
            error_log( 'Pandatask native MCP tool failed: ' . $name . ' (' . get_class( $error ) . ')' );
            return CallToolResult::fromArray( ToolResult::error( new \RuntimeException( 'Internal Pandatask MCP error.' ) ) );
        }
    }
}
