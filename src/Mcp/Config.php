<?php

namespace Pandatask\Mcp;

/** Server-side native MCP settings; no client credentials are retained. */
final class Config {
	public const VERSION = '2.1.0';
    public string $siteUrl;
    public string $apiBaseUrl;
    public bool $defaultDryRun;
    public string $toolProfile;
    public int $maxCollectionItems = 2000;
    public int $maxConcurrency = 1;

    public function __construct( array $overrides = array() ) {
        $this->siteUrl       = rtrim( (string) ( $overrides['siteUrl'] ?? home_url() ), '/' );
        $this->apiBaseUrl    = rtrim( (string) ( $overrides['apiBaseUrl'] ?? rest_url( 'pandatask/v1' ) ), '/' );
        $this->defaultDryRun = (bool) ( $overrides['defaultDryRun'] ?? ( defined( 'PANDATASK_MCP_DRY_RUN' ) ? PANDATASK_MCP_DRY_RUN : true ) );
        $this->toolProfile   = (string) ( $overrides['toolProfile'] ?? ( defined( 'PANDATASK_MCP_TOOL_PROFILE' ) ? PANDATASK_MCP_TOOL_PROFILE : 'core' ) );
        if ( ! in_array( $this->toolProfile, array( 'core', 'full', 'admin' ), true ) ) {
            throw new \InvalidArgumentException( 'PANDATASK_MCP_TOOL_PROFILE must be core, full, or admin.' );
        }
        if ( isset( $overrides['maxCollectionItems'] ) ) {
            $this->maxCollectionItems = max( 1, min( 10000, (int) $overrides['maxCollectionItems'] ) );
        }
    }

    public function publicData(): array {
        return array(
            'site_url'             => $this->siteUrl,
            'api_base_url'         => $this->apiBaseUrl,
			'authentication'       => 'WordPress Application Password (HTTP Basic over HTTPS); OAuth when WordPress MCP Connect is configured',
            'default_dry_run'      => $this->defaultDryRun,
            'tool_profile'         => $this->toolProfile,
            'max_concurrency'      => $this->maxConcurrency,
            'max_collection_items' => $this->maxCollectionItems,
            'transport'           => 'wordpress-native-http',
        );
    }
}
