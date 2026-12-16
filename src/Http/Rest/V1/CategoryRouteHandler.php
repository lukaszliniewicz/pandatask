<?php

namespace Pandatask\Http\Rest\V1;

use Exception;
use Pandatask\Application\Category\CategoryService;
use Pandatask\Http\Rest\V1\Support\RequestHelper;
use WP_Error;
use WP_REST_Response;

final class CategoryRouteHandler {

    private $category_service;

    public function __construct( $category_service = null ) {
        $this->category_service = $category_service ?: new CategoryService();
    }

    public function get_categories( $request ) {
        return new WP_REST_Response( array( 'categories' => $this->category_service->getCategories( $request['board_name'] ) ), 200 );
    }

    public function create_category( $request ) {
        $params = RequestHelper::bodyParams( $request );
        $name   = $this->sanitizeCategoryName( $params['name'] ?? '' );

        if ( is_wp_error( $name ) ) {
            return $name;
        }

        if ( $this->category_service->categoryNameExists( $request['board_name'], $name ) ) {
            return $this->duplicateCategoryError();
        }

        $id = $this->category_service->addCategory( $request['board_name'], $name );

        if ( ! $id ) {
            if ( $this->categoryNamePresentInList( $request['board_name'], $name ) ) {
                return $this->duplicateCategoryError();
            }

			return new WP_Error( 'rest_error', __( 'Failed', 'pandatask' ), array( 'status' => 500 ) );
        }

        if ( RequestHelper::isMinimalResponse( $request ) ) {
			return new WP_REST_Response(
				array(
					'message' => __( 'Category added', 'pandatask' ),
					'id'      => $id,
				),
				201
			);
        }

        return new WP_REST_Response( array( 'category' => array( 'id' => $id, 'name' => $name ) ), 201 );
    }

    public function rename_category( $request ) {
        $params = RequestHelper::bodyParams( $request );
        $name   = $this->sanitizeCategoryName( $params['name'] ?? '' );

        if ( is_wp_error( $name ) ) {
            return $name;
        }

        $category = $this->category_service->getCategory( (int) $request['id'], $request['board_name'] );

        if ( ! $category ) {
            return new WP_Error( 'rest_not_found', __( 'Category not found.', 'pandatask' ), array( 'status' => 404 ) );
        }

        if ( $this->category_service->categoryNameExists( $request['board_name'], $name, (int) $request['id'] ) ) {
            return $this->duplicateCategoryError();
        }

        if ( ! $this->category_service->renameCategory( (int) $request['id'], $request['board_name'], $name ) ) {
            if ( $this->categoryNamePresentInList( $request['board_name'], $name, (int) $request['id'] ) ) {
                return $this->duplicateCategoryError();
            }

			return new WP_Error( 'rest_error', __( 'Failed', 'pandatask' ), array( 'status' => 500 ) );
        }

        return new WP_REST_Response(
            array( 'category' => $this->category_service->getCategory( (int) $request['id'], $request['board_name'] ) ),
            200
        );
    }

    public function seed_default_categories( $request ) {
        $result = $this->category_service->seedSuggestedCategories( $request['board_name'] );

        if ( is_wp_error( $result ) ) {
            return $result;
        }

        return new WP_REST_Response( $result, 200 );
    }

    public function delete_category( $request ) {
        if ( $this->category_service->deleteCategory( $request['id'], $request['board_name'] ) ) {
			return new WP_REST_Response( array( 'message' => __( 'Deleted', 'pandatask' ) ), 200 );
        }

		return new WP_Error( 'rest_error', __( 'Failed', 'pandatask' ), array( 'status' => 500 ) );
    }

    public function create_category_from_batch( $board_name, $data ) {
        if ( ! $board_name ) {
            throw new Exception( '`board_name` is required for create actions.' );
        }

        $name = $this->sanitizeCategoryName( $data['name'] ?? '' );

        if ( is_wp_error( $name ) ) {
            return $name;
        }

        if ( $this->category_service->categoryNameExists( sanitize_key( $board_name ), $name ) ) {
            return $this->duplicateCategoryError();
        }

        $category_id = $this->category_service->addCategory( sanitize_key( $board_name ), $name );

        if ( ! $category_id ) {
            if ( $this->categoryNamePresentInList( sanitize_key( $board_name ), $name ) ) {
                return $this->duplicateCategoryError();
            }

			return new WP_Error( 'rest_error', __( 'Failed', 'pandatask' ), array( 'status' => 500 ) );
        }

        return array(
            'category' => array(
                'id'   => $category_id,
                'name' => $name,
            ),
        );
    }

    public function delete_category_from_batch( $board_name, $data ) {
        if ( ! isset( $data['id'] ) ) {
            throw new Exception( 'ID is required for delete actions.' );
        }

        if ( ! $board_name ) {
            throw new Exception( '`board_name` is required for delete_category.' );
        }

        if ( ! $this->category_service->deleteCategory( $data['id'], $board_name ) ) {
			return new WP_Error( 'rest_error', __( 'Failed', 'pandatask' ), array( 'status' => 500 ) );
        }

		return array( 'message' => __( 'Deleted', 'pandatask' ) );
    }

    private function sanitizeCategoryName( $name ) {
        $name = trim( sanitize_text_field( (string) $name ) );

        if ( '' === $name ) {
            return new WP_Error( 'rest_missing', __( 'Category name is required.', 'pandatask' ), array( 'status' => 400 ) );
        }

        $length = function_exists( 'mb_strlen' ) ? mb_strlen( $name ) : strlen( $name );

        if ( $length > 80 ) {
            return new WP_Error( 'rest_invalid_param', __( 'Category name must be 80 characters or fewer.', 'pandatask' ), array( 'status' => 400 ) );
        }

        return $name;
    }

    private function duplicateCategoryError() {
        return new WP_Error( 'rest_category_duplicate', __( 'A category with this name already exists on the board.', 'pandatask' ), array( 'status' => 409 ) );
    }

    private function categoryNamePresentInList( $board_name, $name, $exclude_category_id = 0 ) {
        foreach ( (array) $this->category_service->getCategories( $board_name ) as $category ) {
            if (
                (int) ( $category->id ?? 0 ) !== (int) $exclude_category_id
                && 0 === strcasecmp( (string) ( $category->name ?? '' ), (string) $name )
            ) {
                return true;
            }
        }

        return false;
    }
}
