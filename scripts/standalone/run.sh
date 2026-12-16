#!/usr/bin/env bash
# Standalone lane for Pandatask (O-06).
#
# One command, `npm run test:standalone`, proves that the public tree builds
# and that the release zip works on a plain WordPress site:
#
#   1. Export a committed ref with scripts/public-tree/export.mjs into an
#      empty temp directory outside this repository, then npm ci, composer
#      install and npm run zip inside the export. No sibling repository is
#      reachable from the export. npm run zip runs the SA-13 package check,
#      and this script runs it again by name.
#   2. Start WordPress and MySQL with Docker Compose (images pinned by
#      digest in docker-compose.yml beside this script; project name
#      pandatask-standalone-<random>; host port free and bound to 127.0.0.1
#      only; the only host bind mounts are inside the lane temp directory).
#   3. Pass 1, WordPress alone: install the zip through WP-CLI, activate,
#      then run the Playwright smoke in smoke.mjs as an administrator and an
#      ordinary member created by this script.
#   4. Pass 2, with BuddyPress pinned by version and zip sha256: the same
#      smoke, plus a group Tasks tab task assigned to the member, which must
#      notify. Both passes check debug.log for PHP messages from the plugin.
#   5. Uninstall (pass 2): delete with data removal off (tables and options
#      stay), install again, then delete with data removal on (no pandat69_
#      tables, options, cron events, or Pandatask BuddyPress rows remain).
#
# The trap on exit removes only this lane project's Compose containers,
# networks and volumes, and the temp directory unless
# PANDATASK_STANDALONE_KEEP=1. It never touches other Docker resources and
# never prunes.
#
# Environment:
#   PANDATASK_STANDALONE_REF   committed ref to export (default HEAD). The
#                              working tree is never exported, so commit first.
#   PANDATASK_STANDALONE_KEEP=1  keep the temp directory (export, artifacts)
#                              after the run for inspection.
#   PANDATASK_STANDALONE_SHOTS=1  also save wp-admin settings page
#                              screenshots into the lane artifacts folder
#                              (see smoke.mjs). Off by default.
#   PANDATASK_STANDALONE_BP_ORDERS  comma-separated BuddyPress install orders
#                              (default all three):
#                              bp-group-pandatask, bp-pandatask-group,
#                              pandatask-bp-group; `all` is an alias for the
#                              default list.
set -Eeuo pipefail

SCRIPT_DIR="$(cd -- "$(dirname -- "$0")" && pwd)"
REPO_ROOT="$(cd -- "$SCRIPT_DIR/../.." && pwd)"
COMPOSE_FILE="$SCRIPT_DIR/docker-compose.yml"
REF="${PANDATASK_STANDALONE_REF:-HEAD}"
START_SECONDS=$SECONDS

# BuddyPress pin: version 14.5.7 from downloads.wordpress.org, the version the
# 12 December 2026 standalone install test exercised. The sha256 is checked
# against the downloaded zip before use.
BP_VERSION="14.5.7"
BP_SHA256="b834ce1014efa7e2e900ed856c6800ca81cfc7acb796e50b60cbe0c3b47b2f1f"

ADMIN_USER="standalone_admin"
MEMBER_USER="standalone_member"
MEMBER_NAME="Standalone Member"
GROUP_SLUG="standalone-test-group"

log() {
    printf '[standalone] %s\n' "$*"
}

die() {
    printf '[standalone] ERROR: %s\n' "$*" >&2
    exit 1
}

# BuddyPress install-order variants (I-25). A fresh install must work whether
# Pandatask is activated before or after BuddyPress and whether the group was
# created before or after Pandatask. Each selected order runs in its own
# fresh WordPress in the BuddyPress pass.
BP_ORDERS_DEFAULT="bp-group-pandatask,bp-pandatask-group,pandatask-bp-group"
BP_ORDERS_RAW="${PANDATASK_STANDALONE_BP_ORDERS:-$BP_ORDERS_DEFAULT}"
BP_ORDERS=()
if [[ "$BP_ORDERS_RAW" == "all" ]]; then
    BP_ORDERS_RAW="$BP_ORDERS_DEFAULT"
fi
IFS=',' read -r -a requested_bp_orders <<< "$BP_ORDERS_RAW"
for requested_order in "${requested_bp_orders[@]}"; do
    requested_order="${requested_order//[[:space:]]/}"
    [[ -n "$requested_order" ]] || continue
    case "$requested_order" in
        bp-group-pandatask|bp-pandatask-group|pandatask-bp-group)
            already_selected=0
            for selected_order in "${BP_ORDERS[@]}"; do
                if [[ "$selected_order" == "$requested_order" ]]; then
                    already_selected=1
                    break
                fi
            done
            if [[ "$already_selected" == "0" ]]; then
                BP_ORDERS+=("$requested_order")
            fi
            ;;
        *)
            die "Unknown PANDATASK_STANDALONE_BP_ORDERS entry '$requested_order' (expected bp-group-pandatask, bp-pandatask-group, pandatask-bp-group or all)."
            ;;
    esac
done
[[ ${#BP_ORDERS[@]} -gt 0 ]] || die "PANDATASK_STANDALONE_BP_ORDERS selects no BuddyPress install order."

for command_name in docker node npm composer curl sha256sum openssl; do
    command -v "$command_name" >/dev/null 2>&1 || die "Required command not found: $command_name"
done
docker compose version >/dev/null 2>&1 || die "Docker Compose is not available."
docker info >/dev/null 2>&1 || die "The Docker daemon is not reachable."

WORK="$(mktemp -d "${TMPDIR:-/tmp}/pandatask-standalone.XXXXXX")"
chmod 755 "$WORK"
mkdir -p "$WORK/incoming" "$WORK/protected" "$WORK/artifacts"
# The CLI container reads /standalone-input as www-data (uid 33), so the
# bind-mounted directories and the files copied into them must be traversable
# and readable regardless of the host umask.
chmod 755 "$WORK/incoming"
chmod 777 "$WORK/protected"
cp "$SCRIPT_DIR/wp.htaccess" "$WORK/incoming/wp.htaccess"
chmod 644 "$WORK/incoming/wp.htaccess"
EXPORT_DIR="$WORK/export"

PROJECT="pandatask-standalone-$(date +%s)-$$-$RANDOM"
PORT="$(node -e 'const net = require("node:net"); const server = net.createServer(); server.listen(0, "127.0.0.1", () => { const port = server.address().port; server.close(() => process.stdout.write(String(port))); });')"
DB_PASSWORD="$(openssl rand -hex 20)"
DB_ROOT_PASSWORD="$(openssl rand -hex 20)"
ADMIN_PASSWORD="$(openssl rand -hex 20)"
MEMBER_PASSWORD="$(openssl rand -hex 20)"
RUN_ID="$(date +%s)-$$"

export PANDATASK_STANDALONE_PROJECT="$PROJECT"
export PANDATASK_STANDALONE_PORT="$PORT"
export PANDATASK_STANDALONE_WORK_DIR="$WORK"
export PANDATASK_STANDALONE_DB_PASSWORD="$DB_PASSWORD"
export PANDATASK_STANDALONE_DB_ROOT_PASSWORD="$DB_ROOT_PASSWORD"

compose() {
    docker compose -f "$COMPOSE_FILE" -p "$PROJECT" "$@"
}

cleanup() {
    local status=$?
    trap - EXIT INT TERM
    if [[ "$PROJECT" =~ ^pandatask-standalone-[a-z0-9-]+$ ]]; then
        compose down -v --remove-orphans >/dev/null 2>&1 || true
    fi
    if [[ "${PANDATASK_STANDALONE_KEEP:-0}" == "1" ]]; then
        printf '[standalone] keeping lane temp directory: %s\n' "$WORK" >&2
    elif [[ "$WORK" == *"/pandatask-standalone."* && -d "$WORK" ]]; then
        rm -rf -- "$WORK"
    fi
    exit "$status"
}
trap cleanup EXIT INT TERM

log "project $PROJECT on 127.0.0.1:$PORT, temp $WORK"

if [[ -n "$(git -C "$REPO_ROOT" status --porcelain)" ]]; then
    log "warning: the working tree has uncommitted changes; the export uses committed ref $REF only."
fi
COMMIT="$(git -C "$REPO_ROOT" rev-parse --verify "${REF}^{commit}")"
log "exporting committed ref $REF ($COMMIT) with no sibling repositories reachable"
node "$REPO_ROOT/scripts/public-tree/export.mjs" "$EXPORT_DIR" "$REF"

log "npm ci, composer install and npm run zip inside the export (proves the public tree builds)"
(
    cd "$EXPORT_DIR"
    npm ci
    composer install --no-interaction --prefer-dist
    npm run zip
    npm run check:plugin-package -- pandatask.zip
)
[[ -f "$EXPORT_DIR/pandatask.zip" ]] || die "npm run zip did not produce pandatask.zip in the export."
cp "$EXPORT_DIR/pandatask.zip" "$WORK/incoming/pandatask.zip"
chmod 644 "$WORK/incoming/pandatask.zip"
log "release zip built: $(sha256sum "$WORK/incoming/pandatask.zip" | awk '{print $1}')"

if ! (cd "$EXPORT_DIR" && node -e "const { chromium } = require('playwright'); const fs = require('node:fs'); process.exit(fs.existsSync(chromium.executablePath()) ? 0 : 1)"); then
    log "installing Chromium for Playwright inside the export"
    (cd "$EXPORT_DIR" && npx playwright install chromium)
fi

wp_cli() {
    compose exec -T cli wp --path=/var/www/html "$@"
}

db_count() {
    # WP-CLI's `wp db query` uses the CLI image's MariaDB client, which
    # cannot authenticate to MySQL 8.4 (caching_sha2_password plugin is not
    # installed there). Ask WordPress's $wpdb instead, with the site's own
    # database connection.
    local output
    output="$(compose exec -T -e PANDATASK_LANE_SQL="$1" cli wp --path=/var/www/html eval 'global $wpdb; echo (int) $wpdb->get_var( getenv( "PANDATASK_LANE_SQL" ) );' 2>/dev/null | tr -dc '0-9')"
    printf '%s' "${output:-0}"
}

assert_equal() {
    if [[ "$1" != "$2" ]]; then
        die "$3 (expected '$2', got '$1')"
    fi
}

assert_at_least() {
    if [[ "$1" -lt "$2" ]]; then
        die "$3 (expected at least $2, got $1)"
    fi
}

wait_for_site() {
    local attempt code
    for attempt in $(seq 1 90); do
        # shellcheck disable=SC2016 # the variable expands inside the db container
        if compose exec -T db sh -c 'mysqladmin ping -h 127.0.0.1 -u root -p"$MYSQL_ROOT_PASSWORD" >/dev/null 2>&1'; then
            break
        fi
        if [[ "$attempt" == 90 ]]; then
            compose logs --tail=80 db wordpress >&2 || true
            die "The database did not become ready."
        fi
        sleep 2
    done
    for attempt in $(seq 1 90); do
        if compose exec -T cli test -f /var/www/html/wp-config.php 2>/dev/null; then
            break
        fi
        if [[ "$attempt" == 90 ]]; then
            compose logs --tail=80 wordpress cli >&2 || true
            die "WordPress did not generate wp-config.php."
        fi
        sleep 2
    done
    for attempt in $(seq 1 90); do
        code="$(curl -s -o /dev/null -w '%{http_code}' "http://127.0.0.1:$PORT/wp-login.php" || true)"
        # Before core install WordPress redirects wp-login.php to the
        # installer (302); either answer proves the web server is serving.
        if [[ "$code" == "200" || "$code" == "302" ]]; then
            break
        fi
        if [[ "$attempt" == 90 ]]; then
            compose logs --tail=80 wordpress >&2 || true
            die "WordPress did not answer on 127.0.0.1:$PORT (last status $code)."
        fi
        sleep 2
    done
}

install_buddypress_plugin() {
    if [[ ! -f "$WORK/incoming/buddypress.zip" ]]; then
        log "downloading BuddyPress $BP_VERSION from wordpress.org"
        curl -fsSL -o "$WORK/incoming/buddypress.zip" "https://downloads.wordpress.org/plugin/buddypress.${BP_VERSION}.zip"
    fi
    printf '%s  %s\n' "$BP_SHA256" "$WORK/incoming/buddypress.zip" | sha256sum -c - >/dev/null \
        || die "BuddyPress $BP_VERSION zip sha256 does not match the pin."
    chmod 644 "$WORK/incoming/buddypress.zip"
    log "installing BuddyPress $BP_VERSION (sha256 verified) through WP-CLI"
    wp_cli plugin install /standalone-input/buddypress.zip --activate >/dev/null
    wp_cli plugin is-active buddypress >/dev/null || die "BuddyPress is not active after install."
}

finish_buddypress_install() {
    # BuddyPress installs its schema and default components from bp_admin_init
    # (bp_setup_updater). A fresh site activated through WP-CLI has no DB
    # version yet, so the first wp-admin visit would run BuddyPress's
    # fresh-install branch and overwrite bp-active-components with defaults
    # that omit groups (see bp-core-update.php: bp_version_updater). Complete
    # the install now, before components are activated, exactly as that first
    # wp-admin visit would, so the first login does not switch groups off.
    local state
    state="$(wp_cli eval 'if ( function_exists( "bp_is_update" ) && bp_is_update() ) { bp_version_updater(); echo "installed"; } else { echo "current"; }' 2>/dev/null | tr -d '\r\n' || true)"
    [[ "$state" == "installed" || "$state" == "current" ]] \
        || die "BuddyPress installation/update did not complete (got '$state')."
    log "BuddyPress database ready ($state)"
}

activate_buddypress_components() {
    # Activating the plugin alone does not switch components on in WP-CLI
    # context (the groups API is then unavailable), so activate the ones the
    # lane needs explicitly. Already-active components error; that is fine.
    for component in activity notifications groups settings members; do
        wp_cli bp component activate "$component" >/dev/null 2>&1 || true
    done
    wp_cli eval 'echo bp_is_active( "groups" ) ? "groups-active" : "groups-inactive";' | grep -q "groups-active" \
        || die "BuddyPress groups component is not active after activation attempts."
}

setup_buddypress_group() {
    local group_id

    cat > "$WORK/incoming/bp-setup.php" <<'PHP'
<?php
if ( function_exists( 'bp_core_add_page_mappings' ) && function_exists( 'bp_core_get_directory_page_default_titles' ) ) {
	// BP 14.5.7 requires the component titles array; passing the defaults
	// creates whichever directory pages (Activity, Groups, Members) are
	// missing, which /groups/ and profile URLs need to resolve.
	bp_core_add_page_mappings( bp_core_get_directory_page_default_titles() );
}
$admin  = get_user_by( 'login', '__ADMIN_USER__' );
$member = get_user_by( 'login', '__MEMBER_USER__' );
if ( ! $admin instanceof WP_User || ! $member instanceof WP_User ) {
	fwrite( STDERR, "Standalone lane: admin or member user is missing.\n" );
	exit( 1 );
}
// WordPress users created through WP-CLI have no xProfile name yet, because
// WP-CLI does not run the wp-admin profile sync. Set the BuddyPress full-name
// field so member search in the task dialog works as it does on a real site.
if ( function_exists( 'bp_xprofile_fullname_field_id' ) && function_exists( 'xprofile_set_field_data' ) ) {
	foreach ( array( $admin, $member ) as $bp_user ) {
		xprofile_set_field_data( bp_xprofile_fullname_field_id(), (int) $bp_user->ID, $bp_user->display_name );
	}
}
if ( ! function_exists( 'groups_create_group' ) ) {
	fwrite( STDERR, "Standalone lane: BuddyPress groups API is unavailable.\n" );
	exit( 1 );
}
$existing = groups_get_group( array( 'slug' => '__GROUP_SLUG__' ) );
if ( $existing && ! empty( $existing->id ) ) {
	$group_id = (int) $existing->id;
} else {
	$group_id = groups_create_group(
		array(
			'name'        => 'Standalone Test Group',
			'slug'        => '__GROUP_SLUG__',
			'description' => 'Disposable group for the standalone lane.',
			'creator_id'  => (int) $admin->ID,
			'status'      => 'public',
			'enable_forum' => 0,
		)
	);
}
if ( ! $group_id || is_wp_error( $group_id ) ) {
	fwrite( STDERR, "Standalone lane: creating the test group failed.\n" );
	exit( 1 );
}
if ( ! groups_is_user_member( (int) $admin->ID, (int) $group_id ) ) {
	groups_join_group( (int) $group_id, (int) $admin->ID );
}
if ( ! groups_is_user_member( (int) $member->ID, (int) $group_id ) ) {
	// A public group joins directly; groups_add_member is the fallback an
	// administrator would use for a group that does not allow joining.
	groups_join_group( (int) $group_id, (int) $member->ID );
}
if ( ! groups_is_user_member( (int) $member->ID, (int) $group_id ) ) {
	groups_add_member( (int) $group_id, (int) $member->ID );
}
if ( ! groups_is_user_member( (int) $member->ID, (int) $group_id ) ) {
	fwrite( STDERR, "Standalone lane: the member is not in the test group.\n" );
	exit( 1 );
}
if ( function_exists( 'groups_update_groupmeta' ) ) {
	groups_update_groupmeta( (int) $group_id, 'pandat69_tasks_enabled', 1 );
	groups_update_groupmeta( (int) $group_id, 'pandat69_task_activity_enabled', 1 );
}
echo (int) $group_id;
PHP
    sed -i \
        -e "s/__ADMIN_USER__/$ADMIN_USER/" \
        -e "s/__MEMBER_USER__/$MEMBER_USER/" \
        -e "s/__GROUP_SLUG__/$GROUP_SLUG/" \
        "$WORK/incoming/bp-setup.php"
    chmod 644 "$WORK/incoming/bp-setup.php"
    group_id="$(wp_cli eval-file /standalone-input/bp-setup.php | tr -dc '0-9\n' | tail -n 1)"
    [[ "$group_id" =~ ^[0-9]+$ ]] || die "BuddyPress group setup did not return a group id."
    GROUP_ID="$group_id"
    wp_cli rewrite flush --hard >/dev/null
    log "BuddyPress group created (id $group_id, slug $GROUP_SLUG)"
    # Diagnostics for the group URLs: directory pages, the group home status
    # and the matching rewrite rules. A 404 here is a fixture (rewrite or
    # directory page) problem, not a product failure.
    log "BuddyPress directory pages: $(wp_cli eval 'echo json_encode( bp_get_option( "bp-pages" ) );' 2>/dev/null || true)"
    log "BuddyPress group home status: $(curl -s -o /dev/null -w '%{http_code}' "http://127.0.0.1:$PORT/groups/$GROUP_SLUG/" || true)"
    wp_cli rewrite list --fields=match,query 2>/dev/null | grep -i "groups" | head -n 5 | sed 's/^/[standalone] rewrite: /' || true
}

install_pandatask_plugin() {
    log "installing the release zip through WP-CLI"
    wp_cli plugin install /standalone-input/pandatask.zip --activate >/dev/null
    wp_cli plugin is-active pandatask >/dev/null || die "Pandatask is not active after install."
}

setup_buddypress() {
    local bp_order="$1"
    log "BuddyPress install order: $bp_order"
    case "$bp_order" in
        bp-group-pandatask)
            install_buddypress_plugin
            finish_buddypress_install
            activate_buddypress_components
            setup_buddypress_group
            install_pandatask_plugin
            ;;
        bp-pandatask-group)
            install_buddypress_plugin
            finish_buddypress_install
            activate_buddypress_components
            install_pandatask_plugin
            setup_buddypress_group
            ;;
        pandatask-bp-group)
            install_pandatask_plugin
            install_buddypress_plugin
            finish_buddypress_install
            activate_buddypress_components
            setup_buddypress_group
            ;;
        *)
            die "Unknown BuddyPress install order '$bp_order'."
            ;;
    esac
}

setup_pass() {
    local pass_mode="$1"
    local bp_order="${2:-}"
    local pass_label="$pass_mode"
    local page_id admin_id
    if [[ "$pass_mode" == "buddypress" && -n "$bp_order" ]]; then
        pass_label="buddypress:$bp_order"
    fi
    log "pass '$pass_label': starting a fresh WordPress from the Compose project"
    compose down -v --remove-orphans >/dev/null 2>&1 || true
    rm -rf -- "$WORK/protected"
    mkdir -p "$WORK/protected"
    chmod 777 "$WORK/protected"
    compose up -d
    wait_for_site

    wp_cli core install --url="http://127.0.0.1:$PORT" \
        --title="Pandatask standalone lane" \
        --admin_user="$ADMIN_USER" --admin_password="$ADMIN_PASSWORD" \
        --admin_email="standalone-admin@example.invalid" --skip-email >/dev/null
    wp_cli config set WP_DEBUG true --raw >/dev/null
    wp_cli config set WP_DEBUG_LOG true --raw >/dev/null
    wp_cli config set WP_DEBUG_DISPLAY false --raw >/dev/null
    wp_cli config set PANDATASK_PROTECTED_MEDIA_DIR /var/www/pandatask-protected >/dev/null
    wp_cli rewrite structure '/%postname%/' >/dev/null
    wp_cli rewrite flush --hard >/dev/null

    wp_cli user create "$MEMBER_USER" standalone-member@example.invalid \
        --role=editor --user_pass="$MEMBER_PASSWORD" >/dev/null
    wp_cli user update "$MEMBER_USER" --display_name="$MEMBER_NAME" >/dev/null
    MEMBER_SLUG="$(wp_cli user get "$MEMBER_USER" --field=user_nicename)"
    export PT_SA_MEMBER_SLUG="$MEMBER_SLUG"

    if [[ "$pass_mode" == "buddypress" ]]; then
        setup_buddypress "$bp_order"
    else
        install_pandatask_plugin
    fi

    # WP-CLI flush --hard cannot regenerate .htaccess here (it warns that it
    # needs special configuration), so install the standard WordPress rules
    # fixture: pretty permalinks and the BuddyPress group URLs need them.
    compose exec -T -u 0 cli cp /standalone-input/wp.htaccess /var/www/html/.htaccess
    compose exec -T -u 0 cli chown 33:33 /var/www/html/.htaccess

    if [[ "$pass_mode" == "buddypress" ]]; then
        # Registration diagnostic: the group Tasks route needs the Pandatask
        # group extension registered, the tasks meta on, and the admin in the
        # group. Log all four so a 404 names the missing link.
        admin_id="$(wp_cli user get "$ADMIN_USER" --field=ID)"
        cat > "$WORK/incoming/bp-diag.php" <<'PHP'
<?php
$bp = buddypress();
echo 'extensions=' . json_encode( array_keys( (array) ( $bp->groups->group_extensions ?? array() ) ) );
echo ' activeComponents=' . json_encode( array_keys( (array) bp_get_option( 'bp-active-components' ) ) );
echo ' bpGroupExt=' . ( class_exists( 'BP_Group_Extension' ) ? '1' : '0' );
echo ' ptExt=' . ( class_exists( 'Pandatask\Integration\BuddyPress\GroupTasksExtension' ) ? '1' : '0' );
echo ' groupsActive=' . ( bp_is_active( 'groups' ) ? '1' : '0' );
echo ' tasksMeta=' . groups_get_groupmeta( __GROUP_ID__, 'pandat69_tasks_enabled', true );
echo ' adminMember=' . ( groups_is_user_member( __ADMIN_ID__, __GROUP_ID__ ) ? '1' : '0' );
echo ' groupUrl=' . bp_get_group_url( groups_get_group( __GROUP_ID__ ) );
PHP
        sed -i \
            -e "s/__ADMIN_ID__/$admin_id/g" \
            -e "s/__GROUP_ID__/${GROUP_ID:-0}/g" \
            "$WORK/incoming/bp-diag.php"
        chmod 644 "$WORK/incoming/bp-diag.php"
        log "BuddyPress extension diagnostic: $(wp_cli eval-file /standalone-input/bp-diag.php 2>/dev/null || true)"
        log "BuddyPress group tasks status (logged out): $(curl -s -o /dev/null -w '%{http_code}' "http://127.0.0.1:$PORT/groups/$GROUP_SLUG/tasks/" || true)"
    fi

    page_id="$(wp_cli post create --post_type=page --post_status=publish \
        --post_title="Standalone board" --post_name=standalone-board \
        --post_content='[task_board board_name="standalone_team"]' --porcelain)"
    [[ "$page_id" =~ ^[0-9]+$ ]] || die "Could not create the board page in pass '$pass_label'."
    log "pass '$pass_label': site ready with admin $ADMIN_USER and member $MEMBER_USER"
}

run_smoke() {
    local pass_mode="$1"
    local bp_order="${2:-}"
    local pass_label="$pass_mode"
    local artifact_key="$pass_mode"
    if [[ "$pass_mode" == "buddypress" && -n "$bp_order" ]]; then
        pass_label="buddypress:$bp_order"
        artifact_key="buddypress-$bp_order"
    fi
    log "pass '$pass_label': running the Playwright smoke"
    PT_SA_BASE_URL="http://127.0.0.1:$PORT" \
    PT_SA_MODE="$pass_mode" \
    PT_SA_BP_ORDER="$bp_order" \
    PT_SA_ADMIN_USER="$ADMIN_USER" \
    PT_SA_ADMIN_PASSWORD="$ADMIN_PASSWORD" \
    PT_SA_MEMBER_USER="$MEMBER_USER" \
    PT_SA_MEMBER_PASSWORD="$MEMBER_PASSWORD" \
    PT_SA_MEMBER_NAME="$MEMBER_NAME" \
    PT_SA_RUN_ID="$RUN_ID" \
    PT_SA_ARTIFACT_DIR="$WORK/artifacts/$artifact_key" \
    PT_SA_BOARD_PATH="/standalone-board/" \
    PT_SA_GROUP_PATH="/groups/$GROUP_SLUG/tasks/" \
    PANDATASK_STANDALONE_SHOTS="${PANDATASK_STANDALONE_SHOTS:-}" \
        node "$EXPORT_DIR/scripts/standalone/smoke.mjs"
}

check_debug_log() {
    local pass_label="$1"
    local log_key="$2"
    local log_file="$WORK/artifacts/debug-$log_key.log"
    local pandatask_lines other_lines
    compose exec -T wordpress sh -c 'cat /var/www/html/wp-content/debug.log 2>/dev/null || true' > "$log_file" || true
    pandatask_lines="$(grep -E 'PHP (Notice|Warning|Deprecated|Fatal error|Parse error)' "$log_file" | grep -F 'wp-content/plugins/pandatask/' || true)"
    other_lines="$(grep -E 'PHP (Notice|Warning|Deprecated|Fatal error|Parse error)|WordPress database error' "$log_file" | grep -vF 'wp-content/plugins/pandatask/' || true)"
    if [[ -n "$other_lines" ]]; then
        log "pass '$pass_label': non-Pandatask debug.log lines (reported, not a failure):"
        printf '%s\n' "$other_lines" | sed 's/^/[standalone]   /'
    fi
    if [[ -n "$pandatask_lines" ]]; then
        printf '%s\n' "$pandatask_lines" >&2
        die "pass '$pass_label': debug.log has PHP messages from wp-content/plugins/pandatask/."
    fi
    log "pass '$pass_label': debug.log is clean for Pandatask"
}

run_uninstall_checks() {
    local tables_before tables_after options_after notifications_after activity_after hooks
    log "uninstall: deleting with data removal off (tables and options must stay)"
    tables_before="$(db_count "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE '%pandat69_%'")"
    assert_at_least "$tables_before" 1 "Expected Pandatask tables to exist before uninstall checks."
    wp_cli plugin deactivate pandatask >/dev/null
    # wp plugin delete only removes files; uninstall runs uninstall.php.
    wp_cli plugin uninstall pandatask >/dev/null
    tables_after="$(db_count "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE '%pandat69_%'")"
    assert_equal "$tables_after" "$tables_before" "Deleting with data removal off changed the Pandatask table count."
    wp_cli option get pandat69_db_version >/dev/null 2>&1 \
        || die "Deleting with data removal off removed the pandat69_db_version option."
    log "uninstall: data stayed (tables $tables_after, pandat69_db_version still present)"

    log "uninstall: installing again, then deleting with data removal on"
    wp_cli plugin install /standalone-input/pandatask.zip --activate >/dev/null
    wp_cli plugin is-active pandatask >/dev/null || die "Pandatask is not active after reinstall for the uninstall check."
    wp_cli option update pandatask_delete_data_on_uninstall 1 >/dev/null
    assert_equal "$(wp_cli option get pandatask_delete_data_on_uninstall)" "1" "Data-removal option was not saved."
    wp_cli plugin deactivate pandatask >/dev/null
    wp_cli plugin uninstall pandatask >/dev/null

    tables_after="$(db_count "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE '%pandat69_%'")"
    assert_equal "$tables_after" "0" "Pandatask tables remain after deleting with data removal on."
    options_after="$(db_count "SELECT COUNT(*) FROM wp_options WHERE option_name LIKE 'pandat69_%' OR option_name LIKE 'pandatask_%' OR option_name LIKE '_transient_pandat69_%' OR option_name LIKE '_transient_timeout_pandat69_%' OR option_name LIKE '_transient_pandatask_%' OR option_name LIKE '_transient_timeout_pandatask_%'")"
    assert_equal "$options_after" "0" "Pandatask options remain after deleting with data removal on."
    notifications_after="$(db_count "SELECT COUNT(*) FROM wp_bp_notifications WHERE component_name = 'pandatask'")"
    assert_equal "$notifications_after" "0" "Pandatask BuddyPress notifications remain after deleting with data removal on."
    activity_after="$(db_count "SELECT COUNT(*) FROM wp_bp_activity WHERE type IN ('pandatask_board_activity', 'pandatask_task')")"
    assert_equal "$activity_after" "0" "Pandatask BuddyPress activity rows remain after deleting with data removal on."
    hooks="$(wp_cli cron event list --fields=hook --format=csv 2>/dev/null | tail -n +2 || true)"
    if printf '%s\n' "$hooks" | grep -Eq 'pandat(69|ask)'; then
        printf '%s\n' "$hooks" >&2
        die "Pandatask cron events remain after deleting with data removal on."
    fi
    log "uninstall: no pandat69_ tables, no Pandatask options, no Pandatask cron events, no Pandatask BuddyPress rows"
}

setup_pass plain
run_smoke plain
check_debug_log plain plain

for bp_order in "${BP_ORDERS[@]}"; do
    setup_pass buddypress "$bp_order"
    run_smoke buddypress "$bp_order"
    check_debug_log "buddypress:$bp_order" "buddypress-$bp_order"
done
run_uninstall_checks

log "STANDALONE PASS in $((SECONDS - START_SECONDS))s (export $COMMIT, plain and BuddyPress $BP_VERSION passes: ${BP_ORDERS[*]}, uninstall checks)"
