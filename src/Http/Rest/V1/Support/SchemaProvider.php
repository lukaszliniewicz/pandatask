<?php

namespace Pandatask\Http\Rest\V1\Support;

final class SchemaProvider {

    public function get_task_schema( $is_update = false ) {
        $schema = array(
            'id'                  => array( 'description' => __( 'Unique identifier for the task.', 'pandatask' ), 'type' => 'integer', 'context' => array( 'view', 'edit', 'embed' ), 'readonly' => true ),
            'name'                => array( 'description' => __( 'The name of the task.', 'pandatask' ), 'type' => 'string', 'required' => ! $is_update, 'maxLength' => 255, 'sanitize_callback' => 'sanitize_text_field' ),
			'estimated_effort_seconds'  => array(
				'description' => __( 'Expected effort in seconds.', 'pandatask' ),
				'type'        => array( 'integer', 'null' ),
				'minimum'     => 0,
			),
            'description'         => array( 'description' => __( 'The description of the task.', 'pandatask' ), 'type' => 'string', 'maxLength' => 10000, 'sanitize_callback' => 'wp_kses_post' ),
            'status'              => array( 'description' => __( 'The board status of the task.', 'pandatask' ), 'type' => 'string', 'minLength' => 1, 'maxLength' => 20, 'pattern' => '^[a-z0-9][a-z0-9-]{0,19}$' ),
            'priority'            => array( 'description' => __( 'Priority from 1 to 10.', 'pandatask' ), 'type' => 'integer', 'minimum' => 1, 'maximum' => 10 ),
            'deadline'            => array( 'description' => __( 'Deadline in YYYY-MM-DD format, or null to clear.', 'pandatask' ), 'type' => array( 'string', 'null' ) ),
            'start_date'          => array( 'description' => __( 'Start date in YYYY-MM-DD format, or null to clear.', 'pandatask' ), 'type' => array( 'string', 'null' ) ),
            'assigned_persons'    => array( 'description' => __( 'Array of user IDs assigned to the task.', 'pandatask' ), 'type' => 'array', 'items' => array( 'type' => 'integer' ) ),
            'supervisor_persons'  => array( 'description' => __( 'Array of user IDs supervising the task.', 'pandatask' ), 'type' => 'array', 'items' => array( 'type' => 'integer' ) ),
            'predecessors'        => array( 'description' => __( 'Array of task IDs this task waits on.', 'pandatask' ), 'type' => 'array', 'items' => array( 'type' => 'integer' ) ),
            'category_id'         => array( 'description' => __( 'The ID of the category, or null to clear.', 'pandatask' ), 'type' => array( 'integer', 'null' ) ),
            'project_id'          => array( 'description' => __( 'The ID of the project.', 'pandatask' ), 'type' => 'integer' ),
			'parent_task_id'            => array(
				'description' => __( 'The ID of the parent task, or null to clear.', 'pandatask' ),
				'type'        => array( 'integer', 'null' ),
			),
            'board_name'          => array( 'description' => __( 'Destination board for a task move.', 'pandatask' ), 'type' => 'string', 'maxLength' => 191, 'sanitize_callback' => 'sanitize_key' ),
            'task_type'           => array( 'description' => __( 'Task type.', 'pandatask' ), 'type' => 'string', 'enum' => array( 'task', 'bug' ) ),
            'bug_url'             => array( 'description' => __( 'Page associated with a bug report.', 'pandatask' ), 'type' => 'string', 'maxLength' => 2048, 'sanitize_callback' => 'esc_url_raw' ),
            'archived'            => array( 'description' => __( 'Whether the task is archived.', 'pandatask' ), 'type' => 'boolean' ),
            'notify_deadline'     => array( 'description' => __( 'Whether deadline notifications are enabled.', 'pandatask' ), 'type' => 'boolean' ),
            'notify_days_before'  => array( 'description' => __( 'Days before the deadline to notify.', 'pandatask' ), 'type' => 'integer', 'minimum' => 1, 'maximum' => 30 ),
			'deadline_days_after_start' => array(
				'description' => __( 'Dynamic deadline duration in days, or null to clear.', 'pandatask' ),
				'type'        => array( 'integer', 'null' ),
				'minimum'     => 1,
			),
            'is_recurring'        => array( 'description' => __( 'Whether this task repeats after its current occurrence.', 'pandatask' ), 'type' => 'boolean' ),
            'recurrence_frequency'=> array( 'description' => __( 'Recurrence type. bi-weekly is a legacy alias for weekly with interval 2.', 'pandatask' ), 'type' => 'string', 'enum' => array( 'weekly', 'bi-weekly', 'monthly', 'custom_weekly', 'monthly_weekday' ) ),
            'recurrence_interval' => array( 'description' => __( 'Positive number of weeks or months between recurrence cycles.', 'pandatask' ), 'type' => 'integer', 'minimum' => 1 ),
            'recurrence_days'     => array( 'description' => __( 'Comma-separated ISO weekdays: 1 is Monday and 7 is Sunday. Required for custom_weekly; monthly_weekday accepts exactly one.', 'pandatask' ), 'type' => 'string' ),
            'recurrence_month_week' => array( 'description' => __( 'Ordinal week for monthly_weekday recurrence.', 'pandatask' ), 'type' => 'string', 'enum' => array( 'first', 'second', 'third', 'fourth', 'last' ) ),
            'recurrence_ends_on'  => array( 'description' => __( 'Date the recurrence should end.', 'pandatask' ), 'type' => 'string' ),
            'attachment_type'     => array( 'description' => __( 'Type of attachment.', 'pandatask' ), 'type' => 'string', 'enum' => array( '', 'file', 'link' ) ),
            'attachment_url'      => array( 'description' => __( 'URL of the attachment.', 'pandatask' ), 'type' => 'string' ),
			'attachment_post_id'        => array(
				'description' => __( 'WP post ID of the attachment. Use null with an empty attachment type to clear.', 'pandatask' ),
				'type'        => array( 'integer', 'null' ),
			),
            'attachment_filename' => array( 'description' => __( 'Filename of the attachment.', 'pandatask' ), 'type' => 'string', 'maxLength' => 255 ),
            'default_assignee_id' => array( 'description' => __( 'Suggested default assignee.', 'pandatask' ), 'type' => 'integer' ),
        );

        if ( ! $is_update ) {
            $schema['status']['default']       = 'pending';
            $schema['priority']['default']     = 5;
            $schema['task_type']['default']    = 'task';
            $schema['is_recurring']['default'] = false;
        }

        return $schema;
    }

    public function get_project_schema( $is_update = false ) {
        return array(
            'id'                 => array( 'description' => __( 'Unique identifier.', 'pandatask' ), 'type' => 'integer', 'context' => array( 'view', 'edit', 'embed' ), 'readonly' => true ),
            'parent_project_id'  => array(
                'description'       => __( 'Parent project ID, or null for a root project.', 'pandatask' ),
                'type'              => array( 'integer', 'null' ),
                'minimum'           => 1,
                'validate_callback' => static function ( $value ) {
                    $normalized = \Pandatask\Domain\Project\ProjectHierarchy::normalizeParentId( $value );

                    return is_wp_error( $normalized ) ? $normalized : true;
                },
                'sanitize_callback' => static function ( $value ) {
                    return $value;
                },
            ),
            'name'               => array( 'description' => __( 'The name of the project.', 'pandatask' ), 'type' => 'string', 'required' => ! $is_update, 'sanitize_callback' => 'sanitize_text_field' ),
            'description'        => array( 'type' => 'string', 'description' => __( 'Project description', 'pandatask' ), 'sanitize_callback' => 'sanitize_textarea_field' ),
            'deadline'           => array( 'type' => 'string', 'description' => __( 'Project deadline', 'pandatask' ) ),
            'assigned_persons'   => array( 'type' => 'array', 'items' => array( 'type' => 'integer' ), 'description' => __( 'Array of user IDs assigned to the project.', 'pandatask' ) ),
            'supervisor_persons' => array( 'type' => 'array', 'items' => array( 'type' => 'integer' ), 'description' => __( 'Array of user IDs supervising the project.', 'pandatask' ) ),
        );
    }

    public function get_category_schema() {
        return array(
            'id'   => array( 'description' => __( 'Unique identifier.', 'pandatask' ), 'type' => 'integer', 'context' => array( 'view', 'edit', 'embed' ), 'readonly' => true ),
            'name' => array( 'description' => __( 'The name of the category.', 'pandatask' ), 'type' => 'string', 'required' => true, 'sanitize_callback' => 'sanitize_text_field' ),
        );
    }

    public function get_comment_schema( $is_update = false ) {
        return array(
            'id'           => array( 'description' => __( 'Unique identifier.', 'pandatask' ), 'type' => 'integer', 'context' => array( 'view', 'edit', 'embed' ), 'readonly' => true ),
            'task_id'      => array( 'description' => __( 'The ID of the task.', 'pandatask' ), 'type' => 'integer', 'required' => ! $is_update ),
            'comment_text' => array( 'description' => __( 'The content of the comment.', 'pandatask' ), 'type' => 'string', 'required' => true, 'sanitize_callback' => 'wp_kses_post' ),
        );
    }
}
