import React, { Suspense, useMemo, useState } from "react";
import { useProjectReferenceMutations } from "../../hooks/useProjectReferenceMutations";
import { useProjectWorkspace } from "../../hooks/useProjectWorkspace";
import {
  PROJECT_WORKSPACE_VIEWS,
  toProjectVisualTasks,
} from "../../projectWorkspaceModel.mjs";
import { lazyWithRetry } from "../../utils/lazyWithRetry";
import {
  formatProjectTaskCounts,
  projectHierarchyRows,
  projectTaskCounts,
} from "../../projectHierarchyModel.mjs";
import Icon from "../Icon";
import ProjectReferenceDialog from "./ProjectReferenceDialog";
import ProjectWorkspaceList from "./ProjectWorkspaceList";
import NoteCollection from "../notes/NoteCollection";
import NoteDialog from "../notes/NoteDialog";
import Button from '../ui/Button';
import SegmentedControl from '../ui/SegmentedControl';
import LazyLoadBoundary from '../LazyLoadBoundary';
import { __, sprintf } from '@wordpress/i18n';

const ProjectFlowView = lazyWithRetry(() => import("./ProjectFlowView"));

const GanttView = lazyWithRetry(() => import("../GanttView"));

const EMPTY_TASKS = [];

const ProjectWorkspace = ({
  currentView,
  onBack,
  onEditProject,
  onDeleteProject,
  isDeleting,
  onTaskAction,
  onViewChange,
  projectId,
  projects = [],
  onOpenProject,
}) => {
  const workspaceQuery = useProjectWorkspace(projectId);
  const referenceMutations = useProjectReferenceMutations(projectId);
  const [isDescriptionExpanded, setIsDescriptionExpanded] = useState(false);
  const [isReferenceDialogOpen, setIsReferenceDialogOpen] = useState(false);
  const [isNoteDialogOpen, setIsNoteDialogOpen] = useState(false);
  const workspace = workspaceQuery.data;
  const project = workspace?.project;
  const tasks = workspace?.tasks || EMPTY_TASKS;
  const references = workspace?.references || [];
  const dependencies = workspace?.dependencies || [];
  const visualTasks = useMemo(() => toProjectVisualTasks(tasks), [tasks]);
  const hierarchy = projectHierarchyRows(projects).find((row) => Number(row.project.id) === Number(projectId));
  const canManage = project?.can_manage !== false;

  const handleTaskAction = (action, task) => {
    if (task.restricted || (!task.task_id && !task.canonical_task_id)) {
      return;
    }
    onTaskAction(action, {
      ...task,
      id: task.task_id || task.canonical_task_id,
    });
  };

  if (workspaceQuery.isLoading) {
    return <div className="pandat69-loading">{__( 'Loading project…', 'pandatask' )}</div>;
  }
  if (workspaceQuery.isError || !project) {
    return (
      <div className="pandat69-project-workspace-error" role="alert">
        <h3>{__( 'This project could not be opened.', 'pandatask' )}</h3>
        <p>
          {workspaceQuery.error?.message || __( 'The project may no longer exist.', 'pandatask' )}
        </p>
        <Button onClick={onBack}>
          {__( 'Back to projects', 'pandatask' )}
        </Button>
      </div>
    );
  }

  return (
    <section
      className="pandat69-project-workspace"
      aria-labelledby="pandatask-project-workspace-title"
    >
      <header className="pandat69-project-workspace-header">
        <nav className="pandat69-project-workspace-breadcrumb" aria-label={__( 'Breadcrumb', 'pandatask' )}>
          <ol>
            <li>
              <button type="button" onClick={onBack}>
                {__( 'Projects', 'pandatask' )}
              </button>
            </li>
            {hierarchy?.ancestors.map((ancestor) => (
              <li key={ancestor.id}>
                <span aria-hidden="true">›</span>
                <button type="button" onClick={() => onOpenProject(ancestor.id)}>
                  {ancestor.name}
                </button>
              </li>
            ))}
          </ol>
        </nav>
        <div className="pandat69-project-workspace-heading">
          <div className="pandat69-project-workspace-title">
            <h3 id="pandatask-project-workspace-title">{project.name}</h3>
            <div className="pandat69-project-workspace-meta">
              {project.board_display_name && (
                <span>
                  <Icon name="users" size={13} /> {project.board_display_name}
                </span>
              )}
              <span className={project.deadline ? "" : "is-muted"}>
                <Icon name="calendar" size={13} />
                {project.deadline
                  ? sprintf(
                      /* translators: %s: project deadline date. */
                      __( 'Due %s', 'pandatask' ),
                      project.deadline
                    )
                  : __( 'No project deadline', 'pandatask' )}
              </span>
              <span>{formatProjectTaskCounts(workspace.counts)}</span>
            </div>
          </div>
          {canManage && (
            <div className="pandat69-project-workspace-actions">
              <Button onClick={() => setIsNoteDialogOpen(true)}><Icon name="file" size={15} />{' '}{__( 'Create note', 'pandatask' )}</Button>
              <Button onClick={() => onEditProject({ parent_project_id: project.id, board_name: project.board_name })}><Icon name="plus" size={15} />{' '}{__( 'Add subproject', 'pandatask' )}</Button>
              <Button
                onClick={() => onEditProject(project)}
              >
                <Icon name="pencil" size={15} />{' '}{__( 'Edit project', 'pandatask' )}
              </Button>
              <Button variant="danger" pending={isDeleting} disabled={hierarchy?.children.length > 0} title={hierarchy?.children.length > 0 ? __( 'Move or delete subprojects first', 'pandatask' ) : __( 'Delete this project', 'pandatask' )} onClick={() => onDeleteProject(project)}><Icon name="trash" size={15} />{' '}{__( 'Delete project', 'pandatask' )}</Button>
              <Button
                onClick={() => setIsReferenceDialogOpen(true)}
              >
                <Icon name="link" size={15} />{' '}{__( 'Add linked task', 'pandatask' )}
              </Button>
            </div>
          )}
        </div>

        {project.description && (
          <div
            className={`pandat69-project-workspace-description ${
              isDescriptionExpanded ? "is-expanded" : ""
            }`}
          >
            <p>{project.description}</p>
            <button
              type="button"
              onClick={() => setIsDescriptionExpanded((expanded) => !expanded)}
              aria-expanded={isDescriptionExpanded}
            >
              {isDescriptionExpanded ? __( 'Show less', 'pandatask' ) : __( 'Show full overview', 'pandatask' )}
              <Icon
                name={isDescriptionExpanded ? "chevron-up" : "chevron-down"}
                size={14}
              />
            </button>
          </div>
        )}
      </header>

      {hierarchy?.children.length > 0 && (
        <section className="pandat69-project-children" aria-label={__( 'Subprojects', 'pandatask' )}>
          <h4>{__( 'Subprojects', 'pandatask' )}</h4>
          <ul>{hierarchy.children.map((child) => <li key={child.id}><button type="button" onClick={() => onOpenProject(child.id)}><Icon name="folder" size={15} /><span>{child.name}</span><span className="pandat69-project-child-count">{formatProjectTaskCounts(projectTaskCounts(child))}</span><Icon name="arrow-right" size={15} /></button></li>)}</ul>
        </section>
      )}
      <p className="pandat69-project-scope-hint">{__( 'Tasks below belong to this project. Open a subproject to see its tasks.', 'pandatask' )}</p>
      <nav className="pandat69-project-view-nav" aria-label={__( 'Project views', 'pandatask' )}>
        <SegmentedControl
          className="pandat69-project-view-switcher"
          ariaLabel={__( 'Project view', 'pandatask' )}
          value={currentView}
          onChange={onViewChange}
          options={PROJECT_WORKSPACE_VIEWS.map((view) => ({
            value: view.id,
            label: view.label,
            icon: <Icon name={view.icon} size={16} />,
          }))}
        />
        <p>
          {currentView === "list" &&
            __( 'Tasks in this project, plus tasks linked from elsewhere.', 'pandatask' )}
          {currentView === "flow" &&
            __( 'Which tasks wait on others, on a shared map you can pan and zoom.', 'pandatask' )}
          {currentView === "timeline" &&
            __( 'Tasks on a timeline, by start and deadline.', 'pandatask' )}
          {currentView === "materials" && __( 'Notes linked to this project.', 'pandatask' )}
        </p>
      </nav>

      <div
        id="pandatask-project-view-panel"
        className={`pandat69-project-view-panel view-${currentView}`}
      >
        {currentView === "materials" && <NoteCollection targetType="project" targetId={projectId} title={__( 'Project notes', 'pandatask' )} />}
        {currentView === "list" && (
          <ProjectWorkspaceList
            canManage={canManage}
            onTaskAction={handleTaskAction}
            referenceMutations={referenceMutations}
            references={references}
            tasks={tasks}
          />
        )}
        {currentView === "flow" && (
          <LazyLoadBoundary>
          <Suspense
            fallback={<div className="pandat69-loading">{__( 'Loading flow…', 'pandatask' )}</div>}
          >
            <ProjectFlowView
              projectId={projectId}
              canManage={project?.can_manage === true}
              dependencies={dependencies}
              onTaskAction={handleTaskAction}
              tasks={tasks}
            />
          </Suspense>
          </LazyLoadBoundary>
        )}
        {currentView === "timeline" && (
          <LazyLoadBoundary>
          <Suspense
            fallback={<div className="pandat69-loading">{__( 'Loading Gantt chart…', 'pandatask' )}</div>}
          >
            <GanttView tasks={visualTasks} onTaskAction={handleTaskAction} />
          </Suspense>
          </LazyLoadBoundary>
        )}
      </div>

      <ProjectReferenceDialog
        isOpen={isReferenceDialogOpen}
        onClose={() => setIsReferenceDialogOpen(false)}
        onSubmit={(data) => referenceMutations.addReference.mutateAsync(data)}
        project={project}
        tasks={tasks}
        references={references}
        isSaving={referenceMutations.addReference.isPending}
      />
      {isNoteDialogOpen && <NoteDialog defaults={{references: [{target_type: 'project', target_id: Number(projectId), title: project.name}]}} onClose={() => setIsNoteDialogOpen(false)} />}
    </section>
  );
};

export default ProjectWorkspace;
