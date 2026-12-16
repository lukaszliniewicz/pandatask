import React, { useEffect, useRef } from 'react';
import { projectHierarchyRows } from '../../projectHierarchyModel.mjs';
import { Controller } from 'react-hook-form';
import Icon from '../Icon';
import TaskSelect from '../TaskSelect';
import RichTaskDescriptionEditor from '../rich-text/RichTaskDescriptionEditor';
import { validateTaskDescriptionLength } from '../../rich-content/markdownContent.mjs';
import { PRIORITY_LEVELS, priorityLevelLabel } from '../../priorityModel.mjs';
import Button from '../ui/Button';
import Select from '../ui/Select';
import TextInput from '../ui/TextInput';
import Field from '../ui/Field';
import { __, sprintf } from '@wordpress/i18n';

const TaskGeneralFields = ({
    active,
    canManageCategories = false,
    categories,
    statuses,
    control,
    createCategory,
    errors,
    fieldPrefix,
    isEdit,
    isUserBoard,
    newCategoryName,
    onCancelCategory,
    onCreateCategory,
    onNewCategoryNameChange,
    onShowCategoryInput,
    parentTaskId,
    projects,
    register,
    showCategoryInput,
    targetBoard,
    task,
    taskType,
    userBoards
}) => {
    const newCategoryInputRef = useRef(null);
    const newCategoryTriggerRef = useRef(null);
    const wasCategoryInputShownRef = useRef(false);

    // The "+" button is replaced by the name field, and the field is
    // replaced by the select again: focus follows into the field on open
    // and back to the trigger on create, cancel or Escape.
    useEffect(() => {
        if (showCategoryInput) {
            newCategoryInputRef.current?.focus();
        } else if (wasCategoryInputShownRef.current) {
            newCategoryTriggerRef.current?.focus();
        }
        wasCategoryInputShownRef.current = showCategoryInput;
    }, [showCategoryInput]);

    return (
    <section
        id={`${fieldPrefix}-general-panel`}
        role="tabpanel"
        aria-labelledby={`${fieldPrefix}-general-tab`}
        className={`pandat69-form-tab-content ${active ? 'active' : ''}`}
        hidden={!active}
    >
        <fieldset className="pandat69-fieldset">
            <legend>{__( 'Details', 'pandatask' )}</legend>
            {isUserBoard && userBoards?.length > 0 && (
                <Field
                    className="pandat69-form-field pandat69-board-target-field"
                    label={isEdit ? __( 'Move to board', 'pandatask' ) : __( 'Create in board', 'pandatask' )}
                    hint={__( 'Project, category, parent, waiting-on task, and role selections clear when the board changes.', 'pandatask' )}
                >
                    <Select id={`${fieldPrefix}-target-board`} {...register('target_board')}>
                        {userBoards.map((board) => (
                            <option key={board.id} value={board.id}>{board.name}</option>
                        ))}
                    </Select>
                </Field>
            )}

            <Field className="pandat69-form-field" label={__( 'Task name', 'pandatask' )} marker="required" error={errors.name?.message}>
                <TextInput
                    id={`${fieldPrefix}-name`}
                    {...register('name', { required: __( 'Task name is required', 'pandatask' ) })}
                />
            </Field>

            <div className="pandat69-form-row">
                <Field className="pandat69-form-field pandat69-form-field-half" label={__( 'Type', 'pandatask' )}>
                    <Select id={`${fieldPrefix}-type`} {...register('task_type')}>
                        <option value="task">{__( 'Standard task', 'pandatask' )}</option>
                        <option value="bug">{__( 'Bug report', 'pandatask' )}</option>
                    </Select>
                </Field>
                {taskType === 'bug' && (
                    <Field className="pandat69-form-field pandat69-form-field-half" label={__( 'Bug URL', 'pandatask' )}>
                        <TextInput id={`${fieldPrefix}-bug-url`} type="url" placeholder={__( 'https://…', 'pandatask' )} {...register('bug_url')} />
                    </Field>
                )}
            </div>

            <Field
                className="pandat69-form-field"
                label={__( 'Description', 'pandatask' )}
                controlId={`${fieldPrefix}-description`}
                hint={__( 'Paste Markdown directly, or use More → Import Markdown. Import is one-way; Mermaid diagrams remain editable.', 'pandatask' )}
                error={errors.description?.message}
            >
                {({ describedBy, invalid }) => (
                    <Controller
                        control={control}
                        name="description"
                        rules={{
                            validate: (value) => validateTaskDescriptionLength(value) || true,
                        }}
                        render={({ field: { onChange, value } }) => (
                            <RichTaskDescriptionEditor
                                id={`${fieldPrefix}-description`}
                                value={value}
                                onChange={onChange}
                                aria-invalid={invalid}
                                aria-describedby={describedBy}
                            />
                        )}
                    />
                )}
            </Field>
        </fieldset>

        <fieldset className="pandat69-fieldset">
            <legend>{__( 'Status, priority and effort', 'pandatask' )}</legend>
            <div className="pandat69-form-row">
                <Field className="pandat69-form-field pandat69-form-field-half" label={__( 'Status', 'pandatask' )}>
                    <Select id={`${fieldPrefix}-status`} {...register('status')}>
                        {statuses?.filter(status => status.is_active !== false && status.is_active !== 0 || status.key === task?.status).map(status => (
                            <option key={status.key} value={status.key} disabled={status.key === 'done' && task?.status !== 'done' || status.is_active === false || status.is_active === 0}>
                                {status.key === 'done' && task?.status !== 'done'
                                    ? sprintf(
                                        /* translators: %s: status label. */
                                        __( '%s (use the complete action)', 'pandatask' ),
                                        status.label
                                      )
                                    : status.label}
                            </option>
                        ))}
                    </Select>
                </Field>
                <Field className="pandat69-form-field pandat69-form-field-half" label={__( 'Priority', 'pandatask' )}>
                    <Select id={`${fieldPrefix}-priority`} {...register('priority_level')}>
                        {PRIORITY_LEVELS.map((level) => <option key={level.name} value={level.name}>{priorityLevelLabel(level.name)}</option>)}
                    </Select>
                </Field>
            </div>

            <div className="pandat69-form-row">
                <Field
                    className="pandat69-form-field pandat69-form-field-half"
                    label={__( 'Estimated effort (hours)', 'pandatask' )}
                    hint={__( 'Expected effort only; actual time is recorded in the work log.', 'pandatask' )}
                >
                    <TextInput id={`${fieldPrefix}-estimate`} type="number" min="0" step="0.25" {...register('estimated_effort_hours', { min: 0 })} />
                </Field>
            </div>
        </fieldset>

        <fieldset className="pandat69-fieldset">
            <legend>{__( 'Project and category', 'pandatask' )}</legend>
            <div className="pandat69-form-row">
                <Field
                    className="pandat69-form-field pandat69-form-field-half"
                    label={__( 'Project', 'pandatask' )}
                    hint={parentTaskId ? __( 'This subtask inherits its parent task\'s project.', 'pandatask' ) : undefined}
                >
                    <Select id={`${fieldPrefix}-project`} {...register('project_id')} disabled={Boolean(parentTaskId)}>
                        <option value="">{__( 'No project', 'pandatask' )}</option>
                        {projectHierarchyRows(projects).map(({ project, path }) => <option key={project.id} value={project.id}>{path}</option>)}
                    </Select>
                </Field>
                {/* The label names whichever control is shown: the category
                    select, or the name field that replaces it while a new
                    category is being created. */}
                <Field className="pandat69-form-field pandat69-form-field-half" label={showCategoryInput && canManageCategories ? __( 'New category name', 'pandatask' ) : __( 'Category', 'pandatask' )}>
                    {({ id: categoryControlId }) => !(showCategoryInput && canManageCategories) ? (
                        <div className="pandat69-inline-control">
                            <Select id={categoryControlId} {...register('category_id')}>
                                <option value="">{__( 'No category', 'pandatask' )}</option>
                                {categories?.map((category) => <option key={category.id} value={category.id}>{category.name}</option>)}
                            </Select>
                            {canManageCategories && <Button ref={newCategoryTriggerRef} className="pandat69-compact-control" onClick={onShowCategoryInput} title={__( 'New category', 'pandatask' )} aria-label={__( 'New category', 'pandatask' )}><Icon name="plus" /></Button>}
                        </div>
                    ) : (
                        <div className="pandat69-inline-control">
                            <TextInput
                                ref={newCategoryInputRef}
                                id={categoryControlId}
                                type="text"
                                placeholder={__( 'Category name', 'pandatask' )}
                                value={newCategoryName}
                                onChange={(event) => onNewCategoryNameChange(event.target.value)}
                                onKeyDown={(event) => {
                                    if (event.key === 'Escape') {
                                        event.preventDefault();
                                        event.stopPropagation();
                                        onCancelCategory();
                                    }
                                }}
                            />
                            <Button className="pandat69-compact-control" pending={createCategory.isPending} onClick={onCreateCategory} aria-label={__( 'Create category', 'pandatask' )}><Icon name="check" /></Button>
                            <Button variant="danger" className="pandat69-compact-control" onClick={onCancelCategory} aria-label={__( 'Cancel category creation', 'pandatask' )}><Icon name="x" /></Button>
                        </div>
                    )}
                </Field>
            </div>
        </fieldset>

        <fieldset className="pandat69-form-field pandat69-fieldset">
            <legend>{__( 'Subtask of (parent task)', 'pandatask' )}</legend>
            <Controller
                control={control}
                name="parent_task_id"
                render={({ field: { onChange, value } }) => (
                    <TaskSelect
                        selectedTaskIds={value}
                        onChange={onChange}
                        currentTaskId={task?.id}
                        mode="single"
                        overrideBoardName={targetBoard}
                        inputLabel={__( 'Search for a parent task', 'pandatask' )}
                    />
                )}
            />
        </fieldset>
    </section>
    );
};

export default TaskGeneralFields;
