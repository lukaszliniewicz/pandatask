<?php

namespace Pandatask\Application\Category;

use Pandatask\Application\Task\TaskCacheInvalidator;
use Pandatask\Infrastructure\Persistence\DatabaseContext;
use Pandatask\Infrastructure\Persistence\CategoryRepository;
use WP_Error;

final class CategoryService {

    public const SUGGESTED_CATEGORIES = array(
        'Administration',
        'Communications',
        'Events',
        'Governance',
        'Research',
        'Technology',
    );

    private $repository;

    private $cache_invalidator;

    public function __construct( $repository = null, $cache_invalidator = null ) {
        $this->repository = $repository ?: new CategoryRepository();
        $this->cache_invalidator = $cache_invalidator ?: new TaskCacheInvalidator();
    }

    public function getCategories( $board_name ) {
        $version       = DatabaseContext::getBoardCacheVersion( $board_name, 'categories' );
        $transient_key = "pandat69_categories_{$board_name}_{$version}";
        $cached        = get_transient( $transient_key );

        if ( false !== $cached ) {
			return array_map( array( $this, 'localize_category' ), (array) $cached );
        }

		$categories = (array) $this->repository->findForBoard( $board_name );
        set_transient( $transient_key, $categories, 12 * HOUR_IN_SECONDS );

		return array_map( array( $this, 'localize_category' ), $categories );
    }

	/**
	 * Canonical seeded category names mapped to their display labels.
	 *
	 * @return array<string,string>
	 */
	private static function default_category_names(): array {
		return array(
			'Administration' => __( 'Administration', 'pandatask' ),
			'Communications' => __( 'Communications', 'pandatask' ),
			'Events'         => __( 'Events', 'pandatask' ),
			'Governance'     => __( 'Governance', 'pandatask' ),
			'Research'       => __( 'Research', 'pandatask' ),
			'Technology'     => __( 'Technology', 'pandatask' ),
		);
	}

	/**
	 * Keep stored default categories canonical when the current locale's
	 * translated display label is submitted back unchanged.
	 *
	 * @param mixed $category_name Submitted category name.
	 * @return string Canonical or custom stored name.
	 */
	private static function canonical_category_name( $category_name ) {
		$name = (string) $category_name;
		if ( in_array( $name, self::SUGGESTED_CATEGORIES, true ) ) {
			return $name;
		}
		foreach ( self::default_category_names() as $canonical => $display ) {
			if ( $name === $display ) {
				return $canonical;
			}
		}
		return $name;
	}

	/**
	 * Translate a seeded default name at display time while the stored value
	 * is still the untranslated default. Custom names stay as stored.
	 *
	 * @param mixed $category Category row.
	 * @return mixed Category row with its display name.
	 */
	private function localize_category( $category ) {
		$is_object = is_object( $category );
		$name      = $is_object ? (string) ( $category->name ?? '' ) : (string) ( ( (array) $category )['name'] ?? '' );
		if ( '' === $name ) {
			return $category;
		}
		$display = self::default_category_names();
		if ( ! isset( $display[ $name ] ) ) {
			return $category;
		}
		if ( $is_object ) {
			$copy       = clone $category;
			$copy->name = $display[ $name ];
			return $copy;
		}
		$copy         = (array) $category;
		$copy['name'] = $display[ $name ];
		return $copy;
	}

    public function addCategory( $board_name, $category_name ) {
		$category_name = self::canonical_category_name( $category_name );
		$category_id   = $this->repository->create( $board_name, $category_name );

        if ( $category_id ) {
            DatabaseContext::invalidateBoardCache( $board_name, array( 'categories' ) );
        }

        return $category_id;
    }

    public function categoryNameExists( $board_name, $category_name, $exclude_category_id = 0 ) {
		$category_name = self::canonical_category_name( $category_name );
        return $this->repository->existsWithNameOnBoard( $board_name, $category_name, $exclude_category_id );
    }

    public function renameCategory( $category_id, $board_name, $category_name ) {
		$category_name = self::canonical_category_name( $category_name );
		$task_ids      = $this->taskIdsForCategory( $category_id, $board_name );
		$result        = $this->repository->updateName( $category_id, $board_name, $category_name );

        if ( $result ) {
            $this->invalidateMutation( $board_name, $task_ids );
        }

        return $result;
    }

    public function getCategory( $category_id, $board_name ) {
		$category = $this->repository->findByIdOnBoard( $category_id, $board_name );
		return null === $category ? null : $this->localize_category( $category );
    }

    public function seedSuggestedCategories( $board_name ) {
		$result  = $this->repository->seedSuggested( $board_name, self::SUGGESTED_CATEGORIES );
        $created = (int) ( $result['created_count'] ?? 0 );

        if ( $created > 0 ) {
            DatabaseContext::invalidateBoardCache( $board_name, array( 'categories' ) );
        }

        if ( ! empty( $result['failed_name'] ) ) {
            return new WP_Error(
                'rest_category_seed_failed',
                __( 'A suggested category could not be created. Please try again.', 'pandatask' ),
                array(
                    'status'        => 500,
                    'created_count' => $created,
                    'failed_name'   => $result['failed_name'],
                )
            );
        }

        return array(
            'categories'    => $this->getCategories( $board_name ),
            'created_count' => (int) $created,
        );
    }

    public function deleteCategory( $category_id, $board_name ) {
        $task_ids = $this->taskIdsForCategory( $category_id, $board_name );
        $result   = $this->repository->delete( $category_id, $board_name );

        if ( $result ) {
            $this->invalidateMutation( $board_name, $task_ids );
        }

        return $result;
    }

    public function isCategoryOnBoard( $category_id, $board_name ) {
        return $this->repository->existsOnBoard( $category_id, $board_name );
    }

    private function invalidateMutation( $board_name, array $task_ids = array() ) {
        $this->cache_invalidator->invalidateBoard( $board_name, array( 'categories', 'tasks', 'parent_tasks', 'reports' ) );

        foreach ( $task_ids as $task_id ) {
            DatabaseContext::invalidateTaskCache( (int) $task_id );
        }
    }

    private function taskIdsForCategory( $category_id, $board_name ) {
        return array_map( 'intval', (array) $this->repository->findTaskIdsForCategory( $category_id, $board_name ) );
    }
}
