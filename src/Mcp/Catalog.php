<?php

namespace Pandatask\Mcp;

final class Catalog {
    private array $data;

    public function __construct() {
        $this->data = json_decode( file_get_contents( __DIR__ . '/catalog.json' ), true, 512, JSON_THROW_ON_ERROR );
    }

    public function tools( string $profile ): array {
        $enabled = array_fill_keys( $this->data['profiles'][ $profile ] ?? array(), true );
        return array_values( array_filter( $this->data['tools'], static fn( $tool ) => isset( $enabled[ $tool['name'] ] ) ) );
    }

    public function instructions(): string {
        return $this->data['instructions'];
    }

    public function resources(): array {
        return $this->data['resources'];
    }

    public function prompts(): array {
        return $this->data['prompts'];
    }
}
