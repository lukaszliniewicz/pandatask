import { __ } from '@wordpress/i18n';
import { useCallback, useEffect, useLayoutEffect, useRef } from 'react';
import { createPendingCaptureStore } from '../../shared/notes/pending-captures.js';
import { useModalControls } from '../components/Modal';
const store = createPendingCaptureStore();

// Serialize autosave, close-time persistence and capture checkpoints.
export const useNoteDraft = ( {
	note,
	pending,
	busy,
	hasDraft,
	dirty,
	makeRecord,
	captureAccount,
	captureId,
	registerClose,
	setDraftStatus,
} ) => {
	const modalControls = useModalControls();
	const writes = useRef( Promise.resolve() ),
		frozenRef = useRef( Boolean( pending ) ),
		durableRef = useRef( Boolean( pending ) );
	const queueWrite = useCallback( ( action ) => {
		const next = writes.current.then( action );
		writes.current = next.catch( () => {} );
		return next;
	}, [] );
	const keepDraft = useCallback( async () => {
		if ( busy ) {
			throw new Error(
				__(
					'Wait for the save receipt before closing; your capture is being kept.',
					'pandatask'
				)
			);
		}
		if ( note ) {
			// Editing a saved note: the Modal's own discard check (the
			// same one the task form uses) has already asked before this
			// close reaches us, so there is no draft to keep here.
			return;
		}
		if ( pending ) {
			return;
		}
		if ( ! hasDraft ) {
			await queueWrite( () => store.remove( captureAccount, captureId ) );
			return;
		}
		await queueWrite( () =>
			frozenRef.current ? undefined : store.put( makeRecord() )
		);
		setDraftStatus( __( 'Draft kept on this device.', 'pandatask' ) );
	}, [
		busy,
		note,
		pending,
		hasDraft,
		queueWrite,
		captureAccount,
		captureId,
		makeRecord,
		setDraftStatus,
	] );
	// A layout effect, so the dialog knows before the next key press.
	// Only edits to a saved note count as unsaved changes: a new capture
	// is autosaved as a draft on this device, so closing it keeps the
	// draft instead of asking to discard it.
	useLayoutEffect( () => {
		modalControls?.setDirty( Boolean( note && dirty ) );
	}, [ modalControls, note, dirty ] );
	useEffect( () => {
		return () => {
			modalControls?.setDirty( false );
		};
	}, [ modalControls ] );
	useEffect( () => {
		registerClose?.( keepDraft );
		return () => registerClose?.( null );
	}, [ keepDraft, registerClose ] );
	useEffect( () => {
		if ( note || pending || ! hasDraft || busy ) {
			return undefined;
		}
		const timer = setTimeout( () => {
			keepDraft().catch( () =>
				setDraftStatus(
					__(
						'Draft storage is unavailable. Keep this window open until it is saved.',
						'pandatask'
					)
				)
			);
		}, 500 );
		return () => clearTimeout( timer );
	}, [ busy, hasDraft, keepDraft, note, pending, setDraftStatus ] );
	return { queueWrite, frozenRef, durableRef };
};
