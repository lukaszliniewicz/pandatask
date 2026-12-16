<?php
/**
 * Focused category-management behavior harness.
 *
 * Run with: php tests/category-management.php
 */

if ( ! class_exists( 'WP_Error' ) ) {
    class WP_Error {
        private $code;
        private $message;
        private $data;

        public function __construct( $code, $message = '', $data = array() ) {
            $this->code    = $code;
            $this->message = $message;
            $this->data    = $data;
        }

        public function get_error_code() { return $this->code; }
        public function get_error_message() { return $this->message; }
        public function get_error_data() { return $this->data; }
    }
}

if ( ! function_exists( 'is_wp_error' ) ) {
    function is_wp_error( $value ) { return $value instanceof WP_Error; }
}

if ( ! class_exists( 'WP_REST_Response' ) ) {
    class WP_REST_Response {
        private $data;
        private $status;

        public function __construct( $data = null, $status = 200 ) {
            $this->data   = $data;
            $this->status = $status;
        }

        public function get_data() { return $this->data; }
        public function get_status() { return $this->status; }
    }
}

$GLOBALS['category_management_translations'] = array();
if ( ! function_exists( '__' ) ) {
    function __( $text, $domain = null ) { unset( $domain ); return $GLOBALS['category_management_translations'][ $text ] ?? $text; }
}

if ( ! function_exists( 'sanitize_text_field' ) ) {
    function sanitize_text_field( $value ) { return trim( strip_tags( (string) $value ) ); }
}

if ( ! function_exists( 'sanitize_key' ) ) {
    function sanitize_key( $value ) { return strtolower( preg_replace( '/[^a-z0-9_-]/', '', (string) $value ) ); }
}

if ( ! function_exists( 'get_transient' ) ) {
    function get_transient( $key ) {
        return array_key_exists( $key, $GLOBALS['category_management_transients'] )
            ? $GLOBALS['category_management_transients'][ $key ]
            : false;
    }
}

if ( ! function_exists( 'set_transient' ) ) {
    function set_transient( $key, $value, $expiration ) {
        unset( $expiration );
        $GLOBALS['category_management_transients'][ $key ] = $value;
        return true;
    }
}

if ( ! function_exists( 'delete_transient' ) ) {
    function delete_transient( $key ) {
        unset( $GLOBALS['category_management_transients'][ $key ] );
        return true;
    }
}

if ( ! defined( 'YEAR_IN_SECONDS' ) ) {
    define( 'YEAR_IN_SECONDS', 31536000 );
}

if ( ! defined( 'HOUR_IN_SECONDS' ) ) {
    define( 'HOUR_IN_SECONDS', 3600 );
}

final class CategoryManagementTestRequest implements ArrayAccess {
    private $params;
    private $body;

    public function __construct( array $params, array $body = array() ) {
        $this->params = $params;
        $this->body   = $body;
    }

    public function get_json_params() { return $this->body; }
    public function get_body_params() { return $this->body; }
    public function offsetExists( $offset ) { return array_key_exists( $offset, $this->params ); }
    public function offsetGet( $offset ) { return $this->params[ $offset ] ?? null; }
    public function offsetSet( $offset, $value ) { $this->params[ $offset ] = $value; }
    public function offsetUnset( $offset ) { unset( $this->params[ $offset ] ); }
}

final class CategoryManagementTestRepository {
    public $categories = array();
    public $tasks      = array();
    public $failed_create_name = null;
    private $next_id   = 1;

    public function findForBoard( $board_name ) {
        $rows = array_values(
            array_filter(
                $this->categories,
                static function ( $category ) use ( $board_name ) {
                    return $category->board_name === sanitize_key( $board_name );
                }
            )
        );

        usort(
            $rows,
            static function ( $left, $right ) {
                return strcasecmp( $left->name, $right->name );
            }
        );

        return $rows;
    }

    public function findByIdOnBoard( $category_id, $board_name ) {
        foreach ( $this->categories as $category ) {
            if ( (int) $category->id === (int) $category_id && $category->board_name === sanitize_key( $board_name ) ) {
                return clone $category;
            }
        }

        return null;
    }

    public function existsWithNameOnBoard( $board_name, $category_name, $exclude_category_id = 0 ) {
        $board_name = sanitize_key( $board_name );
        $name       = strtolower( trim( (string) $category_name ) );

        foreach ( $this->categories as $category ) {
            if (
                $category->board_name === $board_name
                && (int) $category->id !== (int) $exclude_category_id
                && strtolower( $category->name ) === $name
            ) {
                return true;
            }
        }

        return false;
    }

    public function create( $board_name, $category_name ) {
        $board_name = sanitize_key( $board_name );
        $name       = trim( sanitize_text_field( $category_name ) );

        if (
            '' === $name
            || strlen( $name ) > 80
            || $this->existsWithNameOnBoard( $board_name, $name )
            || $name === $this->failed_create_name
        ) {
            return false;
        }

        $category             = (object) array(
            'id'         => $this->next_id++,
            'name'       => $name,
            'board_name' => $board_name,
        );
        $this->categories[]   = $category;

        return $category->id;
    }

    public function updateName( $category_id, $board_name, $category_name ) {
        foreach ( $this->categories as $category ) {
            if ( (int) $category->id !== (int) $category_id || $category->board_name !== sanitize_key( $board_name ) ) {
                continue;
            }

            if ( $this->existsWithNameOnBoard( $board_name, $category_name, $category_id ) ) {
                return false;
            }

            $category->name = trim( sanitize_text_field( $category_name ) );

            return true;
        }

        return false;
    }

    public function seedSuggested( $board_name, array $names ) {
        $created = 0;

        foreach ( $names as $name ) {
            if ( $this->existsWithNameOnBoard( $board_name, $name ) ) {
                continue;
            }

            if ( $this->create( $board_name, $name ) ) {
                $created++;
                continue;
            }

            if ( ! $this->existsWithNameOnBoard( $board_name, $name ) ) {
                return array(
                    'created_count' => $created,
                    'failed_name'   => $name,
                );
            }
        }

        return array(
            'created_count' => $created,
            'failed_name'   => null,
        );
    }

    public function findTaskIdsForCategory( $category_id, $board_name ) {
        $ids = array();

        foreach ( $this->tasks as $task ) {
            if ( (int) $task->category_id === (int) $category_id && $task->board_name === sanitize_key( $board_name ) ) {
                $ids[] = (int) $task->id;
            }
        }

        return $ids;
    }

    public function delete( $category_id, $board_name ) {
        $deleted = false;

        foreach ( $this->categories as $index => $category ) {
            if ( (int) $category->id !== (int) $category_id || $category->board_name !== sanitize_key( $board_name ) ) {
                continue;
            }

            unset( $this->categories[ $index ] );
            $deleted = true;
        }

        if ( $deleted ) {
            foreach ( $this->tasks as $task ) {
                if ( (int) $task->category_id === (int) $category_id && $task->board_name === sanitize_key( $board_name ) ) {
                    $task->category_id = null;
                }
            }
            $this->categories = array_values( $this->categories );
        }

        return $deleted;
    }

    public function existsOnBoard( $category_id, $board_name ) {
        return null !== $this->findByIdOnBoard( $category_id, $board_name );
    }
}

final class CategoryManagementTestCacheInvalidator {
    public $calls = array();

    public function invalidateBoard( $board_name, array $types ) {
        $this->calls[] = array( 'board_name' => $board_name, 'types' => $types );
    }
}

require_once dirname( __DIR__ ) . '/src/Infrastructure/Persistence/DatabaseContext.php';
require_once dirname( __DIR__ ) . '/src/Application/Category/CategoryService.php';
require_once dirname( __DIR__ ) . '/src/Http/Rest/V1/Support/RequestHelper.php';
require_once dirname( __DIR__ ) . '/src/Http/Rest/V1/CategoryRouteHandler.php';

$GLOBALS['category_management_transients'] = array();
$repository                               = new CategoryManagementTestRepository();
$cache                                     = new CategoryManagementTestCacheInvalidator();
$service                                   = new \Pandatask\Application\Category\CategoryService( $repository, $cache );
$handler                                   = new \Pandatask\Http\Rest\V1\CategoryRouteHandler( $service );
$failures                                  = array();

$assert = static function ( $condition, $message ) use ( &$failures ) {
    if ( ! $condition ) {
        $failures[] = $message;
    }
};
$assert_error = static function ( $value, $code, $status, $message ) use ( &$failures ) {
    if ( ! is_wp_error( $value ) || $code !== $value->get_error_code() || $status !== (int) ( $value->get_error_data()['status'] ?? 0 ) ) {
        $failures[] = $message;
    }
};
$response_data = static function ( $response ) {
    return $response instanceof WP_REST_Response ? $response->get_data() : null;
};

$first = $handler->create_category( new CategoryManagementTestRequest( array( 'board_name' => 'board-a', 'response_format' => 'full' ), array( 'name' => '  Custom  ' ) ) );
$assert( 201 === $first->get_status() && 'Custom' === $response_data( $first )['category']['name'], 'Create should trim and return the existing response shape.' );
$duplicate = $handler->create_category( new CategoryManagementTestRequest( array( 'board_name' => 'board-a', 'response_format' => 'full' ), array( 'name' => 'custom' ) ) );
$assert_error( $duplicate, 'rest_category_duplicate', 409, 'Create duplicates should return 409 case-insensitively.' );
$too_long = $handler->create_category( new CategoryManagementTestRequest( array( 'board_name' => 'board-a', 'response_format' => 'full' ), array( 'name' => str_repeat( 'x', 81 ) ) ) );
$assert_error( $too_long, 'rest_invalid_param', 400, 'Create should reject names longer than 80 characters.' );

$board_b = $handler->create_category( new CategoryManagementTestRequest( array( 'board_name' => 'board-b', 'response_format' => 'full' ), array( 'name' => 'Research' ) ) );
$board_b_id = (int) $response_data( $board_b )['category']['id'];
$board_a_research = $handler->create_category( new CategoryManagementTestRequest( array( 'board_name' => 'board-a', 'response_format' => 'full' ), array( 'name' => 'Research' ) ) );
$board_a_id = (int) $response_data( $board_a_research )['category']['id'];
$renamed = $handler->rename_category( new CategoryManagementTestRequest( array( 'id' => $board_a_id, 'board_name' => 'board-a' ), array( 'name' => 'Renamed' ) ) );
$renamed_data = $response_data( $renamed );
$assert( 200 === $renamed->get_status() && $board_a_id === (int) $renamed_data['category']->id && 'Renamed' === $renamed_data['category']->name && 'board-a' === $renamed_data['category']->board_name, 'Rename should preserve identity and return the board-scoped category.' );
$assert( 'Research' === $repository->findByIdOnBoard( $board_b_id, 'board-b' )->name, 'Rename must not affect the same category name on another board.' );
$rename_duplicate = $handler->rename_category( new CategoryManagementTestRequest( array( 'id' => $board_a_id, 'board_name' => 'board-a' ), array( 'name' => 'custom' ) ) );
$assert_error( $rename_duplicate, 'rest_category_duplicate', 409, 'Rename duplicates should return 409 on the same board.' );
$cross_board_rename = $handler->rename_category( new CategoryManagementTestRequest( array( 'id' => $board_a_id, 'board_name' => 'board-a' ), array( 'name' => 'Research' ) ) );
$assert( 200 === $cross_board_rename->get_status(), 'A name used on another board should remain available.' );
$wrong_board = $handler->rename_category( new CategoryManagementTestRequest( array( 'id' => $board_a_id, 'board_name' => 'board-b' ), array( 'name' => 'Wrong board' ) ) );
$assert_error( $wrong_board, 'rest_not_found', 404, 'Rename must require the category to belong to the requested board.' );

$existing_default = $handler->create_category( new CategoryManagementTestRequest( array( 'board_name' => 'seed-board', 'response_format' => 'full' ), array( 'name' => 'administration' ) ) );
$custom = $handler->create_category( new CategoryManagementTestRequest( array( 'board_name' => 'seed-board', 'response_format' => 'full' ), array( 'name' => 'Custom label' ) ) );
$seeded = $handler->seed_default_categories( new CategoryManagementTestRequest( array( 'board_name' => 'seed-board' ) ) );
$seeded_data = $response_data( $seeded );
$assert( 5 === $seeded_data['created_count'] && 7 === count( $seeded_data['categories'] ), 'Seeding should add only missing suggested labels and preserve custom labels.' );
$seeded_again = $response_data( $handler->seed_default_categories( new CategoryManagementTestRequest( array( 'board_name' => 'seed-board' ) ) ) );
$assert( 0 === $seeded_again['created_count'] && 7 === count( $seeded_again['categories'] ), 'Repeated seeding should be idempotent.' );

$GLOBALS['category_management_translations'] = array(
    'Administration' => 'Verwaltung',
    'Communications' => 'Kommunikation',
    'Events'         => 'Veranstaltungen',
    'Governance'     => 'Leitung',
    'Research'       => 'Forschung',
    'Technology'     => 'Technik',
);
$localized_seed = $response_data( $handler->seed_default_categories( new CategoryManagementTestRequest( array( 'board_name' => 'locale-seed-board' ) ) ) );
$stored_locale_names = array_map( static function ( $category ) { return $category->name; }, $repository->findForBoard( 'locale-seed-board' ) );
$displayed_locale_names = array_map( static function ( $category ) { return $category->name; }, $localized_seed['categories'] );
$cached_locale_names = array_map( static function ( $category ) { return $category->name; }, $service->getCategories( 'locale-seed-board' ) );
$assert( 6 === $localized_seed['created_count'] && array( 'Administration', 'Communications', 'Events', 'Governance', 'Research', 'Technology' ) === array_values( array_intersect( $stored_locale_names, array( 'Administration', 'Communications', 'Events', 'Governance', 'Research', 'Technology' ) ) ), 'Seeded categories store canonical default labels.' );
$assert( in_array( 'Verwaltung', $displayed_locale_names, true ) && in_array( 'Verwaltung', $cached_locale_names, true ), 'Seeded category defaults translate at display time, including cached reads.' );
$locale_admin = current( array_filter( $repository->findForBoard( 'locale-seed-board' ), static function ( $category ) { return 'Administration' === $category->name; } ) );
$locale_rename = $response_data( $handler->rename_category( new CategoryManagementTestRequest( array( 'id' => $locale_admin->id, 'board_name' => 'locale-seed-board' ), array( 'name' => 'Verwaltung' ) ) ) );
$assert( 'Verwaltung' === $locale_rename['category']->name && 'Administration' === $repository->findByIdOnBoard( $locale_admin->id, 'locale-seed-board' )->name, 'Saving a translated default category name keeps the canonical stored value.' );
$locale_duplicate = $handler->create_category( new CategoryManagementTestRequest( array( 'board_name' => 'locale-seed-board', 'response_format' => 'full' ), array( 'name' => 'Verwaltung' ) ) );
$assert_error( $locale_duplicate, 'rest_category_duplicate', 409, 'Creating a category with the translated default label detects the canonical default.' );
$GLOBALS['category_management_translations'] = array();

$deleted_default = $repository->findForBoard( 'seed-board' );
$deleted_default = current( array_filter( $deleted_default, static function ( $category ) { return 'Events' === $category->name; } ) );
$assert( true === $repository->delete( $deleted_default->id, 'seed-board' ), 'The test fixture should delete a default category.' );
$restored = $response_data( $handler->seed_default_categories( new CategoryManagementTestRequest( array( 'board_name' => 'seed-board' ) ) ) );
$assert( 1 === $restored['created_count'], 'Explicit seeding should restore a deleted suggested label.' );

$repository->failed_create_name = 'Events';
$seed_failure = $handler->seed_default_categories( new CategoryManagementTestRequest( array( 'board_name' => 'failure-board' ) ) );
$assert_error( $seed_failure, 'rest_category_seed_failed', 500, 'A failed suggested-category insert should surface a database error.' );
$assert( 2 === get_transient( 'pandat69_v_categories_failure-board' ), 'A partial seed failure should invalidate the board category cache.' );
$failure_names = array_map( static function ( $category ) { return $category->name; }, $repository->findForBoard( 'failure-board' ) );
$assert( in_array( 'Administration', $failure_names, true ) && in_array( 'Communications', $failure_names, true ) && ! in_array( 'Events', $failure_names, true ), 'A seed failure should preserve earlier inserts and leave the failed name absent.' );
$repository->failed_create_name = null;
$seed_retry = $response_data( $handler->seed_default_categories( new CategoryManagementTestRequest( array( 'board_name' => 'failure-board' ) ) ) );
$assert( 4 === $seed_retry['created_count'] && 6 === count( $seed_retry['categories'] ), 'A later seed retry should add only the missing suggested categories.' );

$task_category = $repository->findByIdOnBoard( (int) $response_data( $custom )['category']['id'], 'seed-board' );
$repository->tasks[] = (object) array( 'id' => 501, 'board_name' => 'seed-board', 'category_id' => (int) $task_category->id );
$assert( true === $service->deleteCategory( $task_category->id, 'seed-board' ), 'Deleting a category should succeed.' );
$assert( null === $repository->tasks[0]->category_id, 'Deleting a category should preserve tasks while clearing their category link.' );
$assert( null === $repository->findByIdOnBoard( $task_category->id, 'seed-board' ), 'Deleting a category should remove only that board category.' );

if ( ! empty( $failures ) ) {
    fwrite( STDERR, implode( PHP_EOL, $failures ) . PHP_EOL );
    exit( 1 );
}

echo "PASS category validation, rename identity/isolation, idempotent defaults, and deletion behavior\n";
