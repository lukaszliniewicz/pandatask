<?php

namespace Pandatask\Mcp;

final class ApiException extends \RuntimeException {
    public string $apiCode;
    public int $status;
    public mixed $details;

    public function __construct( string $message, int $status, string $apiCode, mixed $details = null ) {
        parent::__construct( $message );
        $this->apiCode = $apiCode;
        $this->status  = $status;
        $this->details = $details;
    }
}
