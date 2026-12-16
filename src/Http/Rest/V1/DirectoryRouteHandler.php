<?php

namespace Pandatask\Http\Rest\V1;

use Pandatask\Application\Board\BoardService;
use Pandatask\Application\User\UserDirectoryService;
use WP_Error;
use WP_REST_Response;

final class DirectoryRouteHandler {

    private $board_service;

    private $user_directory_service;

    public function __construct( $board_service = null, $user_directory_service = null ) {
        $this->board_service          = $board_service ?: new BoardService();
        $this->user_directory_service = $user_directory_service ?: new UserDirectoryService();
    }

	public function get_user_writable_boards( $request ) {
		$options = array();
		$search  = sanitize_text_field( $request['search'] ?? '' );
		if ( '' !== $search ) {
			$options['search'] = $search;
		}
		$limit = isset( $request['limit'] ) ? absint( $request['limit'] ) : 0;
		if ( $limit > 0 ) {
			$options['limit'] = $limit;
		}
		$scope = sanitize_key( $request['scope'] ?? 'mine' );
		if ( '' !== $scope ) {
			$options['scope'] = $scope;
		}

		$boards = $this->board_service->getUserWritableBoards( get_current_user_id(), $options );

		return is_wp_error( $boards ) ? $boards : new WP_REST_Response( array( 'boards' => $boards ), 200 );
	}

    public function get_meta( $request ) {
        $timezone = wp_timezone();

        return new WP_REST_Response(
            array(
                'plugin_version'   => defined( 'PANDAT69_VERSION' ) ? PANDAT69_VERSION : '',
                'today'            => wp_date( 'Y-m-d' ),
                'now'              => wp_date( DATE_ATOM ),
                'timezone'         => $timezone->getName(),
				'start_of_week'    => (int) get_option( 'start_of_week', 1 ),
                'is_administrator' => current_user_can( 'manage_options' ),
                'capabilities'     => array(
					'idempotency'          => true,
					'task_pagination'      => true,
					'notes'                => true,
					'note_versions'        => true,
					'note_capture_durable' => true,
                ),
                'limits'           => array(
					'task_page_size_max'          => 500,
					'idempotency_ttl_seconds'     => DAY_IN_SECONDS,
					'note_page_size_max'          => 100,
					'note_content_characters_max' => 200000,
                ),
            ),
            200
        );
    }

    public function get_boards( $request ) {
        $search = $request['search'];
        $boards = $this->board_service->getAllBoardNames();

        if ( $search ) {
            $boards = array_filter(
                $boards,
                static function ( $board ) use ( $search ) {
                    return false !== stripos( $board->name, $search );
                }
            );
            $boards = array_values( $boards );
        }

        return new WP_REST_Response( $boards, 200 );
    }

    public function get_users( $request ) {
        $search     = $request['search'] ?? '';
        $board_name = $request['board_name'] ?? '';
        $include    = array_slice( array_values( array_unique( array_filter( array_map( 'absint', (array) ( $request['include'] ?? array() ) ) ) ) ), 0, 50 );

        $users = $this->user_directory_service->getUsersForBoard( $board_name, $search, $include );

        return new WP_REST_Response( array( 'users' => $users ), 200 );
    }
}
