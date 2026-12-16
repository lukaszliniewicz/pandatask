import { isDependencyBlocked } from '../../taskDependencyModel.mjs';
import React, { useCallback, useMemo, useState } from 'react';
import { buildProjectTaskTree } from '../../projectTaskModel.mjs';
import { getProjectTaskGroups } from '../../projectWorkspaceModel.mjs';
import Icon from '../Icon';
import ProjectTaskTree from './ProjectTaskTree';

import { taskStatusDefinition, statusTextColor } from '../../hooks/useTaskStatuses';
import Select from '../ui/Select';
import { useConfirm } from '../ui';
import { __, _n, sprintf } from '@wordpress/i18n';

const ProjectReferenceActions = ( {
	canManage,
	onRemove,
	onUpdate,
	references,
	task,
} ) => (
	<div className="pandat69-project-reference-actions">
		{ references.map( ( reference ) => {
			if ( [ 'included', 'related' ].includes( reference.relation_type ) ) {
				return (
					<span key={ reference.reference_key } className="pandat69-project-relation-control">
						{ canManage ? (
							<>
								<label className="pandat69-visually-hidden" htmlFor={ `relation-${ reference.reference_key }` }>
									{sprintf(
										/* translators: %s: task name. */
										__( 'Relationship for %s', 'pandatask' ),
										task.name
									)}
								</label>
								<Select
									id={ `relation-${ reference.reference_key }` }
									value={ reference.relation_type }
									onChange={ ( event ) => onUpdate( reference, event.target.value ) }
								>
									<option value="included">{__( 'Included', 'pandatask' )}</option>
									<option value="related">{__( 'Related', 'pandatask' )}</option>
								</Select>
							</>
						) : (
							<span className="pandat69-project-relation-badge">
								{ reference.relation_type === 'included' ? __( 'Included', 'pandatask' ) : __( 'Related', 'pandatask' ) }
							</span>
						) }
						{ canManage && (
							<button
								type="button"
								onClick={ () => onRemove( reference, task ) }
								aria-label={ sprintf(
								/* translators: %s: task name. */
								__( 'Remove the link to %s', 'pandatask' ),
								task.name
							) }
							>
								<Icon name="x" size={ 13 } />
							</button>
						) }
					</span>
				);
			}

			return (
				<span key={ reference.reference_key } className="pandat69-project-relation-control">
					<span className="pandat69-project-relation-badge is-dependency">{__( 'Waiting on', 'pandatask' )}</span>
					{ canManage && ! reference.restricted && (
						<button
							type="button"
							onClick={ () => onRemove( reference, task ) }
							aria-label={ sprintf(
							/* translators: %s: task name. */
							__( 'Remove the waiting-on link for %s', 'pandatask' ),
							task.name
						) }
						>
							<Icon name="x" size={ 13 } />
						</button>
					) }
				</span>
			);
		} ) }
	</div>
);

const ExternalTaskList = ( {
	canManage,
	onRemove,
	onTaskAction,
	onUpdate,
	references,
	tasks,
} ) => (
	<ul className="pandat69-project-external-list">
		{ tasks.map( ( task ) => {
			const definition = taskStatusDefinition(task);
			const taskReferences = references.filter(
				( reference ) =>
					reference.task_key === task.workspace_key ||
					reference.predecessor_key === task.workspace_key
			);
			return (
				<li key={ task.workspace_key } className={ task.restricted ? 'is-restricted' : '' }>
					<div className="pandat69-project-external-main">
						<span style={task.restricted ? undefined : {backgroundColor: definition.color, color: statusTextColor(definition.color)}} className={ `pandat69-project-status status-${ task.restricted ? 'restricted' : task.status }` }>
							{ task.restricted ? __( 'Restricted', 'pandatask' ) : taskStatusDefinition(task).label }
						</span>
						<div>
							{ task.restricted ? (
								<strong>{ task.name }</strong>
							) : (
								<button type="button" onClick={ () => onTaskAction( 'view', task ) }>
									{ task.name }
								</button>
							) }
							<span>
								{ task.restricted
									? __( 'Source details hidden by permissions', 'pandatask' )
									: task.project_name || task.board_display_name || __( 'Linked task', 'pandatask' ) }
								{ task.deadline ? <>{' · '}{sprintf(
									/* translators: %s: due date. */
									__( 'Due %s', 'pandatask' ),
									task.deadline
								)}</> : '' }
								{ isDependencyBlocked(task) ? <>{' · '}{__( 'Waiting on another task', 'pandatask' )}</> : '' }
							</span>
						</div>
					</div>
					<ProjectReferenceActions
						canManage={ canManage }
						onRemove={ onRemove }
						onUpdate={ onUpdate }
						references={ taskReferences }
						task={ task }
					/>
				</li>
			);
		} ) }
	</ul>
);

const ProjectWorkspaceList = ( {
	canManage,
	onTaskAction,
	referenceMutations,
	references,
	tasks,
} ) => {
	const askConfirm = useConfirm();
	const [ expandedTaskIds, setExpandedTaskIds ] = useState( new Set() );
	const [ mutationError, setMutationError ] = useState( '' );
	const groups = useMemo( () => getProjectTaskGroups( tasks ), [ tasks ] );
	const nativeTaskTree = useMemo(
		() =>
			buildProjectTaskTree(
				groups.native.map( ( task ) => ( {
					...task,
					id: task.workspace_key,
					canonical_task_id: task.task_id,
					parent_task_id: task.parent_workspace_key,
				} ) )
			),
		[ groups.native ]
	);
	const completedNative = groups.native.filter( ( task ) => task.status === 'done' );

	const toggleTask = useCallback( ( taskId ) => {
		setExpandedTaskIds( ( current ) => {
			const next = new Set( current );
			if ( next.has( taskId ) ) {
				next.delete( taskId );
			} else {
				next.add( taskId );
			}
			return next;
		} );
	}, [] );

	const removeReference = async ( reference, task ) => {
		const isDependency = reference.relation_type === 'dependency';
		const confirmed = await askConfirm( {
			title: isDependency
				? sprintf(
						/* translators: %s: task name. */
						__( 'Disconnect the waiting-on link for “%s”?', 'pandatask' ),
						task.name
				  )
				: sprintf(
						/* translators: %s: task name. */
						__( 'Remove the link to “%s”?', 'pandatask' ),
						task.name
				  ),
			description: __( 'The task itself will not be changed.', 'pandatask' ),
			confirmLabel: isDependency
				? __( 'Disconnect', 'pandatask' )
				: __( 'Remove', 'pandatask' ),
			tone: 'danger',
		} );
		if ( ! confirmed ) {
			return;
		}
		try {
			setMutationError( '' );
			await referenceMutations.removeReference.mutateAsync(
				reference.reference_key
			);
		} catch ( error ) {
			setMutationError(
				error?.message ||
					sprintf(
						/* translators: %s: task name. */
						__( 'The link to %s could not be removed.', 'pandatask' ),
						task.name
					)
			);
		}
	};

	const updateReference = async ( reference, relationType ) => {
		try {
			setMutationError( '' );
			await referenceMutations.updateReference.mutateAsync( {
				referenceKey: reference.reference_key,
				relationType,
			} );
		} catch ( error ) {
			setMutationError(
				error?.message ||
					__( 'The relationship could not be updated.', 'pandatask' )
			);
		}
	};

	return (
		<div className="pandat69-project-workspace-list">
			{ mutationError && <div className="pandat69-error" role="alert">{ mutationError }</div> }
			<section className="pandat69-project-native-section" aria-labelledby="pandatask-native-tasks-title">
				<header>
					<h4 id="pandatask-native-tasks-title">{__( 'Project tasks', 'pandatask' )}</h4>
					<span>{ nativeTaskTree.total }{' '}{__( 'open', 'pandatask' )}</span>
				</header>
				{ nativeTaskTree.total ? (
					<ProjectTaskTree
						expandedTaskIds={ expandedTaskIds }
						nodes={ nativeTaskTree.roots }
						onTaskAction={ onTaskAction }
						onToggle={ toggleTask }
					/>
				) : (
					<p className="pandat69-project-empty-tasks">{__( 'No open tasks in this project.', 'pandatask' )}</p>
				) }
				{ completedNative.length > 0 && (
					<details className="pandat69-project-completed-tasks">
						<summary>{sprintf(
							/* translators: %d: number of completed tasks. */
							_n(
								'%d completed task',
								'%d completed tasks',
								completedNative.length,
								'pandatask'
							),
							completedNative.length
						)}</summary>
						<ul>
							{ completedNative.map( ( task ) => (
								<li key={ task.workspace_key }>
									<button type="button" onClick={ () => onTaskAction( 'view', task ) }>
										<Icon name="circle-check" size={ 15 } /> { task.name }
									</button>
								</li>
							) ) }
						</ul>
					</details>
				) }
			</section>

			{ groups.external.length > 0 && (
				<section className="pandat69-project-external-section" aria-labelledby="pandatask-external-tasks-title">
					<header>
						<h4 id="pandatask-external-tasks-title">{__( 'Linked tasks', 'pandatask' )}</h4>
						<span>{ groups.external.length }</span>
					</header>
					<ExternalTaskList
						canManage={ canManage }
						onRemove={ removeReference }
						onTaskAction={ onTaskAction }
						onUpdate={ updateReference }
						references={ references }
						tasks={ groups.external }
					/>
				</section>
			) }

			{ groups.related.length > 0 && (
				<details className="pandat69-project-related-section">
					<summary>
						{__( 'Related tasks', 'pandatask' )}{' '}<span>{ groups.related.length }</span>
					</summary>
					<p>{__( 'Linked for background only. They do not appear in the flow map or the timeline.', 'pandatask' )}</p>
					<ExternalTaskList
						canManage={ canManage }
						onRemove={ removeReference }
						onTaskAction={ onTaskAction }
						onUpdate={ updateReference }
						references={ references }
						tasks={ groups.related }
					/>
				</details>
			) }
		</div>
	);
};

export default ProjectWorkspaceList;
