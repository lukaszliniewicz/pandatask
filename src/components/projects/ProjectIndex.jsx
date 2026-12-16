import React from 'react';
import { formatProjectTaskCounts, projectHierarchyRows, projectTaskCounts } from '../../projectHierarchyModel.mjs';
import Icon from '../Icon';
import Button from '../ui/Button';
import { __, _n, sprintf } from '@wordpress/i18n';

const ProjectIndex = ( {
	projects,
	onAddProject,
	onAddNote,
	onDeleteProject,
	onEditProject,
	onOpenProject,
	onOpenUnassigned,
	isDeleting,
} ) => {
	// The board name only earns its place when the list mixes boards;
	// on one board it repeats the page heading under every project.
	const spansBoards = new Set( ( projects || [] ).map( ( project ) => project.board_name ) ).size > 1;
	return (
	<section className="pandat69-project-index" aria-labelledby="pandatask-project-index-title">
		<header className="pandat69-project-index-header">
			<div>
				<h3 id="pandatask-project-index-title">{__( 'Choose a project', 'pandatask' )}</h3>
				<p>
					{__( 'Open a project to see its tasks and notes in one place.', 'pandatask' )}
				</p>
			</div>
			<div className="pandat69-note-actions"><Button onClick={ onAddNote }><Icon name="file" />{' '}{__( 'Create note', 'pandatask' )}</Button><Button
				 className="pandat69-add-project-btn"
				onClick={ onAddProject }
			>
				<Icon name="plus" />{' '}{__( 'Create project', 'pandatask' )}
			</Button></div>
		</header>

		<ul className="pandat69-project-card-grid">
				{ projectHierarchyRows( projects ).filter( ( row ) => row.depth === 0 ).map( ( { project, children } ) => {
					return (
						<li key={ project.id } className="pandat69-project-card">
							<div className="pandat69-project-card-main">
								<div className="pandat69-project-card-meta">
									{ spansBoards && project.board_scope === 'group' && (
										<span>
											<Icon name="users" size={ 13 } />
											{ project.board_display_name }
										</span>
									) }
									<span className={ project.deadline ? '' : 'is-muted' }>
										<Icon name="calendar" size={ 13 } />
										{ project.deadline ? sprintf(
											/* translators: %s: project deadline date. */
											__( 'Due %s', 'pandatask' ),
											project.deadline
										) : __( 'No deadline', 'pandatask' ) }
									</span>
								</div>
								<button
									type="button"
									className="pandat69-project-card-link"
									onClick={ () => onOpenProject( project.id ) }
								>
									<span>{ project.name }</span>
									<Icon name="arrow-right" />
								</button>
								<p className="pandat69-project-card-description">
									{ project.description || __( 'No project overview yet.', 'pandatask' ) }
								</p>
							</div>
							{ children.length > 0 && (
                                <div className="pandat69-project-children">
                                    <h4>{sprintf(
                                        /* translators: %d: number of subprojects. */
                                        _n( '%d subproject', '%d subprojects', children.length, 'pandatask' ),
                                        children.length
                                    )}</h4>
                                    <ul>{ children.map( ( child ) => (
                                        <li key={child.id}><button type="button" onClick={() => onOpenProject(child.id)}><Icon name="folder" size={14} />{child.name}<Icon name="arrow-right" size={14} /></button></li>
                                    ) ) }</ul>
                                </div>
                            ) }
                            <footer className="pandat69-project-card-footer">
								<span>{ formatProjectTaskCounts( projectTaskCounts( project ) ) }</span>
								{ project.can_manage !== false && (
									<div className="pandat69-project-card-actions">
										<Button size="sm" iconOnly label={sprintf(
											/* translators: %s: project name. */
											__( 'Edit project %s', 'pandatask' ),
											project.name
										)}
											 className="pandat69-icon-button"
											onClick={ () => onEditProject( project ) }
											aria-label={sprintf(
												/* translators: %s: project name. */
												__( 'Edit project %s', 'pandatask' ),
												project.name
											)}
										>
											<Icon name="pencil" size={ 16 } />
										</Button>
										<Button size="sm" iconOnly variant="danger" label={sprintf(
											/* translators: %s: project name. */
											__( 'Delete project %s', 'pandatask' ),
											project.name
										)}
											 className="pandat69-icon-button"
											onClick={ () => onDeleteProject( project ) }
											pending={ isDeleting }
											aria-label={sprintf(
												/* translators: %s: project name. */
												__( 'Delete project %s', 'pandatask' ),
												project.name
											)}
										>
											<Icon name="trash" size={ 16 } />
										</Button>
									</div>
								) }
							</footer>
						</li>
					);
				} ) }
			<li className="pandat69-project-card pandat69-project-card-unassigned">
				<div className="pandat69-project-card-main">
					<div className="pandat69-project-card-meta">
						<span>
							<Icon name="inbox" size={ 13 } />{' '}{__( 'Tasks without a project', 'pandatask' )}
						</span>
					</div>
					<button
						type="button"
						className="pandat69-project-card-link"
						onClick={ onOpenUnassigned }
					>
						<span>{__( 'No project', 'pandatask' )}</span>
						<Icon name="arrow-right" />
					</button>
					<p className="pandat69-project-card-description">
						{__( 'Tasks that are not part of a project. Put a task into a project when it belongs with other work.', 'pandatask' )}
					</p>
				</div>
				<footer className="pandat69-project-card-footer">
					<span>{__( 'Review and organise', 'pandatask' )}</span>
				</footer>
			</li>
		</ul>
	</section>
	);
};

export default ProjectIndex;
