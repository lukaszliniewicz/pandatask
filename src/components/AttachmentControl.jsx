import React, { useEffect, useId, useRef, useState } from 'react';
import Icon from './Icon';
import { useModalControls } from './Modal';
import { useConfig } from '../context/ConfigContext';
import Button from './ui/Button';
import { Radio } from './ui';
import TextInput from './ui/TextInput';
import FileInput from './ui/FileInput';
import { __ } from '@wordpress/i18n';

const readHeaderValue = (headers, name) => {
    if (!headers) return '';
    if (typeof headers.get === 'function') {
        try {
            return headers.get(name) || '';
        } catch {
            return '';
        }
    }
    return headers[name] || headers[name.toLowerCase()] || headers.common?.[name] || '';
};

const mediaUploadTarget = (root) => {
    if (root) {
        try {
            const url = new URL(root, window.location.origin);
            if (url.searchParams.has('rest_route')) {
                url.searchParams.set('rest_route', '/wp/v2/media');
                return url.href;
            }
            const basePath = url.pathname.replace(/pandatask\/v1\/?$/, '');
            url.pathname = `${basePath.replace(/\/?$/, '/')}wp/v2/media`;
            url.search = '';
            return url.href;
        } catch {
            // Fall through to the site-relative media endpoint.
        }
    }
    return '/wp-json/wp/v2/media';
};

const filenameFromValue = (value) => {
    const path = String(value || '');
    if (!path) return '';
    try {
        return decodeURIComponent(new URL(path, window.location.origin).pathname.split('/').filter(Boolean).at(-1) || '');
    } catch {
        return decodeURIComponent(path.split('/').filter(Boolean).at(-1) || '');
    }
};

const linkLabel = (url) => {
    const value = (url || '').trim();
    if (!value) return '';
    try {
        const parsed = new URL(value);
        const path = parsed.pathname === '/' ? '' : parsed.pathname;
        return `${parsed.host}${path}`;
    } catch {
        return value;
    }
};

const AttachmentControl = ({ value, onChange }) => {
    const { apiClient } = useConfig();
    const [mediaUnavailable, setMediaUnavailable] = useState(false);
    const [uploadError, setUploadError] = useState('');
    const mediaFrameRef = useRef(null);
    const mediaCleanupRef = useRef(null);
    const onChangeRef = useRef(onChange);
    const modalControls = useModalControls();
    const uploadButtonRef = useRef(null);
    const preservedLinkUrlRef = useRef(value?.type === 'link' ? value?.url || '' : '');
    const radioName = `pandatask-attachment-${useId().replace(/[^a-z0-9_-]/gi, '')}`;
    const fallbackInputId = `pandatask-fallback-upload-${useId().replace(/[^a-z0-9_-]/gi, '')}`;
    const mode = value?.type === 'link'
        ? 'link'
        : value?.type === 'file'
            ? 'upload'
            : 'none';
    const linkUrl = value?.type === 'link' ? value?.url || '' : preservedLinkUrlRef.current;

    useEffect(() => {
        onChangeRef.current = onChange;
    }, [onChange]);

    useEffect(() => {
        if (value?.type === 'link') {
            preservedLinkUrlRef.current = value?.url || '';
        }
    }, [value?.type, value?.url]);

    useEffect(() => () => {
        const frame = mediaFrameRef.current;
        if (frame) {
            mediaCleanupRef.current?.();
            frame.remove?.();
            mediaFrameRef.current = null;
            mediaCleanupRef.current = null;
        }
    }, []);

    const handleModeChange = (newMode) => {
        if (newMode === 'none') {
            if (value?.type === 'link') preservedLinkUrlRef.current = value?.url || '';
            onChange({ type: '', url: '', id: '', filename: '' });
        } else if (newMode === 'link') {
            const url = value?.type === 'link' ? value?.url || '' : preservedLinkUrlRef.current;
            preservedLinkUrlRef.current = url;
            onChange({ type: 'link', url: url, id: '', filename: linkLabel(url) });
        } else if (newMode === 'upload') {
            if (value?.type === 'link') preservedLinkUrlRef.current = value?.url || '';
            if (value?.type !== 'file') {
                onChange({ type: 'file', url: '', id: '', filename: '' });
            }
        }
    };

    const handleLinkChange = (e) => {
        const url = e.target.value;
        preservedLinkUrlRef.current = url;
        onChange({ type: 'link', url: url, id: '', filename: linkLabel(url) });
    };

    const openMediaUploader = (event) => {
        const trigger = event?.currentTarget || uploadButtonRef.current;
        if (trigger) uploadButtonRef.current = trigger;

        const suspendDialog = () => modalControls?.suspendDialog(trigger || uploadButtonRef.current);
        const showFallback = () => {
            modalControls?.resumeDialog(uploadButtonRef.current || trigger);
            setMediaUnavailable(true);
        };

        try {
            if (typeof wp === 'undefined' || !wp.media) {
                showFallback();
                return;
            }

            if (mediaFrameRef.current) {
                suspendDialog();
                mediaFrameRef.current.open();
                return;
            }

            const frame = wp.media({
                title: __( 'Select or upload file', 'pandatask' ),
                button: { text: __( 'Use this file', 'pandatask' ) },
                multiple: false
            });
            const handleSelect = () => {
                const attachment = frame
                    .state()
                    .get('selection')
                    .first()
                    ?.toJSON();
                if (!attachment) return;
                onChangeRef.current({
                    type: 'file',
                    url: attachment.url,
                    id: attachment.id,
                    filename: attachment.filename
                });
            };
            const handleFrameClose = () => {
                modalControls?.resumeDialog(uploadButtonRef.current || trigger);
            };
            // The frame keeps WordPress's own stacking (160000) through the
            // layer token, above the dialog layer it was opened from. The
            // dialog itself is suspended while the frame is open, because a
            // native modal dialog sits in the top layer above any z-index.
            const handleFrameOpen = () => {
                frame.$el?.css('z-index', 'var(--pandatask-layer-media, 160000)');
            };
            frame.on('select', handleSelect);
            frame.on('close', handleFrameClose);
            frame.on('cancel', handleFrameClose);
            frame.on('open', handleFrameOpen);
            mediaCleanupRef.current = () => {
                frame.off('select', handleSelect);
                frame.off('close', handleFrameClose);
                frame.off('cancel', handleFrameClose);
                frame.off('open', handleFrameOpen);
            };
            mediaFrameRef.current = frame;
            suspendDialog();
            frame.open();
        } catch {
            showFallback();
        }
    };

    const handleFallbackUpload = async (event) => {
        const file = event.target.files?.[0];
        event.target.value = '';
        if (!file) return;

        setUploadError('');
        try {
            const settings = window.pandatask_api_settings || {};
            const headers = apiClient?.defaults?.headers;
            const root = settings.root || apiClient?.defaults?.baseURL || '';
            const nonce = settings.nonce
                || readHeaderValue(headers, 'X-WP-Nonce')
                || readHeaderValue(headers?.common, 'X-WP-Nonce');
            const body = new FormData();
            body.append('file', file);
            const response = await fetch(mediaUploadTarget(root), {
                method: 'POST',
                credentials: 'same-origin',
                headers: nonce ? { 'X-WP-Nonce': nonce } : {},
                body,
            });
            if (!response.ok) throw new Error('Upload failed.');
            const attachment = await response.json();
            const url = attachment.source_url || attachment.url || attachment.guid || '';
            if (!url) throw new Error('Upload failed.');
            const filename = attachment.filename
                || filenameFromValue(attachment.media_details?.file)
                || filenameFromValue(url)
                || file.name;
            onChangeRef.current({
                type: 'file',
                url,
                id: attachment.id,
                filename,
            });
        } catch {
            setUploadError( __( 'The file could not be uploaded. Try again.', 'pandatask' ) );
        }
    };

    const handleRemove = () => {
        handleModeChange('none');
    };

    const displayLabel = value?.type === 'link'
        ? (linkLabel(value?.url || '') || value?.filename || value?.url || '')
        : (value?.filename || value?.url || '');

    return (
        <div className="pandat69-attachment-control">
            <div className="pandat69-attachment-options">
                <Radio
                    label={__( 'None', 'pandatask' )}
                    name={radioName}
                    value="none"
                    checked={mode === 'none'}
                    onChange={() => handleModeChange('none')}
                />
                <Radio
                    label={__( 'Link URL', 'pandatask' )}
                    name={radioName}
                    value="link"
                    checked={mode === 'link'}
                    onChange={() => handleModeChange('link')}
                />
                <Radio
                    label={__( 'Upload file', 'pandatask' )}
                    name={radioName}
                    value="upload"
                    checked={mode === 'upload'}
                    onChange={() => handleModeChange('upload')}
                />
            </div>

            {mode === 'link' && (
                <div className="pandat69-attachment-input-area" style={{ marginTop: '10px' }}>
                    <TextInput
                        type="url"
                        placeholder={__( 'https://…', 'pandatask' )}
                        value={linkUrl}
                        onChange={handleLinkChange}
                        aria-label={__( 'Attachment URL', 'pandatask' )}
                    />
                </div>
            )}

            {mode === 'upload' && (
                <div className="pandat69-attachment-input-area" style={{ marginTop: '10px' }}>
                    <Button
                        ref={uploadButtonRef}
                         className="pandat69-upload-attachment-btn"
                        onClick={openMediaUploader}
                    >
                        {__( 'Select or upload file', 'pandatask' )}
                    </Button>
                    {mediaUnavailable && (
                        <>
                            <p role="alert" className="pandat69-ui-field-error">{__( 'The media library could not be opened.', 'pandatask' )}</p>
                            <FileInput id={fallbackInputId} buttonLabel={__( 'Upload a file', 'pandatask' )} aria-label={__( 'Upload a file', 'pandatask' )} onChange={handleFallbackUpload} />
                            {uploadError && <p role="alert" className="pandat69-ui-field-error">{uploadError}</p>}
                        </>
                    )}
                    <p className="description pandat69-attachment-privacy-note">
                        {__( 'Pandatask stores a protected task copy, but the selected Media Library original may remain publicly reachable. Use a private source for confidential files.', 'pandatask' )}
                    </p>
                </div>
            )}

            {(value?.url || value?.filename) && mode !== 'none' && (
                <div className="pandat69-attachment-display" style={{ marginTop: '10px', display: 'flex', alignItems: 'center', gap: '8px' }}>
                    <div className="pandat69-attachment-info" style={{ background: 'var(--pandatask-color-surface)', padding: '5px 10px', border: '1px solid var(--pandatask-color-border)', borderRadius: '3px', display: 'flex', alignItems: 'center', gap: '5px' }}>
                        <Icon name={value.type === 'file' ? 'file' : 'link'} size={16} />
                        <a href={value.url} target="_blank" rel="noopener noreferrer">{displayLabel}</a>
                        <button
                            type="button"
                            className="pandat69-remove-attachment-btn"
                            onClick={handleRemove}
                            aria-label={__( 'Remove attachment', 'pandatask' )}
                            style={{ background: 'none', border: 'none', cursor: 'pointer', color: 'var(--pandatask-color-danger)', marginLeft: '5px' }}
                        >
                            <Icon name="x" size={16} />
                        </button>
                    </div>
                </div>
            )}
        </div>
    );
};

export default AttachmentControl;
