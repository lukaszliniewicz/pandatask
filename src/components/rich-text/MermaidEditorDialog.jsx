import React, { useEffect, useRef, useState } from 'react';
import Modal from '../Modal';
import {
    MERMAID_MAX_SOURCE_LENGTH,
    defaultMermaidSource,
    normalizeMermaidContent,
    validateMermaidSource,
} from '../../rich-content/mermaidContent.mjs';
import { renderMermaidSvg } from '../../rich-content/renderMermaid';
import { formatNumber } from '../../dateFormat.mjs';
import Button from '../ui/Button';
import { __, sprintf } from '@wordpress/i18n';

const MermaidEditorDialog = ({ initialValue, onClose, onSave }) => {
    const [content, setContent] = useState(() => normalizeMermaidContent({
        source: initialValue?.source || defaultMermaidSource,
        title: initialValue?.title || '',
        caption: initialValue?.caption || '',
        description: initialValue?.description || '',
    }));
    const [previewSvg, setPreviewSvg] = useState('');
    const [previewError, setPreviewError] = useState('');
    const [isRendering, setIsRendering] = useState(false);
    const fileRef = useRef(null);

    useEffect(() => {
        const validation = validateMermaidSource(content.source);
        if (validation) {
            setPreviewSvg('');
            setPreviewError(validation);
            setIsRendering(false);
            return undefined;
        }

        let cancelled = false;
        const timer = window.setTimeout(async () => {
            setIsRendering(true);
            try {
                const svg = await renderMermaidSvg(content);
                if (!cancelled) {
                    setPreviewSvg(svg);
                    setPreviewError('');
                }
            } catch (error) {
                if (!cancelled) {
                    setPreviewSvg('');
                    setPreviewError(error instanceof Error ? error.message : __( 'The diagram could not be rendered.', 'pandatask' ));
                }
            } finally {
                if (!cancelled) setIsRendering(false);
            }
        }, 250);

        return () => {
            cancelled = true;
            window.clearTimeout(timer);
        };
    }, [content]);

    const update = (field, value) => {
        if (field === 'source') {
            // Keep the source exactly as typed, leader and all; it is
            // trimmed by normalizeMermaidContent on save (B-18).
            setContent((current) => ({
                ...current,
                source: String(value ?? '').replace(/\r\n?/g, '\n'),
            }));
            return;
        }
        setContent((current) => normalizeMermaidContent({ ...current, [field]: value }));
    };

    const validationError = validateMermaidSource(content.source);
    const displayedPreviewError = validationError || previewError;
    const canSave = !validationError && !previewError && !isRendering;

    return (
        <Modal isOpen onClose={onClose} title={__( 'Mermaid diagram', 'pandatask' )}>
            <div className="pandat69-mermaid-editor">
                <div className="pandat69-mermaid-editor-fields">
                    <label>
                        <span>{__( 'Title', 'pandatask' )}</span>
                        <input
                            className="pandat69-input"
                            value={content.title}
                            maxLength="180"
                            onChange={(event) => update('title', event.target.value)}
                            placeholder={__( 'Optional diagram title', 'pandatask' )}
                        />
                    </label>
                    <label>
                        <span>{__( 'Accessible description', 'pandatask' )}</span>
                        <textarea
                            className="pandat69-textarea"
                            value={content.description}
                            maxLength="1200"
                            rows="3"
                            onChange={(event) => update('description', event.target.value)}
                            placeholder={__( 'Describe the relationships or sequence conveyed by the diagram.', 'pandatask' )}
                        />
                    </label>
                    <label>
                        <span>{__( 'Caption', 'pandatask' )}</span>
                        <input
                            className="pandat69-input"
                            value={content.caption}
                            maxLength="500"
                            onChange={(event) => update('caption', event.target.value)}
                            placeholder={__( 'Optional context or source note', 'pandatask' )}
                        />
                    </label>
                    <div>
                        <div className="pandat69-mermaid-source-heading">
                            <label htmlFor="pandat69-mermaid-source">{__( 'Mermaid source', 'pandatask' )}</label>
                            <Button className="pandat69-compact-control" onClick={() => fileRef.current?.click()}>
                                {__( 'Upload .mmd', 'pandatask' )}
                            </Button>
                        </div>
                        <textarea
                            id="pandat69-mermaid-source"
                            className="pandat69-mermaid-source-input"
                            value={content.source}
                            rows="14"
                            spellCheck="false"
                            onChange={(event) => update('source', event.target.value)}
                            aria-describedby="pandat69-mermaid-source-help"
                        />
                        <input
                            ref={fileRef}
                            type="file"
                            accept=".mmd,.mermaid,text/plain,text/markdown"
                            hidden
                            onChange={async (event) => {
                                const file = event.target.files?.[0];
                                if (file?.size > MERMAID_MAX_SOURCE_LENGTH * 4) {
                                    setPreviewSvg('');
                                    setPreviewError(sprintf(
                                        /* translators: %s: maximum number of characters. */
                                        __( 'Diagram files must contain %s characters or fewer.', 'pandatask' ),
                                        formatNumber(MERMAID_MAX_SOURCE_LENGTH)
                                    ));
                                } else if (file) {
                                    update('source', await file.text());
                                }
                                event.target.value = '';
                            }}
                        />
                        <p id="pandat69-mermaid-source-help" className="pandat69-ui-field-hint">
                            {__( 'Init/config directives, HTML labels, click actions and external navigation are disabled.', 'pandatask' )}
                        </p>
                    </div>
                </div>

                <div className="pandat69-mermaid-editor-preview-column">
                    <strong>{__( 'Preview', 'pandatask' )}</strong>
                    <div className="pandat69-mermaid-editor-preview">
                        {displayedPreviewError ? (
                            <div className="pandat69-mermaid-preview-error" role="alert">
                                <strong>{__( 'Diagram preview unavailable', 'pandatask' )}</strong>
                                <span>{displayedPreviewError}</span>
                            </div>
                        ) : previewSvg ? (
                            <div className="pandat69-mermaid-preview-svg" dangerouslySetInnerHTML={{ __html: previewSvg }} />
                        ) : (
                            <span className="pandat69-ui-field-hint">{isRendering ? __( 'Rendering…', 'pandatask' ) : __( 'Enter a diagram to see its preview.', 'pandatask' )}</span>
                        )}
                    </div>
                </div>
            </div>
            <div className="pandat69-form-actions pandat69-mermaid-editor-actions">
                <Button onClick={onClose}>{__( 'Cancel', 'pandatask' )}</Button>
                <Button variant="primary"
                    disabled={!canSave}
                    onClick={() => onSave(normalizeMermaidContent(content))}
                >
                    {__( 'Save diagram', 'pandatask' )}
                </Button>
            </div>
        </Modal>
    );
};

export default MermaidEditorDialog;
