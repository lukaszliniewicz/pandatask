import React from 'react';
import { Controller } from 'react-hook-form';
import AttachmentControl from '../AttachmentControl';
import UserSelect from '../UserSelect';
import { __ } from '@wordpress/i18n';

const TaskPeopleFields = ({ active, control, fieldPrefix, targetBoard }) => (
    <section
        id={`${fieldPrefix}-people-panel`}
        role="tabpanel"
        aria-labelledby={`${fieldPrefix}-people-tab`}
        className={`pandat69-form-tab-content ${active ? 'active' : ''}`}
        hidden={!active}
    >
        <fieldset className="pandat69-form-field pandat69-fieldset">
            <legend>{__( 'Assigned to', 'pandatask' )}</legend>
            <p className="pandat69-ui-field-hint">{__( 'Users responsible for doing the work.', 'pandatask' )}</p>
            <Controller
                control={control}
                name="assigned_persons"
                render={({ field: { onChange, value } }) => (
                    <UserSelect
                        selectedUserIds={value}
                        onChange={onChange}
                        overrideBoardName={targetBoard}
                        inputLabel={__( 'Search people to assign', 'pandatask' )}
                    />
                )}
            />
        </fieldset>

        <fieldset className="pandat69-form-field pandat69-fieldset">
            <legend>{__( 'Supervisors', 'pandatask' )}</legend>
            <p className="pandat69-ui-field-hint">{__( 'Users overseeing the work and receiving notifications.', 'pandatask' )}</p>
            <Controller
                control={control}
                name="supervisor_persons"
                render={({ field: { onChange, value } }) => (
                    <UserSelect
                        selectedUserIds={value}
                        onChange={onChange}
                        overrideBoardName={targetBoard}
                        inputLabel={__( 'Search supervisors', 'pandatask' )}
                    />
                )}
            />
        </fieldset>

        <fieldset className="pandat69-form-field pandat69-fieldset">
            <legend>{__( 'Attachment / external link', 'pandatask' )}</legend>
            <Controller
                control={control}
                name="attachment"
                render={({ field: { onChange, value } }) => (
                    <AttachmentControl value={value} onChange={onChange} />
                )}
            />
        </fieldset>
    </section>
);

export default TaskPeopleFields;
