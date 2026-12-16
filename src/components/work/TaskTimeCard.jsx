import React, { useRef, useState } from 'react';
import { useActivityTypes, useTaskWork, useWorkMutations } from '../../hooks/useWorkLog';
import WorkEntryForm from './WorkEntryForm';
import { Disclosure, useConfirm, useToast } from '../ui';
import { formatDate, formatDuration as formatDurationValue } from '../../dateFormat.mjs';
import { getCapacityLabel, getWorkTypeLabel } from '../../workReportModel.mjs';
import { useFocusAfterRemoval } from '../../utils/focusNeighbour';
import Button from '../ui/Button';
import { Checkbox } from '../ui';
import TextInput from '../ui/TextInput';
import Field from '../ui/Field';
import { __, sprintf } from '@wordpress/i18n';
import { interpolateTextParts } from '../../utils.js';

const CompletionWorkBreakdownFields = React.lazy(() => import('./CompletionWorkBreakdownFields'));

const formatDuration = ( seconds ) =>
	seconds == null ? '-' : formatDurationValue( seconds );

const interpolateTimeParts = ( template, value ) =>
	interpolateTextParts( template, [ value ] ).flatMap( ( part ) => {
		const match = /^(\s+)([\s\S]+)$/.exec( part );
		return match ? [ match[1], match[2] ] : [ part ];
	} );

const TimeResolutionForm = ( { taskId, specificSeconds } ) => {
	const { resolveTaskTime } = useWorkMutations();
	const [ hours, setHours ] = useState(
		Math.floor( Number( specificSeconds || 0 ) / 3600 )
	);
	// Keep the seconds of the logged time: rounding to whole minutes on
	// load changed a 7m30s total into 8 minutes before it was confirmed.
	// The seconds are submitted exactly until hours or minutes are
	// edited, from which point the entry is whole minutes.
	const [ minutes, setMinutes ] = useState(
		Math.floor( ( Number( specificSeconds || 0 ) % 3600 ) / 60 )
	);
	const [ seconds, setSeconds ] = useState(
		Number( specificSeconds || 0 ) % 60
	);
	const [ notTracked, setNotTracked ] = useState( false );
	const [ workItems, setWorkItems ] = useState( [] );
	const [ residual, setResidual ] = useState( { activity_type: '', capacity: '' } );
	const [ error, setError ] = useState( '' );

	const actualSeconds = Math.max(
		0,
		Number( hours || 0 ) * 3600 +
			Number( minutes || 0 ) * 60 +
			Number( seconds || 0 )
	);

	const submit = async ( event ) => {
		event.preventDefault();
		setError( '' );
		if ( ! notTracked && ( actualSeconds <= 0 || Number( minutes || 0 ) > 59 || Number( seconds || 0 ) > 59 ) ) {
			setError( __( 'Enter your actual time, or choose Not tracked.', 'pandatask' ) );
			return;
		}
		try {
			const { serializeCompletionWorkItems, serializeResidualClassification } = await import('./completionWorkModel.mjs');
			await resolveTaskTime.mutateAsync( {
				taskId,
				actualSeconds: notTracked ? null : actualSeconds,
				notTracked,
				workItems: notTracked ? [] : serializeCompletionWorkItems( workItems, actualSeconds - Number( specificSeconds || 0 ) ),
				residual: notTracked ? {} : serializeResidualClassification( residual ),
			} );
		} catch ( err ) {
			setError(
				err?.response?.data?.message ||
					err?.message ||
					__( 'Failed to resolve task time.', 'pandatask' )
			);
		}
	};

	return (
		<form className="pandat69-task-time-resolution" onSubmit={ submit }>
			<strong>{__( 'Resolve your time for this completed task', 'pandatask' )}</strong>
			<p className="pandat69-ui-field-hint">
				{sprintf(
					/* translators: %s: duration of detailed work already logged. */
					__( 'Detailed time already logged: %s. Confirm your cumulative actual time or mark it as not tracked.', 'pandatask' ),
					formatDuration( specificSeconds )
				)}
			</p>
			<Checkbox
				label={__( 'Not tracked', 'pandatask' )}
				checked={ notTracked }
				onChange={ ( event ) =>
					setNotTracked( event.target.checked )
				}
			/>
			{ ! notTracked && (
				<div className="pandat69-form-row">
					<Field className="pandat69-form-field pandat69-form-field-half" label={__( 'Hours', 'pandatask' )}>
						<TextInput
							type="number"
							min="0"
							value={ hours }
							onChange={ ( event ) => {
								setSeconds( 0 );
								setHours( event.target.value );
							} }
						/>
					</Field>
					<Field className="pandat69-form-field pandat69-form-field-half" label={__( 'Minutes', 'pandatask' )}>
						<TextInput
							type="number"
							min="0"
							max="59"
							value={ minutes }
							onChange={ ( event ) => {
								setSeconds( 0 );
								setMinutes( event.target.value );
							} }
						/>
					</Field>
				</div>
			) }
			{ ! notTracked && (
				<React.Suspense fallback={ null }>
<CompletionWorkBreakdownFields
					actualSeconds={ actualSeconds }
					specificSeconds={ specificSeconds }
					workItems={ workItems }
					onWorkItemsChange={ setWorkItems }
					residual={ residual }
					onResidualChange={ setResidual }
					disabled={ resolveTaskTime.isPending }
				/>
</React.Suspense>
			) }
			{ error && (
				<div className="pandat69-error" role="alert">
					{ error }
				</div>
			) }
			<Button variant="primary"
				type="submit"
				disabled={ resolveTaskTime.isPending }
			>
				{ resolveTaskTime.isPending ? __( 'Saving…', 'pandatask' ) : __( 'Resolve time', 'pandatask' ) }
			</Button>
		</form>
	);
};

const TaskTimeCard = ( { task } ) => {
    const { data, isLoading, isError } = useTaskWork( task.id );
    const { data: activityTypes = [] } = useActivityTypes();
    const { updateEntry, deleteEntry } = useWorkMutations();
    const askConfirm = useConfirm();
    const toast = useToast();
    const cardRef = useRef( null );
    const { remember, restore } = useFocusAfterRemoval( cardRef );
    const [ logging, setLogging ] = useState( false );
    const [ editing, setEditing ] = useState( null );
    const resolution = data?.my_time?.resolution;
    const specific = Number( data?.my_time?.specific_seconds || 0 );
    const aggregate = data?.aggregate;
    const done = task.status === 'done';
    // Aggregate allocations already include reconciled residual time for all
    // contributors. Never add the personal declared actual to this total.
    const recorded = done ? aggregate?.original_occurrence_seconds : aggregate?.direct_seconds;
    const estimateDifference = recorded == null || task.estimated_effort_seconds == null ? null : Number(recorded) - Number(task.estimated_effort_seconds);
    const needsResolution = done && ( resolution?.state === 'unresolved' || ( ! resolution && specific > 0 ) );
    const stats = [
        [ __( 'Your itemised time', 'pandatask' ), specific ],
        ...( resolution?.state === 'resolved' ? [
            [ __( 'Your total actual', 'pandatask' ), resolution.declared_actual_seconds ],
            [ __( 'Unitemised portion of your actual', 'pandatask' ), Math.max(0, Number(resolution.declared_actual_seconds) - specific) ],
        ] : [] ),
        [ __( 'All contributors · task time', 'pandatask' ), aggregate?.original_occurrence_seconds ],
        ...( Number(aggregate?.post_completion_seconds) > 0 ? [ [ __( 'After completion', 'pandatask' ), aggregate.post_completion_seconds ] ] : [] ),
        ...( Number(aggregate?.follow_up_task_count) > 0 ? [ [ __( 'Separate follow-up tasks', 'pandatask' ), aggregate.follow_up_task_seconds ] ] : [] ),
        [ __( 'Task total including work after completion', 'pandatask' ), aggregate?.direct_seconds ],
        ...( Number(aggregate?.descendant_count) > 0 ? [ [ __( 'Including subtasks', 'pandatask' ), aggregate.including_subtasks_seconds ] ] : [] ),
        ...( Number(aggregate?.follow_up_task_count) > 0 ? [ [ __( 'Related work including follow-up tasks', 'pandatask' ), aggregate.related_work_seconds ] ] : [] ),
    ];
    const deleteWorkEntry = async ( entry, trigger ) => {
        if ( deleteEntry.isPending ) return;
        const confirmed = await askConfirm( {
            title: __( 'Delete this work entry?', 'pandatask' ),
            description: sprintf(
                /* translators: %s: work entry title. */
                __( '“%s” will be permanently deleted from your work log. This cannot be undone.', 'pandatask' ),
                entry.title
            ),
            confirmLabel: __( 'Delete', 'pandatask' ),
            tone: 'danger',
        } );
        if ( ! confirmed ) return;
        remember( trigger, 'li' );
        try {
            await deleteEntry.mutateAsync( { id: entry.id } );
            if ( editing?.id === entry.id ) setEditing( null );
            toast( __( 'Work entry deleted.', 'pandatask' ) );
            window.requestAnimationFrame( () => restore( { fallbackSelector: '.pandat69-task-time-card .pandat69-ui-disclosure-trigger' } ) );
        } catch ( err ) {
            toast(
                err?.response?.data?.message ||
                    err?.message ||
                    __( 'Failed to delete the work entry.', 'pandatask' )
            );
            window.requestAnimationFrame( () => restore() );
        }
    };

    return (
        <Disclosure
            ref={ cardRef }
            className="pandat69-task-time-card"
            title={(
                <span className="pandat69-time-summary">
                    <span className="pandat69-time-label">{__( 'Time', 'pandatask' )}</span>
                    {isLoading ? <span role="status">{__( 'Loading…', 'pandatask' )}</span> : isError ? <span role="alert">{__( 'Could not load time', 'pandatask' )}</span> : <>
                        <span className="pandat69-time-total">{interpolateTimeParts(
                            /* translators: %s: recorded duration. */
                            done ? __( '%s recorded', 'pandatask' ) : __( '%s logged so far', 'pandatask' ),
                            formatDuration(recorded ?? 0)
                        )}</span>
                        {task.estimated_effort_seconds != null && <span className="pandat69-time-estimate">{interpolateTimeParts(
                            /* translators: %s: estimated duration. */
                            __( 'Estimated %s', 'pandatask' ),
                            formatDuration(task.estimated_effort_seconds)
                        )}</span>}
                        {Number(aggregate?.post_completion_seconds) > 0 && <span>{sprintf(
                            /* translators: %s: duration after completion. */
                            __( '+ %s after completion', 'pandatask' ),
                            formatDuration(aggregate.post_completion_seconds)
                        )}</span>}
                        {needsResolution && <span className="pandat69-time-attention">{__( 'Your time needs review', 'pandatask' )}</span>}
                        {resolution?.state === 'not_tracked' && <span>{__( 'Your time not tracked', 'pandatask' )}</span>}
                    </>}
                </span>
            )}
        >
            <Disclosure variant="inline" headingLevel={4} className="pandat69-time-accounting" title={__( 'Full time breakdown', 'pandatask' )}>
                <p className="pandat69-ui-field-hint">{__( 'These figures include overlapping totals for all contributors; do not add them together.', 'pandatask' )}</p>
                <dl className="pandat69-task-time-breakdown">
                    {stats.map(([label, seconds]) => <div key={label}><dt>{label}</dt><dd>{formatDuration(seconds)}</dd></div>)}
                </dl>
            </Disclosure>
                {estimateDifference != null && <p className="pandat69-ui-field-hint">{(() => {
                    const timeLabel = done ? __( 'Recorded time', 'pandatask' ) : __( 'Logged so far', 'pandatask' );
                    if (estimateDifference === 0) return sprintf(
                        /* translators: %s: label for the recorded or logged time. */
                        __( '%s matches the estimate.', 'pandatask' ),
                        timeLabel
                    );
                    return estimateDifference > 0 ? sprintf(
                        /* translators: 1: label for the recorded or logged time, 2: duration over the estimate. */
                        __( '%1$s is %2$s over the estimate.', 'pandatask' ),
                        timeLabel,
                        formatDuration(Math.abs(estimateDifference))
                    ) : sprintf(
                        /* translators: 1: label for the recorded or logged time, 2: duration under the estimate. */
                        __( '%1$s is %2$s under the estimate.', 'pandatask' ),
                        timeLabel,
                        formatDuration(Math.abs(estimateDifference))
                    );
                })()}</p>}
                {needsResolution && <TimeResolutionForm taskId={task.id} specificSeconds={specific} />}
                <Button onClick={() => { setEditing(null); setLogging(value => !value); }}>
                    {logging ? __( 'Cancel logging', 'pandatask' ) : done ? __( 'Log follow-up work', 'pandatask' ) : __( 'Add time', 'pandatask' )}
                </Button>
                {logging && <WorkEntryForm task={task} compact onSaved={() => setLogging(false)} />}
                {editing && <WorkEntryForm key={editing.id} initialValues={editing} isSubmitting={updateEntry.isPending}
                    submitLabel={__( 'Save work entry', 'pandatask' )} onSubmitOverride={payload => updateEntry.mutateAsync({ id: editing.id, data: payload, previousAllocations: editing.allocations })}
                    onSaved={() => setEditing(null)} />}
                {editing && <Button variant="quiet" size="sm" onClick={() => setEditing(null)}>{__( 'Cancel editing', 'pandatask' )}</Button>}
                {data?.entries?.length > 0 && <div className="pandat69-task-work-details">
                    <h4>{__( 'Your work entries', 'pandatask' )}</h4>
                    <ul>{data.entries.map(entry => <li key={entry.id}>
                        <div><strong>{entry.title}</strong><br />{formatDate(entry.work_date)} · {formatDuration(entry.duration_seconds)}{entry.activity_type ? ` · ${getWorkTypeLabel(entry.activity_type, activityTypes)}` : ''}{entry.capacity ? ` · ${getCapacityLabel(entry.capacity) || entry.capacity}` : ''}</div>
                        {entry.kind !== 'residual' && entry.can_manage && <span className="pandat69-task-entry-actions">
                            <Button variant="quiet" size="sm" aria-label={sprintf(
                                /* translators: %s: work entry title. */
                                __( 'Edit %s', 'pandatask' ),
                                entry.title
                            )} onClick={() => { setLogging(false); setEditing(entry); }}>{__( 'Edit', 'pandatask' )}</Button>
                            <Button variant="quiet" size="sm" pending={deleteEntry.isPending} aria-label={sprintf(
                                /* translators: %s: work entry title. */
                                __( 'Delete %s', 'pandatask' ),
                                entry.title
                            )} onClick={(event) => void deleteWorkEntry(entry, event.currentTarget)}>{__( 'Delete', 'pandatask' )}</Button>
                        </span>}
                    </li>)}</ul>
                </div>}
        </Disclosure>
    );
};

export default TaskTimeCard;
