import React from 'react';
import { useTaskSnapshot } from '../hooks/useTaskSnapshot';
import { useConfig } from '../context/ConfigContext';
import { generateGCalUrl, taskCalendarIcsUrl } from '../calendarExportModel.mjs';
import Button from './ui/Button';
import { __, sprintf } from '@wordpress/i18n';

const readHeaderValue = (headers, name) => {
    if (!headers || typeof headers !== 'object') {
        return '';
    }
    return headers[name] || headers.common?.[name] || '';
};

// A plain download link cannot send the REST nonce header, so it carries
// the nonce as a query argument, as the note asset download links do. The
// task id itself stays in the route path only.
const useIcsUrl = (taskId) => {
    const { apiClient } = useConfig();
    const settings = (typeof window !== 'undefined' && window.pandatask_api_settings) || {};
    const headers = apiClient?.defaults?.headers;
    const root = settings.root || apiClient?.defaults?.baseURL || '';
    const nonce = settings.nonce || readHeaderValue(headers, 'X-WP-Nonce');
    return taskCalendarIcsUrl(taskId, root, nonce);
};

const TaskCalendarExport = ({ task }) => {
    const snapshot = useTaskSnapshot(task.id);
    const icsUrl = useIcsUrl(task.id);
    if (!snapshot.data) {
        return snapshot.isError ? (
            <div role="alert">
                <p>{__( 'The task could not be loaded for adding to a calendar.', 'pandatask' )}</p>
                <Button onClick={() => void snapshot.refetch()}>{__( 'Try again', 'pandatask' )}</Button>
            </div>
        ) : <p role="status">{__( 'Preparing calendar details…', 'pandatask' )}</p>;
    }
    const url = generateGCalUrl(snapshot.data);
    return url ? (
        <div>
            <p>{snapshot.data.name}</p>
            <div className="pandat69-calendar-export-actions">
                <Button
                    variant="secondary"
                    href={icsUrl || undefined}
                    download={`pandatask-task-${snapshot.data.id}.ics`}
                    aria-label={sprintf(
                        /* translators: %s: task name. */
                        __( 'Download calendar file (.ics) for %s', 'pandatask' ),
                        snapshot.data.name
                    )}
                >
                    {__( 'Download calendar file (.ics)', 'pandatask' )}
                </Button>
                <Button variant="primary" href={url} target="_blank" rel="noopener noreferrer">
                    {__( 'Add to Google Calendar', 'pandatask' )}
                </Button>
            </div>
        </div>
    ) : <p role="status">{__( 'Set a deadline on this task before adding it to a calendar.', 'pandatask' )}</p>;
};

export default TaskCalendarExport;
