import React, { useRef } from 'react';
import { Chip } from './ui';
import Button from './ui/Button';
import { restoreWhenRemoved } from '../utils/focusNeighbour';
import { __ } from '@wordpress/i18n';

// One row naming every active filter. Removing a chip hands focus to
// the next chip, else the Reset button, else the caller's fallback
// (the filter button on the tasks tab), so focus never lands on <body>
// when the chip under it unmounts.
const ActiveFilters = ({ chips, onRemove, showReset = false, onReset, fallbackRef = null, label = __( 'Active filters', 'pandatask' ) }) => {
	const rowRef = useRef(null);
	const resetRef = useRef(null);

	const fallbackTarget = () => {
		const fallback = fallbackRef?.current;
		if (fallback?.isConnected) {
			return fallback;
		}
		const root = rowRef.current?.closest('.pandat69-container') || document;
		const heading = root.querySelector('#pandatask-project-index-title');
		if (heading) {
			if (!heading.hasAttribute('tabindex')) {
				heading.setAttribute('tabindex', '-1');
			}
			return heading;
		}
		return root.querySelector('[data-active-filter-fallback]') || null;
	};

	const focusAfterRemoval = (removedElement, index) => {
		if (!removedElement) {
			return;
		}
		restoreWhenRemoved(removedElement, () => {
			const row = rowRef.current;
			const removeButtons = row
				? [...row.querySelectorAll('.pandat69-ui-chip-action')]
				: [];
			const target = removeButtons[index]
				|| (resetRef.current?.isConnected ? resetRef.current : null)
				|| fallbackTarget();
			target?.focus({ preventScroll: true });
		});
	};

	if (!chips.length && !showReset) {
		return null;
	}

	return (
		<div ref={rowRef} className="pandat69-active-filters" aria-label={label}>
			{chips.map((chip, index) => (
				<Chip
					key={chip.id}
					onRemove={(event) => {
						focusAfterRemoval(event.currentTarget, index);
						onRemove(chip);
					}}
					removeLabel={chip.removeLabel}
				>
					{chip.label}
				</Chip>
			))}
			{showReset && (
				<Button
					ref={resetRef}
					variant="quiet"
					size="sm"
					className="pandat69-active-filters-reset"
					onClick={(event) => {
						focusAfterRemoval(event.currentTarget, chips.length);
						onReset?.();
					}}
				>
					{__( 'Reset filters', 'pandatask' )}
				</Button>
			)}
		</div>
	);
};

export default ActiveFilters;
