import { useEffect, useMemo, useReducer, useRef, useState } from 'react';
import {
	copyFlowPresentation,
	createFlowEditor,
	flowEditorReducer,
	flowPresentationsEqual,
} from '../projectFlowCanvasModel.mjs';
import { useConfirm } from '../components/ui';
import { __ } from '@wordpress/i18n';

// Layout refreshes update the shared presentation without replacing an active draft.
// Query-cache ownership and pending-save identity guards remain in useProjectFlowLayout.
export const useProjectFlowDraft = ( {
	canManage,
	layout,
	initialDraft,
	onDraftChange,
	onSave,
	onReload,
} ) => {
	const [ editor, dispatch ] = useReducer(
		flowEditorReducer,
		initialDraft,
		( draft ) =>
			canManage && draft?.active
				? { ...draft, dragBefore: null }
				: createFlowEditor()
	);
	const askConfirm = useConfirm();
	const [ saving, setSaving ] = useState( false );
	const savingRef = useRef( false );
	const [ saveError, setSaveError ] = useState( null );
	const [ notice, setNotice ] = useState( '' );
	const arranging = editor.active && canManage;
	const savedPresentation = useMemo(
		() => copyFlowPresentation( layout ),
		[ layout ]
	);
	const presentation = arranging ? editor.present : savedPresentation;
	const dirty =
		arranging &&
		! flowPresentationsEqual( editor.present, editor.baseline );
	const conflict =
		arranging &&
		( editor.revision !== layout.revision || saveError?.status === 409 );

	useEffect( () => {
		onDraftChange( editor );
	}, [ editor, onDraftChange ] );
	useEffect( () => {
		if ( ! canManage && editor.active ) {
			dispatch( { type: 'stop' } );
		}
	}, [ canManage, editor.active ] );
	useEffect( () => {
		if ( ! dirty ) {
			return undefined;
		}
		const beforeUnload = ( event ) => {
			event.preventDefault();
			event.returnValue = '';
		};
		window.addEventListener( 'beforeunload', beforeUnload );
		return () => window.removeEventListener( 'beforeunload', beforeUnload );
	}, [ dirty ] );

	const startArrangement = ( positions ) => {
		dispatch( {
			type: 'start',
			layout: { ...savedPresentation, positions },
			baseline: { ...savedPresentation, positions },
			revision: layout.revision,
		} );
		setSaveError( null );
		setNotice( '' );
	};
	const discardArrangement = async () => {
		if (
			dirty &&
			! ( await askConfirm( {
				title: __( 'Discard your unsaved arrangement?', 'pandatask' ),
				description: __(
					'Your unsaved arrangement will be lost.',
					'pandatask'
				),
				confirmLabel: __( 'Discard', 'pandatask' ),
				tone: 'danger',
			} ) )
		) {
			return false;
		}
		dispatch( { type: 'stop' } );
		setSaveError( null );
		setNotice( __( 'Arrangement discarded.', 'pandatask' ) );
		return true;
	};
	const saveArrangement = async ( positions, taskKeys ) => {
		if ( savingRef.current || conflict ) {
			return false;
		}
		savingRef.current = true;
		setSaving( true );
		setSaveError( null );
		const allowed = new Set( taskKeys );
		try {
			await onSave( {
				expected_revision: editor.revision,
				density: editor.present.density,
				positions: Object.fromEntries(
					Object.entries( positions ).filter( ( [ key ] ) =>
						allowed.has( key )
					)
				),
				accents: Object.fromEntries(
					Object.entries( editor.present.accents ).filter(
						( [ key ] ) => allowed.has( key )
					)
				),
			} );
			dispatch( { type: 'stop' } );
			setNotice( __( 'Shared view saved for everyone.', 'pandatask' ) );
			return true;
		} catch ( error ) {
			setSaveError( error );
			return false;
		} finally {
			savingRef.current = false;
			setSaving( false );
		}
	};
	const reloadArrangement = async () => {
		if (
			dirty &&
			! ( await askConfirm( {
				title: __( 'Load the latest shared view?', 'pandatask' ),
				description: __(
					'Your unsaved arrangement will be discarded.',
					'pandatask'
				),
				confirmLabel: __( 'Discard and load', 'pandatask' ),
				tone: 'danger',
			} ) )
		) {
			return false;
		}
		try {
			const result = await onReload();
			if ( result.isError ) {
				throw result.error;
			}
			dispatch( { type: 'stop' } );
			setSaveError( null );
			setNotice( __( 'Latest shared view loaded.', 'pandatask' ) );
			return true;
		} catch ( error ) {
			setSaveError( error );
			return false;
		}
	};

	return {
		editor,
		dispatch,
		arranging,
		presentation,
		dirty,
		conflict,
		saving,
		savingRef,
		saveError,
		notice,
		setNotice,
		startArrangement,
		discardArrangement,
		saveArrangement,
		reloadArrangement,
	};
};
