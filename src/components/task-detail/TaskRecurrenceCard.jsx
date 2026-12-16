import React, { useState } from 'react';
import { useTaskRecurrence } from '../../hooks/useTaskRecurrence';
import Icon from '../Icon';
import Button from '../ui/Button';
import { Disclosure } from '../ui';
import { createInterpolateElement } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

const TaskRecurrenceCard = ( { task, onNavigate, embedded = false } ) => {
	const [ beforeSequence, setBeforeSequence ] = useState( null );
	const { data, isLoading, isError, isFetching, refetch } = useTaskRecurrence(
		task,
		beforeSequence
	);
	if ( ! task.recurrence_series_id ) {
		return null;
	}
	const series = data?.series;
	return (
		<section
			className="pandat69-recurrence-card"
			aria-busy={ isFetching }
			aria-label={__( 'Repeating task', 'pandatask' )}
		>
			{embedded ? <p><strong>{sprintf(
				/* translators: %s: occurrence number. */
				__( 'Occurrence %s', 'pandatask' ),
				task.recurrence_sequence
			)}</strong></p> : <h3>
				<Icon name="refresh" size={ 18 } />{' '}{sprintf(
					/* translators: %s: occurrence number. */
					__( 'Repeating task · occurrence %s', 'pandatask' ),
					task.recurrence_sequence
				)}
			</h3>}
			<p>
				{sprintf(
					/* translators: %s: original scheduled start date. */
					__( 'Originally scheduled for %s. This occurrence keeps its own checklist and work history.', 'pandatask' ),
					task.recurrence_scheduled_start
				)}
			</p>
			{ isLoading && <p role="status">{__( 'Loading series…', 'pandatask' )}</p> }
			{ isError && (
				<p role="alert">
					{createInterpolateElement(
						__( 'The series could not be loaded. <button>Try again</button>', 'pandatask' ),
						{ button: <Button variant="quiet" size="sm" onClick={ () => refetch() } /> }
					)}
				</p>
			) }
			{ series && (
				<>
					<p>
						{ series.active
							? sprintf(
									/* translators: %s: next scheduled start date or unavailable. */
									__( 'Next scheduled start: %s.', 'pandatask' ),
									series.next_start_date || __( 'unavailable', 'pandatask' )
							  )
							: __( 'No further occurrences are scheduled.', 'pandatask' ) }
					</p>
					{ series.active &&
						Number( series.current_task_id ) ===
							Number( task.id ) &&
						task.status === 'done' && (
							<p role="status">
								{__( 'This occurrence is complete. Creation of the next task is pending; the scheduler will retry.', 'pandatask' )}
							</p>
						) }
					{ series.current_task_id &&
						Number( series.current_task_id ) !==
							Number( task.id ) && (
							<Button
								onClick={ () =>
									onNavigate( series.current_task_id )
								}
							>
								{__( 'Open latest occurrence', 'pandatask' )}
							</Button>
						) }
					<Disclosure variant="inline" headingLevel={4} title={__( 'Occurrence history', 'pandatask' )}>
						<ul className="pandat69-recurrence-history">
							{ data.occurrences.map( ( occurrence ) => (
								<li key={ occurrence.id }>
									<Button
										variant="quiet"
										size="sm"
										aria-current={
											Number( occurrence.id ) ===
											Number( task.id )
												? 'page'
												: undefined
										}
										onClick={ () =>
											onNavigate( occurrence.id )
										}
									>
										{
											occurrence.recurrence_scheduled_start
										}{ ' ' }
										· { occurrence.name }
									</Button>
									<span>
										{ Number( occurrence.archived ) === 1
											? __( 'Archived', 'pandatask' )
											: occurrence.status.replace(
													'-',
													' '
											  ) }
										{ occurrence.checklist_total ? (
											<>
												{ ' · ' }
												{ sprintf(
													/* translators: 1: checked steps, 2: total steps. */
													__( '%1$d/%2$d steps', 'pandatask' ),
													occurrence.checklist_checked,
													occurrence.checklist_total
												) }
											</>
										) : '' }
									</span>
								</li>
							) ) }
						</ul>
						{ data.has_more && (
							<Button
								onClick={ () =>
									setBeforeSequence(
										data.next_before_sequence
									)
								}
							>
								{__( 'Older occurrences', 'pandatask' )}
							</Button>
						) }
						{ beforeSequence && (
							<Button
								onClick={ () => setBeforeSequence( null ) }
							>
								{__( 'Recent occurrences', 'pandatask' )}
							</Button>
						) }
					</Disclosure>
				</>
			) }
		</section>
	);
};
export default TaskRecurrenceCard;
