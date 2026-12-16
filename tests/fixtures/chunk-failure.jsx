import React, { Suspense, useState } from 'react';
import { createRoot } from 'react-dom/client';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { AppearanceProvider } from '../../src/appearance/AppearanceContext';
import AppErrorBoundary from '../../src/components/AppErrorBoundary';
import LazyLoadBoundary from '../../src/components/LazyLoadBoundary';
import Modal from '../../src/components/Modal';
import { ToastProvider } from '../../src/components/ui';
import { ConfigProvider } from '../../src/context/ConfigContext';
import {
	CompletionProvider,
	useTaskStatusTransition,
} from '../../src/context/CompletionContext';
import { DEFAULT_TASK_STATUSES } from '../../src/hooks/useTaskStatuses';
import { lazyWithRetry } from '../../src/utils/lazyWithRetry';
import '../../assets/scss/main.scss';

const ViewA = lazyWithRetry( () =>
	import( /* webpackChunkName: "chunk-view-a" */ './chunks/ViewA' )
);
const ViewB = lazyWithRetry( () =>
	import( /* webpackChunkName: "chunk-view-b" */ './chunks/ViewB' )
);
const DialogBody = lazyWithRetry( () =>
	import( /* webpackChunkName: "chunk-dialog-body" */ './chunks/DialogBody' )
);
const SelfModal = lazyWithRetry( () =>
	import( /* webpackChunkName: "chunk-self-modal" */ './chunks/SelfModal' )
);
const Reporter = lazyWithRetry( () =>
	import( /* webpackChunkName: "chunk-reporter" */ './chunks/Reporter' )
);

const ThrowingView = () => {
	throw new Error( 'Render blew up' );
};

const LoadingChunk = () => (
	<div className="pandat69-loading" role="status">
		Loading…
	</div>
);

// The completion and reopen dialogs load lazily from CompletionProvider,
// which TaskBoard mounts above its AppErrorBoundary.
const completionApi = {
	get: async ( path ) => {
		if ( path.endsWith( '/statuses' ) ) {
			return { statuses: DEFAULT_TASK_STATUSES, can_manage: false };
		}
		if ( /^tasks\/\d+\/work$/.test( path ) ) {
			return {
				my_time: { specific_seconds: 0, resolution: null },
				can_complete_without_personal_time: true,
			};
		}
		return {};
	},
	post: async () => ( {} ),
	put: async () => ( {} ),
	delete: async () => ( {} ),
};
const completionConfig = {
	apiClient: completionApi,
	boardName: 'fixture',
	currentUser: { id: 8, name: 'Fixture member' },
	features: { workLog: true },
};
const completionQueries = new QueryClient( {
	defaultOptions: { queries: { retry: false }, mutations: { retry: false } },
} );
const openTask = {
	id: 31,
	name: 'Print the agenda',
	status: 'pending',
	board_name: 'fixture',
	can_edit: true,
};

const CompletionControls = () => {
	const { setStatus } = useTaskStatusTransition();
	return (
		<p>
			<button
				type="button"
				onClick={ () => void setStatus( openTask, 'done' ).catch( () => {} ) }
			>
				Complete the task
			</button>{' '}
			<button
				type="button"
				onClick={ () =>
					void setStatus( { ...openTask, status: 'done' }, 'pending' ).catch(
						() => {}
					)
				}
			>
				Reopen the task
			</button>
		</p>
	);
};

const Fixture = () => {
	const [ tab, setTab ] = useState( 'b' );
	const [ dialogOpen, setDialogOpen ] = useState( false );
	const [ selfOpen, setSelfOpen ] = useState( false );
	return (
		<main className="pandat69-root pandat69-container">
			<h1>Chunk failure fixture</h1>
			<div role="tablist" aria-label="Fixture views">
				<button
					type="button"
					role="tab"
					aria-selected={ tab === 'a' }
					onClick={ () => setTab( 'a' ) }
				>
					Lazy view A
				</button>{' '}
				<button
					type="button"
					role="tab"
					aria-selected={ tab === 'b' }
					onClick={ () => setTab( 'b' ) }
				>
					Lazy view B
				</button>{' '}
				<button
					type="button"
					role="tab"
					aria-selected={ tab === 'broken' }
					onClick={ () => setTab( 'broken' ) }
				>
					Broken view
				</button>
			</div>
			<div data-testid="view-panel">
				{ tab === 'a' && (
					<LazyLoadBoundary>
						<Suspense fallback={ <LoadingChunk /> }>
							<ViewA />
						</Suspense>
					</LazyLoadBoundary>
				) }
				{ tab === 'b' && (
					<LazyLoadBoundary>
						<Suspense fallback={ <LoadingChunk /> }>
							<ViewB />
						</Suspense>
					</LazyLoadBoundary>
				) }
				{ tab === 'broken' && <ThrowingView /> }
			</div>
			<button type="button" onClick={ () => setDialogOpen( true ) }>
				Open lazy dialog
			</button>
			<button type="button" onClick={ () => setSelfOpen( true ) }>
				Open self-owned dialog
			</button>
			{ selfOpen && (
				<LazyLoadBoundary
					dialogTitle="Self-owned dialog"
					onClose={ () => setSelfOpen( false ) }
				>
					<Suspense fallback={ <LoadingChunk /> }>
						<SelfModal onClose={ () => setSelfOpen( false ) } />
					</Suspense>
				</LazyLoadBoundary>
			) }
			<Modal
				isOpen={ dialogOpen }
				onClose={ () => setDialogOpen( false ) }
				title="Lazy dialog"
			>
				<LazyLoadBoundary>
					<Suspense fallback={ <LoadingChunk /> }>
						<DialogBody />
					</Suspense>
				</LazyLoadBoundary>
			</Modal>
			<CompletionControls />
			<div data-testid="reporter-slot">
				<LazyLoadBoundary quiet>
					<Suspense fallback={ null }>
						<Reporter />
					</Suspense>
				</LazyLoadBoundary>
			</div>
		</main>
	);
};

// The owner is the themed mount itself, as in the product: dialogs portal to
// <body> and take their palette from it.
const Mount = () => {
	const [ owner, setOwner ] = useState( null );
	return (
		<div
			ref={ setOwner }
		>
			<AppearanceProvider owner={ owner }>
				<ConfigProvider config={ completionConfig }>
					<QueryClientProvider client={ completionQueries }>
						<ToastProvider>
							<CompletionProvider>
								<AppErrorBoundary>
									<Fixture />
								</AppErrorBoundary>
							</CompletionProvider>
						</ToastProvider>
					</QueryClientProvider>
				</ConfigProvider>
			</AppearanceProvider>
		</div>
	);
};

createRoot( document.getElementById( 'root' ) ).render( <Mount /> );
