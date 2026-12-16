<?php

namespace Pandatask\Infrastructure\Persistence;

/**
 * Persistence boundary for task private notes and their metadata-only audit.
 *
 * Audit rows deliberately contain audience flags only. Note bodies never cross
 * this repository's audit methods and therefore cannot enter ordinary history,
 * options, or transient response storage through this feature.
 */
final class TaskPrivateNoteRepository {

    public function findNoteByTaskId( $task_id ) {
        global $wpdb;

        $table = DatabaseContext::getDbPrefix() . 'task_private_notes';
        $note  = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT task_id, owner_user_id, content, share_with_assignees,
                        share_with_supervisors, version, created_at, updated_at
                 FROM {$table}
                 WHERE task_id = %d",
                (int) $task_id
            )
        );

        return $this->normalizeNote( $note );
    }

    public function insertNote( $task_id, $owner_user_id, $content, $share_with_assignees, $share_with_supervisors, $version, $created_at = null, $updated_at = null ) {
        global $wpdb;

        $table = DatabaseContext::getDbPrefix() . 'task_private_notes';
        $now   = gmdate( 'Y-m-d H:i:s' );

        return false !== $wpdb->insert(
            $table,
            array(
                'task_id'               => (int) $task_id,
                'owner_user_id'         => (int) $owner_user_id,
                'content'               => (string) $content,
                'share_with_assignees'  => $share_with_assignees ? 1 : 0,
                'share_with_supervisors' => $share_with_supervisors ? 1 : 0,
                'version'               => (int) $version,
                'created_at'            => $created_at ?: $now,
                'updated_at'            => $updated_at ?: $now,
            ),
            array( '%d', '%d', '%s', '%d', '%d', '%d', '%s', '%s' )
        );
    }

    public function updateNote( $task_id, $content, $share_with_assignees, $share_with_supervisors, $version, $updated_at = null ) {
        global $wpdb;

        $table = DatabaseContext::getDbPrefix() . 'task_private_notes';

        return false !== $wpdb->update(
            $table,
            array(
                'content'                => (string) $content,
                'share_with_assignees'   => $share_with_assignees ? 1 : 0,
                'share_with_supervisors' => $share_with_supervisors ? 1 : 0,
                'version'                => (int) $version,
                'updated_at'             => $updated_at ?: gmdate( 'Y-m-d H:i:s' ),
            ),
            array( 'task_id' => (int) $task_id ),
            array( '%s', '%d', '%d', '%d', '%s' ),
            array( '%d' )
        );
    }

    /**
     * Return metadata-only audit rows, newest first, with a hard upper bound.
     *
     * @return array<int,object>
     */
    public function findAuditByTaskId( $task_id, $limit = 50 ) {
        global $wpdb;

        $table = DatabaseContext::getDbPrefix() . 'task_private_note_audit';
        $limit = max( 1, min( 50, (int) $limit ) );
        $rows  = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT id, actor_id, version, event, content_changed,
                        old_share_with_assignees, new_share_with_assignees,
                        old_share_with_supervisors, new_share_with_supervisors,
                        changed_at
                 FROM {$table}
                 WHERE task_id = %d
                 ORDER BY id DESC
                 LIMIT %d",
                (int) $task_id,
                $limit
            )
        );

        foreach ( $rows as $row ) {
            $row->id                         = (int) $row->id;
            $row->actor_id                    = (int) $row->actor_id;
            $row->version                     = (int) $row->version;
            $row->content_changed             = (bool) $row->content_changed;
            $row->old_share_with_assignees    = (bool) $row->old_share_with_assignees;
            $row->new_share_with_assignees    = (bool) $row->new_share_with_assignees;
            $row->old_share_with_supervisors  = (bool) $row->old_share_with_supervisors;
            $row->new_share_with_supervisors  = (bool) $row->new_share_with_supervisors;
        }

        return (array) $rows;
    }

    public function insertAudit( $task_id, $actor_id, $version, $event, $content_changed, $old_share_with_assignees, $new_share_with_assignees, $old_share_with_supervisors, $new_share_with_supervisors, $changed_at = null ) {
        global $wpdb;

        $table = DatabaseContext::getDbPrefix() . 'task_private_note_audit';

        return false !== $wpdb->insert(
            $table,
            array(
                'task_id'                   => (int) $task_id,
                'actor_id'                  => (int) $actor_id,
                'version'                   => (int) $version,
                'event'                     => sanitize_key( $event ),
                'content_changed'           => $content_changed ? 1 : 0,
                'old_share_with_assignees'  => $old_share_with_assignees ? 1 : 0,
                'new_share_with_assignees'  => $new_share_with_assignees ? 1 : 0,
                'old_share_with_supervisors' => $old_share_with_supervisors ? 1 : 0,
                'new_share_with_supervisors' => $new_share_with_supervisors ? 1 : 0,
                'changed_at'                => $changed_at ?: gmdate( 'Y-m-d H:i:s' ),
            ),
            array( '%d', '%d', '%d', '%s', '%d', '%d', '%d', '%d', '%d', '%s' )
        );
    }

    public function deleteNoteAndAudit( $task_id ) {
        global $wpdb;

        $note_table  = DatabaseContext::getDbPrefix() . 'task_private_notes';
        $audit_table = DatabaseContext::getDbPrefix() . 'task_private_note_audit';
        $task_id     = (int) $task_id;

        if ( false === $wpdb->delete( $audit_table, array( 'task_id' => $task_id ), array( '%d' ) ) ) {
            return false;
        }

        return false !== $wpdb->delete( $note_table, array( 'task_id' => $task_id ), array( '%d' ) );
    }

    private function normalizeNote( $note ) {
        if ( ! $note ) {
            return null;
        }

        $note->task_id                  = (int) $note->task_id;
        $note->owner_user_id            = (int) $note->owner_user_id;
        $note->share_with_assignees     = (bool) $note->share_with_assignees;
        $note->share_with_supervisors   = (bool) $note->share_with_supervisors;
        $note->version                  = (int) $note->version;

        return $note;
    }
}
