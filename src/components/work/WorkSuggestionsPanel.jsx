import React, { useState } from 'react';
import { useWorkMutations, useWorkSuggestions } from '../../hooks/useWorkLog';
import WorkEntryForm from './WorkEntryForm';
import { buildSuggestionAllocationOverride } from '../../workLogModel.mjs';
import { formatDate, formatDuration } from '../../dateFormat.mjs';
import Button from '../ui/Button';
import { createInterpolateElement } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

const WorkSuggestionsPanel = ( { filters = {} } ) => {
	const {
		data: suggestions = [],
		isLoading,
		isError,
		refetch,
	} = useWorkSuggestions( filters );
	const { confirmSuggestion, dismissSuggestion } = useWorkMutations();
	const [ adjustingKey, setAdjustingKey ] = useState( '' );
	const [ error, setError ] = useState( '' );

	if ( isLoading ) {
		return (
			<div className="pandat69-work-suggestions is-status" role="status">
				{__( 'Checking connected sources for possible work…', 'pandatask' )}
			</div>
		);
	}
	if ( isError ) {
		return (
			<div className="pandat69-work-suggestions is-status">
				<span>{__( 'Connected work suggestions could not be checked.', 'pandatask' )}</span>
				<Button
					 className="pandat69-compact-control"
					onClick={ () => refetch() }
				>
					{__( 'Try again', 'pandatask' )}
				</Button>
			</div>
		);
	}
	if ( suggestions.length === 0 ) return null;

	const keyFor = ( suggestion ) =>
		`${ suggestion.provider_key }:${ suggestion.external_key }`;

	const acceptSuggestion = async ( suggestion ) => {
		setError( '' );
		try {
			await confirmSuggestion.mutateAsync( {
				provider_key: suggestion.provider_key,
				external_key: suggestion.external_key,
			} );
			setAdjustingKey( '' );
		} catch ( err ) {
			setError(
				err?.response?.data?.message ||
					err?.message ||
					__( 'Could not confirm this work.', 'pandatask' )
			);
		}
	};

	const confirmAdjusted = async ( suggestion, workPayload ) => {
		setError( '' );
		const taskAllocations = Array.isArray( workPayload.allocations )
			? workPayload.allocations
			: [];
		const durationSeconds = Number( workPayload.duration_seconds || 0 );
		const overrides = {
			title: workPayload.title,
			notes: workPayload.notes,
			activity_type: workPayload.activity_type,
			capacity: workPayload.capacity,
			work_date: workPayload.work_date,
			duration_seconds: durationSeconds,
		};

		const allocationOverride = buildSuggestionAllocationOverride(
			durationSeconds,
			suggestion.allocations || [],
			taskAllocations
		);
		if ( allocationOverride ) overrides.allocations = allocationOverride;

		const result = await confirmSuggestion.mutateAsync( {
			provider_key: suggestion.provider_key,
			external_key: suggestion.external_key,
			...overrides,
		} );
		setAdjustingKey( '' );
		return result?.entry || result;
	};

	const dismiss = async ( suggestion ) => {
		setError( '' );
		try {
			await dismissSuggestion.mutateAsync( {
				provider_key: suggestion.provider_key,
				external_key: suggestion.external_key,
			} );
		} catch ( err ) {
			setError(
				err?.response?.data?.message ||
					err?.message ||
					__( 'Could not dismiss this suggestion.', 'pandatask' )
			);
		}
	};

	return (
		<section
			className="pandat69-work-suggestions"
			aria-labelledby="pandat69-work-suggestions-heading"
		>
			<div className="pandat69-work-suggestions-header">
				<div>
					<h3 id="pandat69-work-suggestions-heading">
						{createInterpolateElement(
							sprintf(
								/* translators: %d: number of work suggestions. */
								__( 'Needs confirmation <count>(%d)</count>', 'pandatask' ),
								suggestions.length
							),
							{ count: <span /> }
						)}
					</h3>
					<p>
						{
							__( 'Possible work from connected providers. Nothing here counts toward your totals until you confirm it.', 'pandatask' )
						}
					</p>
				</div>
			</div>

			{ error && (
				<div className="pandat69-error" role="alert">
					{ error }
				</div>
			) }

			<ul className="pandat69-work-suggestion-list">
				{ suggestions.map( ( suggestion ) => {
					const suggestionKey = keyFor( suggestion );
					const isAdjusting = adjustingKey === suggestionKey;
					return (
						<li key={ suggestionKey }>
							{ isAdjusting ? (
								<div style={ { width: '100%' } }>
									<WorkEntryForm
										key={ suggestionKey }
										compact
										initialValues={ suggestion }
										onSubmitOverride={ ( payload ) =>
											confirmAdjusted(
												suggestion,
												payload
											)
										}
										isSubmitting={
											confirmSuggestion.isPending
										}
										submitLabel={__( 'Confirm adjusted', 'pandatask' )}
										allocationHint={__( 'Allocate any part of this work to tasks if useful. When the provider supplied a group allocation, any remaining time stays with that group.', 'pandatask' )}
									/>
									<Button
										onClick={ () => setAdjustingKey( '' ) }
									>
										{__( 'Cancel adjustment', 'pandatask' )}
									</Button>
								</div>
							) : (
								<>
									<div className="pandat69-work-suggestion-main">
										<strong>{ suggestion.title }</strong>
										<span>
											{ formatDate( suggestion.work_date ) } ·{ ' ' }
											{ formatDuration(
												suggestion.duration_seconds
											) }{ ' ' }
											· { suggestion.provider_label }
										</span>
										{ suggestion.reason && (
											<small>{ suggestion.reason }</small>
										) }
										{ suggestion.source_url && (
											<a
												href={ suggestion.source_url }
												target="_blank"
												rel="noreferrer"
											>
												{__( 'Open source', 'pandatask' )}
											</a>
										) }
									</div>
									<div className="pandat69-work-suggestion-actions">
										<Button variant="primary"
											disabled={
												confirmSuggestion.isPending ||
												dismissSuggestion.isPending
											}
											onClick={ () =>
												acceptSuggestion( suggestion )
											}
										>
											{sprintf(
												/* translators: %s: duration of the suggested work. */
												__( 'Confirm %s', 'pandatask' ),
												formatDuration( suggestion.duration_seconds )
											)}
										</Button>
										<Button
											onClick={ () =>
												setAdjustingKey( suggestionKey )
											}
										>
											{__( 'Adjust', 'pandatask' )}
										</Button>
										<Button
											disabled={
												confirmSuggestion.isPending ||
												dismissSuggestion.isPending
											}
											onClick={ () =>
												dismiss( suggestion )
											}
										>
											{__( 'Didn\'t attend', 'pandatask' )}
										</Button>
									</div>
								</>
							) }
						</li>
					);
				} ) }
			</ul>
		</section>
	);
};

export default WorkSuggestionsPanel;
