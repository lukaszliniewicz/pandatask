<?php
/**
 * Task authorization reader contract.
 *
 * @package Pandatask
 */

namespace Pandatask\Application\Task;

/**
 * Defines the narrow read contract used by task authorization.
 *
 * @package Pandatask
 */
interface TaskAuthorizationReader {

	/**
	 * Read the canonical record used to authorize access to a task.
	 *
	 * @param int $task_id Task identifier.
	 * @return object|null Authorization record, if found.
	 */
	public function getTaskForAuthorization( $task_id ); // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Preserve the established public authorization method name.
}
