import React, { useEffect, useMemo, useRef, useState } from 'react';
import { useTaskHistory } from '../../hooks/useTaskHistory';
import { parseUtcDateTime } from '../../utils';
import { formatDateTime } from '../../dateFormat.mjs';
import Icon from '../Icon';
import { Button, Disclosure } from '../ui';
import { renderHistoryItem } from './taskDetailFormatters';
import { __ } from '@wordpress/i18n';

const TaskHistory = ({ taskId }) => {
    const {
        data,
        isLoading,
        hasNextPage,
        isFetchingNextPage,
        isFetchNextPageError,
        fetchNextPage,
    } = useTaskHistory(taskId);
    const entries = useMemo(
        () => data?.pages?.flatMap((page) => page?.history ?? []) ?? [],
        [data],
    );
    const showOlderRef = useRef(null);
    const entryRefs = useRef(new Map());
    // After "Show older" loads a page, focus goes to the button again while
    // more pages remain, or to the first newly shown entry when that was
    // the last page, so focus is never left on <body> (I-20).
    const [focusTarget, setFocusTarget] = useState(null);

    useEffect(() => {
        if (!focusTarget) return;
        const element = focusTarget.type === 'button'
            ? showOlderRef.current
            : entryRefs.current.get(focusTarget.id);
        if (element) {
            element.focus();
            setFocusTarget(null);
        }
    }, [focusTarget, entries]);

    const showOlder = async () => {
        const result = await fetchNextPage();
        const pages = result?.data?.pages;
        if (!pages?.length) return;
        const lastPage = pages[pages.length - 1];
        if (lastPage?.next_before_id != null) {
            setFocusTarget({ type: 'button' });
        } else if (lastPage?.history?.length > 0) {
            setFocusTarget({ type: 'entry', id: lastPage.history[0].id });
        }
    };

    const setEntryRef = (id) => (element) => {
        if (element) {
            entryRefs.current.set(id, element);
        } else {
            entryRefs.current.delete(id);
        }
    };

    return (
        <Disclosure
            className="pandat69-history-section"
            title={<><Icon name="history" />{' '}{__( 'Audit log & history', 'pandatask' )}</>}
        >
            <div className="pandat69-history-content">
                <ul className="pandat69-history-list">
                    {isLoading ? (
                        <li>{__( 'Loading history…', 'pandatask' )}</li>
                    ) : entries.length > 0 ? (
                        entries.map((entry) => (
                            <li
                                key={entry.id}
                                ref={setEntryRef(entry.id)}
                                tabIndex={-1}
                            >
                                <div className="history-change">{renderHistoryItem(entry)}</div>
                                <div className="history-meta">
                                    {formatDateTime(parseUtcDateTime(entry.changed_at))}
                                </div>
                            </li>
                        ))
                    ) : (
                        <li>{__( 'No history recorded.', 'pandatask' )}</li>
                    )}
                </ul>
            </div>
            {hasNextPage && (
                <div className="pandat69-history-more">
                    <Button
                        ref={showOlderRef}
                        variant="secondary"
                        size="sm"
                        busy={isFetchingNextPage}
                        onClick={showOlder}
                    >
                        {__( 'Show older', 'pandatask' )}
                    </Button>
                    {isFetchNextPageError && (
                        <p className="pandat69-history-error" role="alert">
                            {__( 'Older history could not be loaded. Please try again.', 'pandatask' )}
                        </p>
                    )}
                </div>
            )}
        </Disclosure>
    );
};

export default TaskHistory;
