<?php
/**
 * I-25: BuddyPress group extension registration contract.
 *
 * BuddyPress 14.5.7 instantiates registered group extensions from
 * bp_init_group_extensions() on bp_init priority 11, and BP_Group_Extension
 * registers the read screen for every extension in its constructor. Pandatask
 * must therefore register its three extensions on bp_init before that priority,
 * only when the Groups component is active. This test exercises the bootstrap
 * with stubs because it runs without BuddyPress loaded.
 *
 * Run with: php tests/buddypress-extension-registration.php
 */

namespace {
    if ( ! defined( 'ABSPATH' ) ) {
        define( 'ABSPATH', dirname( __DIR__ ) . '/' );
    }

    $GLOBALS['bp_test_actions'] = array();
    $GLOBALS['bp_test_registered_extensions'] = array();
    $GLOBALS['bp_test_groups_active'] = true;

    class BP_Group_Extension {
        public $slug = '';
        public $init_args = array();

        public function init( $args = array() ) {
            $this->init_args = (array) $args;
            $this->slug = isset( $this->init_args['slug'] ) ? $this->init_args['slug'] : '';
        }
    }

    function buddypress() {
        return new \stdClass();
    }

    function add_action( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
        $GLOBALS['bp_test_actions'][] = array(
            'hook'          => $hook,
            'callback'      => $callback,
            'priority'      => (int) $priority,
            'accepted_args' => (int) $accepted_args,
        );
        return true;
    }

    function bp_is_active( $component ) {
        return 'groups' === $component && $GLOBALS['bp_test_groups_active'];
    }

    function bp_register_group_extension( $group_extension_class = '' ) {
        $GLOBALS['bp_test_registered_extensions'][] = $group_extension_class;
        return true;
    }

    function __( $text, $domain = null ) {
        unset( $domain );
        return $text;
    }

    require_once dirname( __DIR__ ) . '/src/autoload.php';
    require_once dirname( __DIR__ ) . '/src/Integration/BuddyPress/BuddyPressBootstrap.php';

    $failures = array();
    $assert = static function ( $condition, $message ) use ( &$failures ) {
        if ( ! $condition ) {
            $failures[] = $message;
        }
    };

    $bootstrap = \Pandatask\Integration\BuddyPress\BuddyPressBootstrap::get_instance();
    $bp_init_hooks = array_values(
        array_filter(
            $GLOBALS['bp_test_actions'],
            static function ( $action ) use ( $bootstrap ) {
                return 'bp_init' === $action['hook']
                    && is_array( $action['callback'] )
                    && $action['callback'][0] === $bootstrap
                    && 'register_group_extension' === $action['callback'][1];
            }
        )
    );
    $assert( 1 === count( $bp_init_hooks ), 'Bootstrap must hook register_group_extension on bp_init once.' );
    if ( 1 === count( $bp_init_hooks ) ) {
        // BuddyPress 14.5.7 hooks bp_init_group_extensions on bp_init at 11.
        $assert(
            $bp_init_hooks[0]['priority'] < 11,
            'Bootstrap must register extensions before BuddyPress instantiates them on bp_init priority 11.'
        );
    }

    $bootstrap->register_group_extension();
    $expected = array(
        \Pandatask\Integration\BuddyPress\GroupTasksExtension::class,
        \Pandatask\Integration\BuddyPress\GroupWorkLogsExtension::class,
        \Pandatask\Integration\BuddyPress\GroupBugTrackerExtension::class,
    );
    $assert(
        $expected === $GLOBALS['bp_test_registered_extensions'],
        'All three group extensions must be registered when the Groups component is active.'
    );

    $GLOBALS['bp_test_registered_extensions'] = array();
    $GLOBALS['bp_test_groups_active'] = false;
    $bootstrap->register_group_extension();
    $assert(
        array() === $GLOBALS['bp_test_registered_extensions'],
        'No group extension may be registered when the Groups component is inactive.'
    );

    $slugs = array();
    foreach ( $expected as $class_name ) {
        $extension = new $class_name();
        $slugs[ $class_name ] = $extension->slug;
        $assert(
            $extension instanceof \BP_Group_Extension,
            $class_name . ' must extend BP_Group_Extension.'
        );
    }
    $assert( 'tasks' === $slugs[ $expected[0] ], 'GroupTasksExtension must use the tasks slug.' );
    $assert( 'work-logs' === $slugs[ $expected[1] ], 'GroupWorkLogsExtension must use the work-logs slug.' );
    $assert( 'bug-tracker' === $slugs[ $expected[2] ], 'GroupBugTrackerExtension must use the bug-tracker slug.' );

    if ( ! empty( $failures ) ) {
        fwrite( STDERR, implode( PHP_EOL, $failures ) . PHP_EOL );
        exit( 1 );
    }

    echo "BuddyPress extension registration tests passed.\n";
}
