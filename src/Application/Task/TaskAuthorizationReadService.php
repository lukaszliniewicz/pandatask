<?php
/**
 * Task authorization record reader.
 *
 * @package Pandatask
 */

namespace Pandatask\Application\Task;

use Pandatask\Infrastructure\Persistence\TaskRepository;

/**
 * Reads canonical task records for authorization decisions.
 *
 * @package Pandatask
 */
final class TaskAuthorizationReadService implements TaskAuthorizationReader {

	/**
	 * Repository used to read canonical task authorization records.
	 *
	 * @var TaskRepository
	 */
	private $repository;

	/**
	 * Create the reader with the task repository to query.
	 *
	 * @param TaskRepository|null $repository Optional task repository.
	 */
	public function __construct( $repository = null ) {
		$this->repository = null === $repository ? new TaskRepository() : $repository;
	}

	/**
	 * Read the canonical record used to authorize access to a task.
	 *
	 * @param int $task_id Task identifier.
	 * @return object|null Authorization record, if found.
	 */
	public function getTaskForAuthorization( $task_id ) { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Preserve the established public authorization method name.
		return $this->repository->findAccessRecordById( (int) $task_id );
	}
}
