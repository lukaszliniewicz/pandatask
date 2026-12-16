import { __ } from '@wordpress/i18n';
import {
	normalizeMermaidContent,
	readMermaidFigure,
	validateMermaidSource,
} from './mermaidContent.mjs';

let mermaidPromise = null;
let renderSequence = 0;
let appliedThemeKey = '';

// Appearance token fallbacks, used only when no boundary element can be
// read (the editor preview before a board mounts). Values mirror
// assets/scss/base/_tokens.scss.
const TOKEN_FALLBACKS = {
	light: {
		surface: '#ffffff',
		text: '#343a40',
		muted: '#5f6872',
		sunken: '#eef1f5',
		canvas: '#f8f9fa',
		controlBorder: '#788391',
		action: '#246fbd',
		selection: '#dcecff',
		selectionText: '#17395f',
	},
	dark: {
		surface: '#18222e',
		text: '#edf2f7',
		muted: '#b6c2cf',
		sunken: '#0d141c',
		canvas: '#111820',
		controlBorder: '#8394a8',
		action: '#9ecbff',
		selection: '#294f76',
		selectionText: '#f2f7ff',
	},
};
const BOUNDARY_SELECTOR = '[data-pandatask-mode]';
const MERMAID_FIGURE_SELECTOR = 'figure.pandat69-mermaid, figure.iarf-mermaid';
const MERMAID_STAGE_SELECTOR = '.pandat69-mermaid-stage, .iarf-mermaid-stage';

// Theme variables come from the appearance tokens on the element's boundary,
// so a diagram drawn in light is redrawn in the dark values after a switch
// instead of keeping a forced white stage (PT-UX-057).
export const resolveMermaidTheme = ( element ) => {
	const doc = element?.ownerDocument || document;
	const boundary =
		element?.closest?.( BOUNDARY_SELECTOR ) ||
		doc.querySelector( BOUNDARY_SELECTOR ) ||
		doc.documentElement;
	const modeValue =
		boundary?.dataset?.pandataskMode ||
		boundary?.closest?.( '[data-pandatask-mode]' )?.dataset
			?.pandataskMode ||
		doc.documentElement.dataset?.pandataskMode ||
		( doc.defaultView?.matchMedia?.( '(prefers-color-scheme: dark)' )
			.matches
			? 'dark'
			: 'light' );
	const mode = modeValue === 'dark' ? 'dark' : 'light';
	const fallback = TOKEN_FALLBACKS[ mode ];
	const computed = doc.defaultView?.getComputedStyle( boundary );
	const token = ( name, key ) => {
		const value = computed?.getPropertyValue( name ).trim();
		return value || fallback[ key ];
	};
	const surface = token( '--pandatask-color-surface', 'surface' );
	const text = token( '--pandatask-color-text', 'text' );
	const controlBorder = token(
		'--pandatask-color-control-border',
		'controlBorder'
	);
	return {
		mode,
		fontFamily:
			computed?.getPropertyValue( '--pandatask-font-family' ).trim() ||
			undefined,
		themeVariables: {
			background: surface,
			mainBkg: surface,
			textColor: text,
			primaryColor: token( '--pandatask-color-sunken', 'sunken' ),
			primaryTextColor: text,
			primaryBorderColor: controlBorder,
			secondaryColor: token( '--pandatask-color-canvas', 'canvas' ),
			tertiaryColor: token( '--pandatask-color-sunken', 'sunken' ),
			lineColor: token( '--pandatask-color-muted', 'muted' ),
			nodeBorder: controlBorder,
			clusterBkg: token( '--pandatask-color-sunken', 'sunken' ),
			clusterBorder: controlBorder,
			defaultLinkColor: token( '--pandatask-color-action', 'action' ),
			edgeLabelBackground: surface,
			actorBkg: token( '--pandatask-color-sunken', 'sunken' ),
			actorBorder: controlBorder,
			actorTextColor: text,
			actorLineColor: token( '--pandatask-color-muted', 'muted' ),
			signalColor: text,
			signalTextColor: text,
			noteBkgColor: token( '--pandatask-color-selection', 'selection' ),
			noteTextColor: token(
				'--pandatask-color-selection-text',
				'selectionText'
			),
			noteBorderColor: controlBorder,
			labelTextColor: text,
			titleColor: text,
		},
	};
};

const PANDATASK_MERMAID_CONFIG = {
	startOnLoad: false,
	securityLevel: 'strict',
	suppressErrorRendering: true,
	theme: 'base',
	fontFamily:
		'system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif',
	htmlLabels: false,
	maxTextSize: 50_000,
	maxEdges: 500,
	secure: [
		'secure',
		'securityLevel',
		'startOnLoad',
		'maxTextSize',
		'maxEdges',
		'suppressErrorRendering',
		'theme',
		'themeVariables',
		'themeCSS',
		'fontFamily',
		'htmlLabels',
		'dompurifyConfig',
	],
	flowchart: {
		htmlLabels: false,
		useMaxWidth: true,
	},
};

// Own the module and its lockfile-resolved sanitizer. The published standalone
// asset embeds an older DOMPurify and an unrelated page global is not our runtime.
const loadMermaid = async () => {
	if ( ! mermaidPromise ) {
		mermaidPromise = import( 'mermaid' )
			.then( ( { default: mermaid } ) => {
				mermaid.initialize( PANDATASK_MERMAID_CONFIG );
				return mermaid;
			} )
			.catch( ( error ) => {
				mermaidPromise = null;
				throw error;
			} );
	}
	return mermaidPromise;
};

const replaceAccessibility = ( svg, content, id ) => {
	if ( ! content.title && ! content.description ) {
		return;
	}

	svg.querySelectorAll( ':scope > title, :scope > desc' ).forEach( ( node ) =>
		node.remove()
	);

	if ( content.description ) {
		const description = svg.ownerDocument.createElementNS(
			'http://www.w3.org/2000/svg',
			'desc'
		);
		description.id = `${ id }-description`;
		description.textContent = content.description;
		svg.insertBefore( description, svg.firstChild );
		svg.setAttribute( 'aria-describedby', description.id );
	} else {
		svg.removeAttribute( 'aria-describedby' );
	}

	if ( content.title ) {
		const title = svg.ownerDocument.createElementNS(
			'http://www.w3.org/2000/svg',
			'title'
		);
		title.id = `${ id }-title`;
		title.textContent = content.title;
		svg.insertBefore( title, svg.firstChild );
		svg.setAttribute( 'aria-labelledby', title.id );
	} else {
		svg.removeAttribute( 'aria-labelledby' );
	}

	svg.setAttribute( 'role', 'img' );
};

const isSafeSvgReference = ( value ) => {
	const normalized = value.trim();
	return ! normalized || normalized.startsWith( '#' );
};

export const sanitizeRenderedSvg = ( rawSvg, content, id ) => {
	const documentNode = new globalThis.DOMParser().parseFromString(
		rawSvg,
		'image/svg+xml'
	);
	if ( documentNode.querySelector( 'parsererror' ) ) {
		throw new Error( __( 'Mermaid returned invalid SVG.', 'pandatask' ) );
	}

	const svg = documentNode.documentElement;
	if ( svg.localName.toLowerCase() !== 'svg' ) {
		throw new Error(
			__( 'Mermaid did not return an SVG document.', 'pandatask' )
		);
	}

	svg.querySelectorAll(
		'script, foreignObject, iframe, object, embed'
	).forEach( ( node ) => node.remove() );
	svg.querySelectorAll( '*' ).forEach( ( element ) => {
		Array.from( element.attributes ).forEach( ( attribute ) => {
			const name = attribute.name.toLowerCase();
			if ( name.startsWith( 'on' ) ) {
				element.removeAttribute( attribute.name );
				return;
			}
			if (
				( name === 'href' || name === 'xlink:href' ) &&
				! isSafeSvgReference( attribute.value )
			) {
				element.removeAttribute( attribute.name );
				return;
			}
			if (
				name === 'style' &&
				/url\((?!\s*['"]?#)/i.test( attribute.value )
			) {
				element.removeAttribute( attribute.name );
			}
		} );
	} );
	svg.querySelectorAll( 'style' ).forEach( ( style ) => {
		if ( /@import|url\((?!\s*['"]?#)/i.test( style.textContent || '' ) ) {
			style.remove();
		}
	} );

	svg.removeAttribute( 'height' );
	svg.removeAttribute( 'width' );
	svg.setAttribute( 'preserveAspectRatio', 'xMidYMid meet' );
	svg.setAttribute( 'focusable', 'false' );
	replaceAccessibility( svg, content, id );

	return new globalThis.XMLSerializer().serializeToString( svg );
};

export const renderMermaidSvg = async ( input, options = {} ) => {
	const content = normalizeMermaidContent( input );
	const validationError = validateMermaidSource( content.source );
	if ( validationError ) {
		throw new Error( validationError );
	}

	const theme = options.theme || resolveMermaidTheme( options.element );
	const mermaid = await loadMermaid();
	const themeKey = JSON.stringify( theme.themeVariables );
	if ( themeKey !== appliedThemeKey ) {
		mermaid.initialize( {
			...PANDATASK_MERMAID_CONFIG,
			themeVariables: theme.themeVariables,
			...( theme.fontFamily ? { fontFamily: theme.fontFamily } : {} ),
		} );
		appliedThemeKey = themeKey;
	}
	const id = `pandatask-mermaid-${ Date.now().toString(
		36
	) }-${ ( ++renderSequence ).toString( 36 ) }`;
	const result = await mermaid.render( id, content.source );
	return sanitizeRenderedSvg( result.svg, content, id );
};

const watchedRoots = new WeakSet();
// Rendering replaces the stage markup, including the source element a
// later appearance change needs, so the parsed content is kept per stage.
const stageContent = new WeakMap();

// Redraw rendered diagrams when the appearance changes under a mounted
// board: the host runtime broadcast, the boundary mode attribute and the
// system preference each mean the current SVG colours are stale.
const watchAppearance = ( root ) => {
	if ( ! root || watchedRoots.has( root ) ) {
		return;
	}
	watchedRoots.add( root );
	const doc = root.ownerDocument || document;
	let observer = null;
	const media = doc.defaultView?.matchMedia?.(
		'(prefers-color-scheme: dark)'
	);
	const rerender = () => {
		if ( ! root.isConnected ) {
			observer?.disconnect();
			media?.removeEventListener?.( 'change', rerender );
			watchedRoots.delete( root );
			return;
		}
		const stale = Array.from(
			root.querySelectorAll( MERMAID_STAGE_SELECTOR )
		).some(
			( stage ) =>
				stage.dataset.pandataskMermaidRendered === '1' &&
				stage.dataset.pandataskMermaidMode !==
					resolveMermaidTheme( stage ).mode
		);
		if ( stale ) {
			void renderMermaidFigures( root );
		}
	};
	observer = new (
		doc.defaultView?.MutationObserver || globalThis.MutationObserver
	)( rerender );
	const filter = {
		attributes: true,
		attributeFilter: [ 'data-pandatask-mode', 'style', 'class' ],
	};
	observer.observe( doc.documentElement, filter );
	const boundary =
		root.closest?.( BOUNDARY_SELECTOR ) ||
		doc.querySelector( BOUNDARY_SELECTOR );
	if ( boundary && boundary !== doc.documentElement ) {
		observer.observe( boundary, filter );
	}
	media?.addEventListener?.( 'change', rerender );
};

export const renderMermaidFigures = async ( root ) => {
	if ( ! root ) {
		return;
	}

	const figures = Array.from(
		root.querySelectorAll( MERMAID_FIGURE_SELECTOR )
	);
	await Promise.all(
		figures.map( async ( figure ) => {
			const stage = figure.querySelector( MERMAID_STAGE_SELECTOR );
			const theme = resolveMermaidTheme( figure );
			if (
				! stage ||
				( stage.dataset.pandataskMermaidRendered === '1' &&
					stage.dataset.pandataskMermaidMode === theme.mode )
			) {
				return;
			}

			const content =
				stageContent.get( stage ) || readMermaidFigure( figure );
			stageContent.set( stage, content );
			const sourceMarkup = stage.innerHTML;
			stage.setAttribute( 'aria-busy', 'true' );

			try {
				const svg = await renderMermaidSvg( content, { theme } );
				stage.innerHTML = svg;
				stage.dataset.pandataskMermaidRendered = '1';
				stage.dataset.pandataskMermaidMode = theme.mode;
				stage.classList.remove( 'pandat69-mermaid-stage-error' );
			} catch ( error ) {
				stage.innerHTML = sourceMarkup;
				stage.classList.add( 'pandat69-mermaid-stage-error' );
				const message = document.createElement( 'p' );
				message.className = 'pandat69-mermaid-error';
				message.setAttribute( 'role', 'status' );
				message.textContent =
					error instanceof Error
						? error.message
						: __( 'Diagram preview unavailable.', 'pandatask' );
				stage.appendChild( message );
			} finally {
				stage.removeAttribute( 'aria-busy' );
			}
		} )
	);
	watchAppearance( root );
};

export const mermaidRuntimeIsLoaded = () => mermaidPromise !== null;
