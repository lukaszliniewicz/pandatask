import React, { useEffect, useId, useLayoutEffect, useRef, useState } from 'react';
import { useForm, Controller } from 'react-hook-form';
import { useProjectMutations } from '../hooks/useProjectMutations';
import { useProjects } from '../hooks/useProjects';
import { useConfig } from '../context/ConfigContext';
import { projectParentOptions } from '../projectHierarchyModel.mjs';
import UserSelect from './UserSelect';
import { useModalControls } from './Modal';
import Button from './ui/Button';
import DateField from './ui/DateField';
import Select from './ui/Select';
import TextInput from './ui/TextInput';
import Textarea from './ui/Textarea';
import Field from './ui/Field';
import { __ } from '@wordpress/i18n';

const ProjectForm = ({ project = null, onClose }) => {
    const isEdit = !!project?.id;
    const { boardName } = useConfig();
    const targetBoard = project?.board_name || boardName;
    const { data: projects = [], isLoading, isError } = useProjects(targetBoard);
    const parentOptions = projectParentOptions(projects, targetBoard, project?.id);
    const [saveError, setSaveError] = useState('');
    const submitButtonRef = useRef(null);
    const fieldPrefix = useId();

    // Submitting disables the focused button and drops focus to <body>.
    // On failure the form stays open, so restore focus to the button.
    useEffect(() => {
        if (saveError && document.activeElement === document.body) {
            submitButtonRef.current?.focus();
        }
    }, [saveError]);
    const { register, handleSubmit, control, formState: { errors, isSubmitting, isDirty } } = useForm({
        defaultValues: {
            name: project?.name || '',
            parent_project_id: project?.parent_project_id || '',
            description: project?.description || '',
            deadline: project?.deadline || '',
            assigned_persons: project?.assigned_user_ids?.map(id => parseInt(id, 10)) || [],
            supervisor_persons: project?.supervisor_user_ids?.map(id => parseInt(id, 10)) || [],
        }
    });

    const modalControls = useModalControls();

    // A layout effect, so the dialog knows before the next key press.
    useLayoutEffect(() => {
        modalControls?.setDirty(isDirty);
    }, [modalControls, isDirty]);

    useEffect(() => () => {
        modalControls?.setDirty(false);
    }, [modalControls]);

    const { createProject, updateProject } = useProjectMutations();

    const onSubmit = async (data) => {
        setSaveError('');
        const payload = { ...data, board_name: targetBoard, parent_project_id: data.parent_project_id ? Number(data.parent_project_id) : null };
        try {
            if (isEdit) {
                await updateProject.mutateAsync({ id: project.id, data: payload });
            } else {
                await createProject.mutateAsync(payload);
            }
            onClose();
        } catch (error) {
            setSaveError(error?.message || __( 'Failed to save project. Please try again.', 'pandatask' ));
        }
    };

    return (
        <form onSubmit={handleSubmit(onSubmit)} className="pandat69-form">
            {saveError && <p className="pandat69-form-message pandat69-error" role="alert">{saveError}</p>}
            <fieldset className="pandat69-fieldset">
                <legend>{__( 'Project details', 'pandatask' )}</legend>
            <Field className="pandat69-form-field" label={__( 'Project name', 'pandatask' )} marker="required" error={errors.name?.message}>
                <TextInput
                    id={`${fieldPrefix}-name`}
                    {...register('name', { required: __( 'Project name is required', 'pandatask' ) })}
                />
            </Field>
            <Field
                className="pandat69-form-field"
                label={__( 'Parent project', 'pandatask' )}
                controlId={`${fieldPrefix}-parent`}
                hint={__( 'Subprojects keep their own tasks, people, and deadlines.', 'pandatask' )}
                error={isError ? __( 'Projects could not be loaded. Close and reopen this form to try again.', 'pandatask' ) : undefined}
            >
                {({ describedBy, invalid }) => (
                    <Controller
                        control={control}
                        name="parent_project_id"
                        render={({ field }) => (
                            <Select {...field} id={`${fieldPrefix}-parent`} aria-describedby={describedBy} aria-invalid={invalid} disabled={isLoading || isError}>
                                <option value="">{__( 'None (top-level project)', 'pandatask' )}</option>
                                {parentOptions.map(({ project: candidate, path }) => (
                                    <option key={candidate.id} value={candidate.id}>{path}</option>
                                ))}
                            </Select>
                        )}
                    />
                )}
            </Field>

            <Field className="pandat69-form-field" label={__( 'Description', 'pandatask' )}>
                <Textarea
                    id={`${fieldPrefix}-description`}
                    rows="4"
                    {...register('description')}
                />
            </Field>

            <Field className="pandat69-form-field" label={__( 'Deadline', 'pandatask' )}>
                <DateField id={`${fieldPrefix}-deadline`} {...register('deadline')} />
            </Field>
            </fieldset>

            <fieldset className="pandat69-form-field pandat69-fieldset">
                <legend>{__( 'Assigned to', 'pandatask' )}</legend>
                <Controller
                    control={control}
                    name="assigned_persons"
                    render={({ field: { onChange, value } }) => (
                        <UserSelect overrideBoardName={targetBoard} selectedUserIds={value} onChange={onChange} inputLabel={__( 'Search people to assign', 'pandatask' )} />
                    )}
                />
            </fieldset>

            <fieldset className="pandat69-form-field pandat69-fieldset">
                <legend>{__( 'Supervisors', 'pandatask' )}</legend>
                <Controller
                    control={control}
                    name="supervisor_persons"
                    render={({ field: { onChange, value } }) => (
                        <UserSelect overrideBoardName={targetBoard} selectedUserIds={value} onChange={onChange} inputLabel={__( 'Search supervisors', 'pandatask' )} />
                    )}
                />
            </fieldset>

            <div className="pandat69-form-actions">
                <Button
                    onClick={modalControls ? modalControls.requestClose : onClose}
                    disabled={isSubmitting}
                >
                    {__( 'Cancel', 'pandatask' )}
                </Button>
                <Button ref={submitButtonRef} variant="primary"
                    type="submit"
                    disabled={isSubmitting || isLoading || isError}
                >
                    {isSubmitting ? __( 'Saving…', 'pandatask' ) : (isEdit ? __( 'Save changes', 'pandatask' ) : __( 'Create project', 'pandatask' ))}
                </Button>
            </div>
        </form>
    );
};

export default ProjectForm;
