<?php
namespace Pandatask\Infrastructure\Notifications;

use DateTimeImmutable;
use Exception;
use Pandatask\Application\Security\TaskAccessPolicy;
use Pandatask\Application\Task\TaskDescriptionService;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class EmailNotifier {

    /**
     * Send notification to newly assigned users
     * 
     * @param int $task_id The task ID
     * @param array $new_user_ids Array of newly assigned user IDs
	 * @param string $role The role of the assignment ('assignee', 'supervisor', or 'assignee_and_supervisor').
     * @return void
     */
    public static function send_assignment_notification($task_id, $new_user_ids, $role = 'assignee') {
        if (empty($new_user_ids)) {
            return;
        }
        
        // Get task details
        $task = self::get_task($task_id);
        if (!$task) {
            return;
        }
        
        $admin_email = get_option('admin_email'); // Used for 'From' address fallback
		$site_name   = get_bloginfo( 'name' );
		$site_url    = home_url();
		if ( 'supervisor' === $role ) {
			/* translators: %s: Site name. */
			$subject_template = __( 'You have been assigned as supervisor for a task on %s', 'pandatask' );
			$intro_template   = __( 'You have been assigned as supervisor for the following task:', 'pandatask' );
		} elseif ( 'assignee_and_supervisor' === $role ) {
			/* translators: %s: Site name. */
			$subject_template = __( 'You have been assigned to and made supervisor of a task on %s', 'pandatask' );
			$intro_template   = __( 'You have been assigned to and made supervisor of the following task:', 'pandatask' );
		} else {
			/* translators: %s: Site name. */
			$subject_template = __( 'You have been assigned to a task on %s', 'pandatask' );
			$intro_template   = __( 'You have been assigned to the following task:', 'pandatask' );
		}
        
        // Try to determine task URL
        $task_url = self::get_task_board_url($task->board_name, $task_id);
        $button_text = __('See task', 'pandatask');
        $description_excerpt = TaskDescriptionService::notificationExcerpt( $task->description ?? '', 40 );
        
        foreach ($new_user_ids as $user_id) {
            $user = get_userdata($user_id);
            if (!$user || !$user->user_email) {
                continue;
            }
            
			$subject = sprintf( $subject_template, $site_name );
            
            // --- Plain text email ---
            // translators: %s: User display name.
			$greeting         = sprintf( __( 'Hello %s,', 'pandatask' ), $user->display_name );
			$assignment_intro = $intro_template;
            // translators: %s: Task name.
            $task_line = sprintf( __('Task: %s', 'pandatask'), $task->name );
            // translators: %s: Plain-text task description excerpt.
            $description_line = '' !== $description_excerpt
                ? sprintf( __('Description: %s', 'pandatask'), $description_excerpt ) . "\n"
                : '';
			// translators: %s: Task status (e.g., "Pending", "In progress").
            $status_line = sprintf( __('Status: %s', 'pandatask'), ucfirst(str_replace('-', ' ', $task->status)) );
            // translators: %s: Task priority number (1-10).
            $priority_line = sprintf( __('Priority: %s', 'pandatask'), $task->priority );
            // translators: %s: Task deadline string (e.g., "YYYY-MM-DD" or "No deadline").
            $deadline_line = sprintf( __('Deadline: %s', 'pandatask'), $task->deadline ?: __('No deadline', 'pandatask') );
            $instructions = __('Please login to view the task details and update its status as needed.', 'pandatask');
            $task_link_line = '';
            if ($task_url) {
                // translators: %1$s: Button text, %2$s: URL.
                $task_link_line = sprintf( __('%1$s: %2$s', 'pandatask'), $button_text, $task_url ) . "\n\n";
            }
            $regards = __('Regards,', 'pandatask');
            $signature = $site_name; 

            $text_message = $greeting . "\n\n" .
                            $assignment_intro . "\n\n" .
                            $task_line . "\n" .
                            $description_line .
                            $status_line . "\n" .
                            $priority_line . "\n" .
                            $deadline_line . "\n\n" .
                            $instructions . "\n\n" .
                            $task_link_line . // Already includes \n\n if present
                            $regards . "\n" .
                            $signature; // Use the variable directly
            
            // --- HTML email ---
            $html_message = '<p>' . esc_html($greeting) . '</p>' .
                            '<p>' . esc_html($assignment_intro) . '</p>' .
                            '<table style="border-collapse: collapse; width: 100%%; margin-bottom: 20px; border: 1px solid #ddd;">' .
                                '<tr><td style="padding: 8px; border: 1px solid #ddd; width: 30%"><strong>' . esc_html(__('Task', 'pandatask')) . '</strong></td><td style="padding: 8px; border: 1px solid #ddd;">' . esc_html($task->name) . '</td></tr>' .
                                ( '' !== $description_excerpt ? '<tr><td style="padding: 8px; border: 1px solid #ddd;"><strong>' . esc_html(__('Description', 'pandatask')) . '</strong></td><td style="padding: 8px; border: 1px solid #ddd;">' . esc_html($description_excerpt) . '</td></tr>' : '' ) .
                                '<tr><td style="padding: 8px; border: 1px solid #ddd;"><strong>' . esc_html(__('Status', 'pandatask')) . '</strong></td><td style="padding: 8px; border: 1px solid #ddd;">' . esc_html(ucfirst(str_replace('-', ' ', $task->status))) . '</td></tr>' .
                                '<tr><td style="padding: 8px; border: 1px solid #ddd;"><strong>' . esc_html(__('Priority', 'pandatask')) . '</strong></td><td style="padding: 8px; border: 1px solid #ddd;">' . esc_html($task->priority) . '</td></tr>' .
                                '<tr><td style="padding: 8px; border: 1px solid #ddd;"><strong>' . esc_html(__('Deadline', 'pandatask')) . '</strong></td><td style="padding: 8px; border: 1px solid #ddd;">' . esc_html($task->deadline ?: __('No deadline', 'pandatask')) . '</td></tr>' .
                            '</table>' .
                            '<p>' . esc_html($instructions) . '</p>' .
                            ($task_url ? '<p><a href="' . esc_url($task_url) . '" style="background-color: #384D68; color: white; padding: 10px 15px; text-decoration: none; border-radius: 4px; display: inline-block;">' . esc_html($button_text) . '</a></p>' : '') .
                            '<p>' . esc_html($regards) . '<br>' . esc_html($site_name) . '</p>';
            
			self::send_email( $user, $subject, $text_message, $html_message );
        }
    }
    
    /**
     * Send notification to mentioned users
     * 
     * @param int $task_id The task ID
     * @param array $mentioned_user_ids Array of mentioned user IDs
     * @param int $mentioner_id The user ID who mentioned them
     * @param string $content The content (comment or description) containing the mention
     * @param string $context The context of the mention ('comment' or 'description')
     * @return void
     */
    public static function send_mention_notification($task_id, $mentioned_user_ids, $mentioner_id, $content, $context = 'comment') {
        if (empty($mentioned_user_ids)) {
            return;
        }
        
        // Get task details
        $task = self::get_task($task_id);
        if (!$task) {
            return;
        }
        
        $admin_email = get_option('admin_email');
        $site_name = get_bloginfo('name');
        $mentioner = get_userdata($mentioner_id);
        
        if (!$mentioner) {
            $mentioner_name = __('A user', 'pandatask');
        } else {
            $mentioner_name = $mentioner->display_name;
        }

        // Clean up content for plain text email (strip HTML)
        // Handle both HTML anchors (TinyMCE) and Markdown (React Comments)
        $content_temp = preg_replace('/<a\s+[^>]*class="pandat69-mention"[^>]*>@([^<]+)<\/a>/i', '@$1', $content);
        $content_temp = preg_replace('/@\[([^\]]+)\]\([^\)]+\)/', '@$1', $content_temp);
        $plain_text_content = wp_strip_all_tags($content_temp);
        
        if ($context === 'description') {
            /* translators: %s: Name of the user who mentioned them */
            $mention_intro = sprintf(__('%s mentioned you in a task description:', 'pandatask'), $mentioner_name);
            /* translators: %s: The plain text content of the description */
            $content_line = sprintf(__('Description: %s', 'pandatask'), $plain_text_content);
            $content_label = __('Description', 'pandatask');
            $button_text = __('See task', 'pandatask');
        } else { // 'comment'
            /* translators: %s: Name of the user who mentioned them */
            $mention_intro = sprintf(__('%s mentioned you in a comment on a task:', 'pandatask'), $mentioner_name);
            /* translators: %s: The plain text content of the comment */
            $content_line = sprintf(__('Comment: %s', 'pandatask'), $plain_text_content);
            $content_label = __('Comment', 'pandatask');
            $button_text = __('See comment', 'pandatask');
        }
        
        // Try to determine task URL
        $task_url = self::get_task_board_url($task->board_name, $task_id);
        
        foreach ($mentioned_user_ids as $user_id) {
            $user = get_userdata($user_id);
            if (!$user || !$user->user_email) {
                continue;
            }
            
            // translators: %s: Task name
            $subject = sprintf(__('You were mentioned in task: %s', 'pandatask'), $task->name);
            
            // --- Plain text email ---
            // translators: %s: User display name
            $greeting = sprintf(__('Hello %s,', 'pandatask'), $user->display_name);
            // $mention_intro is set above based on context
            // translators: %s: Task name
            $task_line = sprintf(__('Task: %s', 'pandatask'), $task->name);
            // $content_line is set above based on context
            $instructions = __('Please login to view the task and respond if needed.', 'pandatask');
            $task_link_line = '';
            if ($task_url) {
                // translators: %1$s: Button text, %2$s: URL.
                $task_link_line = sprintf(__('%1$s: %2$s', 'pandatask'), $button_text, $task_url) . "\n\n";
            }
            $regards = __('Regards,', 'pandatask');
            $signature = $site_name;
    
            $text_message = $greeting . "\n\n" .
                            $mention_intro . "\n\n" .
                            $task_line . "\n" .
                            $content_line . "\n\n" .
                            $instructions . "\n\n" .
                            $task_link_line .
                            $regards . "\n" .
                            $signature;
            
            // --- HTML email ---
            $html_message = '<p>' . esc_html($greeting) . '</p>' .
                            '<p>' . esc_html($mention_intro) . '</p>' .
                            '<table style="border-collapse: collapse; width: 100%; margin-bottom: 20px; border: 1px solid #ddd;">' .
                                '<tr><td style="padding: 8px; border: 1px solid #ddd; width: 30%"><strong>' . esc_html(__('Task', 'pandatask')) . '</strong></td><td style="padding: 8px; border: 1px solid #ddd;">' . esc_html($task->name) . '</td></tr>' .
                                '<tr><td style="padding: 8px; border: 1px solid #ddd;"><strong>' . esc_html($content_label) . '</strong></td><td style="padding: 8px; border: 1px solid #ddd;">' . wp_kses_post($content) . '</td></tr>' .
                            '</table>' .
                            '<p>' . esc_html($instructions) . '</p>' .
                            ($task_url ? '<p><a href="' . esc_url($task_url) . '" style="background-color: #384D68; color: white; padding: 10px 15px; text-decoration: none; border-radius: 4px; display: inline-block;">' . esc_html($button_text) . '</a></p>' : '') .
                            '<p>' . esc_html($regards) . '<br>' . esc_html($site_name) . '</p>';
            
			self::send_email( $user, $subject, $text_message, $html_message );
        }
    }
    
    /**
     * Send notification for a missed deadline.
     *
     * @param int $task_id The task ID.
     * @param int $user_id The user ID to notify (assignee or supervisor).
     * @return bool Whether the email was sent successfully.
     */
    public static function send_missed_deadline_notification($task_id, $user_id, $task = null) {
        $task = $task ?: self::get_task($task_id);
        if (!$task || !$task->deadline) {
            return false;
        }
		if ( ! self::can_notify_task_reader( $task_id, $user_id ) ) {
			return false;
		}

        $user = get_userdata($user_id);
        if (!$user || !$user->user_email) {
            return false;
        }

        $site_name = get_bloginfo('name');
        $task_url = self::get_task_board_url($task->board_name, $task_id);
        $button_text = __('See task', 'pandatask');

        /* translators: %s: Task name */
        $subject = sprintf(__('Task deadline missed: %s', 'pandatask'), $task->name);

        // --- Plain text email ---
        /* translators: %s: User display name */
        $greeting = sprintf(__('Hello %s,', 'pandatask'), $user->display_name);
        /* translators: %1$s: Task name, %2$s: Deadline date */
        $missed_intro = sprintf(__('This is a notification that the deadline for task "%1$s" was on %2$s and has been missed.', 'pandatask'), $task->name, $task->deadline);
        /* translators: %s: Task status */
        $status_line = sprintf(__('Current status: %s', 'pandatask'), ucfirst(str_replace('-', ' ', $task->status)));
        $instructions = __('Please review the task and take appropriate action.', 'pandatask');
        $task_link_line = $task_url ? sprintf(__('%1$s: %2$s', 'pandatask'), $button_text, $task_url) . "\n\n" : '';
        $regards = __('Regards,', 'pandatask');

        $text_message = $greeting . "\n\n" .
                        $missed_intro . "\n" .
                        $status_line . "\n\n" .
                        $instructions . "\n\n" .
                        $task_link_line .
                        $regards . "\n" .
                        $site_name;

        // --- HTML email ---
        $html_message = '<p>' . esc_html($greeting) . '</p>' .
                        '<p>' . esc_html($missed_intro) . '</p>' .
                        '<table style="border-collapse: collapse; width: 100%; margin-bottom: 20px; border: 1px solid #ddd;">' .
                            '<tr><td style="padding: 8px; border: 1px solid #ddd; width: 30%"><strong>' . esc_html(__('Task', 'pandatask')) . '</strong></td><td style="padding: 8px; border: 1px solid #ddd;">' . esc_html($task->name) . '</td></tr>' .
                            '<tr><td style="padding: 8px; border: 1px solid #ddd;"><strong>' . esc_html(__('Deadline', 'pandatask')) . '</strong></td><td style="padding: 8px; border: 1px solid #ddd;">' . esc_html($task->deadline) . '</td></tr>' .
                            '<tr><td style="padding: 8px; border: 1px solid #ddd;"><strong>' . esc_html(__('Status', 'pandatask')) . '</strong></td><td style="padding: 8px; border: 1px solid #ddd;">' . esc_html(ucfirst(str_replace('-', ' ', $task->status))) . '</td></tr>' .
                        '</table>' .
                        '<p>' . esc_html($instructions) . '</p>' .
                        ($task_url ? '<p><a href="' . esc_url($task_url) . '" style="background-color: #384D68; color: white; padding: 10px 15px; text-decoration: none; border-radius: 4px; display: inline-block;">' . esc_html($button_text) . '</a></p>' : '') .
                        '<p>' . esc_html($regards) . '<br>' . esc_html($site_name) . '</p>';

		return self::send_email( $user, $subject, $text_message, $html_message );
    }
    
    /**
     * Send notification to supervisors when a task is updated.
     *
     * @param int $task_id The task ID.
     * @param int $user_id The supervisor's user ID.
     * @param array $changed_fields Associative array of changed fields with 'from' and 'to' values.
     * @param object $task The updated task object.
     * @return bool Whether the email was sent successfully.
     */
    
    /**
     * Send notification to assigned users when a comment is added
     * 
     * @param int $task_id The task ID
     * @param int $comment_user_id The user ID who added the comment
     * @param string $comment_text The comment text (HTML allowed from DB)
	 * @param array  $exclude_user_ids User IDs to skip, such as users already notified about a mention in this comment.
	 * @return int[] User IDs that were emailed.
	 */
	public static function send_comment_notification( $task_id, $comment_user_id, $comment_text, $exclude_user_ids = array() ) {
        // Get task details
        $task = self::get_task($task_id);
        if (!$task) {
			return array();
        }
        
        // Collect all notification recipients (assignees and supervisors)
        $notification_recipients = array();

        // Add assignees
        if (!empty($task->assigned_user_ids)) {
            $notification_recipients = array_merge($notification_recipients, $task->assigned_user_ids);
        }

        // Add supervisors
        if (!empty($task->supervisor_user_ids)) {
            $notification_recipients = array_merge($notification_recipients, $task->supervisor_user_ids);
        }

        // Remove duplicates
		$notification_recipients = array_unique( $notification_recipients );

		// Former group members and other non-readers must not receive comment notifications.
		$task_access_policy      = new TaskAccessPolicy();
		$notification_recipients = array_values(
			array_filter(
				array_map( 'intval', $notification_recipients ),
				static function ( $recipient_id ) use ( $task_id, $task_access_policy ) {
					return true === $task_access_policy->canReadTask( (int) $task_id, (int) $recipient_id );
				}
			)
		);

        // If no recipients, exit
        if (empty($notification_recipients)) {
			return array();
        }

		$exclude_user_ids = array_map( 'intval', (array) $exclude_user_ids );
        
        $admin_email = get_option('admin_email'); // Used for 'From' address fallback
        $site_name = get_bloginfo('name');
        $commenter = get_userdata($comment_user_id);
        
        if (!$commenter) {
            // translators: Fallback name if the user who commented cannot be found.
            $commenter_name = __('A user', 'pandatask');
        } else {
            $commenter_name = $commenter->display_name;
        }
        
        // Clean up comment text for *plain text* email (keep HTML for HTML version)
        // Handle both HTML anchors (legacy) and Markdown (React)
        $comment_temp = preg_replace('/<a\s+[^>]*class="pandat69-mention"[^>]*>@([^<]+)<\/a>/i', '@$1', $comment_text);
        $comment_temp = preg_replace('/@\[([^\]]+)\]\([^\)]+\)/', '@$1', $comment_temp);
        $plain_text_comment = wp_strip_all_tags($comment_temp);
        
        // Try to determine task URL
        $task_url = self::get_task_board_url($task->board_name, $task_id);
        $button_text = __('See comment', 'pandatask');
        
		$sent_user_ids = array();

        foreach ($notification_recipients as $user_id) {
            // Skip sending notification to the commenter themselves
            if ($user_id == $comment_user_id) {
                continue;
            }

			// Skip users already notified about a mention in this comment.
			if ( in_array( (int) $user_id, $exclude_user_ids, true ) ) {
				continue;
			}
            
            $user = get_userdata($user_id);
            if (!$user || !$user->user_email) {
                continue;
            }
            
            // translators: %s: Task name.
            $subject = sprintf(__('New comment on task: %s', 'pandatask'), $task->name);
            
            // --- Plain text email ---
            // translators: %s: User display name.
            $greeting = sprintf( __('Hello %s,', 'pandatask'), $user->display_name );
            // translators: %s: Name of the user who added the comment.
            $comment_intro = sprintf( __('%s has commented on a task you are assigned to:', 'pandatask'), $commenter_name );
            // translators: %s: Task name.
            $task_line = sprintf( __('Task: %s', 'pandatask'), $task->name );
            // translators: %s: The plain text content of the comment.
            $comment_line = sprintf( __('Comment: %s', 'pandatask'), $plain_text_comment );
            $instructions = __('Please login to view the task and respond if needed.', 'pandatask');
            $task_link_line = '';
            if ($task_url) {
                // translators: %1$s: Button text, %2$s: URL.
                $task_link_line = sprintf( __('%1$s: %2$s', 'pandatask'), $button_text, $task_url ) . "\n\n";
            }
            $regards = __('Regards,', 'pandatask');
            $signature = $site_name;

            $text_message = $greeting . "\n\n" .
                            $comment_intro . "\n\n" .
                            $task_line . "\n" .
                            $comment_line . "\n\n" .
                            $instructions . "\n\n" .
                            $task_link_line .
                            $regards . "\n" .
                            $signature; // Use the variable directly
            
            // --- HTML email ---
            $html_message = '<p>' . esc_html($greeting) . '</p>' .
                            '<p>' . esc_html($comment_intro) . '</p>' .
                            '<table style="border-collapse: collapse; width: 100%%; margin-bottom: 20px; border: 1px solid #ddd;">' .
                                '<tr><td style="padding: 8px; border: 1px solid #ddd; width: 30%"><strong>' . esc_html(__('Task', 'pandatask')) . '</strong></td><td style="padding: 8px; border: 1px solid #ddd;">' . esc_html($task->name) . '</td></tr>' .
                                '<tr><td style="padding: 8px; border: 1px solid #ddd;"><strong>' . esc_html(__('Comment', 'pandatask')) . '</strong></td><td style="padding: 8px; border: 1px solid #ddd;">' . wp_kses_post($comment_text) . '</td></tr>' . // Use wp_kses_post again for safety
                            '</table>' .
                            '<p>' . esc_html($instructions) . '</p>' .
                            ($task_url ? '<p><a href="' . esc_url($task_url) . '" style="background-color: #384D68; color: white; padding: 10px 15px; text-decoration: none; border-radius: 4px; display: inline-block;">' . esc_html($button_text) . '</a></p>' : '') .
                            '<p>' . esc_html($regards) . '<br>' . esc_html($site_name) . '</p>';
            
			self::send_email( $user, $subject, $text_message, $html_message );
			$sent_user_ids[] = (int) $user_id;
        }

		return $sent_user_ids;
    }
    
    /**
     * Helper to get human-readable labels for field names.
     */
    private static function get_field_label($field_key) {
        $labels = [
            'name' => __('Name', 'pandatask'),
            'description' => __('Description', 'pandatask'),
            'status' => __('Status', 'pandatask'),
            'deadline' => __('Deadline', 'pandatask'),
            'priority' => __('Priority', 'pandatask'),
            'start_date' => __('Start date', 'pandatask'),
            'category_id' => __('Category', 'pandatask'),
            'project_id' => __('Project', 'pandatask'),
            'parent_task_id' => __('Parent task', 'pandatask'),
            'notify_deadline' => __('Deadline notification', 'pandatask'),
            'notify_days_before' => __('Days to notify before deadline', 'pandatask'),
            'assignee_added' => __('Assignee', 'pandatask'),
            'assignee_removed' => __('Assignee', 'pandatask'),
            'supervisor_added' => __('Supervisor', 'pandatask'),
            'supervisor_removed' => __('Supervisor', 'pandatask'),
        ];
        return isset($labels[$field_key]) ? $labels[$field_key] : ucfirst(str_replace('_', ' ', $field_key));
    }
    
	/**
	 * Sends one email to an account, with both HTML and plain text versions.
	 *
	 * A site can hold email back for an account, for example while it is suspended. Such an email counts as
	 * dealt with, so the deadline jobs do not try it again or report it as a failure.
	 *
	 * @param \WP_User $user         The account the email is for.
	 * @param string   $subject      The subject.
	 * @param string   $text_message The plain text version.
	 * @param string   $html_message The HTML version.
	 * @return bool Whether the email was sent or held back on purpose.
	 */
	private static function send_email( $user, $subject, $text_message, $html_message ) {
		/**
		 * Filters whether an account gets email from Pandatask. Notifications inside the site are not affected.
		 *
		 * @param bool $receives Whether the email goes out.
		 * @param int  $user_id  The account the email is for.
		 */
		if ( ! apply_filters( 'pandatask_account_receives_email', true, (int) $user->ID ) ) {
			return true;
		}

        $admin_email = get_option('admin_email');
        $site_name = get_bloginfo('name');
        
        // Use WordPress default From headers
        $from_name = apply_filters('wp_mail_from_name', get_bloginfo('name'));
        $from_email = apply_filters('wp_mail_from', $admin_email);
        
        // Gmail API compatible headers - simpler is better
        $headers = array(
            'From: ' . $from_name . ' <' . $from_email . '>',
            'Content-Type: text/html; charset=UTF-8'
        );
        
        // Gmail API prefers simple HTML messages
        $message = $html_message; // Just use the HTML part
        
        // Send email with error handling
        try {
			$result = wp_mail( $user->user_email, $subject, $message, $headers );
            return $result;
        } catch (Exception $e) {
            // error_log('Pandatask email error: ' . $e->getMessage());
            return false;
        }
    }
    /**
     * Send notification for approaching deadline
     *
     * @param int $task_id The task ID
     * @param int $user_id The user ID to notify
     * @return bool Whether the email was sent
     */
    public static function send_deadline_notification($task_id, $user_id, $task = null) {
        // Get task details
        $task = $task ?: self::get_task($task_id);
        if (!$task || !$task->deadline) {
            return false;
        }
		if ( ! self::can_notify_task_reader( $task_id, $user_id ) ) {
			return false;
		}

        $user = get_userdata($user_id);
        if (!$user || !$user->user_email) {
            return false;
        }

        $admin_email = get_option('admin_email');
        $site_name = get_bloginfo('name');
        $today = new DateTimeImmutable( 'today', wp_timezone() );
        $deadline_date = DateTimeImmutable::createFromFormat( '!Y-m-d', $task->deadline, wp_timezone() );
        $days_remaining = $deadline_date
            ? max( 1, (int) $today->diff( $deadline_date )->format( '%a' ) )
            : 1;

        // Try to determine task URL
        $task_url = self::get_task_board_url($task->board_name, $task_id);
        $button_text = __('See task', 'pandatask');

        // translators: %s: Site name
        $subject = sprintf(__('Deadline approaching for task on %s', 'pandatask'), $site_name);

        // --- Plain text email ---
        // translators: %s: User display name
        $greeting = sprintf(__('Hello %s,', 'pandatask'), $user->display_name);

        // Separate translation from formatting for the deadline intro
        /* translators: %1$s: Task name, %2$d: Number of days. */
        $deadline_format = _n(
            'The deadline for task "%1$s" is approaching (%2$d day remaining).',
            'The deadline for task "%1$s" is approaching (%2$d days remaining).',
            $days_remaining,
            'pandatask'
        );
        $deadline_intro = sprintf(
            $deadline_format,
            $task->name,
            $days_remaining
        );

        // translators: %s: Task name
        $task_line = sprintf(__('Task: %s', 'pandatask'), $task->name);
        // translators: %s: Task deadline date
        $deadline_line = sprintf(__('Deadline: %s', 'pandatask'), $task->deadline);
        // translators: %s: Task status
        $status_line = sprintf(__('Status: %s', 'pandatask'), ucfirst(str_replace('-', ' ', $task->status)));
        // translators: %s: Task priority
        $priority_line = sprintf(__('Priority: %s', 'pandatask'), $task->priority);

        $instructions = __('Please login to view the task details and update its status as needed.', 'pandatask');
        $task_link_line = '';
        if ($task_url) {
            // translators: %1$s: Button text, %2$s: URL.
            $task_link_line = sprintf(__('%1$s: %2$s', 'pandatask'), $button_text, $task_url) . "\n\n";
        }
        $regards = __('Regards,', 'pandatask');
        $signature = $site_name;

        $text_message = $greeting . "\n\n" .
                        $deadline_intro . "\n\n" .
                        $task_line . "\n" .
                        $deadline_line . "\n" .
                        $status_line . "\n" .
                        $priority_line . "\n\n" .
                        $instructions . "\n\n" .
                        $task_link_line .
                        $regards . "\n" .
                        $signature;

        // --- HTML email ---
        // Note: $deadline_intro already contains the correctly formatted string
        $html_message = '<p>' . esc_html($greeting) . '</p>' .
                        '<p>' . esc_html($deadline_intro) . '</p>' . // Use the generated intro string
                        '<table style="border-collapse: collapse; width: 100%; margin-bottom: 20px; border: 1px solid #ddd;">' .
                            '<tr><td style="padding: 8px; border: 1px solid #ddd; width: 30%"><strong>' . esc_html__('Task', 'pandatask') . '</strong></td><td style="padding: 8px; border: 1px solid #ddd;">' . esc_html($task->name) . '</td></tr>' .
                            '<tr><td style="padding: 8px; border: 1px solid #ddd;"><strong>' . esc_html__('Deadline', 'pandatask') . '</strong></td><td style="padding: 8px; border: 1px solid #ddd;">' . esc_html($task->deadline) . '</td></tr>' .
                            '<tr><td style="padding: 8px; border: 1px solid #ddd;"><strong>' . esc_html__('Status', 'pandatask') . '</strong></td><td style="padding: 8px; border: 1px solid #ddd;">' . esc_html(ucfirst(str_replace('-', ' ', $task->status))) . '</td></tr>' .
                            '<tr><td style="padding: 8px; border: 1px solid #ddd;"><strong>' . esc_html__('Priority', 'pandatask') . '</strong></td><td style="padding: 8px; border: 1px solid #ddd;">' . esc_html($task->priority) . '</td></tr>' .
                        '</table>' .
                        '<p>' . esc_html($instructions) . '</p>' .
                        ($task_url ? '<p><a href="' . esc_url($task_url) . '" style="background-color: #384D68; color: white; padding: 10px 15px; text-decoration: none; border-radius: 4px; display: inline-block;">' . esc_html($button_text) . '</a></p>' : '') .
                        '<p>' . esc_html($regards) . '<br>' . esc_html($site_name) . '</p>';

		return self::send_email( $user, $subject, $text_message, $html_message );
    }    
    /**
     * Helper function to try and find a URL for the task board
     */
    /**
     * Send an aggregated notification for multiple updates on a task.
     *
     * @param int $task_id The task ID.
     * @param array $recipient_user_ids Array of user IDs to notify.
     * @param int $actor_id The user ID who made the changes.
     * @param array $log_changes Associative array of all changes.
     * @param string $aggregated_comment All comments combined.
     * @param object $task The updated task object.
     * @return void
     */
    public static function send_aggregated_update_notification($task_id, $recipient_user_ids, $actor_id, $log_changes, $aggregated_comment, $task) {
        if (empty($recipient_user_ids) || empty($log_changes)) {
            return;
        }

		$task_access_policy = new TaskAccessPolicy();
		$recipient_user_ids = array_values(
			array_filter(
				array_unique( array_map( 'intval', (array) $recipient_user_ids ) ),
				static function ( $recipient_id ) use ( $task_id, $task_access_policy ) {
					return true === $task_access_policy->canReadTask( (int) $task_id, (int) $recipient_id );
				}
			)
		);
		if ( empty( $recipient_user_ids ) ) {
			return;
		}

        $actor = get_userdata($actor_id);
        $actor_name = ($actor) ? $actor->display_name : __('A user', 'pandatask');
        $site_name = get_bloginfo('name');
        $task_url = self::get_task_board_url($task->board_name, $task_id);
        $button_text = __('See task', 'pandatask');

        /* translators: %s: Task name */
        $subject = sprintf(__('Task updated: %s', 'pandatask'), $task->name);

        $changes_text = '';
        $changes_html = '';

        foreach ($log_changes as $field => $change_data) {
            $field_label = self::get_field_label($field);
            $change_line = '';

			if ( 'checklist' === $field ) {
				$summary = isset( $change_data['summary'] ) && is_array( $change_data['summary'] ) ? $change_data['summary'] : array();
				$parts   = array();
				if ( ! empty( $summary['checked'] ) ) {
					/* translators: %d: Number of checklist items checked. */
					$parts[] = sprintf( _n( 'checked %d item', 'checked %d items', (int) $summary['checked'], 'pandatask' ), (int) $summary['checked'] );
				}
				if ( ! empty( $summary['unchecked'] ) ) {
					/* translators: %d: Number of checklist items unchecked. */
					$parts[] = sprintf( _n( 'unchecked %d item', 'unchecked %d items', (int) $summary['unchecked'], 'pandatask' ), (int) $summary['unchecked'] );
				}
				if ( ! empty( $summary['added'] ) ) {
					/* translators: %d: Number of checklist items added. */
					$parts[] = sprintf( _n( 'added %d item', 'added %d items', (int) $summary['added'], 'pandatask' ), (int) $summary['added'] );
				}
				if ( ! empty( $summary['removed'] ) ) {
					/* translators: %d: Number of checklist items removed. */
					$parts[] = sprintf( _n( 'removed %d item', 'removed %d items', (int) $summary['removed'], 'pandatask' ), (int) $summary['removed'] );
				}
				if ( ! empty( $summary['edited'] ) ) {
					/* translators: %d: Number of checklist items edited. */
					$parts[] = sprintf( _n( 'edited %d item', 'edited %d items', (int) $summary['edited'], 'pandatask' ), (int) $summary['edited'] );
				}
				if ( ! empty( $parts ) ) {
					/* translators: %s: Net effect of a burst of checklist saves, for example "checked 7 items, unchecked 3". */
					$change_line = sprintf( __( 'Checklist was updated: %s.', 'pandatask' ), implode( ', ', $parts ) );
				} else {
					$change_line = __( 'Checklist was updated.', 'pandatask' );
				}
			} elseif ( false !== strpos( $field, '_added' ) ) {
                $names = implode(', ', $change_data['values']);
                /* translators: %1$s: Field label (e.g., Assignee), %2$s: Name(s) of users added. */
                $change_line = sprintf(__('%1$s Added: %2$s', 'pandatask'), $field_label, $names);
            } elseif (strpos($field, '_removed') !== false) {
                $names = implode(', ', $change_data['values']);
                /* translators: %1$s: Field label (e.g., Assignee), %2$s: Name(s) of users removed. */
                $change_line = sprintf(__('%1$s Removed: %2$s', 'pandatask'), $field_label, $names);
            } else {
                $from = $change_data['from'] ?? __('not set', 'pandatask');
                $to = $change_data['to'] ?? __('not set', 'pandatask');
                if ($field === 'status') {
                    $from = ucfirst(str_replace('-', ' ', $from));
                    $to = ucfirst(str_replace('-', ' ', $to));
                }
                /* translators: %1$s: Field label, %2$s: Old value, %3$s: New value. */
                $change_line = sprintf(__('%1$s was changed from "%2$s" to "%3$s".', 'pandatask'), $field_label, $from, $to);
            }
            
            $changes_text .= '- ' . $change_line . "\n";
            $changes_html .= '<li>' . esc_html($change_line) . '</li>';
        }

        $comment_text = '';
        $comment_html = '';
        if (!empty($aggregated_comment)) {
            // Clean markdown for plain text
            $clean_comment = preg_replace('/@\[([^\]]+)\]\([^\)]+\)/', '@$1', $aggregated_comment);
            
            /* translators: %s: Comment text */
            $comment_text = "\n" . __('Comment:', 'pandatask') . "\n" . $clean_comment . "\n";
            $comment_html = '<h4>' . esc_html__('Comment:', 'pandatask') . '</h4><p><em>' . nl2br(esc_html($clean_comment)) . '</em></p>';
        }

        /* translators: %1$s: Actor name, %2$s: Task name */
        $update_intro = sprintf(__('%1$s has updated the following details for task "%2$s":', 'pandatask'), $actor_name, $task->name);
        $instructions = __('Please review the changes.', 'pandatask');
        $task_link_line = $task_url ? sprintf(__('%1$s: %2$s', 'pandatask'), $button_text, $task_url) . "\n\n" : '';
        $regards = __('Regards,', 'pandatask');
        
        $text_message_body = $update_intro . "\n" .
                             $comment_text . "\n" . // Comment moved to the top
                             $changes_text . "\n" .
                             $instructions . "\n\n" .
                             $task_link_line .
                             $regards . "\n" .
                             $site_name;

        $html_message_body = '<p>' . esc_html($update_intro) . '</p>' .
                             $comment_html . // Comment moved to the top
                             '<ul>' . $changes_html . '</ul>' .
                             '<p>' . esc_html($instructions) . '</p>' .
                             ($task_url ? '<p><a href="' . esc_url($task_url) . '" style="background-color: #384D68; color: white; padding: 10px 15px; text-decoration: none; border-radius: 4px; display: inline-block;">' . esc_html($button_text) . '</a></p>' : '') .
                             '<p>' . esc_html($regards) . '<br>' . esc_html($site_name) . '</p>';

        foreach ($recipient_user_ids as $user_id) {
            $user = get_userdata($user_id);
            if (!$user || !$user->user_email) {
                continue;
            }
            /* translators: %s: User display name */
            $greeting = sprintf(__('Hello %s,', 'pandatask'), $user->display_name);
            $text_message = $greeting . "\n\n" . $text_message_body;
            $html_message = '<p>' . esc_html($greeting) . '</p>' . $html_message_body;

			self::send_email( $user, $subject, $text_message, $html_message );
        }
    }

	/**
	 * Notify a group administrator that a departing member still has open assigned tasks.
	 *
	 * @param int                 $admin_user_id Administrator user ID.
	 * @param array<string,mixed> $notice Notice payload from GroupMemberTaskNoticeService.
	 * @return bool Whether the email was sent.
	 */
	public static function send_group_member_open_tasks_notification( $admin_user_id, array $notice ) {
		$user = get_userdata( (int) $admin_user_id );
		if ( ! $user || empty( $user->user_email ) ) {
			return false;
		}

		$member_name = (string) ( $notice['member_name'] ?? __( 'A member', 'pandatask' ) );
		$group_name  = (string) ( $notice['group_name'] ?? __( 'the group', 'pandatask' ) );
		$tasks       = (array) ( $notice['tasks'] ?? array() );
		$remaining   = max( 0, (int) ( $notice['remaining'] ?? 0 ) );
		$board_url   = (string) ( $notice['board_url'] ?? '' );
		$site_name   = get_bloginfo( 'name' );

		/* translators: %s: Member display name. */
		$subject = sprintf( __( 'Open tasks still assigned to %s', 'pandatask' ), $member_name );
		/* translators: 1: Member display name, 2: Group name. */
		$intro = sprintf( __( '%1$s is no longer a member of %2$s. These open tasks are still assigned to them:', 'pandatask' ), $member_name, $group_name );

		$task_lines = array();
		$html_items = '';
		foreach ( $tasks as $task ) {
			$task_name = (string) ( $task['name'] ?? '' );
			$task_url  = (string) ( $task['url'] ?? '' );
			if ( '' !== $task_url ) {
				/* translators: 1: Task name, 2: Task URL. */
				$task_lines[] = sprintf( __( '- %1$s: %2$s', 'pandatask' ), $task_name, $task_url );
				$html_items  .= '<li><a href="' . esc_url( $task_url ) . '">' . esc_html( $task_name ) . '</a></li>';
			} else {
				$task_lines[] = '- ' . $task_name;
				$html_items  .= '<li>' . esc_html( $task_name ) . '</li>';
			}
		}

		$more_text = '';
		if ( $remaining > 0 ) {
			if ( 1 === $remaining ) {
				$more_text = __( 'One more open task is not listed.', 'pandatask' );
			} else {
				/* translators: %d: Number of remaining open tasks. */
				$more_text = sprintf( __( '%d more open tasks are not listed.', 'pandatask' ), $remaining );
			}
		}

		/* translators: %s: Administrator display name. */
		$greeting = sprintf( __( 'Hello %s,', 'pandatask' ), $user->display_name );
		$regards  = __( 'Regards,', 'pandatask' );

		$text_parts = array( $greeting, '', $intro, '' );
		if ( '' !== $html_items ) {
			$text_parts = array_merge( $text_parts, $task_lines );
		}
		if ( '' !== $more_text ) {
			$text_parts[] = $more_text;
		}
		if ( '' !== $board_url ) {
			$text_parts[] = '';
			/* translators: %s: Group tasks URL. */
			$text_parts[] = sprintf( __( 'Open the group\'s tasks: %s', 'pandatask' ), $board_url );
		}
		$text_parts[] = '';
		$text_parts[] = $regards;
		$text_parts[] = $site_name;

		$html_message = '<p>' . esc_html( $greeting ) . '</p>' .
						'<p>' . esc_html( $intro ) . '</p>' .
						( '' !== $html_items ? '<ul>' . $html_items . '</ul>' : '' ) .
						( '' !== $more_text ? '<p>' . esc_html( $more_text ) . '</p>' : '' ) .
						( '' !== $board_url ? '<p><a href="' . esc_url( $board_url ) . '">' . esc_html__( 'Open the group\'s tasks', 'pandatask' ) . '</a></p>' : '' ) .
						'<p>' . esc_html( $regards ) . '<br>' . esc_html( $site_name ) . '</p>';

		return self::send_email( $user, $subject, implode( "\n", $text_parts ), $html_message );
	}

	/**
	 * Whether a task notification recipient may still read the task.
	 *
	 * @param int $task_id Task ID.
	 * @param int $user_id Recipient user ID.
	 * @return bool
	 */
	private static function can_notify_task_reader( $task_id, $user_id ) {
		$policy = new TaskAccessPolicy();
		return true === $policy->canReadTask( (int) $task_id, (int) $user_id );
	}

    private static function get_task($task_id) {
        $task_service = new \Pandatask\Application\Task\TaskService();

        return $task_service->getTask($task_id);
    }

    private static function get_task_board_url($board_name, $task_id = 0) {
        return \Pandatask\Infrastructure\Notifications\TaskBoardUrlResolver::resolve($board_name, $task_id);
    }
}
