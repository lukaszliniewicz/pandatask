import React from 'react';
import Icon from './Icon';
import { priorityLevelLabel, priorityLevelName } from '../priorityModel.mjs';
import { __, sprintf } from '@wordpress/i18n';

// Priority on cards and rows: High and Urgent are named, with a flag glyph;
// Normal and Low are the default noise and show nothing. Detail metadata
// passes `always` so every level is named there.
export const PriorityLabel = ({ priority, always = false }) => {
	const level = priorityLevelName(priority);
	if (!always && (level === 'Low' || level === 'Normal')) {
		return null;
	}
	const label = priorityLevelLabel(level);
	const className = level === 'Urgent' ? 'pandat69-meta-urgent-priority' : 'pandat69-meta-high-priority';
	return (
		<span title={sprintf(
			/* translators: %s: priority level. */
			__( 'Priority: %s', 'pandatask' ),
			label
		)} className={className}>
			<Icon name="flag" size={15} /> {label}
		</span>
	);
};

// Overdue is a word and an icon beside the date, never colour alone.
export const OverdueLabel = () => (
	<span className="pandat69-meta-overdue-label">
		<Icon name="circle-alert" size={15} />{' '}{__( 'Overdue', 'pandatask' )}
	</span>
);
