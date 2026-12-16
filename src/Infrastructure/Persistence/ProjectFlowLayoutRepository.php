<?php

namespace Pandatask\Infrastructure\Persistence;

use RuntimeException;

/**
 * Persistence for the single presentation document associated with a project.
 */
final class ProjectFlowLayoutRepository {

    public function lockProject( $project_id ) {
        global $wpdb;

        $projects_table = DatabaseContext::getDbPrefix() . 'projects';
        $project = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT id, board_name
                 FROM {$projects_table}
                 WHERE id = %d
                 FOR UPDATE",
                (int) $project_id
            )
        );
        $this->throwOnDatabaseError();

        return $project;
    }

    public function findLayout( $project_id ) {
        global $wpdb;

        $layouts_table = DatabaseContext::getDbPrefix() . 'project_flow_layouts';
        $layout = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT project_id, revision, layout_json, updated_by, updated_at
                 FROM {$layouts_table}
                 WHERE project_id = %d",
                (int) $project_id
            )
        );
        $this->throwOnDatabaseError();

        return $layout;
    }

    public function insertLayout( $project_id, $revision, $layout_json, $updated_by, $updated_at ) {
        global $wpdb;

        $result = $wpdb->insert(
            DatabaseContext::getDbPrefix() . 'project_flow_layouts',
            array(
                'project_id' => (int) $project_id,
                'revision'   => (int) $revision,
                'layout_json' => (string) $layout_json,
                'updated_by' => (int) $updated_by,
                'updated_at' => (string) $updated_at,
            ),
            array( '%d', '%d', '%s', '%d', '%s' )
        );
        $this->throwOnDatabaseError();

        if ( false === $result ) {
            throw new RuntimeException( 'Project flow layout insert failed.' );
        }

        return 1 === (int) $result;
    }

    public function updateLayout( $project_id, $expected_revision, $revision, $layout_json, $updated_by, $updated_at ) {
        global $wpdb;

        $layouts_table = DatabaseContext::getDbPrefix() . 'project_flow_layouts';
        $result = $wpdb->query(
            $wpdb->prepare(
                "UPDATE {$layouts_table}
                 SET revision = %d,
                     layout_json = %s,
                     updated_by = %d,
                     updated_at = %s
                 WHERE project_id = %d
                   AND revision = %d",
                (int) $revision,
                (string) $layout_json,
                (int) $updated_by,
                (string) $updated_at,
                (int) $project_id,
                (int) $expected_revision
            )
        );

        if ( false === $result ) {
            $this->throwOnDatabaseError();
            throw new RuntimeException( 'Project flow layout update failed.' );
        }
        $this->throwOnDatabaseError();

        return (int) $result;
    }

    public function deleteLayout( $project_id ) {
        global $wpdb;

        $result = $wpdb->delete(
            DatabaseContext::getDbPrefix() . 'project_flow_layouts',
            array( 'project_id' => (int) $project_id ),
            array( '%d' )
        );
        $this->throwOnDatabaseError();

        if ( false === $result ) {
            throw new RuntimeException( 'Project flow layout delete failed.' );
        }

        return $result;
    }

    private function throwOnDatabaseError() {
        global $wpdb;

        if ( ! empty( $wpdb->last_error ) ) {
            throw new RuntimeException( 'Project flow layout database operation failed.' );
        }
    }
}
