<?php

namespace Pandatask;

use Pandatask\Bootstrap\AssetRegistrar;
use Pandatask\Bootstrap\CoreRegistrar;
use Pandatask\Bootstrap\CronRegistrar;
use Pandatask\Bootstrap\FrontendRegistrar;
use Pandatask\Infrastructure\Scheduler\DeadlineNotificationHandler;
use Pandatask\Infrastructure\Media\ProtectedAttachmentService;
use Pandatask\Infrastructure\Setup\DatabaseLifecycle;
use Pandatask\Integration\BuddyPress\BuddyPressRegistrar;

final class Plugin {

    private static $instance;

    private $core_registrar;

    private $asset_registrar;

    private $frontend_registrar;

    private $cron_registrar;

    private $buddypress_registrar;

    public static function instance() {
        if ( null === self::$instance ) {
            self::$instance = new self();
        }

        return self::$instance;
    }

    private function __construct() {
        $this->core_registrar       = new CoreRegistrar();
        $this->asset_registrar      = new AssetRegistrar();
        $this->frontend_registrar   = new FrontendRegistrar();
        $this->cron_registrar       = new CronRegistrar();
        $this->buddypress_registrar = new BuddyPressRegistrar();
    }

    public function boot() {
		add_action( 'init', array( $this, 'load_textdomain' ) );
		add_action( 'admin_notices', array( $this, 'render_old_wordpress_notice' ) );
        ProtectedAttachmentService::registerHooks();
		( new \Pandatask\Infrastructure\Privacy\NotePrivacyRegistrar() )->register();
		( new \Pandatask\Infrastructure\Privacy\CapturePrivacyRegistrar() )->register();
		( new \Pandatask\Infrastructure\Privacy\TaskPrivacyRegistrar() )->register();
		( new \Pandatask\Infrastructure\Scheduler\CaptureMaintenanceRegistrar() )->register();
		( new \Pandatask\Infrastructure\Scheduler\NoteOrphanCollectionRegistrar() )->register();
		( new \Pandatask\Infrastructure\Cli\NoteGarbageCollectionCommand() )->register();
		( new \Pandatask\Infrastructure\Cli\RepairResidualTimeCommand() )->register();
        $this->core_registrar->register();
        $this->asset_registrar->register();
        $this->frontend_registrar->register();
        $this->cron_registrar->register();
        $this->buddypress_registrar->register();
    }

	/**
	 * Load the plugin's PHP translations from languages/ (L-05). The
	 * Domain Path header declares the same folder for WordPress's
	 * just-in-time loading.
	 *
	 * @return void
	 */
	public function load_textdomain() {
		load_plugin_textdomain(
			'pandatask',
			false,
			dirname( plugin_basename( dirname( __DIR__ ) . '/pandatask.php' ) ) . '/languages'
		);
	}

	/**
	 * Warn administrators on WordPress older than 6.6, where the board bundle
	 * cannot load (O-07). The header requirement normally stops activation;
	 * this covers sites where the plugin was already present before an
	 * older WordPress was restored.
	 *
	 * @return void
	 */
	public function render_old_wordpress_notice() {
		$wp_version = isset( $GLOBALS['wp_version'] ) ? (string) $GLOBALS['wp_version'] : '';
		if ( '' === $wp_version || ! current_user_can( 'manage_options' ) || version_compare( $wp_version, '6.6', '>=' ) ) {
			return;
		}
		echo '<div class="notice notice-error"><p>' . esc_html__( 'Pandatask needs WordPress 6.6 or newer. Please update WordPress to use Pandatask.', 'pandatask' ) . '</p></div>';
	}

	/**
	 * Activate the plugin for the current site.
	 *
	 * @param bool $network_wide Whether WordPress requested network-wide activation.
	 * @return void
	 */
	public static function activate( $network_wide = false ) {
		if ( is_multisite() && $network_wide ) {
			wp_die(
				esc_html__( 'Pandatask works on single sites and can be activated per site on a multisite network.', 'pandatask' ),
				esc_html__( 'Pandatask cannot be activated network-wide', 'pandatask' ),
				array( 'response' => 403 )
			);
		}

		DatabaseLifecycle::activate();

        $frontend_registrar = new FrontendRegistrar();
        $frontend_registrar->addRewriteRules();

        $cron_registrar = new CronRegistrar();
        $cron_registrar->registerSchedulers();
        $cron_registrar->initializeDeadlineNotifications();

        flush_rewrite_rules();
    }

    public static function deactivate() {
		wp_unschedule_hook( 'pandatask_capture_maintenance' );
		wp_unschedule_hook( 'pandatask_capture_erase_user' );
        wp_clear_scheduled_hook( 'pandat69_daily_task_start_check' );
        wp_clear_scheduled_hook( 'pandat69_check_recurring_tasks' );
        wp_clear_scheduled_hook( 'pandat69_check_deadlines' );
        wp_clear_scheduled_hook( 'pandatask_process_buffered_changes' );
        wp_clear_scheduled_hook( 'pandatask_recover_change_buffers' );
        wp_clear_scheduled_hook( 'pandatask_cleanup_idempotency_locks' );
		wp_clear_scheduled_hook( 'pandatask_migrate_board_activity' );
		wp_clear_scheduled_hook( 'pandatask_refresh_public_board_activity' );
		wp_clear_scheduled_hook( 'pandatask_scrub_board_activity_authors' );
		wp_clear_scheduled_hook( 'pandatask_collect_note_orphans' );

        DeadlineNotificationHandler::deactivate();

        flush_rewrite_rules();
    }
}
