import React, { useMemo } from 'react';
import { useActivityTypes } from '../../hooks/useWorkLog';
import Icon from '../Icon';
import { formatDuration } from '../../dateFormat.mjs';
import Button from '../ui/Button';
import Select from '../ui/Select';
import TextInput from '../ui/TextInput';
import Field from '../ui/Field';
import { __, sprintf } from '@wordpress/i18n';

let sequence = 0;
const newCompletionWorkItem = () => ({
    key: `completion-work-${++sequence}`,
    minutes: 15,
    activity_type: '',
    capacity: '',
    title: '',
});

const CompletionWorkBreakdownFields = ({
    actualSeconds = 0,
    specificSeconds = 0,
    workItems,
    onWorkItemsChange,
    residual,
    onResidualChange,
    disabled = false,
}) => {
    const { data: activityTypes = [] } = useActivityTypes();
    const activeTypes = useMemo(
        () => activityTypes.filter(type => type.is_active !== false && type.is_active !== 0),
        [activityTypes]
    );
    const itemisedSeconds = workItems.reduce(
        (sum, item) => sum + Math.max(0, Number(item.minutes || 0)) * 60,
        0
    );
    const availableSeconds = Math.max(
        0,
        Number(actualSeconds || 0) - Number(specificSeconds || 0)
    );
    const overageSeconds = Math.max(0, itemisedSeconds - availableSeconds);
    const remainingSeconds = Math.max(0, availableSeconds - itemisedSeconds);

    const updateItem = (key, changes) =>
        onWorkItemsChange(
            workItems.map(item => (item.key === key ? { ...item, ...changes } : item))
        );

    return (
        <fieldset className="pandat69-completion-breakdown" disabled={disabled}>
            <legend>{__( 'Optional work type', 'pandatask' )}</legend>
            <p className="pandat69-ui-field-hint">
                {remainingSeconds > 0
                    ? sprintf(
                        /* translators: %s: remaining duration. */
                        __( 'Itemise any still-unlogged work, or leave the remaining %s to the work type below. Detailed work already logged is not repeated here.', 'pandatask' ),
                        formatDuration(remainingSeconds)
                    )
                    : __( 'Itemise any still-unlogged work, or leave the remaining time to the work type below. Detailed work already logged is not repeated here.', 'pandatask' )}
            </p>

            {workItems.map((item, index) => (
                <div className="pandat69-completion-work-item" key={item.key}>
                    <label>
                        <span className="pandat69-visually-hidden">{sprintf(
                            /* translators: %s: work item number. */
                            __( 'Item %s minutes', 'pandatask' ),
                            index + 1
                        )}</span>
                        <TextInput
                            type="number"
                            min="1"
                            step="1"
                            required
                            value={item.minutes}
                            onChange={event => updateItem(item.key, { minutes: event.target.value })}
                            aria-label={sprintf(
                                /* translators: %s: work item number. */
                                __( 'Item %s minutes', 'pandatask' ),
                                index + 1
                            )}
                        />
                        <span>{__( 'min', 'pandatask' )}</span>
                    </label>
                    <label>
                        <span className="pandat69-visually-hidden">{sprintf(
                            /* translators: %s: work item number. */
                            __( 'Item %s work type', 'pandatask' ),
                            index + 1
                        )}</span>
                        <Select
                            value={item.activity_type}
                            onChange={event => updateItem(item.key, { activity_type: event.target.value })}
                            required
                            aria-label={sprintf(
                                /* translators: %s: work item number. */
                                __( 'Item %s work type', 'pandatask' ),
                                index + 1
                            )}
                        >
                            <option value="">{__( 'Work type…', 'pandatask' )}</option>
                            {activeTypes.map(type => (
                                <option key={type.key} value={type.key}>{type.label}</option>
                            ))}
                        </Select>
                    </label>
                    <label>
                        <span className="pandat69-visually-hidden">{sprintf(
                            /* translators: %s: work item number. */
                            __( 'Item %s capacity', 'pandatask' ),
                            index + 1
                        )}</span>
                        <Select
                            value={item.capacity}
                            onChange={event => updateItem(item.key, { capacity: event.target.value })}
                            aria-label={sprintf(
                                /* translators: %s: work item number. */
                                __( 'Item %s capacity', 'pandatask' ),
                                index + 1
                            )}
                        >
                            <option value="">{__( 'Capacity…', 'pandatask' )}</option>
                            <option value="paid">{__( 'Paid', 'pandatask' )}</option>
                            <option value="volunteer">{__( 'Volunteer', 'pandatask' )}</option>
                            <option value="other">{__( 'Other', 'pandatask' )}</option>
                        </Select>
                    </label>
                    <Button iconOnly label={sprintf(
                        /* translators: %s: work item number. */
                        __( 'Remove item %s', 'pandatask' ),
                        index + 1
                    )}
                         className="pandat69-icon-button"
                        aria-label={sprintf(
                            /* translators: %s: work item number. */
                            __( 'Remove item %s', 'pandatask' ),
                            index + 1
                        )}
                        onClick={() => onWorkItemsChange(workItems.filter(current => current.key !== item.key))}
                    >
                        <Icon name="trash" size={15} />
                    </Button>
                </div>
            ))}

            {overageSeconds > 0 && (
                <div className="pandat69-form-message pandat69-error" role="alert">
                    {sprintf(
                        /* translators: %s: duration over the unlogged time. */
                        __( 'Itemised work exceeds the unlogged time by %s.', 'pandatask' ),
                        formatDuration(overageSeconds)
                    )}
                </div>
            )}

            <Button
                onClick={() => onWorkItemsChange([...workItems, newCompletionWorkItem()])}
            >
                {__( 'Add itemised work', 'pandatask' )}
            </Button>

            <div className="pandat69-completion-residual-fields">
                <Field label={__( 'Remaining time work type', 'pandatask' )}>
                    <Select
                        value={residual.activity_type || ''}
                        onChange={event => onResidualChange({ ...residual, activity_type: event.target.value })}
                    >
                        <option value="">{__( 'No work type', 'pandatask' )}</option>
                        {activeTypes.map(type => (
                            <option key={type.key} value={type.key}>{type.label}</option>
                        ))}
                    </Select>
                </Field>
                <Field label={__( 'Capacity', 'pandatask' )}>
                    <Select
                        value={residual.capacity || ''}
                        onChange={event => onResidualChange({ ...residual, capacity: event.target.value })}
                    >
                        <option value="">{__( 'Unspecified', 'pandatask' )}</option>
                        <option value="paid">{__( 'Paid', 'pandatask' )}</option>
                        <option value="volunteer">{__( 'Volunteer', 'pandatask' )}</option>
                        <option value="other">{__( 'Other', 'pandatask' )}</option>
                    </Select>
                </Field>
            </div>
        </fieldset>
    );
};

export default CompletionWorkBreakdownFields;
