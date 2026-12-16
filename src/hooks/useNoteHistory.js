import { __ } from '@wordpress/i18n';
import { useState } from 'react';
import { useConfig } from '../context/ConfigContext';

export const useNoteHistory = ( noteId ) => {
	const { apiClient } = useConfig();
	const [ state, setState ] = useState( {
		revisions: null,
		past: null,
		page: 1,
		pages: 1,
		busy: false,
		error: '',
	} );
	const clear = () =>
		setState( {
			revisions: null,
			past: null,
			page: 1,
			pages: 1,
			busy: false,
			error: '',
		} );
	const load = async ( version = null, page = 1 ) => {
		setState( ( value ) => ( { ...value, busy: true, error: '' } ) );
		try {
			const result = await apiClient.get(
				`notes/${ noteId }/revisions${ version ? `/${ version }` : '' }`,
				version ? {} : { params: { page, per_page: 30 } }
			);
			setState( ( value ) => ( {
				...value,
				busy: false,
				...( version
					? { past: result.revision }
					: {
							revisions: result.revisions,
							page: result.page,
							pages: result.total_pages,
						} ),
			} ) );
		} catch {
			setState( ( value ) => ( {
				...value,
				busy: false,
				past: null,
				revisions: null,
				error: __( 'History could not be opened.', 'pandatask' ),
			} ) );
		}
	};
	return { ...state, load, clear };
};
