<?php

namespace Pandatask\Mcp;

final class WorkflowException extends \RuntimeException {
    public string $apiCode;
    public mixed $details;

    public function __construct( string $message, string $apiCode, mixed $details = null ) {
        parent::__construct( $message );
        $this->apiCode = $apiCode;
        $this->details = $details;
    }
}
