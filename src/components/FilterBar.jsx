import React, { useId, useRef, useState } from 'react';
import { useConfig } from '../context/ConfigContext';
import { useProjects } from '../hooks/useProjects';
import Icon from './Icon';
import { Menu, MenuItem } from './ui';
import DependencyFilter from './DependencyFilter';
import { Switch } from './ui';
import { useTaskStatuses, statusIsActive } from '../hooks/useTaskStatuses';
import Button from './ui/Button';
import Select from './ui/Select';
import SearchInput from './ui/SearchInput';
import ActiveFilters from './ActiveFilters';
import {
	DEFAULT_FILTERS,
	DEFAULT_SORT,
	countNonDefaultFilters,
	differsFromDefaults,
	getActiveFilterChips,
} from '../filterModel.mjs';
import { __, _n, sprintf } from '@wordpress/i18n';

const SORT_OPTIONS = [
    { value: 'name_asc', label: __( 'Name (A-Z)', 'pandatask' ) },
    { value: 'project_name_asc', label: __( 'Project (A-Z)', 'pandatask' ) },
    { value: 'priority_desc', label: __( 'Priority (high)', 'pandatask' ) },
    { value: 'deadline_asc', label: __( 'Deadline (soon)', 'pandatask' ) },
    { value: 'created_at_desc', label: __( 'Newest first', 'pandatask' ) },
];

// The shared Menu owns the trigger semantics, arrow-key roving,
// type-ahead, Escape with focus return, ArrowDown on the closed
// trigger, and Tab moving on to the next control after the trigger.
const Dropdown = ({ icon, title, value, options, onChange, isActive = false, activeCount = 0, ariaLabel, triggerRef, onOpenChange }) => {
    const [open, setOpen] = useState(false);
    const accessibleLabel = ariaLabel || title;

    return (
        <div className="pandat69-icon-filter">
            <Menu
                label={title}
                align="end"
                open={open}
                onOpenChange={(next) => { setOpen(next); onOpenChange?.(next); }}
                trigger={(
                    <Button ref={triggerRef} size="sm" iconOnly label={accessibleLabel}
                         className={`pandat69-icon-button ${isActive ? 'active' : ''}`}
                        title={accessibleLabel}
                        aria-label={accessibleLabel}
                        aria-pressed={isActive ? true : undefined}
                    >
                        <Icon name={icon} />
                        {activeCount > 0 && (
                            <span className="pandat69-filter-count" aria-hidden="true">{activeCount}</span>
                        )}
                    </Button>
                )}
            >
                {options.map((option) => (
                    <MenuItem
                        key={option.value}
                        checked={value === option.value}
                        onClick={() => onChange(option.value)}
                    >
                        {option.label}
                    </MenuItem>
                ))}
            </Menu>
        </div>
    );
};

const FilterBar = ({
    filters,
    onFilterChange,
    hideProjectSelect = false,
    hideStatusFilter = false,
    hideDependencyFilter = false,
    showSubtaskToggle,
    onToggleSubtasks,
    allSubtasksExpanded,
    showProjectGrouping,
    groupByProject,
    onToggleProjectGrouping,
}) => {
    const { boardName } = useConfig();
    // Statuses are read only when the status filter first opens (I-22):
    // a board load must not spend a request on a menu nobody opened.
    // Until then the hook serves the defaults, and whatever the board
    // itself has already loaded for its views stays in the shared cache.
    const [statusFilterOpened, setStatusFilterOpened] = useState(false);
    const { statuses } = useTaskStatuses(undefined, { enabled: statusFilterOpened });
    const statusOptions = [
        { value: 'open', label: __( 'Open tasks', 'pandatask' ) },
        { value: '', label: __( 'All statuses', 'pandatask' ) },
        // An archived status nothing uses only clutters the list; one that
        // still has tasks stays, labelled, so those tasks remain reachable.
        ...statuses
            .filter(status => statusIsActive(status) || Number(status.task_count ?? 1) > 0)
            .map(status => ({ value: status.key, label: statusIsActive(status) ? status.label : sprintf(
                /* translators: %s: status label. */
                __( '%s (archived)', 'pandatask' ),
                status.label
            ) })),
    ];
    const isUserBoard = boardName?.startsWith('user_');
    const { data: projects } = useProjects(undefined, {
        privateOnly: isUserBoard && filters.onlyMyTasks,
    });
    const projectFilterId = useId();
    const sortTriggerRef = useRef(null);
    const statusTriggerRef = useRef(null);
    const activeCount = countNonDefaultFilters(filters);
    const selectedProjectName = filters.project && filters.project !== 'all' && filters.project !== 'none'
        ? projects?.find((project) => String(project.id) === String(filters.project))?.name
        : null;
    const activeChips = getActiveFilterChips(filters, {
        statusOptions,
        projectName: selectedProjectName,
        isUserBoard,
        hideStatusFilter,
    });
    const statusButtonLabel = activeCount > 0
        ? sprintf(
            /* translators: %d: number of active filters. */
            _n( 'Filter by status, %d active filter', 'Filter by status, %d active filters', activeCount, 'pandatask' ),
            activeCount
        )
        : __( 'Filter by status', 'pandatask' );

    const resetFilters = () => {
        Object.entries(DEFAULT_FILTERS)
            .filter(([key]) => key !== 'archived')
            .forEach(([key, value]) => onFilterChange(key, value));
    };

    return (
        <>
        <div className="pandat69-filters">
            <div className="pandat69-filter-group-left">
                <SearchInput
                    placeholder={__( 'Search tasks…', 'pandatask' )}
                    aria-label={__( 'Search tasks', 'pandatask' )}
                    value={filters.search || ''}
                    onChange={(e) => onFilterChange('search', e.target.value)}
                />
            </div>

            <div className="pandat69-filter-group-right">
                {!hideDependencyFilter && <DependencyFilter active={filters.dependencyBlockedOnly} onChange={value => onFilterChange('dependencyBlockedOnly', value)} />}
                {/* Sorting Icon */}
                <Dropdown
                    icon="arrow-down-up"
                    title={__( 'Sort tasks', 'pandatask' )}
                    value={filters.sort}
                    onChange={(val) => onFilterChange('sort', val)}
                    options={SORT_OPTIONS}
                    triggerRef={sortTriggerRef}
                    isActive={(filters.sort ?? DEFAULT_SORT) !== DEFAULT_SORT}
                />

                {/* Kanban and Gantt have their own visibility controls. */}
                {!hideStatusFilter && <Dropdown
                    icon="list-filter"
                    title={__( 'Filter by status', 'pandatask' )}
                    value={filters.status}
                    onOpenChange={(next) => { if (next) setStatusFilterOpened(true); }}
                    onChange={(val) => onFilterChange('status', val)}
                    options={statusOptions}
                    triggerRef={statusTriggerRef}
                    isActive={activeCount > 0}
                    activeCount={activeCount}
                    ariaLabel={statusButtonLabel}
                />}

                {!hideProjectSelect && (
                    <>
                    <label className="pandat69-visually-hidden" htmlFor={projectFilterId}>{__( 'Filter tasks by project', 'pandatask' )}</label>
                    <Select
                        id={projectFilterId}
                        className="pandat69-project-filter-select"
                        value={filters.project}
                        onChange={(e) => onFilterChange('project', e.target.value)}
                        style={{maxWidth: '150px'}}
                    >
                        <option value="all">{__( 'All projects', 'pandatask' )}</option>
                        <option value="none">{__( 'No project', 'pandatask' )}</option>
                        {projects?.map(p => <option key={p.id} value={p.id}>{p.name}</option>)}
                    </Select>
                    </>
                )}

                {showProjectGrouping && (
                    <div className="pandat69-icon-filter">
                        <Button size="sm" iconOnly label={groupByProject ? __( 'Disable project grouping', 'pandatask' ) : __( 'Group tasks by project', 'pandatask' )}
                             className={`pandat69-icon-button ${groupByProject ? 'active' : ''}`}
                            onClick={onToggleProjectGrouping}
                            title={groupByProject ? __( 'Show a flat task list', 'pandatask' ) : __( 'Group tasks by project', 'pandatask' )}
                            aria-label={groupByProject ? __( 'Disable project grouping', 'pandatask' ) : __( 'Group tasks by project', 'pandatask' )}
                            aria-pressed={groupByProject}
                        >
                            <Icon name="layers" />
                        </Button>
                    </div>
                )}

                {showSubtaskToggle && (
                    <div className="pandat69-icon-filter">
                        <Button size="sm" iconOnly label={allSubtasksExpanded ? __( 'Collapse subtasks', 'pandatask' ) : __( 'Expand subtasks', 'pandatask' )}
                             className={`pandat69-icon-button ${allSubtasksExpanded ? 'active' : ''}`}
                            onClick={onToggleSubtasks}
                            title={allSubtasksExpanded ? __( 'Collapse subtasks', 'pandatask' ) : __( 'Expand subtasks', 'pandatask' )}
                            aria-label={allSubtasksExpanded ? __( 'Collapse subtasks', 'pandatask' ) : __( 'Expand subtasks', 'pandatask' )}
                            aria-pressed={allSubtasksExpanded}
                        >
                            <Icon name="list-tree" />
                        </Button>
                    </div>
                )}

                <div className="pandat69-toggle-container">
                    <Switch
                        label={isUserBoard ? __( 'Show private-board items only', 'pandatask' ) : __( 'Show my assigned tasks only', 'pandatask' )}
                        checked={Boolean(filters.onlyMyTasks)}
                        onChange={(checked) => onFilterChange('onlyMyTasks', checked)}
                    >
                        {isUserBoard ? __( 'Private only', 'pandatask' ) : __( 'Mine', 'pandatask' )}
                    </Switch>
                </div>
            </div>
        </div>
        <ActiveFilters
            chips={activeChips}
            onRemove={(chip) => onFilterChange(chip.filterKey, chip.filterValue)}
            showReset={differsFromDefaults(filters)}
            onReset={resetFilters}
            fallbackRef={hideStatusFilter ? sortTriggerRef : statusTriggerRef}
        />
        </>
    );
};

export default FilterBar;
