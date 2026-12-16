<?php

namespace Pandatask\Bootstrap;

use Pandatask\Application\Settings\FeatureSettings;

final class AssetRegistrar {

    private static $frontend_assets_registered = false;
    private static $floating_assets_registered = false;

	public function register() {
		if ( class_exists( AppearanceRegistrar::class ) ) {
			AppearanceRegistrar::register();
		}
		if ( function_exists( 'add_filter' ) ) {
			add_filter( 'load_script_translation_file', array( __CLASS__, 'filter_script_translation_file' ), 10, 3 );
		}
        add_action( 'wp_enqueue_scripts', array( $this, 'maybeEnqueueAppearanceTokens' ), 2 );
        add_action( 'wp_enqueue_scripts', array( $this, 'registerFrontendAssets' ) );
        add_action( 'wp_enqueue_scripts', array( $this, 'registerFloatingReporterAssets' ) );
        add_action( 'wp_enqueue_scripts', array( $this, 'maybeEnqueueFrontendAssets' ), 20 );
        add_action( 'wp_enqueue_scripts', array( $this, 'maybeEnqueueFloatingReporterAssets' ), 30 );
        add_action( 'admin_enqueue_scripts', array( $this, 'enqueueAdminAssets' ) );
    }

    public function maybeEnqueueAppearanceTokens() {
        if ( is_admin() || ( ! $this->shouldEnqueueFrontendAssets() && ! $this->floatingBugReporterIsVisible() ) ) {
            return;
        }

		if ( class_exists( AppearanceRegistrar::class ) ) {
			AppearanceRegistrar::enqueueTokenStyle();
			self::register_script_translations( 'pandat69-appearance-adapter' );
		}
	}

	/**
	 * Mount classes with any host adapter classes appended.
	 *
	 * @param string $base Base mount classes.
	 * @return string
	 */
	public static function mount_classes( $base ) {
		$classes = array_filter( preg_split( '/\s+/', trim( (string) $base ) ) );
		$extra   = apply_filters( 'pandatask_mount_classes', array() );
		foreach ( (array) $extra as $class ) {
			if ( is_string( $class ) && preg_match( '/^[A-Za-z0-9_-]+$/D', $class ) ) {
				$classes[] = $class;
			}
		}
		return implode( ' ', $classes );
	}

	/**
	 * Host adapter data attributes, escaped for direct output in a tag.
	 *
	 * @param string $context Mount or fullscreen-body.
	 * @return string
	 */
	public static function mount_attributes( $context = 'mount' ) {
		$attributes = apply_filters( 'pandatask_mount_attributes', array(), $context );
		$html       = '';
		foreach ( (array) $attributes as $name => $value ) {
			if ( is_string( $name ) && preg_match( '/^data-[a-z0-9-]+$/D', $name ) && is_scalar( $value ) ) {
				$html .= ' ' . $name . '="' . esc_attr( (string) $value ) . '"';
			}
		}
		return $html;
	}

    public function registerFrontendAssets() {
        self::registerFrontendAssetHandles();
    }

    public function registerFloatingReporterAssets() {
        self::registerFloatingReporterAssetHandles();
    }

    public function maybeEnqueueFrontendAssets() {
        if ( is_admin() || ! $this->shouldEnqueueFrontendAssets() ) {
            return;
        }

        $this->enqueueFrontendAssets();
    }

    public function maybeEnqueueFloatingReporterAssets() {
        if ( is_admin() || ! $this->floatingBugReporterIsVisible() || $this->shouldEnqueueFrontendAssets() ) {
            return;
        }

        self::enqueueFloatingReporterAssetHandles();
    }

    public function enqueueFrontendAssets() {
        if ( is_admin() ) {
            return;
        }

        self::enqueueFrontendAssetHandles();
    }

    public static function enqueueFrontendAssetHandles() {
        if ( ! self::registerFrontendAssetHandles() ) {
            return;
        }

        wp_enqueue_style( 'pandat69-style' );

		if ( class_exists( AppearanceRegistrar::class ) ) {
			AppearanceRegistrar::enqueue_late_assets();
			self::register_script_translations( 'pandat69-appearance-adapter' );
		}

        if ( current_user_can( 'upload_files' ) ) {
            wp_enqueue_media();
        }

        wp_enqueue_script( 'pandat69-bundle' );
    }

    public static function enqueueFloatingReporterAssetHandles() {
        if ( ! self::registerFloatingReporterAssetHandles() ) {
            return;
        }

        wp_enqueue_style( 'pandat69-floating-reporter-style' );
        wp_enqueue_script( 'pandat69-floating-reporter' );
    }

	/**
	 * Attach the domain's combined script catalogue to a registered handle
	 * (L-05). One JSON per locale serves main.js and every lazy chunk,
	 * because chunks resolve strings through the shared wp.i18n store.
	 *
	 * @param string $handle Registered script handle.
	 * @return void
	 */
	private static function register_script_translations( $handle ) {
		if ( function_exists( 'wp_set_script_translations' ) ) {
			wp_set_script_translations( $handle, 'pandatask', PANDAT69_PLUGIN_DIR . 'languages' );
		}
	}

	/**
	 * Point the domain's script handles at the combined per-locale file
	 * instead of a per-handle or md5-suffixed path.
	 *
	 * @param mixed $file Host translation file path.
	 * @param mixed $handle Script handle.
	 * @param mixed $domain Text domain.
	 * @return mixed
	 */
	public static function filter_script_translation_file( $file, $handle, $domain ) {
		$handles = array( 'pandat69-bundle', 'pandat69-floating-reporter', 'pandat69-appearance-adapter' );
		if ( 'pandatask' !== $domain || ! in_array( $handle, $handles, true ) ) {
			return $file;
		}
		if ( function_exists( 'determine_locale' ) ) {
			$locale = determine_locale();
		} elseif ( function_exists( 'get_locale' ) ) {
			$locale = get_locale();
		} else {
			$locale = 'en_US';
		}
		return rtrim( PANDAT69_PLUGIN_DIR, '/\\' ) . '/languages/pandatask-' . $locale . '.json';
	}

    private static function registerFrontendAssetHandles() {
        if ( self::$frontend_assets_registered ) {
            return true;
        }

        $asset_file_path = PANDAT69_PLUGIN_DIR . 'build/main.asset.php';

        if ( ! file_exists( $asset_file_path ) ) {
            return false;
        }

        $asset_file = include $asset_file_path;

		wp_register_style(
			'pandat69-style',
			PANDAT69_PLUGIN_URL . 'build/main.css',
			array(),
			$asset_file['version']
		);

        wp_register_script(
            'pandat69-bundle',
            PANDAT69_PLUGIN_URL . 'build/main.js',
            $asset_file['dependencies'],
            $asset_file['version'],
            true
        );

		self::register_script_translations( 'pandat69-bundle' );

        wp_localize_script(
            'pandat69-bundle',
            'pandatask_api_settings',
            self::getFrontendApiSettings()
        );

        self::$frontend_assets_registered = true;

        return true;
    }

    private static function registerFloatingReporterAssetHandles() {
        if ( self::$floating_assets_registered ) {
            return true;
        }

        $asset_file_path = PANDAT69_PLUGIN_DIR . 'build/main.asset.php';
        $asset_file      = file_exists( $asset_file_path ) ? include $asset_file_path : array();
        $asset_version   = isset( $asset_file['version'] ) ? $asset_file['version'] : PANDAT69_VERSION;

		wp_register_style(
			'pandat69-floating-reporter-style',
			PANDAT69_PLUGIN_URL . 'assets/css/floating-bug-reporter.css',
			array(),
			$asset_version
		);

        wp_register_script(
            'pandat69-floating-reporter',
            PANDAT69_PLUGIN_URL . 'assets/js/floating-bug-reporter.js',
            $asset_file['dependencies'] ?? array(),
            $asset_version,
            true
        );

		self::register_script_translations( 'pandat69-floating-reporter' );

        wp_localize_script(
            'pandat69-floating-reporter',
            'pandatask_floating_reporter_settings',
            array(
                'fullScriptUrl' => esc_url_raw( add_query_arg( 'ver', $asset_version, PANDAT69_PLUGIN_URL . 'build/main.js' ) ),
                'fullStyleUrl'  => esc_url_raw( add_query_arg( 'ver', $asset_version, PANDAT69_PLUGIN_URL . 'build/main.css' ) ),
                'apiSettings'   => self::getFrontendApiSettings(),
            )
        );

        self::$floating_assets_registered = true;

        return true;
    }

    private static function getFrontendApiSettings() {
        return array(
            'root'                      => esc_url_raw( rest_url( 'pandatask/v1/' ) ),
            'nonce'                     => wp_create_nonce( 'wp_rest' ),
            'home_url'                  => home_url( '/' ),
			'login_url'                 => wp_login_url( home_url( '/' ) ),
            'current_user_id'           => get_current_user_id(),
            'current_user_display_name' => is_user_logged_in() ? wp_get_current_user()->display_name : '',
			'timezone'                  => wp_timezone_string(),
			'start_of_week'             => (int) get_option( 'start_of_week', 1 ),
            'features'                  => array(
				'workLog'       => ( new FeatureSettings() )->workLogEnabled(),
				'workAreas'     => ( new FeatureSettings() )->workAreasEnabled(),
				'workAreaLabel' => ( new FeatureSettings() )->workAreaLabel(),
            ),
            'text'                      => array(
                'confirm_delete_task'     => esc_js( __( 'Are you sure you want to delete this task?', 'pandatask' ) ),
                'confirm_delete_category' => esc_js( __( 'Are you sure you want to delete this category? Tasks using it will lose their category.', 'pandatask' ) ),
                'error_general'           => esc_js( __( 'An error occurred. Please try again.', 'pandatask' ) ),
                'no_results_found'        => esc_js( __( 'No users found', 'pandatask' ) ),
                'type_to_search'          => esc_js( __( 'Type to search users…', 'pandatask' ) ),
                'searching'               => esc_js( __( 'Searching…', 'pandatask' ) ),
                'delete_recurring_title'  => esc_js( __( 'Delete recurring task', 'pandatask' ) ),
                'delete_recurring_text'   => esc_js( __( 'This is a recurring task. How would you like to delete it?', 'pandatask' ) ),
                'delete_single_instance'  => esc_js( __( 'This instance only', 'pandatask' ) ),
                'delete_all_instances'    => esc_js( __( 'This & all future', 'pandatask' ) ),
                'cancel'                  => esc_js( __( 'Cancel', 'pandatask' ) ),
            ),
        );
    }

    private function shouldEnqueueFrontendAssets() {
        if ( get_query_var( 'pandatask_fullscreen_page' ) ) {
            return true;
        }

        if ( $this->postContainsPandataskShortcode() ) {
            return true;
        }

        if ( $this->isBuddyPressPandataskSurface() ) {
            return true;
        }

        return false;
    }

    private function postContainsPandataskShortcode() {
        global $post;

        if ( ! is_a( $post, 'WP_Post' ) ) {
            return false;
        }

		return has_shortcode( $post->post_content, 'task_board' )
			|| has_shortcode( $post->post_content, 'pandatask_bug_tracker' )
			|| has_shortcode( $post->post_content, 'pandatask_group_work_logs' );
    }

    private function isBuddyPressPandataskSurface() {
        $request_path = isset( $_SERVER['REQUEST_URI'] )
            ? ( wp_parse_url( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ), PHP_URL_PATH ) ?: '' )
            : '';

        if (
            preg_match( '#/(groups|members)/[^/]+/(tasks|bug-tracker)(/|$)#', $request_path )
            || preg_match( '#/groups/[^/]+/work-logs(/|$)#', $request_path )
        ) {
            return true;
        }

        if (
            function_exists( 'bp_is_group_single' )
            && bp_is_group_single()
            && function_exists( 'bp_is_current_action' )
            && ( bp_is_current_action( 'tasks' ) || bp_is_current_action( 'bug-tracker' ) || bp_is_current_action( 'work-logs' ) )
        ) {
            return true;
        }

        if (
            function_exists( 'bp_is_user' )
            && bp_is_user()
            && function_exists( 'bp_current_component' )
            && 'tasks' === bp_current_component()
        ) {
            return true;
        }

        return false;
    }

    private function floatingBugReporterIsVisible() {
        $settings = get_option( 'pandatask_bug_tracker_settings', array() );

        $default_visibility = isset( $settings['enable'] ) && $settings['enable'] ? 'logged_in' : 'off';
        $visibility         = isset( $settings['visibility'] ) ? $settings['visibility'] : $default_visibility;

        if ( 'off' === $visibility || empty( $settings['board'] ) ) {
            return false;
        }

        if ( 'logged_in' === $visibility ) {
            return is_user_logged_in();
        }

        if ( 'logged_out' === $visibility ) {
            return ! is_user_logged_in();
        }

        return true;
    }

	public function enqueueAdminAssets( $hook_suffix ) {
		// Only the settings page loads admin styles; the removed AI assistant
		// page no longer registers a screen or any script.
		if ( 'toplevel_page_pandatask-settings' !== $hook_suffix ) {
			return;
		}

		wp_enqueue_style(
			'pandat69-admin-style',
			PANDAT69_PLUGIN_URL . 'assets/css/pandat69-admin-style.css',
			array(),
			PANDAT69_VERSION
		);
	}
}
