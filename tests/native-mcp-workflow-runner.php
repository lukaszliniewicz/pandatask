<?php

/** Checks native PHP workflows against fixed synthetic contract fixtures. */

use Pandatask\Mcp\ApiException;
use Pandatask\Mcp\Config;
use Pandatask\Mcp\RestClient;
use Pandatask\Mcp\WorkflowException;
use Pandatask\Mcp\WorkflowTools;

if ( ! function_exists( 'home_url' ) ) {
    function home_url() { return 'https://example.test'; }
}
if ( ! function_exists( 'rest_url' ) ) {
    function rest_url( $path = '' ) { return 'https://example.test/wp-json/' . ltrim( $path, '/' ); }
}
if ( ! function_exists( 'get_current_user_id' ) ) {
    function get_current_user_id() { return 1; }
}
if ( ! function_exists( '__' ) ) {
    function __( $text, $domain = null ) { unset( $domain ); return $text; }
}
if ( ! function_exists( 'wp_json_encode' ) ) {
    function wp_json_encode( $value ) { return json_encode( $value, JSON_THROW_ON_ERROR ); }
}

require_once dirname( __DIR__ ) . '/vendor/autoload.php';

final class NativeWorkflowContractClient extends RestClient {
    public array $calls = array();
    private array $responses;
    private int $response_index = 0;

    public function __construct( array $responses, array $config = array() ) {
        $this->responses = $responses;
        $this->config = new Config(
            array_merge(
                array(
                    'siteUrl'            => 'https://example.test',
                    'apiBaseUrl'         => 'https://example.test/wp-json/pandatask/v1',
                    'defaultDryRun'      => false,
                    'maxCollectionItems' => 3,
                ),
                $config
            )
        );
    }

    public function request( array $options ): mixed {
        $this->calls[] = $this->normalizeCall( $options );
        $response = $this->responses[ $this->response_index++ ] ?? null;
        if ( ! is_array( $response ) ) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Diagnostic exception for a synthetic fixture.
            throw new RuntimeException( 'Synthetic fixture ran out of responses at request ' . $this->response_index . '.' );
        }
        $status = (int) ( $response['status'] ?? 200 );
        $body   = $response['body'] ?? array();
        if ( $status >= 400 ) {
            throw new ApiException(
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Synthetic REST error data is test-only.
                (string) ( $body['message'] ?? 'Synthetic REST failure.' ),
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Synthetic REST error data is test-only.
                $status,
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Synthetic REST error data is test-only.
                (string) ( $body['code'] ?? 'http_' . $status ),
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Synthetic REST error data is test-only.
                $body
            );
        }
        return $body;
    }

    public function preview( array $options ): array {
        $operation = array(
            'method' => $options['method'] ?? 'POST',
            'path'   => $options['path'],
            'query'  => $options['query'] ?? array(),
        );
        if ( array_key_exists( 'body', $options ) ) {
            $operation['body'] = $options['body'];
        }
        if ( isset( $options['idempotencyKey'] ) ) {
            $operation['idempotency_key'] = $options['idempotencyKey'];
        }
        return array( 'dry_run' => true, 'validation_scope' => 'local_schema', 'would_execute' => $operation );
    }

    public function mutate( array $options, bool $requestedDryRun = false ): mixed {
        return $this->isDryRun( $requestedDryRun ) ? $this->preview( $options ) : $this->request( $options );
    }

    public function isDryRun( bool $requested = false ): bool {
        return $this->config->defaultDryRun || $requested;
    }

    private function normalizeCall( array $options ): array {
        $query = array();
        foreach ( (array) ( $options['query'] ?? array() ) as $key => $value ) {
            if ( is_array( $value ) ) {
                $query[ $key . '[]' ] = array_map( 'strval', $value );
            } elseif ( null !== $value && '' !== $value ) {
                $query[ $key ] = is_bool( $value ) ? ( $value ? 'true' : 'false' ) : (string) $value;
            }
        }
        return array(
            'method'          => strtoupper( (string) ( $options['method'] ?? 'GET' ) ),
            'path'            => $options['path'],
            'query'           => $query,
            'body'            => $options['body'] ?? null,
            'idempotency_key' => $options['idempotencyKey'] ?? null,
        );
    }
}

function native_contract_fail( string $message ): void {
    // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Diagnostic exception for a synthetic fixture.
    throw new RuntimeException( $message );
}

function native_contract_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        native_contract_fail( $message );
    }
}

function native_contract_normalize( mixed $value ): mixed {
    if ( is_array( $value ) ) {
        $normalized = array();
        foreach ( $value as $key => $item ) {
            if ( 'latency_ms' === $key ) {
                continue;
            }
            if ( 'url' === $key && is_string( $item ) && str_starts_with( $item, 'https://example.test/wp-json/pandatask/v1' ) ) {
                $item = native_contract_url( $item );
                $key  = 'path';
                $normalized[ $key ] = native_contract_normalize( $item['path'] );
                $normalized['query'] = native_contract_normalize( $item['query'] );
                continue;
            }
            $normalized[ $key ] = native_contract_normalize( $item );
        }
        if ( ! array_is_list( $normalized ) ) {
            ksort( $normalized );
        }
        return $normalized;
    }
    return $value;
}

function native_contract_url( string $url ): array {
    $parsed = parse_url( $url );
    parse_str( (string) ( $parsed['query'] ?? '' ), $query );
    return array( 'path' => substr( (string) ( $parsed['path'] ?? '' ), strlen( '/wp-json/pandatask/v1' ) ), 'query' => $query );
}

function native_contract_php_result( string $tool, array $arguments, array $scenario ): array {
    $client = new NativeWorkflowContractClient( (array) $scenario['responses'], array( 'maxCollectionItems' => 3 ) );
    $workflow = new WorkflowTools( $client );
    try {
        $value = $workflow->execute( $tool, $arguments );
        return array( 'envelope' => array( 'ok' => true, 'data' => $value ), 'calls' => $client->calls, 'unused_responses' => count( $scenario['responses'] ) - count( $client->calls ) );
    } catch ( ApiException $error ) {
        return array( 'envelope' => array( 'ok' => false, 'error' => array( 'code' => $error->apiCode, 'message' => $error->getMessage(), 'http_status' => $error->status, 'details' => $error->details ) ), 'calls' => $client->calls, 'unused_responses' => count( $scenario['responses'] ) - count( $client->calls ) );
    } catch ( WorkflowException $error ) {
        return array( 'envelope' => array( 'ok' => false, 'error' => array( 'code' => $error->apiCode, 'message' => $error->getMessage(), 'details' => $error->details ) ), 'calls' => $client->calls, 'unused_responses' => count( $scenario['responses'] ) - count( $client->calls ) );
    }
}

try {
    $scenario = static function ( string $name, string $tool, array $arguments, array $responses ): array {
        return array( 'name' => $name, 'tool' => $tool, 'arguments' => $arguments, 'responses' => $responses );
    };
    $task_page = array(
        'tasks' => array(
            array( 'id' => 1, 'name' => 'Late', 'status' => 'pending', 'priority' => 8, 'deadline' => '2026-09-19', 'assigned_user_ids' => array(), 'is_blocked' => true ),
            array( 'id' => 2, 'name' => 'Today', 'status' => 'in-progress', 'priority' => 3, 'deadline' => '2026-09-20', 'assigned_user_ids' => array( 7 ) ),
        ),
    );
    $scenarios = array(
        $scenario( 'context', 'board_get_context', array( 'board_name' => 'user_7', 'include_completed' => true, 'include_archived' => false, 'include_templates' => true, 'task_limit' => 100, 'user_board_scope' => 'private' ), array(
            array( 'body' => $task_page ),
            array( 'body' => array( 'projects' => array( array( 'id' => 9, 'name' => 'Project' ) ) ) ),
            array( 'body' => array( 'categories' => array( array( 'id' => 3, 'name' => 'Research' ) ) ) ),
            array( 'body' => array( 'users' => array( array( 'id' => 7, 'name' => 'User' ) ) ) ),
            array( 'body' => array( 'today' => '2026-09-20', 'timezone' => 'Europe/Warsaw' ) ),
        ) ),
        $scenario( 'summary', 'board_get_summary', array( 'board_name' => 'alpha', 'today' => '2026-09-20' ), array(
            array( 'body' => $task_page ),
            array( 'body' => array( 'today' => '2026-09-20', 'timezone' => 'Europe/Warsaw' ) ),
        ) ),
        $scenario( 'visible', 'task_list_visible', array( 'status' => 'all', 'sort' => 'created_at_desc', 'limit' => 2, 'offset' => 0, 'include_templates' => true, 'fields' => array( 'id', 'name' ) ), array(
            array( 'body' => array( 'tasks' => array( array( 'id' => 101 ), array( 'id' => 102 ) ), 'pagination' => array( 'has_more' => true, 'next_offset' => 2 ) ) ),
            array( 'body' => array( 'tasks' => array( array( 'id' => 103 ) ), 'pagination' => array( 'has_more' => false, 'next_offset' => null ) ) ),
        ) ),
        $scenario( 'project_dry', 'project_plan', array( 'board_name' => 'alpha', 'allow_custom_board' => true, 'project' => array( 'name' => 'Plan' ), 'tasks' => array( array( 'name' => 'First' ), array( 'name' => 'Second', 'depends_on_task_indexes' => array( 0 ) ) ), 'rollback_on_failure' => true, 'dry_run' => true, 'idempotency_key' => 'stable-plan', 'response_mode' => 'full' ), array() ),
        $scenario( 'project_success', 'project_plan', array( 'board_name' => 'alpha', 'allow_custom_board' => true, 'project' => array( 'name' => 'Plan' ), 'tasks' => array( array( 'name' => 'First' ), array( 'name' => 'Second', 'depends_on_task_indexes' => array( 0 ) ) ), 'idempotency_key' => 'stable-plan', 'response_mode' => 'full' ), array(
            array( 'body' => array( 'project' => array( 'id' => 50 ) ) ),
            array( 'body' => array( 'task' => array( 'id' => 101 ) ) ),
            array( 'body' => array( 'task' => array( 'id' => 102 ) ) ),
        ) ),
        $scenario( 'project_rollback', 'project_plan', array( 'board_name' => 'alpha', 'allow_custom_board' => true, 'project' => array( 'name' => 'Plan' ), 'tasks' => array( array( 'name' => 'First' ), array( 'name' => 'Second' ) ), 'rollback_on_failure' => true, 'response_mode' => 'full' ), array(
            array( 'body' => array( 'project' => array( 'id' => 70 ) ) ),
            array( 'body' => array( 'task' => array( 'id' => 301 ) ) ),
            array( 'status' => 500, 'body' => array( 'code' => 'rest_error', 'message' => 'Task failed' ) ),
            array( 'body' => array( 'message' => 'Deleted' ) ),
            array( 'body' => array( 'message' => 'Deleted' ) ),
        ) ),
    );
    $contract_fixtures = json_decode(
        file_get_contents( __DIR__ . '/fixtures/native-mcp-contracts/workflow-runner.json' ),
        true,
        512,
        JSON_THROW_ON_ERROR
    );
    $scenario_names = array_map( static fn( array $item ): string => $item['name'], $scenarios );
    native_contract_assert( array_keys( $contract_fixtures ) === $scenario_names, 'Fixed workflow contract scenario set/order mismatch.' );

    foreach ( $scenarios as $item ) {
        $name = $item['name'];
        $actual = native_contract_php_result( $item['tool'], $item['arguments'], $item );
        $expected = $contract_fixtures[ $name ] ?? null;
        native_contract_assert( is_array( $expected ), 'Fixed contract fixture missing scenario ' . $name . '.' );
        native_contract_assert(
            native_contract_normalize( $actual['envelope'] ) === native_contract_normalize( $expected['envelope'] ?? null ),
            'Envelope mismatch in native contract scenario ' . $name . ': ' . wp_json_encode(
                array(
                    'actual'   => native_contract_normalize( $actual['envelope'] ),
                    'expected' => native_contract_normalize( $expected['envelope'] ?? null ),
                )
            )
        );
        native_contract_assert(
            native_contract_normalize( $actual['calls'] ) === native_contract_normalize( $expected['calls'] ?? null ),
            'Request mismatch in native contract scenario ' . $name . ': ' . wp_json_encode(
                array( 'actual' => $actual['calls'], 'expected' => $expected['calls'] ?? null )
            )
        );
        native_contract_assert(
            0 === (int) ( $expected['unused_responses'] ?? -1 ) && 0 === (int) $actual['unused_responses'],
            'Fixture response consumption mismatch in native contract scenario ' . $name . '.'
        );
        native_contract_assert(
            (int) $expected['unused_responses'] === (int) $actual['unused_responses'],
            'Expected and actual response consumption differ in native contract scenario ' . $name . '.'
        );
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Test progress is emitted to the CLI.
        echo 'PASS native contract ' . $name . "\n";
    }

} catch ( Throwable $error ) {
    fwrite( STDERR, 'FAIL native MCP contract: ' . $error->getMessage() . "\n" );
    exit( 1 );
}
