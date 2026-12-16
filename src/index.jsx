import React, { Suspense, useMemo } from 'react';
import { createRoot } from 'react-dom/client';
import { QueryClientProvider } from '@tanstack/react-query';
import TaskBoard from './components/TaskBoard';
import AppErrorBoundary from './components/AppErrorBoundary';
import LazyLoadBoundary from './components/LazyLoadBoundary';
import { ConfigProvider } from './context/ConfigContext';
import { CompletionProvider } from './context/CompletionContext';
import { createApiClient } from './api/client';
import { createPandataskQueryClient } from './query/createQueryClient';
import { lazyWithRetry } from './utils/lazyWithRetry';
import '../assets/scss/main.scss';
import { AppearanceProvider } from './appearance/AppearanceContext';
import { attachOwnAppearance } from './appearance/preference';
import { ConfirmProvider, ToastProvider } from './components/ui';
import { __ } from '@wordpress/i18n';

const GroupWorkLogsView = lazyWithRetry( () =>
	import( /* webpackChunkName: "group-work-logs-view" */ './components/GroupWorkLogsView' )
);
const BugTracker = lazyWithRetry( () =>
	import( /* webpackChunkName: "bug-tracker" */ './components/BugTracker' )
);
const FloatingBugReporter = lazyWithRetry( () =>
	import( /* webpackChunkName: "floating-bug-reporter" */ './components/FloatingBugReporter' )
);

const mountedRoots = new WeakMap();

const applyPandataskBoundary = ( root ) => {
	if ( ! root ) {
		return () => {};
	}

	// The mount node is deliberately separate from the application shell. Keeping
	// `.pandat69-container` on both levels makes host-theme list/layout rules leak
	// into the nested board and causes duplicated spacing on shortcode pages.
	root.classList.remove( 'pandat69-container', 'pandat69-viewport-shell' );
	root.classList.add( 'pandat69-mount', 'pandat69-root' );
	const adapter = typeof window !== 'undefined' ? window.PandataskAppearanceAdapter : null;
	if ( typeof adapter?.mount === 'function' ) {
		return adapter.mount( root );
	}
	return attachOwnAppearance( root );
};

const renderInto = ( container, element ) => {
	if ( ! container ) {
		throw new Error( 'A valid Pandatask mount container is required.' );
	}

	let record = mountedRoots.get( container );

	if ( ! record ) {
		container.replaceChildren();
		record = { root: createRoot( container ), token: null, restoreAppearance: applyPandataskBoundary( container ) };
		mountedRoots.set( container, record );
	} else {
		container.classList.remove( 'pandat69-container', 'pandat69-viewport-shell' );
		container.classList.add( 'pandat69-mount', 'pandat69-root' );
	}

	const token = Symbol( 'pandatask-mount' );
	record.token = token;
	record.root.render( <AppearanceProvider owner={ container }>{ element }</AppearanceProvider> );
	container.dataset.reactMounted = 'true';

	return () => {
		const current = mountedRoots.get( container );
		if ( ! current || current.token !== token ) {
			return;
		}
		current.root.unmount();
		if ( typeof current.restoreAppearance === 'function' ) {
			current.restoreAppearance();
		}
		mountedRoots.delete( container );
		delete container.dataset.reactMounted;
	};
};

// Wrapper for simple components that need API context but not the full board.
const AppWrapper = ( { apiSettings, currentUser, children, boardName } ) => {
	const queryClient = useMemo( () => createPandataskQueryClient(), [] );
	const apiClient = useMemo(
		() =>
			apiSettings.apiClient ||
			createApiClient( {
				root: apiSettings.root,
				nonce: apiSettings.nonce,
			} ),
		[ apiSettings.apiClient, apiSettings.nonce, apiSettings.root ]
	);
	const config = useMemo(
		() => ( {
			boardName,
			apiClient,
			currentUser,
			isStandalone: true,
			text: apiSettings.text || {},
		} ),
		[ apiClient, apiSettings.text, boardName, currentUser ]
	);

	return (
		<ConfigProvider config={ config }>
			<QueryClientProvider client={ queryClient }>
				<AppErrorBoundary><ToastProvider><ConfirmProvider><CompletionProvider>{ children }</CompletionProvider></ConfirmProvider></ToastProvider></AppErrorBoundary>
			</QueryClientProvider>
		</ConfigProvider>
	);
};

const resolveSettings = ( apiSettings ) =>
	apiSettings || window.pandatask_api_settings || {};

const resolveCurrentUser = ( settings, currentUser ) =>
	currentUser || {
		id: settings.current_user_id,
		name: settings.current_user_display_name,
	};

const mountBoard = ( container, props = {} ) => {
	const settings = resolveSettings( props.apiSettings );
	const currentUser = resolveCurrentUser( settings, props.currentUser );

	// Signed-out visitors get a sign-in prompt and no board queries (O-07,
	// SA-05). The shortcode already refuses no-access visitors server side;
	// hosts mounting through this API can pass accessDenied for the same.
	if ( ! Number( currentUser?.id ) || props.accessDenied || container?.dataset?.boardAccess === 'denied' ) {
		const signedOut = ! Number( currentUser?.id );
		const loginUrl = settings.login_url || `${ settings.home_url || '' }wp-login.php`;
		return renderInto(
			container,
			<div className="pandat69-shortcode-notice" role="note">
				{ signedOut ? (
					<>
						<p>{__( 'Sign in to view this board.', 'pandatask' )}</p>
						<p>
							<a href={ loginUrl }>{__( 'Sign in', 'pandatask' )}</a>
						</p>
					</>
				) : (
					<p>{__( 'You do not have access to this board.', 'pandatask' )}</p>
				) }
			</div>
		);
	}

	return renderInto(
		container,
		<AppErrorBoundary>
			<TaskBoard
				boardName={ props.boardName || container?.dataset?.boardName }
				apiSettings={ settings }
				currentUser={ resolveCurrentUser( settings, props.currentUser ) }
				isStandalone={ props.isStandalone ?? true }
				embedded={ Boolean( props.embedded ) }
			/>
		</AppErrorBoundary>
	);
};

const mountFloatingBugReporter = ( container, props = {} ) => {
	const settings = resolveSettings( props.apiSettings );
	const boardName = props.boardName || container?.dataset?.boardName;
	return renderInto(
		container,
		<AppErrorBoundary>
			<AppWrapper
				apiSettings={ settings }
				currentUser={ resolveCurrentUser( settings, props.currentUser ) }
				boardName={ boardName }
			>
				<LazyLoadBoundary quiet>
					<Suspense fallback={ null }>
						<FloatingBugReporter
							boardName={ boardName }
							defaultAssigneeId={
								props.defaultAssigneeId ||
								container?.dataset?.defaultAssigneeId
							}
							initialOpen={ props.initialOpen || false }
						/>
					</Suspense>
				</LazyLoadBoundary>
			</AppWrapper>
		</AppErrorBoundary>
	);
};

const mountGroupWorkLogs = ( container, props = {} ) => {
	const settings = resolveSettings( props.apiSettings );
	const groupId = Number( props.groupId || container?.dataset?.groupId || 0 );
	return renderInto(
		container,
		<AppErrorBoundary>
			<AppWrapper
				apiSettings={ settings }
				currentUser={ resolveCurrentUser( settings, props.currentUser ) }
				boardName={ `group_${ groupId }` }
			>
				<LazyLoadBoundary>
					<Suspense
						fallback={
							<div className="pandat69-loading" role="status">
								{__( 'Loading shared work logs…', 'pandatask' )}
							</div>
						}
					>
						<GroupWorkLogsView groupId={ groupId } />
					</Suspense>
				</LazyLoadBoundary>
			</AppWrapper>
		</AppErrorBoundary>
	);
};

// Merge with integrations registered by the host instead of replacing the
// shared namespace.
window.Pandatask = {
	...( window.Pandatask || {} ),
	mountBoard,
	mountFloatingBugReporter,
	mountGroupWorkLogs,
};

const bootstrapStandaloneMounts = () => {
	const apiSettings = resolveSettings();
	const currentUser = resolveCurrentUser( apiSettings );

	document
		.querySelectorAll( '[data-pandatask-board-root]' )
		.forEach( ( container ) => {
			if ( container.dataset.reactMounted !== 'true' ) {
				mountBoard( container, {
					boardName: container.dataset.boardName,
					apiSettings,
					currentUser,
					isStandalone: true,
				} );
			}
		} );

	document
		.querySelectorAll( '.pandat69-bug-tracker-container' )
		.forEach( ( container ) => {
			if ( container.dataset.reactMounted === 'true' ) {
				return;
			}
			const { boardName, defaultAssigneeId } = container.dataset;
			renderInto(
				container,
				<AppErrorBoundary>
					<AppWrapper
						apiSettings={ apiSettings }
						currentUser={ currentUser }
						boardName={ boardName }
					>
						<LazyLoadBoundary>
							<Suspense
								fallback={
									<div className="pandat69-loading" role="status">
										{__( 'Loading reports…', 'pandatask' )}
									</div>
								}
							>
								<BugTracker
									boardName={ boardName }
									defaultAssigneeId={ defaultAssigneeId }
								/>
							</Suspense>
						</LazyLoadBoundary>
					</AppWrapper>
				</AppErrorBoundary>
			);
		} );

	document
		.querySelectorAll( '[data-pandatask-group-work-logs-root]' )
		.forEach( ( container ) => {
			if ( container.dataset.reactMounted !== 'true' ) {
				mountGroupWorkLogs( container, {
					groupId: container.dataset.groupId,
					apiSettings,
					currentUser,
				} );
			}
		} );

	const floatingContainer = document.getElementById(
		'pandat69-floating-bug-reporter-root'
	);
	if (
		floatingContainer &&
		floatingContainer.dataset.reactMounted !== 'true' &&
		floatingContainer.dataset.pandataskLoading !== 'true'
	) {
		mountFloatingBugReporter( floatingContainer, {
			boardName: floatingContainer.dataset.boardName,
			defaultAssigneeId: floatingContainer.dataset.defaultAssigneeId,
			apiSettings,
			currentUser,
		} );
	}
};

if ( document.readyState === 'loading' ) {
	document.addEventListener( 'DOMContentLoaded', bootstrapStandaloneMounts, {
		once: true,
	} );
} else {
	queueMicrotask( bootstrapStandaloneMounts );
}
