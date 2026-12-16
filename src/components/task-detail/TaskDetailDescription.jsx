import React from 'react';
import RichTaskDescription from '../rich-text/RichTaskDescription';
import { __ } from '@wordpress/i18n';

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

const middleTruncate = (text, maxLength = 64) => {
    if (text.length <= maxLength) return text;
    const keep = Math.floor((maxLength - 1) / 2);
    return `${text.slice(0, keep)}…${text.slice(-keep)}`;
};

const TaskDetailDescription = ({ task }) => {
    const isLink = task.attachment_type === 'link';
    const attachmentLabel = isLink
        ? middleTruncate(linkLabel(task.attachment_url) || task.attachment_url || '')
        : (task.attachment_filename || __( 'View file', 'pandatask' ));
    return !task.description && !task.description_rendered && !task.attachment_url ? null : (
        <section className="pandat69-detail-description-box" aria-labelledby={`pandatask-description-${task.id}`}>
            <h3 id={`pandatask-description-${task.id}`}>{task.description || task.description_rendered ? __( 'Description', 'pandatask' ) : __( 'Attachment', 'pandatask' )}</h3>
            {(task.description || task.description_rendered) && <RichTaskDescription
                className="pandat69-description-content"
                headingLevel={4}
                html={task.description_rendered || task.description}
            />}
            {task.attachment_url && (
                <div className="pandat69-detail-attachment">
                    <strong>{__( 'Attachment:', 'pandatask' )}{' '}</strong>
                    <a href={task.attachment_url} target="_blank" rel="noopener noreferrer" title={isLink ? task.attachment_url : undefined}>
                        {attachmentLabel}
                    </a>
                    {task.attachment_public_source_retained && (
                        <p className="description pandat69-attachment-privacy-note">
                            {__( 'This download is protected, but its Media Library source may still be publicly reachable.', 'pandatask' )}
                        </p>
                    )}
                </div>
            )}
        </section>
    );
};

export default TaskDetailDescription;
