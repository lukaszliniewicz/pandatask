import React from 'react';
import { Controller } from 'react-hook-form';
import TaskSelect from '../TaskSelect';
import { Checkbox, SegmentedControl } from '../ui';
import DateField from '../ui/DateField';
import Select from '../ui/Select';
import TextInput from '../ui/TextInput';
import Field from '../ui/Field';
import { formatWeekdayDate } from '../../dateFormat.mjs';
import { nextRecurrenceDates, recurrenceSummary } from '../../recurrenceModel.mjs';
import {
    validateFixedDateOrder,
    validateRecurrenceDays,
    validateRecurrenceEndsOn,
    validateRecurrenceInterval,
} from '../../taskFormModel.mjs';
import { __, _n, sprintf } from '@wordpress/i18n';

const WEEKDAYS = [
    __( 'Mon', 'pandatask' ),
    __( 'Tue', 'pandatask' ),
    __( 'Wed', 'pandatask' ),
    __( 'Thu', 'pandatask' ),
    __( 'Fri', 'pandatask' ),
    __( 'Sat', 'pandatask' ),
    __( 'Sun', 'pandatask' ),
];

const recurrenceUnit = (frequency, interval) => {
    const count = Number(interval);
    if (frequency === 'monthly' || frequency === 'monthly_weekday') {
        return _n( 'month', 'months', count, 'pandatask' );
    }
    return _n( 'week', 'weeks', count, 'pandatask' );
};

const TaskScheduleFields = ({
    active,
    control,
    deadline,
    errors,
    fieldPrefix,
    getValues,
    isRecurring,
    notifyDeadline,
    projectId,
    recurrenceDays,
    recurrenceEndsOn,
    recurrenceFrequency,
    recurrenceInterval,
    recurrenceMonthWeek,
    recurrenceScope,
    recurrenceWeekday,
    register,
    scheduleMode,
    setValue,
    startDate,
    targetBoard,
    task
}) => {
    const isDynamicSchedule = scheduleMode === 'dynamic';
    // The fixed-date inputs only exist in the fixed branch, so they
    // unmount when Dynamic is chosen. Writing both dates back into the
    // form on every switch keeps them across a Fixed -> Dynamic ->
    // Fixed round trip instead of relying on the inputs staying
    // registered while unmounted (PT-UX-024). They are still only
    // dropped from the saved payload when Dynamic is submitted.
    const handleScheduleModeChange = (value) => {
        const currentStartDate = getValues?.('start_date') ?? startDate ?? '';
        const currentDeadline = getValues?.('deadline') ?? deadline ?? '';
        setValue('schedule_mode', value, { shouldDirty: true, shouldValidate: true });
        setValue('start_date', currentStartDate);
        setValue('deadline', currentDeadline);
    };
    const recurrenceDaysForSummary = recurrenceFrequency === 'monthly_weekday'
        ? recurrenceWeekday
        : recurrenceDays;
    const summary = recurrenceSummary({
        frequency: recurrenceFrequency,
        interval: recurrenceInterval,
        days: recurrenceDaysForSummary,
        monthWeek: recurrenceMonthWeek,
        endsOn: recurrenceEndsOn,
    });
    const nextDates = nextRecurrenceDates(startDate, {
        frequency: recurrenceFrequency,
        interval: recurrenceInterval,
        days: recurrenceDaysForSummary,
        monthWeek: recurrenceMonthWeek,
        endsOn: recurrenceEndsOn,
    });

    return (
    <section
        id={`${fieldPrefix}-schedule-panel`}
        role="tabpanel"
        aria-labelledby={`${fieldPrefix}-schedule-tab`}
        className={`pandat69-form-tab-content ${active ? 'active' : ''}`}
        hidden={!active}
    >
        <fieldset className="pandat69-form-field pandat69-fieldset pandat69-schedule-mode">
            <legend>{__( 'Timeline and waiting on', 'pandatask' )}</legend>
            <SegmentedControl
                ariaLabel={__( 'Schedule type', 'pandatask' )}
                value={scheduleMode}
                onChange={handleScheduleModeChange}
                options={[
                    { value: 'fixed', label: __( 'Fixed dates', 'pandatask' ) },
                    { value: 'dynamic', label: __( 'Dynamic', 'pandatask' ) },
                ]}
            />

        {scheduleMode === 'fixed' ? (
            <div className="pandat69-form-row pandat69-form-panel">
                <Field className="pandat69-form-field pandat69-form-field-half" label={__( 'Start date', 'pandatask' )} error={errors.start_date?.message}>
                    <DateField
                        id={`${fieldPrefix}-start-date`}
                        value={startDate || ''}
                        {...register('start_date', {
                            validate: (value, formValues) => formValues.schedule_mode === 'dynamic'
                                ? true
                                : validateFixedDateOrder(value, formValues.deadline),
                        })}
                    />
                </Field>
                <Field className="pandat69-form-field pandat69-form-field-half" label={__( 'Deadline date', 'pandatask' )} error={errors.deadline?.message}>
                    <DateField
                        id={`${fieldPrefix}-deadline`}
                        value={deadline || ''}
                        {...register('deadline', {
                            validate: (value, formValues) => formValues.schedule_mode === 'dynamic'
                                ? true
                                : validateFixedDateOrder(formValues.start_date, value),
                        })}
                    />
                </Field>
            </div>
        ) : (
            <div className="pandat69-form-panel pandat69-dynamic-schedule">
                <Field
                    className="pandat69-form-field"
                    label={__( 'Task duration (days)', 'pandatask' )}
                    marker="required"
                    hint={__( 'How many days will this take once started?', 'pandatask' )}
                    error={errors.deadline_days_after_start?.message}
                >
                    <TextInput
                        id={`${fieldPrefix}-duration`}
                        type="number"
                        min="1"
                        placeholder={__( 'For example, 5', 'pandatask' )}
                        {...register('deadline_days_after_start', {
                            required: scheduleMode === 'dynamic' ? __( 'Duration is required', 'pandatask' ) : false
                        })}
                    />
                </Field>

                <fieldset className="pandat69-form-field pandat69-fieldset pandat69-dependent-tasks">
                    <legend>{__( 'Waiting on', 'pandatask' )}</legend>
                    <p className="pandat69-ui-field-hint">
                        {__( 'Choose tasks that must finish first. Provisional dates are shown until the last one is completed, and a pending task then starts automatically.', 'pandatask' )}
                    </p>
                    <Controller
                        control={control}
                        name="predecessors"
                        render={({ field: { onChange, value } }) => (
                            <TaskSelect
                                selectedTaskIds={value}
                                onChange={onChange}
                                currentTaskId={task?.id}
                                excludeDone
                                overrideBoardName={targetBoard}
                                projectId={projectId}
                                showDependencyBulkActions
                                inputLabel={__( 'Search for tasks to wait on', 'pandatask' )}
                            />
                        )}
                    />
                </fieldset>
            </div>
        )}
        </fieldset>

        <div className="pandat69-form-field pandat69-checkbox-field">
            <Checkbox label={__( 'Notify users before the deadline', 'pandatask' )} {...register('notify_deadline')} />
        </div>

        {notifyDeadline && (
            <Field className="pandat69-form-field pandat69-indented-field" label={__( 'Days before deadline to notify', 'pandatask' )}>
                <TextInput id={`${fieldPrefix}-notify-days`} type="number" className="pandat69-small-number" min="1" max="30" {...register('notify_days_before')} />
            </Field>
        )}

        {(!task?.recurrence_series_id || recurrenceScope === 'future') && <fieldset className="pandat69-form-field pandat69-fieldset">
            <legend className="pandat69-visually-hidden">{__( 'Recurrence', 'pandatask' )}</legend>
            <Checkbox
                label={<strong>{__( 'Make this a repeating task', 'pandatask' )}</strong>}
                disabled={isDynamicSchedule}
                description={isDynamicSchedule ? __( 'Recurrence needs fixed start and deadline dates, so it is not available with dynamic scheduling.', 'pandatask' ) : undefined}
                {...register('is_recurring')}
            />

            {isRecurring && !isDynamicSchedule && (
                <div className="pandat69-recurrence-options pandat69-form-panel">
                    <Field className="pandat69-form-field" label={__( 'Repeat pattern', 'pandatask' )}>
                        <Select id={`${fieldPrefix}-recurrence-frequency`} {...register('recurrence_frequency')}>
                            <option value="weekly">{__( 'Weekly', 'pandatask' )}</option>
                            <option value="custom_weekly">{__( 'Selected weekdays', 'pandatask' )}</option>
                            <option value="monthly">{__( 'Monthly on the start date', 'pandatask' )}</option>
                            <option value="monthly_weekday">{__( 'Monthly by weekday', 'pandatask' )}</option>
                        </Select>
                    </Field>

                    <Field className="pandat69-form-field" label={__( 'Repeat every', 'pandatask' )} error={errors.recurrence_interval?.message}>
                        {({ id: intervalId }) => (
                            <div className="pandat69-choice-row">
                                <TextInput
                                    id={intervalId}
                                    type="number"
                                    min="1"
                                    className="pandat69-small-number"
                                    aria-describedby={`${fieldPrefix}-recurrence-interval-unit`}
                                    {...register('recurrence_interval', {
                                        valueAsNumber: true,
                                        required: __( 'Repeat every is required.', 'pandatask' ),
                                        validate: (value) => validateRecurrenceInterval(value),
                                    })}
                                />
                                <span id={`${fieldPrefix}-recurrence-interval-unit`}>
                                    {recurrenceUnit(recurrenceFrequency, recurrenceInterval)}
                                </span>
                            </div>
                        )}
                    </Field>

                    {recurrenceFrequency === 'custom_weekly' && (
                        <fieldset className="pandat69-form-field pandat69-fieldset">
                            <legend>{__( 'Select days', 'pandatask' )}</legend>
                            <div className="pandat69-choice-row pandat69-weekday-choices">
                                {WEEKDAYS.map((day, index) => (
                                    <Checkbox
                                        key={day}
                                        label={day}
                                        value={index + 1}
                                        {...register('recurrence_days', {
                                            validate: (value) => validateRecurrenceDays(value),
                                        })}
                                    />
                                ))}
                            </div>
                            {errors.recurrence_days && (
                                <p className="pandat69-ui-field-error" role="alert">{errors.recurrence_days.message}</p>
                            )}
                        </fieldset>
                    )}

                    {recurrenceFrequency === 'monthly_weekday' && (
                        <div className="pandat69-form-row">
                            <Field className="pandat69-form-field pandat69-form-field-half" label={__( 'Week of month', 'pandatask' )}>
                                <Select id={`${fieldPrefix}-recurrence-month-week`} {...register('recurrence_month_week')}>
                                    <option value="first">{__( 'First', 'pandatask' )}</option>
                                    <option value="second">{__( 'Second', 'pandatask' )}</option>
                                    <option value="third">{__( 'Third', 'pandatask' )}</option>
                                    <option value="fourth">{__( 'Fourth', 'pandatask' )}</option>
                                    <option value="last">{__( 'Last', 'pandatask' )}</option>
                                </Select>
                            </Field>
                            <Field className="pandat69-form-field pandat69-form-field-half" label={__( 'Weekday', 'pandatask' )}>
                                <Select id={`${fieldPrefix}-recurrence-weekday`} {...register('recurrence_weekday')}>
                                    {WEEKDAYS.map((day, index) => (
                                        <option key={day} value={index + 1}>{day}</option>
                                    ))}
                                </Select>
                            </Field>
                        </div>
                    )}

                    <Field className="pandat69-form-field" label={__( 'Stop repeating on', 'pandatask' )} error={errors.recurrence_ends_on?.message}>
                        <DateField
                            id={`${fieldPrefix}-recurrence-end`}
                            value={recurrenceEndsOn || ''}
                            {...register('recurrence_ends_on', {
                                validate: (value, formValues) => validateRecurrenceEndsOn(formValues.start_date, value),
                            })}
                        />
                    </Field>

                    {summary && (
                        <div>
                            <p className="pandat69-ui-field-hint" role="status">{summary}.</p>
                            {nextDates.length > 0 && (
                                <p className="pandat69-ui-field-hint">
                                    {sprintf(
                                        /* translators: %s: comma-separated list of upcoming recurrence dates. */
                                        __( 'Next: %s', 'pandatask' ),
                                        nextDates.map((date) => formatWeekdayDate(date)).join(', ')
                                    )}
                                </p>
                            )}
                        </div>
                    )}
                </div>
            )}
        </fieldset>}
    </section>
    );
};

export default TaskScheduleFields;
