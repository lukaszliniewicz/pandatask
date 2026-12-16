import React, {
  useCallback,
  useEffect,
  useId,
  useMemo,
  useRef,
  useState,
} from "react";
import { createPortal } from "react-dom";
import {
  Background,
  MarkerType,
  ReactFlow,
  ReactFlowProvider,
  useNodesInitialized,
  useReactFlow,
  useViewport,
} from "@xyflow/react";
import "@xyflow/react/dist/base.css";
import "../../../assets/scss/components/_project-flow.scss";
import {
  buildProjectFlowFocus,
  buildProjectFlowModel,
} from "../../projectWorkspaceModel.mjs";
import {
  FLOW_CARD_WIDTH,
  FLOW_POSITION_LIMIT,
  flowGroupHeight,
  flowGroupIsExpanded,
  getFlowEdges,
  getFlowPositions,
} from "../../projectFlowCanvasModel.mjs";
import { useProjectFlowLayout } from "../../hooks/useProjectFlowLayout";
import { useProjectFlowDraft } from "../../hooks/useProjectFlowDraft";
import { useProjectFlowFullscreen } from "../../hooks/useProjectFlowFullscreen";
import Icon from "../Icon";
import { Button, SegmentedControl } from "../ui";
import ProjectFlowGroup from "./ProjectFlowGroup";
import ProjectFlowEdge from "./ProjectFlowEdge";
import Select from '../ui/Select';
import TextInput from '../ui/TextInput';
import { __, _n, sprintf } from '@wordpress/i18n';

const NODE_TYPES = { projectGroup: ProjectFlowGroup };
const EDGE_TYPES = { projectDependency: ProjectFlowEdge };
const GRID = [16, 16];
const EXTENT = [
  [-FLOW_POSITION_LIMIT, -FLOW_POSITION_LIMIT],
  [FLOW_POSITION_LIMIT, FLOW_POSITION_LIMIT],
];
const clamp = (coordinate) =>
  Math.max(-FLOW_POSITION_LIMIT, Math.min(FLOW_POSITION_LIMIT, coordinate));
const duration = () =>
  window.matchMedia("(prefers-reduced-motion: reduce)").matches ? 0 : 180;

// Keep initial fitting stable while onMove updates the parent viewport ref.
// A fullscreen remount restores the viewer's viewport instead of fitting again.
const FlowDiagram = ({ viewportRef, ...props }) => {
  const [initialViewport] = useState(() => viewportRef.current);
  const initialized = useNodesInitialized();
  const { fitView, setViewport, viewportInitialized } = useReactFlow();
  const positioned = useRef(false);
  useEffect(() => {
    if (!initialized || !viewportInitialized || positioned.current) return;
    positioned.current = true;
    if (initialViewport) setViewport(initialViewport);
    else fitView({ padding: 0.15, maxZoom: 1 });
  }, [fitView, initialized, initialViewport, setViewport, viewportInitialized]);
  return (
    <ReactFlow
      {...props}
      defaultViewport={initialViewport || { x: 0, y: 0, zoom: 1 }}
    />
  );
};

const ProjectFlowCanvas = ({
  tasks,
  dependencies,
  layout,
  canManage,
  onTaskAction,
  onSave,
  onReload,
  initialDraft,
  onDraftChange,
}) => {
  const {
    editor,
    dispatch,
    arranging,
    presentation,
    dirty,
    conflict,
    saving,
    savingRef,
    saveError,
    notice,
    setNotice,
    startArrangement,
    discardArrangement,
    saveArrangement,
    reloadArrangement,
  } = useProjectFlowDraft({
    canManage,
    layout,
    initialDraft,
    onDraftChange,
    onSave,
    onReload,
  });
  const { fullscreen, setFullscreen, fullscreenButton, fullscreenDialog } =
    useProjectFlowFullscreen();
  const [filter, setFilter] = useState("all");
  const [localDensity, setLocalDensity] = useState(null);
  const [expansion, setExpansion] = useState({});
  const [focusedKey, setFocusedKey] = useState("");
  const [inspectedEdge, setInspectedEdge] = useState(null);
  const [allRelations, setAllRelations] = useState(false);
  const [search, setSearch] = useState("");
  const [pendingFind, setPendingFind] = useState("");
  const currentViewport = useViewport();
  const zoom = currentViewport.zoom;
  const [measurements, setMeasurements] = useState({});
  const flow = useRef(null);
  const section = useRef(null);
  const viewport = useRef(null);
  const searchId = useId();
  useEffect(() => {
    viewport.current = currentViewport;
  }, [currentViewport]);
  const density = arranging
    ? presentation.density
    : localDensity || presentation.density;
  const allModel = useMemo(
    () => buildProjectFlowModel(tasks, dependencies),
    [tasks, dependencies],
  );
  const model = useMemo(
    () =>
      arranging || filter === "all"
        ? allModel
        : buildProjectFlowModel(tasks, dependencies, filter),
    [allModel, arranging, dependencies, filter, tasks],
  );
  const positions = useMemo(
    () => getFlowPositions(allModel, presentation),
    [allModel, presentation],
  );
  const focus = useMemo(
    () => buildProjectFlowFocus(allModel, focusedKey),
    [allModel, focusedKey],
  );
  const diagramEdges = useMemo(
    () => getFlowEdges(model, density, expansion),
    [density, expansion, model],
  );
  const canonicalRelations = useMemo(
    () =>
      getFlowEdges(allModel, "expanded").flatMap((edge) => edge.data.relations),
    [allModel],
  );
  const relations = allRelations
    ? canonicalRelations
    : inspectedEdge
    ? canonicalRelations.filter((relation) =>
        inspectedEdge.includes(relation.id),
      )
    : focusedKey
    ? canonicalRelations.filter((relation) => focus.edgeIds.has(relation.id))
    : [];
  const showingRelations = Boolean(allRelations || inspectedEdge || focusedKey);
  const matches = search.trim()
    ? allModel.nodes
        .filter(
          (node) =>
            !node.task.restricted &&
            `${node.task.name} #${
              node.task.task_id || node.task.canonical_task_id || node.task.id || ""
            }`
              .toLowerCase()
              .includes(search.trim().toLowerCase()),
        )
        .slice(0, 8)
    : [];

  useEffect(() => {
    const handleKey = (event) => {
      if (document.querySelector(".pandat69-react-modal[open]")) return;
      if (event.key === "Escape") {
        event.preventDefault();
        if (search) setSearch("");
        else if (showingRelations) {
          setFocusedKey("");
          setInspectedEdge(null);
          setAllRelations(false);
        } else if (fullscreen) setFullscreen(false);
      }
    };
    document.addEventListener("keydown", handleKey);
    return () => document.removeEventListener("keydown", handleKey);
  }, [fullscreen, search, showingRelations, setFullscreen]);
  useEffect(() => {
    if (!pendingFind) return undefined;
    const frame = requestAnimationFrame(() => {
      flow.current?.fitView({
        nodes: [{ id: pendingFind }],
        padding: 0.6,
        maxZoom: 1.1,
        duration: duration(),
      });
      setPendingFind("");
    });
    return () => cancelAnimationFrame(frame);
  }, [pendingFind]);

  const openTask = useCallback(
    (task) => {
      if (!task.restricted) onTaskAction("view", task);
    },
    [onTaskAction],
  );
  const focusTask = useCallback((key) => {
    setInspectedEdge(null);
    setAllRelations(false);
    setFocusedKey((current) => (current === key ? "" : key));
  }, []);
  const expandGroup = useCallback(
    (key, expanded) =>
      setExpansion((current) => ({ ...current, [key]: expanded })),
    [],
  );
  const changeAccent = useCallback(
    (key, accent) => {
      if (!arranging || savingRef.current) return;
      const accents = { ...editor.present.accents };
      if (accent === "default") delete accents[key];
      else accents[key] = accent;
      dispatch({
        type: "change",
        presentation: { ...editor.present, accents },
      });
    },
    [arranging, editor.present, dispatch, savingRef],
  );
  const nudgeGroup = useCallback(
    (key, x, y) => {
      if (!arranging || savingRef.current) return;
      const position = {
        x: clamp(positions[key].x + x),
        y: clamp(positions[key].y + y),
      };
      dispatch({ type: "move", positions: { [key]: position } });
      setNotice(
        sprintf(
          /* translators: 1: horizontal position, 2: vertical position. */
          __( 'Task group moved to %1$s, %2$s.', 'pandatask' ),
          Math.round(position.x),
          Math.round(position.y)
        ),
      );
    },
    [arranging, positions, dispatch, savingRef, setNotice],
  );
  const nodes = useMemo(
    () =>
      model.groups.map((group) => {
        const expanded = flowGroupIsExpanded(group.key, density, expansion);
        return {
          id: group.key,
          type: "projectGroup",
          position: positions[group.key],
          measured: measurements[group.key],
          width: FLOW_CARD_WIDTH,
          height: flowGroupHeight(group, expanded),
          className:
            focusedKey &&
            !group.members.some((member) => focus.taskKeys.has(member.key))
              ? "is-dimmed"
              : "",
          dragHandle: ".pandat69-project-flow-drag-handle",
          draggable: arranging && !saving,
          connectable: false,
          focusable: false,
          selectable: false,
          deletable: false,
          zIndex: expanded && density === "compact" ? 5 : 1,
          style: {
            // Browsing still needs card buttons when node dragging is disabled.
            pointerEvents: "all",
            width: FLOW_CARD_WIDTH,
            height: flowGroupHeight(group, expanded),
          },
          data: {
            group,
            expanded,
            arranging,
            busy: saving,
            accent: presentation.accents[group.key] || "default",
            onExpand: expandGroup,
            onFocus: focusTask,
            onOpen: openTask,
            onAccent: changeAccent,
            onNudge: nudgeGroup,
            focusedKeys: focus.taskKeys,
          },
        };
      }),
    [
      arranging,
      changeAccent,
      density,
      expandGroup,
      expansion,
      focus.taskKeys,
      focusTask,
      focusedKey,
      model.groups,
      measurements,
      nudgeGroup,
      openTask,
      positions,
      presentation.accents,
      saving,
    ],
  );
  const edges = useMemo(
    () =>
      diagramEdges.map((edge) => {
        const highlighted = edge.data.relations.some((relation) =>
          focus.edgeIds.has(relation.id),
        );
        return {
          ...edge,
          selectable: true,
          focusable: true,
          deletable: false,
          reconnectable: false,
          ariaLabel: edge.data.relations
            .map((relation) =>
              sprintf(
                /* translators: 1: task name, 2: task it waits on. */
                __( '%1$s waits on %2$s', 'pandatask' ),
                relation.toTask.name,
                relation.fromTask.name
              ),
            )
            .join("; "),
          markerEnd: {
            type: MarkerType.ArrowClosed,
            width: 18,
            height: 18,
            color: highlighted ? "var(--pandatask-color-link)" : "var(--pandatask-color-control-border)",
          },
          style: {
            stroke: highlighted ? "var(--pandatask-color-link)" : "var(--pandatask-color-control-border)",
            strokeWidth: highlighted ? 2.4 : 1.5,
            opacity: focusedKey && !highlighted ? 0.18 : 1,
          },
        };
      }),
    [diagramEdges, focus.edgeIds, focusedKey],
  );
  const onNodesChange = useCallback(
    (changes) => {
      const dimensions = changes.filter(
        (change) => change.type === "dimensions" && change.dimensions,
      );
      if (dimensions.length) {
        setMeasurements((current) => {
          const changed = dimensions.filter(
            (change) =>
              current[change.id]?.width !== change.dimensions.width ||
              current[change.id]?.height !== change.dimensions.height,
          );
          return changed.length
            ? {
                ...current,
                ...Object.fromEntries(
                  changed.map((change) => [change.id, change.dimensions]),
                ),
              }
            : current;
        });
      }
      if (!arranging || savingRef.current) return;
      const moved = {};
      for (const change of changes) {
        if (
          change.type === "position" &&
          Number.isFinite(change.position?.x) &&
          Number.isFinite(change.position?.y)
        )
          moved[change.id] = {
            x: clamp(change.position.x),
            y: clamp(change.position.y),
          };
      }
      if (Object.keys(moved).length)
        dispatch({ type: "move", positions: moved });
    },
    [arranging, dispatch, savingRef],
  );

  const startArrange = () => {
    startArrangement(positions);
    setLocalDensity(null);
    setExpansion({});
    setFilter("all");
  };
  const cancelArrange = async () => {
    if (await discardArrangement()) setExpansion({});
  };
  const saveLayout = async () => {
    if (await saveArrangement(positions, allModel.nodes.map((node) => node.key))) {
      setLocalDensity(null);
      setExpansion({});
    }
  };
  const reloadShared = async () => {
    if (await reloadArrangement()) setExpansion({});
  };
  const changeDensity = (next) => {
    if (arranging)
      dispatch({
        type: "change",
        presentation: { ...editor.present, density: next },
      });
    else setLocalDensity(next);
    setExpansion({});
  };
  const findTask = (node) => {
    setFilter("all");
    setSearch("");
    setInspectedEdge(null);
    setAllRelations(false);
    setFocusedKey(node.key);
    setExpansion((current) => ({ ...current, [node.groupKey]: true }));
    setPendingFind(node.groupKey);
  };
  const fitAll = () =>
    flow.current?.fitView({ padding: 0.15, maxZoom: 1, duration: duration() });
  const inspect = (edge) => {
    setInspectedEdge(edge.data.relations.map((relation) => relation.id));
    setFocusedKey("");
    setAllRelations(false);
  };
  const clearFocus = () => {
    setFocusedKey("");
    setInspectedEdge(null);
    setAllRelations(false);
  };
  const renderRelationTask = (task) =>
    task.restricted ? (
      <span>{task.name}</span>
    ) : (
      <Button variant="quiet" size="sm" className="pandat69-flow-relation-button" onClick={() => openTask(task)}>
        {task.name}
      </Button>
    );

  const canvas = (
    <section
      className={`pandat69-project-flow ${fullscreen ? "is-fullscreen" : ""} ${
        arranging ? "is-arranging" : ""
      }`}
      ref={section}
      aria-label={__( 'Project flow', 'pandatask' )}
    >
      <div className="pandat69-flow-toolbar">
        <div className="pandat69-flow-toolbar-heading">
          <div>
            <h4>{arranging ? __( 'Arrange the shared view', 'pandatask' ) : __( 'Project flow', 'pandatask' )}</h4>
            <p>
              {arranging
                ? __( 'Changes stay in your draft until you save for everyone.', 'pandatask' )
                : __( 'A shared map of the project and which tasks wait on others.', 'pandatask' )}
            </p>
          </div>
          <div className="pandat69-flow-actions">
            {arranging ? (
              <>
                <Button disabled={saving} onClick={cancelArrange}>
                  {__( 'Cancel', 'pandatask' )}
                </Button>
                <Button
                  variant="primary"
                  disabled={saving || conflict}
                  onClick={saveLayout}
                >
                  {saving ? __( 'Saving…', 'pandatask' ) : __( 'Save for everyone', 'pandatask' )}
                </Button>
              </>
            ) : (
              canManage && (
                <Button variant="primary" onClick={startArrange} icon={<Icon name="grip" size={15} />}>
                  {__( 'Arrange', 'pandatask' )}
                </Button>
              )
            )}
            <Button
              ref={fullscreenButton}
              size="sm"
              iconOnly
              label={
                fullscreen
                  ? __( 'Exit focus mode', 'pandatask' )
                  : __( 'Open flow in focus mode', 'pandatask' )
              }
              icon={<Icon name={fullscreen ? "minimize" : "maximize"} size={16} />}
              onClick={() => setFullscreen((current) => !current)}
            />
          </div>
        </div>
        <div className="pandat69-flow-tools">
          <SegmentedControl
            ariaLabel={
              arranging ? __( 'Default density for everyone', 'pandatask' ) : __( 'Task density', 'pandatask' )
            }
            value={density}
            onChange={changeDensity}
            options={[
              { value: "expanded", label: __( 'Expanded', 'pandatask' ), disabled: saving },
              { value: "compact", label: __( 'Compact', 'pandatask' ), disabled: saving },
            ]}
          />
          {arranging ? (
            <div className="pandat69-flow-actions">
              <Button
                size="sm"
                iconOnly
                label={__( 'Undo arrangement change', 'pandatask' )}
                icon={<Icon name="undo" size={15} />}
                disabled={saving || !editor.past.length}
                onClick={() => dispatch({ type: "undo" })}
              />
              <Button
                size="sm"
                iconOnly
                label={__( 'Redo arrangement change', 'pandatask' )}
                icon={<Icon name="redo" size={15} />}
                disabled={saving || !editor.future.length}
                onClick={() => dispatch({ type: "redo" })}
              />
              <Button
                disabled={saving}
                onClick={() => {
                  dispatch({
                    type: "change",
                    presentation: {
                      ...editor.present,
                      positions: getFlowPositions(
                        allModel,
                        editor.present,
                        false,
                      ),
                    },
                  });
                  setExpansion({});
                }}
              >
                {__( 'Auto-arrange', 'pandatask' )}
              </Button>
            </div>
          ) : (
            <label className="pandat69-flow-filter">
              <span className="pandat69-visually-hidden">{__( 'Filter tasks', 'pandatask' )}</span>
              <Select
                size="sm"
                value={filter}
                onChange={(event) => setFilter(event.target.value)}
              >
                <option value="all">{__( 'All tasks', 'pandatask' )}</option>
                <option value="open">{__( 'Open tasks', 'pandatask' )}</option>
                <option value="blocked">{__( 'Waiting on another task', 'pandatask' )}</option>
              </Select>
            </label>
          )}
          <Button
            size="sm"
            aria-pressed={allRelations}
            onClick={() => {
              setAllRelations((current) => !current);
              setFocusedKey("");
              setInspectedEdge(null);
            }}
          >
            {sprintf(
              /* translators: %d: number of relations. */
              __( 'Relations (%d)', 'pandatask' ),
              canonicalRelations.length
            )}
          </Button>
          <div className="pandat69-flow-zoom">
            <Button
              size="sm"
              iconOnly
              label={__( 'Zoom out', 'pandatask' )}
              icon={<Icon name="minus" size={14} />}
              onClick={() => flow.current?.zoomOut({ duration: duration() })}
            />
            <Button
              size="sm"
              onClick={fitAll}
              title={__( 'Fit all tasks in view', 'pandatask' )}
            >
              {sprintf(
                /* translators: %s: zoom percentage. */
                __( 'Fit · %s%%', 'pandatask' ),
                Math.round(zoom * 100)
              )}
            </Button>
            <Button
              size="sm"
              iconOnly
              label={__( 'Zoom in', 'pandatask' )}
              icon={<Icon name="plus" size={14} />}
              onClick={() => flow.current?.zoomIn({ duration: duration() })}
            />
          </div>
          <form
            className="pandat69-flow-search"
            onSubmit={(event) => {
              event.preventDefault();
              if (matches[0]) findTask(matches[0]);
            }}
            role="search"
          >
            <label htmlFor={searchId} className="pandat69-visually-hidden">
              {__( 'Search for a task in this project', 'pandatask' )}
            </label>
            <Icon name="search" size={14} />
            <TextInput
              id={searchId}
              value={search}
              onChange={(event) => setSearch(event.target.value)}
              placeholder={__( 'Search for a task…', 'pandatask' )}
              autoComplete="off"
            />
            {search.trim() && (
              <ul className="pandat69-flow-search-results">
                {matches.length ? (
                  matches.map((node) => (
                    <li key={node.key}>
                      <Button variant="quiet" size="sm" className="pandat69-flow-search-result-button" onClick={() => findTask(node)}>
                        {node.task.name}
                      </Button>
                    </li>
                  ))
                ) : (
                  <li>{__( 'No matching tasks', 'pandatask' )}</li>
                )}
              </ul>
            )}
          </form>
        </div>
      </div>
      {(conflict || saveError) && (
        <div className="pandat69-flow-message is-error" role="alert">
          <span>
            {conflict
              ? __( 'The shared view was updated while this draft was open. Your draft is still here; load the latest version before arranging again.', 'pandatask' )
              : sprintf(
                  /* translators: %s: error message. */
                  __( '%s Your draft has been kept.', 'pandatask' ),
                  saveError.message || __( 'The layout could not be saved.', 'pandatask' )
                )}
          </span>
          {conflict && (
            <Button size="sm" onClick={reloadShared}>
              {__( 'Load latest shared view', 'pandatask' )}
            </Button>
          )}
        </div>
      )}
      {showingRelations && (
        <aside
          className="pandat69-flow-relations"
          aria-label={__( 'Tasks waiting on others', 'pandatask' )}
        >
          <div className="pandat69-flow-relations-heading">
            <strong>
              {sprintf(
                /* translators: %d: number of waiting-on links. */
                _n( '%d waiting-on link', '%d waiting-on links', relations.length, 'pandatask' ),
                relations.length
              )}
            </strong>
            {focusedKey && (
              <Button
                size="sm"
                onClick={() =>
                  flow.current?.fitView({
                    nodes: nodes.filter((node) =>
                      node.data.group.members.some((member) =>
                        focus.taskKeys.has(member.key),
                      ),
                    ),
                    padding: 0.3,
                    maxZoom: 1,
                    duration: duration(),
                  })
                }
              >
                {__( 'Fit highlighted tasks', 'pandatask' )}
              </Button>
            )}
            <Button size="sm" onClick={clearFocus}>
              {__( 'Clear highlight', 'pandatask' )}
            </Button>
          </div>
          {relations.length ? (
            <ul>
              {relations.map((relation) => (
                <li key={relation.id}>
                  {renderRelationTask(relation.toTask)}
                  <span>{__( 'waits on', 'pandatask' )}</span>
                  {renderRelationTask(relation.fromTask)}
                </li>
              ))}
            </ul>
          ) : (
            <p>{__( 'No tasks waiting on others for this selection.', 'pandatask' )}</p>
          )}
        </aside>
      )}
      <div className="pandat69-flow-viewport">
        <FlowDiagram
          viewportRef={viewport}
          nodes={nodes}
          edges={edges}
          nodeTypes={NODE_TYPES}
          edgeTypes={EDGE_TYPES}
          onNodesChange={onNodesChange}
          onNodeDragStart={() => dispatch({ type: "drag-start" })}
          onNodeDragStop={() => dispatch({ type: "drag-end" })}
          onEdgeClick={(event, edge) => inspect(edge)}
          onSelectionChange={(selection) => {
            if (selection.edges[0]) inspect(selection.edges[0]);
          }}
          onInit={(instance) => {
            flow.current = instance;
          }}
          onMove={(event, nextViewport) => {
            viewport.current = nextViewport;
          }}
          fitViewOptions={{ padding: 0.15, maxZoom: 1 }}
          nodesDraggable={arranging && !saving}
          nodesConnectable={false}
          edgesReconnectable={false}
          nodesFocusable={false}
          edgesFocusable
          elementsSelectable={false}
          deleteKeyCode={null}
          selectionKeyCode={null}
          multiSelectionKeyCode={null}
          snapToGrid
          snapGrid={GRID}
          nodeExtent={EXTENT}
          panOnDrag
          panOnScroll
          zoomOnScroll={false}
          zoomOnPinch
          minZoom={0.2}
          maxZoom={1.6}
          aria-label={__( 'Project task diagram', 'pandatask' )}
        >
          <Background gap={18} color="var(--pandatask-color-border)" />
        </FlowDiagram>
        {!nodes.length && (
          <p className="pandat69-flow-empty">{__( 'No tasks match this view.', 'pandatask' )}</p>
        )}
      </div>
      <div className="pandat69-flow-footer">
        <span>
          {arranging
            ? sprintf(
                /* translators: %s: arrangement state (Unsaved arrangement or Shared arrangement). */
                __( '%s · Density and header colours save for everyone. Drag a grip to move a task group.', 'pandatask' ),
                dirty ? __( 'Unsaved arrangement', 'pandatask' ) : __( 'Shared arrangement', 'pandatask' )
              )
            : __( 'Pan, zoom, and expand freely. Arrows show which task waits on another.', 'pandatask' )}
        </span>
        <span role="status" aria-live="polite">
          {notice}
        </span>
      </div>
    </section>
  );
  return fullscreen
    ? createPortal(
        <dialog
          className="pandat69-root pandat69-project-flow-portal"
          ref={fullscreenDialog}
          onCancel={(event) => {
            event.preventDefault();
            setFullscreen(false);
          }}
          onClose={() => setFullscreen(false)}
          aria-label={__( 'Project flow in focus mode', 'pandatask' )}
        >
          {canvas}
        </dialog>,
        document.body,
      )
    : canvas;
};

const ProjectFlowView = ({
  projectId,
  canManage,
  tasks,
  dependencies,
  onTaskAction,
}) => {
  const { query, save, draft, storeDraft } = useProjectFlowLayout(projectId);
  if (query.isPending)
    return (
      <p className="pandat69-project-loading" role="status">
        {__( 'Loading shared flow…', 'pandatask' )}
      </p>
    );
  if (!query.data || [401, 403, 404].includes(query.error?.status))
    return (
      <div className="pandat69-project-loading" role="alert">
        <p>{query.error?.message || __( 'The shared flow could not be loaded.', 'pandatask' )}</p>
        <Button size="sm" onClick={() => query.refetch()}>
          {__( 'Retry', 'pandatask' )}
        </Button>
      </div>
    );
  return (
    <ReactFlowProvider key={projectId}>
      <ProjectFlowCanvas
        tasks={tasks}
        dependencies={dependencies}
        layout={query.data}
        canManage={canManage === true}
        onTaskAction={onTaskAction}
        onSave={save.mutateAsync}
        onReload={query.refetch}
        initialDraft={draft}
        onDraftChange={storeDraft}
      />
    </ReactFlowProvider>
  );
};

export default ProjectFlowView;
