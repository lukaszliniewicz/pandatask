import React from 'react';
import '../../assets/scss/components/_projects.scss';
import { useProjects } from '../hooks/useProjects';
import { useProjectMutations } from '../hooks/useProjectMutations';
import { useTasks } from '../hooks/useTasks';
import Icon from './Icon';
import TaskList from './TaskList';
import ProjectIndex from './projects/ProjectIndex';
import ProjectWorkspace from './projects/ProjectWorkspace';
import { useConfirm, useToast } from './ui';
import { focusHeadingIfFocusLost, memberErrorMessage } from '../utils';
import ActiveFilters from './ActiveFilters';
import { getActiveFilterChips } from '../filterModel.mjs';
import { __, sprintf } from '@wordpress/i18n';

const UnassignedTasksView = ( { onBack, onTaskAction, privateOnly } ) => {
	const { data: tasks, isLoading, isError, error } = useTasks( {
		project: 'none',
		archived: false,
		status: 'open',
		onlyMyTasks: privateOnly,
	} );

	return (
		<section
			className="pandat69-project-unassigned"
			aria-labelledby="pandatask-unassigned-title"
		>
			<div className="pandat69-project-workspace-breadcrumb">
				<button type="button" onClick={ onBack }>
					<Icon name="chevron-left" size={ 15 } />{' '}{__( 'All projects', 'pandatask' )}
				</button>
			</div>
			<header className="pandat69-project-workspace-header">
				<div>
					<h3 id="pandatask-unassigned-title">{__( 'No project', 'pandatask' )}</h3>
					<p>
						{__( 'Open tasks that are not part of a project.', 'pandatask' )}
					</p>
				</div>
			</header>
			{ isLoading && (
				<div className="pandat69-loading">{__( 'Loading tasks with no project…', 'pandatask' )}</div>
			) }
			{ isError && (
				<div className="pandat69-error" role="alert">
					{ error?.message || __( 'Tasks with no project could not be loaded.', 'pandatask' ) }
				</div>
			) }
			{ ! isLoading && ! isError && (
				<TaskList
					tasks={ tasks || [] }
					onTaskAction={ onTaskAction }
					groupByProject={ false }
				/>
			) }
		</section>
	);
};

const ProjectsView = ( {
	onEditProject,
	onAddNote,
	onTaskAction,
	privateOnly,
	selectedProjectId,
	onSelectProject,
	currentProjectView,
	onProjectViewChange,
} ) => {
	const { data: projects, isLoading, isError, error } = useProjects(
		undefined,
		{ privateOnly }
	);
	const { deleteProject } = useProjectMutations();
	const askConfirm = useConfirm();
	const toast = useToast();
	const hasSelectedProject =
		Number.isInteger( Number( selectedProjectId ) ) &&
		Number( selectedProjectId ) > 0;
	const selectedProjectName = hasSelectedProject
		? projects?.find( ( project ) => String( project.id ) === String( selectedProjectId ) )?.name
		: null;
	const projectChips = getActiveFilterChips(
		{ project: selectedProjectId },
		{ hideStatusFilter: true, projectName: selectedProjectName }
	);
	const selectedChipRow = selectedProjectId !== 'all' ? (
		<ActiveFilters
			chips={ projectChips }
			onRemove={ () => onSelectProject( 'all' ) }
		/>
	) : null;

	const handleDelete = async ( project ) => {
		if ( deleteProject.isPending ) {
			return;
		}
		// The control that asked, to find this board for the focus fallback.
		const scope = document.activeElement;
		const confirmed = await askConfirm( {
			title: sprintf(
				/* translators: %s: project name. */
				__( 'Delete “%s”?', 'pandatask' ),
				project.name
			),
			description:
				__( 'This permanently deletes the project. Its tasks will have no project, and its assignments, references and note links are removed. Move or delete any subprojects first.', 'pandatask' ),
			confirmLabel: __( 'Delete', 'pandatask' ),
			tone: 'danger',
		} );
		if ( ! confirmed ) {
			return;
		}
		try {
			await deleteProject.mutateAsync( project.id );
			toast( sprintf(
				/* translators: %s: project name. */
				__( 'Deleted project “%s”.', 'pandatask' ),
				project.name
			) );
			focusHeadingIfFocusLost( scope );
			if ( String( selectedProjectId ) === String( project.id ) ) {
				onSelectProject( 'all' );
			}
		} catch ( mutationError ) {
			toast(
				memberErrorMessage(
					mutationError,
					__( 'Failed to delete the project. Try again.', 'pandatask' )
				)
			);
		}
	};

	if ( selectedProjectId === 'none' ) {
		return (
			<>
				{ selectedChipRow }
				<UnassignedTasksView
					onBack={ () => onSelectProject( 'all' ) }
					onTaskAction={ onTaskAction }
					privateOnly={ privateOnly }
				/>
			</>
		);
	}

	if ( hasSelectedProject ) {
		return (
			<>
			{ selectedChipRow }
			<ProjectWorkspace
				key={ selectedProjectId }
				projects={ projects || [] }
				onOpenProject={ onSelectProject }
				projectId={ Number( selectedProjectId ) }
				currentView={ currentProjectView }
				onViewChange={ onProjectViewChange }
				onBack={ () => onSelectProject( 'all' ) }
				onEditProject={ onEditProject }
				onDeleteProject={ handleDelete }
				isDeleting={ deleteProject.isPending }
				onTaskAction={ onTaskAction }
			/>
			</>
		);
	}

	if ( isLoading ) {
		return <div className="pandat69-loading">{__( 'Loading projects…', 'pandatask' )}</div>;
	}
	if ( isError ) {
		return (
			<div className="pandat69-error" role="alert">
				{ error?.message || __( 'Projects could not be loaded.', 'pandatask' ) }
			</div>
		);
	}

	return (
		<ProjectIndex
			projects={ projects || [] }
			onAddNote={ onAddNote }
			onAddProject={ () => onEditProject( null ) }
			onDeleteProject={ handleDelete }
			onEditProject={ onEditProject }
			onOpenProject={ onSelectProject }
			isDeleting={ deleteProject.isPending }
			onOpenUnassigned={ () => onSelectProject( 'none' ) }
		/>
	);
};

export default ProjectsView;
