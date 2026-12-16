import React, { useEffect, useMemo, useRef } from 'react';
import { sanitizeTaskHtml } from '../../rich-content/sanitizeTaskHtml.mjs';

const RichTaskDescription = ({ html, emptyHtml = '' , className = '', headingLevel = null }) => {
    const rootRef = useRef(null);
    const content = useMemo(() => {
        const source = html || emptyHtml;
        if (!source) return source;
        if (!headingLevel) return sanitizeTaskHtml(source);
        // The saved brief keeps its original markup. Only the embedded display
        // is rebased beneath the task's section heading.
        const doc = new DOMParser().parseFromString(source, 'text/html');
        const headings = [...doc.body.querySelectorAll('h1, h2, h3, h4, h5, h6')];
        const firstLevel = Math.min(...headings.map(heading => Number(heading.tagName.slice(1))));
        headings.forEach(heading => {
            const level = Math.min(6, headingLevel + Number(heading.tagName.slice(1)) - firstLevel);
            const replacement = doc.createElement(`h${level}`);
            [...heading.attributes].forEach(attribute => replacement.setAttribute(attribute.name, attribute.value));
            replacement.append(...heading.childNodes);
            heading.replaceWith(replacement);
        });
        return sanitizeTaskHtml(doc.body.innerHTML);
    }, [html, emptyHtml, headingLevel]);

    useEffect(() => {
        if (!content || !rootRef.current) return undefined;
        let cancelled = false;
        const root = rootRef.current;

        Promise.all([
            import('../../../assets/scss/components/_rich-content.scss'),
            import('../../rich-content/renderMermaid'),
        ]).then(([, { renderMermaidFigures }]) => {
            if (cancelled) return;
            return renderMermaidFigures(root);
        }).catch((error) => {
            if (!cancelled) console.error('Failed to render Mermaid task description:', error);
        });

        return () => {
            cancelled = true;
        };
    }, [content]);

    return (
        <div
            ref={rootRef}
            className={className}
            dangerouslySetInnerHTML={{ __html: content }}
        />
    );
};

export default RichTaskDescription;
