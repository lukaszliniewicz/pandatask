import { mergeAttributes, Node } from '@tiptap/core';
import { __ } from '@wordpress/i18n';

const text = ( element, selector ) =>
	element.querySelector( selector )?.textContent?.trim() || '';

const MERMAID_SELECTOR = ( name ) =>
	`.pandat69-mermaid-${ name }, .iarf-mermaid-${ name }`;

const MermaidNode = Node.create( {
	name: 'mermaid',
	group: 'block',
	atom: true,
	draggable: true,
	selectable: true,

	addAttributes() {
		return {
			source: { default: '' },
			title: { default: '' },
			caption: { default: '' },
			description: { default: '' },
		};
	},

	parseHTML() {
		return [
			{
				tag: 'figure.pandat69-mermaid, figure.iarf-mermaid',
				getAttrs: ( node ) => ( {
					source: text(
						node,
						'.pandat69-mermaid-source code, .iarf-mermaid-source code'
					),
					title: text( node, MERMAID_SELECTOR( 'title' ) ),
					caption: text( node, MERMAID_SELECTOR( 'caption' ) ),
					description: text(
						node,
						MERMAID_SELECTOR( 'description' )
					),
				} ),
			},
		];
	},

	renderHTML( { HTMLAttributes } ) {
		const source = String( HTMLAttributes.source || '' );
		const title = String( HTMLAttributes.title || '' );
		const caption = String( HTMLAttributes.caption || '' );
		const description = String( HTMLAttributes.description || '' );
		// The legacy iarf-mermaid* class names are written alongside the
		// Pandatask names only for rollback safety to 1.9.8 and earlier; they
		// can go two releases after this one.
		const figureAttributes = mergeAttributes(
			{ class: 'pandat69-mermaid iarf-mermaid' },
			Object.fromEntries(
				Object.entries( HTMLAttributes ).filter(
					( [ key ] ) =>
						! [
							'source',
							'title',
							'caption',
							'description',
						].includes( key )
				)
			)
		);

		return [
			'figure',
			figureAttributes,
			[
				'div',
				{ class: 'pandat69-mermaid-header iarf-mermaid-header' },
				[
					'span',
					{ class: 'pandat69-mermaid-badge iarf-mermaid-badge' },
					__( 'Diagram', 'pandatask' ),
				],
				...( title
					? [
							[
								'strong',
								{
									class: 'pandat69-mermaid-title iarf-mermaid-title',
								},
								title,
							],
						]
					: [] ),
			],
			[
				'div',
				{ class: 'pandat69-mermaid-stage iarf-mermaid-stage' },
				[
					'pre',
					{ class: 'pandat69-mermaid-source iarf-mermaid-source' },
					[ 'code', { class: 'language-mermaid' }, source ],
				],
			],
			...( caption
				? [
						[
							'figcaption',
							{
								class: 'pandat69-mermaid-caption iarf-mermaid-caption',
							},
							caption,
						],
					]
				: [] ),
			...( description
				? [
						[
							'span',
							{
								class: 'pandat69-mermaid-description iarf-mermaid-description',
							},
							description,
						],
					]
				: [] ),
		];
	},
} );

export default MermaidNode;
