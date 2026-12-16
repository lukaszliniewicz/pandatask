<?php
namespace Pandatask\Admin;

if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly.
}

class AdminPage {
    public function register() {
		add_action( 'admin_menu', array( $this, 'add_admin_menu_page' ) );
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_action( 'admin_page_access_denied', array( $this, 'redirect_legacy_ai_assistant_page' ) );
		add_action( 'admin_post_pandatask_manage_work_area', array( $this, 'save_work_area' ) );
    }

	public function add_admin_menu_page() {
		// One top-level item only. With a single page WordPress shows no
		// submenu list, and clicking Pandatask opens the settings page.
		add_menu_page(
			__( 'Pandatask settings', 'pandatask' ),
			__( 'Pandatask', 'pandatask' ),
			'manage_options', // Capability required
			'pandatask-settings',
			array( $this, 'render_settings_page' ),
			$this->get_menu_icon(),
			26
		);
	}

	/**
	 * Return the destination for bookmarks to the removed AI assistant page.
	 *
	 * @return string Settings page URL, or an empty string when no redirect applies.
	 */
	public function legacy_ai_assistant_redirect_url() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only page lookup, not a mutation.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		if ( 'pandatask-ai-assistant' !== $page || ! current_user_can( 'manage_options' ) ) {
			return '';
		}
		return admin_url( 'admin.php?page=pandatask-settings' );
	}

	/**
	 * Send bookmarks to the removed AI assistant page to the settings page.
	 *
	 * Runs on admin_page_access_denied, which WordPress fires just before it
	 * refuses the unregistered page slug with a 403. The access check in
	 * wp-admin/includes/menu.php runs before admin_init, so a redirect on
	 * admin_init never fires.
	 *
	 * @return void
	 */
	public function redirect_legacy_ai_assistant_page() {
		$url = $this->legacy_ai_assistant_redirect_url();
		if ( '' === $url ) {
			return;
		}
		wp_safe_redirect( $url );
		exit;
	}

    /**
     * Return a compact Lucide ListTodo icon for the WordPress admin menu.
     *
     * @return string
     */
    private function get_menu_icon() {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="black" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m3 17 2 2 4-4"/><path d="m3 7 2 2 4-4"/><path d="M13 6h8"/><path d="M13 12h8"/><path d="M13 18h8"/></svg>';

        return 'data:image/svg+xml;base64,' . base64_encode( $svg );
    }

    public function render_settings_page() {
        ?>
        <div class="wrap pandat69-admin-wrap">
			<h1><?php esc_html_e( 'Pandatask settings', 'pandatask' ); ?></h1>
            <form method="post" action="options.php">
                <?php
				settings_fields( 'pandatask_settings_group' );
				do_settings_sections( 'pandatask-settings' );
				submit_button( __( 'Save settings', 'pandatask' ) );
                ?>
            </form>
			<?php $this->render_work_area_manager(); ?>
        </div>
        <?php
    }

    public function register_settings() {
        register_setting(
            'pandatask_settings_group',
            'pandatask_feature_settings',
            array( 'sanitize_callback' => array( $this, 'sanitize_feature_settings' ) )
        );

        register_setting(
            'pandatask_settings_group',
            'pandatask_bug_tracker_settings',
            array( 'sanitize_callback' => array( $this, 'sanitize_bug_tracker_settings' ) )
        );

		register_setting(
			'pandatask_settings_group',
			'pandatask_delete_data_on_uninstall',
			array(
				'type'              => 'boolean',
				'default'           => false,
				'sanitize_callback' => array( $this, 'sanitize_delete_data_on_uninstall' ),
			)
		);

		register_setting(
			'pandatask_settings_group',
			\Pandatask\Application\Settings\OAuthScopeSetting::OPTION,
			array(
				'type'              => 'string',
				'default'           => \Pandatask\Application\Settings\OAuthScopeSetting::READ_WRITE,
				'sanitize_callback' => array( $this, 'sanitize_oauth_initial_scopes' ),
			)
		);

        add_settings_section(
            'pandatask_feature_section',
            __( 'Feature settings', 'pandatask' ),
            null,
            'pandatask-settings'
        );

        add_settings_field(
            'pandatask_work_log_enabled',
            __( 'Work log', 'pandatask' ),
            array( $this, 'render_work_log_enabled_field' ),
            'pandatask-settings',
            'pandatask_feature_section'
        );

		add_settings_field(
			'pandatask_work_areas',
			__( 'Work areas', 'pandatask' ),
			array( $this, 'render_work_areas_settings' ),
			'pandatask-settings',
			'pandatask_feature_section'
		);

        add_settings_section(
            'pandatask_bug_tracker_section',
			__( 'Floating bug tracker settings', 'pandatask' ),
            null,
            'pandatask-settings'
        );

        add_settings_field(
            'pandatask_bug_tracker_enable',
			'<label for="pandatask-bug-tracker-visibility">' . esc_html__( 'Visibility', 'pandatask' ) . '</label>',
			array( $this, 'render_bug_tracker_enable_field' ),
            'pandatask-settings',
            'pandatask_bug_tracker_section'
        );

        add_settings_field(
            'pandatask_bug_tracker_board',
			'<label for="pandatask-bug-tracker-board">' . esc_html__( 'Target board', 'pandatask' ) . '</label>',
			array( $this, 'render_bug_tracker_board_field' ),
            'pandatask-settings',
            'pandatask_bug_tracker_section'
        );

        add_settings_field(
            'pandatask_bug_tracker_assignee',
			'<label for="pandatask-bug-tracker-assignee">' . esc_html__( 'Default assignee', 'pandatask' ) . '</label>',
			array( $this, 'render_bug_tracker_assignee_field' ),
            'pandatask-settings',
            'pandatask_bug_tracker_section'
        );

		add_settings_section(
			'pandatask_data_section',
			__( 'Plugin data', 'pandatask' ),
			null,
			'pandatask-settings'
		);

		add_settings_field(
			'pandatask_protected_storage',
			__( 'Protected file storage', 'pandatask' ),
			array( $this, 'render_protected_storage_field' ),
			'pandatask-settings',
			'pandatask_data_section'
		);

		add_settings_field(
			'pandatask_delete_data_on_uninstall',
			__( 'When the plugin is deleted', 'pandatask' ),
			array( $this, 'render_delete_data_on_uninstall_field' ),
			'pandatask-settings',
			'pandatask_data_section'
		);

		if ( \Pandatask\Application\Settings\OAuthScopeSetting::companion_active() ) {
			add_settings_section(
				'pandatask_ai_connections_section',
				__( 'AI connections (MCP)', 'pandatask' ),
				null,
				'pandatask-settings'
			);

			add_settings_field(
				'pandatask_oauth_initial_scopes',
				__( 'Permissions requested by new connections', 'pandatask' ),
				array( $this, 'render_oauth_initial_scopes_field' ),
				'pandatask-settings',
				'pandatask_ai_connections_section'
			);
		}
    }

	/**
	 * Sanitize the new-connection permission choice to the two supported values.
	 *
	 * @param mixed $input Submitted setting value.
	 * @return string Either read_write or all.
	 */
	public function sanitize_oauth_initial_scopes( $input ) {
		return \Pandatask\Application\Settings\OAuthScopeSetting::sanitize( $input );
	}

	/**
	 * Render the new-connection permissions radio pair when MCP Connect is active.
	 *
	 * @return void
	 */
	public function render_oauth_initial_scopes_field() {
		if ( ! \Pandatask\Application\Settings\OAuthScopeSetting::companion_active() ) {
			return;
		}
		$current = \Pandatask\Application\Settings\OAuthScopeSetting::value();
		?>
		<fieldset>
			<legend class="screen-reader-text"><?php esc_html_e( 'Permissions requested by new connections', 'pandatask' ); ?></legend>
			<label for="pandatask-oauth-initial-scopes-read-write">
				<input type="radio" id="pandatask-oauth-initial-scopes-read-write" name="<?php echo esc_attr( \Pandatask\Application\Settings\OAuthScopeSetting::OPTION ); ?>" value="<?php echo esc_attr( \Pandatask\Application\Settings\OAuthScopeSetting::READ_WRITE ); ?>" <?php checked( \Pandatask\Application\Settings\OAuthScopeSetting::READ_WRITE, $current ); ?> />
				<?php esc_html_e( 'Read and write tasks (recommended)', 'pandatask' ); ?>
			</label>
			<br />
			<label for="pandatask-oauth-initial-scopes-all">
				<input type="radio" id="pandatask-oauth-initial-scopes-all" name="<?php echo esc_attr( \Pandatask\Application\Settings\OAuthScopeSetting::OPTION ); ?>" value="<?php echo esc_attr( \Pandatask\Application\Settings\OAuthScopeSetting::ALL ); ?>" <?php checked( \Pandatask\Application\Settings\OAuthScopeSetting::ALL, $current ); ?> />
				<?php esc_html_e( 'Everything the account may do', 'pandatask' ); ?>
			</label>
			<p class="description"><?php esc_html_e( 'New connections ask for the chosen permissions at first consent. Other permissions are requested when a tool needs them: claude.ai handles that, while Claude Code needs a fresh connection. Existing connections keep what they were granted.', 'pandatask' ); ?></p>
		</fieldset>
		<?php
	}

	/**
	 * Render the protected file storage status (O-07, SA-01).
	 *
	 * @return void
	 */
	public function render_protected_storage_field() {
		$status = \Pandatask\Infrastructure\Media\ProtectedStorage::status();
		if ( $status['configured'] && $status['usable'] ) {
			echo '<p>' . esc_html__( 'Protected files (note images and task attachments) are stored in:', 'pandatask' ) . ' <code class="pandatask-settings-path">' . esc_html( $status['root'] ) . '</code></p>';
			echo '<p class="description">' . esc_html__( 'This directory is set with PANDATASK_PROTECTED_MEDIA_DIR in wp-config.php and sits outside the web root.', 'pandatask' ) . '</p>';
			return;
		}
		if ( ! $status['configured'] && $status['usable'] ) {
			echo '<p>' . esc_html__( 'Protected files (note images and task attachments) are using the default directory:', 'pandatask' ) . ' <code class="pandatask-settings-path">' . esc_html( $status['root'] ) . '</code></p>';
		} elseif ( $status['inside_web_root'] ) {
			echo '<p><strong>' . esc_html__( 'Protected file storage is inside the web root and cannot be used.', 'pandatask' ) . '</strong> ' . esc_html__( 'Files are stored in:', 'pandatask' ) . ' <code class="pandatask-settings-path">' . esc_html( $status['root'] ) . '</code></p>';
		} else {
			echo '<p><strong>' . esc_html__( 'Protected file storage is not usable yet.', 'pandatask' ) . '</strong> ' . esc_html__( 'Files would be stored in:', 'pandatask' ) . ' <code class="pandatask-settings-path">' . esc_html( $status['root'] ) . '</code></p>';
		}
		if ( ! \Pandatask\Infrastructure\Media\ProtectedStorage::inside_web_root( \Pandatask\Infrastructure\Media\ProtectedStorage::default_dir() ) ) {
			echo '<p class="description">' . esc_html__( 'To choose your own private directory outside the web root, add this line to wp-config.php:', 'pandatask' ) . '</p>';
			echo '<p><code class="pandatask-settings-path">' . esc_html( \Pandatask\Infrastructure\Media\ProtectedStorage::suggested_config_line() ) . '</code></p>';
		} else {
			echo '<p class="description">' . esc_html__( 'Set PANDATASK_PROTECTED_MEDIA_DIR in wp-config.php to a private directory outside the web root. The default directory beside WordPress is inside the web root on this install, so it cannot be used.', 'pandatask' ) . '</p>';
		}
	}

	/**
	 * Sanitize the opt-in data-removal setting to on or off.
	 *
	 * @param mixed $input Submitted checkbox value.
	 * @return int 1 when enabled, otherwise 0.
	 */
	public function sanitize_delete_data_on_uninstall( $input ) {
		return ! empty( $input ) ? 1 : 0;
	}

	/**
	 * Render the opt-in data-removal checkbox.
	 *
	 * @return void
	 */
	public function render_delete_data_on_uninstall_field() {
		$enabled = (bool) get_option( 'pandatask_delete_data_on_uninstall', 0 );
		?>
		<input type="hidden" name="pandatask_delete_data_on_uninstall" value="0" />
		<label for="pandatask-delete-data-on-uninstall">
			<input type="checkbox" id="pandatask-delete-data-on-uninstall" name="pandatask_delete_data_on_uninstall" value="1" <?php checked( $enabled ); ?> />
			<?php esc_html_e( 'Delete all Pandatask data', 'pandatask' ); ?>
		</label>
		<p class="description"><?php esc_html_e( 'Off by default. When on, deleting the plugin removes Pandatask tables, options, transients, scheduled events, protected files, and BuddyPress activity and notifications.', 'pandatask' ); ?></p>
		<?php
	}

    public function sanitize_feature_settings( $input ) {
        $input = is_array( $input ) ? $input : array();

        return array(
			'work_log_enabled'   => empty( $input['work_log_enabled'] ) ? 0 : 1,
			'work_areas_enabled' => empty( $input['work_areas_enabled'] ) ? 0 : 1,
			'work_area_label'    => $this->sanitize_work_area_label( $input['work_area_label'] ?? '' ),
        );
    }

    public function render_work_log_enabled_field() {
        $settings = get_option( 'pandatask_feature_settings', array() );
        $enabled  = ! is_array( $settings ) || ! array_key_exists( 'work_log_enabled', $settings )
            ? true
            : (bool) $settings['work_log_enabled'];
        ?>
        <label for="pandatask-work-log-enabled">
            <input type="checkbox" id="pandatask-work-log-enabled" name="pandatask_feature_settings[work_log_enabled]" value="1" <?php checked( $enabled ); ?> />
            <?php esc_html_e( 'Enable work logging and task time tracking', 'pandatask' ); ?>
        </label>
        <p class="description"><?php esc_html_e( 'When disabled, existing work data is preserved and completing tasks does not ask for personal time.', 'pandatask' ); ?></p>
        <?php
	}

	/**
	 * Sanitize the configured work area display name.
	 *
	 * @param mixed $value Submitted label.
	 * @return string
	 */
	private function sanitize_work_area_label( $value ) {
		$label = trim( sanitize_text_field( is_string( $value ) ? $value : '' ) );
		if ( '' === $label ) {
			return 'Work area';
		}
		return function_exists( 'mb_substr' ) ? mb_substr( $label, 0, 60 ) : substr( $label, 0, 60 );
	}

	/**
	 * Render the settings controls for work areas.
	 *
	 * @return void
	 */
	public function render_work_areas_settings() {
		$settings = new \Pandatask\Application\Settings\FeatureSettings();
		?>
		<label for="pandatask-work-areas-enabled">
			<input type="checkbox" id="pandatask-work-areas-enabled" name="pandatask_feature_settings[work_areas_enabled]" value="1" <?php checked( $settings->workAreasEnabled() ); ?> />
			<?php esc_html_e( 'Enable work areas on work entries', 'pandatask' ); ?>
		</label>
		<p class="pandat69-field-inline">
			<label for="pandatask-work-area-label"><?php esc_html_e( 'Display name', 'pandatask' ); ?></label>
			<input type="text" id="pandatask-work-area-label" class="regular-text" name="pandatask_feature_settings[work_area_label]" value="<?php echo esc_attr( $settings->workAreaLabel() ); ?>" maxlength="60" />
		</p>
		<p class="description"><?php esc_html_e( 'Use work areas to describe what work contributes to. Work types describe how work was performed; task categories organise tasks within their own boards. Disabling this feature hides the selector but retains all historical work areas.', 'pandatask' ); ?></p>
		<?php
	}

	/**
	 * Render the work area vocabulary manager.
	 *
	 * @return void
	 */
	public function render_work_area_manager() {
		$areas = ( new \Pandatask\Application\Work\WorkAreaService() )->all();
		$url   = admin_url( 'admin-post.php' );
		?>
		<hr />
		<h2><?php esc_html_e( 'Work areas', 'pandatask' ); ?></h2>
		<p><?php esc_html_e( 'Site-wide reporting labels that members can choose on work entries. Add a work area, then optionally group a more specific work area beneath it. Archived work areas remain attached to past entries.', 'pandatask' ); ?></p>
		<?php // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only notice, not a mutation. ?>
			<?php if ( isset( $_GET['pandatask_area_error'] ) ) : ?>
			<div class="notice notice-error"><p><?php // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only escaped query string. ?>
				<?php echo esc_html( sanitize_text_field( wp_unslash( $_GET['pandatask_area_error'] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Escaped notice only. ?></p></div>
		<?php endif; ?>
		<form class="pandat69-work-area-add" method="post" action="<?php echo esc_url( $url ); ?>">
			<?php wp_nonce_field( 'pandatask_manage_work_area' ); ?>
			<input type="hidden" name="action" value="pandatask_manage_work_area" />
			<div class="pandat69-field">
				<label for="pandatask-new-work-area-name"><?php esc_html_e( 'Name', 'pandatask' ); ?></label>
				<input type="text" id="pandatask-new-work-area-name" name="area_name" required maxlength="80" />
			</div>
			<div class="pandat69-field">
				<label for="pandatask-new-work-area-parent"><?php esc_html_e( 'Parent (optional)', 'pandatask' ); ?></label>
				<select id="pandatask-new-work-area-parent" name="parent_id"><option value="0"><?php esc_html_e( 'Top-level work area', 'pandatask' ); ?></option>
					<?php foreach ( $areas as $area ) : ?>
						<?php if ( ! $area->parent_id && $area->is_active ) : ?>
							<option value="<?php echo esc_attr( (string) $area->id ); ?>"><?php echo esc_html( $area->name ); ?></option>
						<?php endif; ?>
					<?php endforeach; ?>
				</select>
			</div>
			<?php submit_button( __( 'Add work area', 'pandatask' ), 'secondary', 'submit', false ); ?>
		</form>
		<?php if ( $areas ) : ?>
		<div class="pandat69-work-areas-table-wrap">
		<table class="widefat striped">
			<thead><tr><th scope="col"><?php esc_html_e( 'Name', 'pandatask' ); ?></th><th scope="col"><?php esc_html_e( 'Level', 'pandatask' ); ?></th><th scope="col"><?php esc_html_e( 'Status', 'pandatask' ); ?></th><th scope="col"><?php esc_html_e( 'Save', 'pandatask' ); ?></th></tr></thead>
			<tbody>
			<?php foreach ( $areas as $area ) : ?>
				<?php $area_form_id = 'pandatask-work-area-' . (string) $area->id; ?>
				<tr>
					<td>
						<form id="<?php echo esc_attr( $area_form_id ); ?>" method="post" action="<?php echo esc_url( $url ); ?>">
						<?php wp_nonce_field( 'pandatask_manage_work_area' ); ?>
						<input type="hidden" name="action" value="pandatask_manage_work_area" />
						<input type="hidden" name="area_id" value="<?php echo esc_attr( (string) $area->id ); ?>" />
						<label class="screen-reader-text" for="pandatask-work-area-name-<?php echo esc_attr( (string) $area->id ); ?>"><?php /* translators: %s is the work area name. */ echo esc_html( sprintf( __( 'Work area name for %s', 'pandatask' ), $area->name ) ); ?></label>
						<input type="text" id="pandatask-work-area-name-<?php echo esc_attr( (string) $area->id ); ?>" name="area_name" value="<?php echo esc_attr( $area->name ); ?>" required maxlength="80" style="width:100%;box-sizing:border-box" />
						</form>
					</td>
					<td><?php echo $area->parent_id ? esc_html__( 'Subarea', 'pandatask' ) : esc_html__( 'Top level', 'pandatask' ); ?></td>
					<td><label for="pandatask-work-area-active-<?php echo esc_attr( (string) $area->id ); ?>"><input id="pandatask-work-area-active-<?php echo esc_attr( (string) $area->id ); ?>" form="<?php echo esc_attr( $area_form_id ); ?>" type="checkbox" name="is_active" value="1" <?php checked( $area->is_active ); ?> /><?php esc_html_e( 'Active', 'pandatask' ); ?></label></td>
					<td><input type="submit" form="<?php echo esc_attr( $area_form_id ); ?>" class="button button-secondary" value="<?php esc_attr_e( 'Save', 'pandatask' ); ?>" /></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		</div>
			<?php
		endif;
	}

	/**
	 * Save the administrator action after nonce and permission checks.
	 *
	 * @return void
	 */
	public function save_work_area() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You cannot manage work areas.', 'pandatask' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'pandatask_manage_work_area' );
		$id       = isset( $_POST['area_id'] ) ? absint( $_POST['area_id'] ) : 0;
		$name     = isset( $_POST['area_name'] ) ? sanitize_text_field( wp_unslash( $_POST['area_name'] ) ) : '';
		$service  = new \Pandatask\Application\Work\WorkAreaService();
		$result   = $id
			? $service->update(
				$id,
				array(
					'name'      => $name,
					'is_active' => isset( $_POST['is_active'] ),
				)
			)
			: $service->create( $name, absint( $_POST['parent_id'] ?? 0 ) );
		$redirect = admin_url( 'admin.php?page=pandatask-settings' );
		if ( is_wp_error( $result ) ) {
			$redirect = add_query_arg( 'pandatask_area_error', $result->get_error_message(), $redirect );
		}
		wp_safe_redirect( $redirect );
		exit;
    }

    public function sanitize_bug_tracker_settings( $input ) {
        $input      = is_array( $input ) ? $input : array();
        $visibility = isset( $input['visibility'] ) ? sanitize_key( $input['visibility'] ) : 'off';
        $board      = isset( $input['board'] ) ? sanitize_key( $input['board'] ) : '';
        $assignee   = isset( $input['assignee'] ) ? absint( $input['assignee'] ) : 0;

        if ( ! in_array( $visibility, array( 'off', 'logged_in', 'logged_out', 'both' ), true ) ) {
            $visibility = 'off';
        }

        if ( $assignee && ! user_can( $assignee, 'manage_options' ) ) {
            $assignee = 0;
        }

        return array(
            'visibility' => $visibility,
            'board'      => $board,
            'assignee'   => $assignee,
        );
    }

    public function render_bug_tracker_enable_field() {
		$options = get_option( 'pandatask_bug_tracker_settings', array() );
        // Default to 'off' unless 'enable' was previously set to 1, then 'logged_in'
		$default_visibility = ( isset( $options['enable'] ) && $options['enable'] ) ? 'logged_in' : 'off';
		$visibility         = $options['visibility'] ?? $default_visibility;
        ?>
		<select id="pandatask-bug-tracker-visibility" name="pandatask_bug_tracker_settings[visibility]">
			<option value="off" <?php selected( $visibility, 'off' ); ?>><?php esc_html_e( 'Disabled', 'pandatask' ); ?></option>
			<option value="logged_in" <?php selected( $visibility, 'logged_in' ); ?>><?php esc_html_e( 'Logged-in users only', 'pandatask' ); ?></option>
			<option value="logged_out" <?php selected( $visibility, 'logged_out' ); ?>><?php esc_html_e( 'Logged-out users only', 'pandatask' ); ?></option>
			<option value="both" <?php selected( $visibility, 'both' ); ?>><?php esc_html_e( 'Everyone', 'pandatask' ); ?></option>
        </select>
		<p class="description"><?php esc_html_e( 'Control who can see and use the floating bug report button.', 'pandatask' ); ?></p>
        <?php
    }
    
    public function render_bug_tracker_board_field() {
		$options        = get_option( 'pandatask_bug_tracker_settings', array() );
		$board_service  = new \Pandatask\Application\Board\BoardService();
		$boards         = $board_service->getAllBoardNames();
        $selected_board = $options['board'] ?? '';
        ?>
		<select id="pandatask-bug-tracker-board" name="pandatask_bug_tracker_settings[board]">
			<option value=""><?php esc_html_e( 'Select a board', 'pandatask' ); ?></option>
			<?php foreach ( $boards as $board ) : ?>
				<option value="<?php echo esc_attr( $board->id ); ?>" <?php selected( $selected_board, $board->id ); ?>>
					<?php echo esc_html( $board->name ); ?>
                </option>
            <?php endforeach; ?>
        </select>
		<p class="description"><?php esc_html_e( 'Choose the board where new bug reports submitted with the floating bug report button are created.', 'pandatask' ); ?></p>
        <?php
    }
    
    public function render_bug_tracker_assignee_field() {
		$options         = get_option( 'pandatask_bug_tracker_settings', array() );
		$admin_users_raw = get_users(
			array(
				'role'    => 'administrator',
				'orderby' => 'display_name',
			)
		);
		$users           = array();
		foreach ( $admin_users_raw as $user ) {
			$users[] = array(
				'id'   => $user->ID,
				'name' => $user->display_name,
			);
        }
        $selected_assignee = $options['assignee'] ?? 0;
        ?>
		<select id="pandatask-bug-tracker-assignee" name="pandatask_bug_tracker_settings[assignee]">
			<option value="0"><?php esc_html_e( 'None', 'pandatask' ); ?></option>
			<?php foreach ( $users as $user ) : ?>
				<option value="<?php echo esc_attr( $user['id'] ); ?>" <?php selected( $selected_assignee, $user['id'] ); ?>>
					<?php echo esc_html( $user['name'] ); ?>
                </option>
            <?php endforeach; ?>
        </select>
		<p class="description"><?php esc_html_e( 'Optionally assign every new bug report to a default administrator.', 'pandatask' ); ?></p>
        <?php
    }
}
