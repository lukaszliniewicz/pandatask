<?php

namespace Pandatask\Bootstrap;

use Pandatask\Admin\AdminPage;
use Pandatask\Frontend\TaskBoardShortcode;
use Pandatask\Infrastructure\Persistence\TextCharset;
use Pandatask\Infrastructure\Setup\DatabaseLifecycle;
use Pandatask\Infrastructure\Notifications\BuddyPressNotifier;

final class CoreRegistrar {

    public function register() {
		TextCharset::register();
        add_action( 'plugins_loaded', array( $this, 'initializePlugin' ) );
        add_action( 'rest_api_init', array( $this, 'registerRestApi' ) );
        ( new \Pandatask\Mcp\HttpEndpoint() )->register();
    }

    public function initializePlugin() {
        $shortcode = new TaskBoardShortcode();
        $shortcode->register();

        BuddyPressNotifier::init();

        DatabaseLifecycle::updateDbCheck();

        if ( is_admin() ) {
            $admin = new AdminPage();
            $admin->register();
        }
    }

    public function registerRestApi() {
        $rest_api = new \Pandatask\Http\Rest\V1\RestApi();
        $rest_api->registerRoutes();
    }
}
