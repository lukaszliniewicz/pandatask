import '../../assets/scss/components/_inbox.scss';
import React, { useEffect, useMemo, useRef, useState } from 'react';
import {
    useInbox,
    useInboxDelegates,
    useInboxMutations,
    useSharedInboxes,
} from '../hooks/useInbox';
import { captureSourceLabel, flattenInboxPages } from '../inboxModel.mjs';
import UserSelect from './UserSelect';
import TaskMoveDialog from './TaskMoveDialog';
import { EmptyState, useToast } from './ui';
import { restoreWhenRemoved, useFocusAfterRemoval } from '../utils/focusNeighbour';
import Button from './ui/Button';
import Select from './ui/Select';
import TextInput from './ui/TextInput';
import Textarea from './ui/Textarea';
import SearchInput from './ui/SearchInput';
import Field from './ui/Field';
import { memberErrorMessage } from '../utils';
import { __, _n, sprintf } from '@wordpress/i18n';

const InboxView = ({ onOpenTask }) => {
    const { data: sharedData } = useSharedInboxes();
    const shared = sharedData?.inboxes || [];
    const readableShared = shared.filter(item => item.can_read);
    const submitTargets = shared.filter(item => item.can_submit);
    const [ownerUserId, setOwnerUserId] = useState(null);
    const [captureOwnerUserId, setCaptureOwnerUserId] = useState(null);
    const [search, setSearch] = useState('');
    const {
        data: inboxData,
        isLoading,
        isError,
        fetchNextPage,
        hasNextPage,
        isFetchingNextPage,
    } = useInbox(ownerUserId, {
        search,
        status: 'open',
        limit: 200,
    });
    const { capture, setState, setDiscarded, replaceDelegates } = useInboxMutations();
    const toast = useToast();
    const captureTitleRef = useRef(null);
    const focusAfterRemoval = useFocusAfterRemoval();
    const { data: delegateData } = useInboxDelegates();
    const [title, setTitle] = useState('');
    const [note, setNote] = useState('');
    const [sourceUrl, setSourceUrl] = useState('');
    const [error, setError] = useState('');
    const [movingTask, setMovingTask] = useState(null);
    const [delegateIds, setDelegateIds] = useState([]);
    const [delegateRoles, setDelegateRoles] = useState({});
    const [delegateNames, setDelegateNames] = useState({});

    const isOwnInbox = ownerUserId === null;
    const tasks = useMemo(
        () =>
            inboxData?.pages
                ? flattenInboxPages(inboxData.pages)
                : inboxData?.tasks || [],
        [inboxData]
    );

    useEffect(() => {
        const delegates = delegateData?.delegates || [];
        setDelegateIds(delegates.map(item => Number(item.user_id)));
        setDelegateRoles(
            Object.fromEntries(delegates.map(item => [Number(item.user_id), item.role]))
        );
        setDelegateNames(
            Object.fromEntries(
                delegates
                    .filter(item => item.display_name)
                    .map(item => [Number(item.user_id), item.display_name])
            )
        );
    }, [delegateData]);

    useEffect(() => {
        setDelegateRoles(current => {
            const next = {};
            delegateIds.forEach(id => {
                next[id] = current[id] || 'contributor';
            });
            return next;
        });
    }, [delegateIds]);

    const selectedOwnerName = useMemo(() => {
        if (ownerUserId === null) return __( 'My inbox', 'pandatask' );
        return readableShared.find(item => Number(item.owner_user_id) === Number(ownerUserId))?.owner_name || __( 'Shared inbox', 'pandatask' );
    }, [ownerUserId, readableShared]);

    const submitCapture = async event => {
        event.preventDefault();
        setError('');
        const capturedTitle = title.trim();
        if (!capturedTitle) return;
        try {
            await capture.mutateAsync({
                ownerUserId: captureOwnerUserId || null,
                data: {
                    name: capturedTitle,
                    description: note,
                    ...(sourceUrl.trim() ? { source_url: sourceUrl.trim() } : {}),
                    capture_source: 'pandatask_quick_add',
                },
            });
            setTitle('');
            setNote('');
            setSourceUrl('');
            // Stay in the field for the next capture, and say it worked.
            captureTitleRef.current?.focus();
            toast( sprintf(
                /* translators: %s: captured item title. */
                __( 'Captured “%s”.', 'pandatask' ),
                capturedTitle
            ) );
        } catch (err) {
            setError(memberErrorMessage(err, __( 'Could not capture the item.', 'pandatask' )));
        }
    };

    const saveDelegates = async () => {
        setError('');
        try {
            await replaceDelegates.mutateAsync(
                delegateIds.map(userId => ({
                    user_id: Number(userId),
                    role: delegateRoles[Number(userId)] || 'contributor',
                }))
            );
        } catch (err) {
            setError(memberErrorMessage(err, __( 'Could not save inbox delegation.', 'pandatask' )));
        }
    };

    const loadMore = async () => {
        setError('');
        try {
            const result = await fetchNextPage();
            if (result?.isError) {
                setError(memberErrorMessage(result.error, __( 'Could not load more inbox items.', 'pandatask' )));
            }
        } catch (err) {
            setError(memberErrorMessage(err, __( 'Could not load more inbox items.', 'pandatask' )));
        }
    };

    const discardTask = async (task, event) => {
        const button = event?.currentTarget || document.activeElement;
        focusAfterRemoval.remember(button, '.pandat69-inbox-item');
        const stopWatching = restoreWhenRemoved(button, () =>
            focusAfterRemoval.restore({ focusSelector: 'button' })
        );
        setError('');
        try {
            await setDiscarded.mutateAsync({ taskId: task.id, discarded: true });
            toast(sprintf(
                /* translators: %s: discarded item title. */
                __( 'Discarded “%s”.', 'pandatask' ),
                task.name
            ), {
                onUndo: async () => {
                    try {
                        await setDiscarded.mutateAsync({ taskId: task.id, discarded: false });
                        toast(sprintf(
                            /* translators: %s: restored item title. */
                            __( 'Restored “%s”.', 'pandatask' ),
                            task.name
                        ));
                    } catch {
                        toast( __( 'The item could not be restored. Try again.', 'pandatask' ) );
                    }
                },
            });
        } catch (err) {
            stopWatching();
            setError(memberErrorMessage(err, __( 'Could not discard the item.', 'pandatask' )));
        }
    };

    const toggleInboxState = async (task) => {
        setError('');
        try {
            await setState.mutateAsync({
                taskId: task.id,
                state: task.inbox_state === 'reviewed' ? 'untriaged' : 'reviewed',
            });
        } catch (err) {
            setError(memberErrorMessage(err, __( 'Could not update inbox item.', 'pandatask' )));
        }
    };

    return (
        <section className="pandat69-inbox-view">
            <header className="pandat69-inbox-header">
                <div>
                    <h2>{selectedOwnerName}</h2>
                    <p className="pandat69-ui-field-hint">
                        {__( 'Capture first, classify later. Inbox items are normal tasks and keep their identity when moved to a board.', 'pandatask' )}
                    </p>
                </div>
                {readableShared.length > 0 && (
                    <Field label={__( 'Inbox', 'pandatask' )}>
                        <Select
                            value={ownerUserId || ''}
                            onChange={event => setOwnerUserId(event.target.value ? Number(event.target.value) : null)}
                        >
                            <option value="">{__( 'My inbox', 'pandatask' )}</option>
                            {readableShared.map(item => (
                                <option key={item.owner_user_id} value={item.owner_user_id}>{item.owner_name}</option>
                            ))}
                        </Select>
                    </Field>
                )}
            </header>

            <form className="pandat69-inbox-capture" onSubmit={submitCapture}>
                <div className="pandat69-inbox-capture-primary">
                    <label className="pandat69-visually-hidden" htmlFor="pandat69-inbox-title">{__( 'Quick capture title', 'pandatask' )}</label>
                    <TextInput
                        ref={captureTitleRef}
                        id="pandat69-inbox-title"
                        value={title}
                        onChange={event => setTitle(event.target.value)}
                        placeholder={__( 'Capture something…', 'pandatask' )}
                        required
                    />
                    {(submitTargets.length > 0) && (
                        <Select
                            value={captureOwnerUserId || ''}
                            onChange={event => setCaptureOwnerUserId(event.target.value ? Number(event.target.value) : null)}
                            aria-label={__( 'Capture destination', 'pandatask' )}
                        >
                            <option value="">{__( 'My inbox', 'pandatask' )}</option>
                            {submitTargets.map(item => (
                                <option key={item.owner_user_id} value={item.owner_user_id}>{sprintf(
                                    /* translators: %s: member name. */
                                    __( '%s\'s inbox', 'pandatask' ),
                                    item.owner_name
                                )}</option>
                            ))}
                        </Select>
                    )}
                    <Button variant="primary"  type="submit" pending={capture.isPending}>
                        {capture.isPending ? __( 'Capturing…', 'pandatask' ) : __( 'Capture', 'pandatask' )}
                    </Button>
                </div>
                <details>
                    <summary>{__( 'Add note or source URL', 'pandatask' )}</summary>
                    <Field className="pandat69-form-field" label={__( 'Note', 'pandatask' )}>
                        <Textarea rows="3" value={note} onChange={event => setNote(event.target.value)} />
                    </Field>
                    <Field className="pandat69-form-field" label={__( 'Source URL', 'pandatask' )}>
                        <TextInput type="url" value={sourceUrl} onChange={event => setSourceUrl(event.target.value)} />
                    </Field>
                </details>
            </form>

            <div className="pandat69-inbox-toolbar">
                <SearchInput aria-label={__( 'Search inbox', 'pandatask' )} value={search} onChange={event => setSearch(event.target.value)} placeholder={__( 'Search inbox…', 'pandatask' )} />
                <span>{sprintf(
                    /* translators: %d: number of open inbox items. */
                    _n( '%d open item', '%d open items', tasks.length, 'pandatask' ),
                    tasks.length
                )}</span>
            </div>

            {error && <div className="pandat69-form-message pandat69-error" role="alert">{error}</div>}
            {isLoading && <div className="pandat69-loading" role="status">{__( 'Loading inbox…', 'pandatask' )}</div>}
            {isError && <div className="pandat69-form-message pandat69-error" role="alert">{__( 'Could not load inbox.', 'pandatask' )}</div>}
            {!isLoading && !isError && tasks.length === 0 && (
                <EmptyState>{__( 'No open items. New captures will appear here.', 'pandatask' )}</EmptyState>
            )}
            <div className="pandat69-inbox-list">
                {tasks.map(task => (
                    <article className={`pandat69-inbox-item ${task.inbox_state === 'reviewed' ? 'is-reviewed' : ''}`} key={task.id} data-task-id={task.id}>
                        <button type="button" className="pandat69-inbox-item-title" onClick={() => onOpenTask?.(task.id)}>
                            {task.name}
                        </button>
                        <div className="pandat69-inbox-item-meta">
                            <span>{task.inbox_state === 'reviewed' ? __( 'Reviewed', 'pandatask' ) : __( 'New', 'pandatask' )}</span>
                            {task.capture_source && <span>{captureSourceLabel(task.capture_source)}</span>}
                            {task.capture_url && <a href={task.capture_url} target="_blank" rel="noreferrer">{__( 'Source', 'pandatask' )}</a>}
                        </div>
                        <div className="pandat69-inbox-item-actions">
                            <Button
                                pending={setState.isPending && setState.variables?.taskId === task.id}
                                onClick={() => toggleInboxState(task)}
                            >
                                {task.inbox_state === 'reviewed' ? __( 'Mark as new', 'pandatask' ) : __( 'Mark reviewed', 'pandatask' )}
                            </Button>
                            <Button
                                variant="quiet"
                                pending={setDiscarded.isPending && setDiscarded.variables?.taskId === task.id}
                                onClick={event => discardTask(task, event)}
                            >
                                {__( 'Discard', 'pandatask' )}
                            </Button>
                            <Button variant="primary" onClick={() => setMovingTask(task)}>
                                {__( 'Triage', 'pandatask' )}
                            </Button>
                        </div>
                    </article>
                ))}
            </div>

            {hasNextPage && (
                <Button
                     className="pandat69-inbox-load-more"
                    onClick={loadMore}
                    pending={isFetchingNextPage}
                >
                    {isFetchingNextPage ? __( 'Loading…', 'pandatask' ) : __( 'Load older inbox items', 'pandatask' )}
                </Button>
            )}

            {isOwnInbox && (
                <details className="pandat69-inbox-delegation">
                    <summary>{__( 'Inbox access', 'pandatask' )}</summary>
                    <p className="pandat69-ui-field-hint">
                        {__( 'Contributors may submit items without seeing your inbox. Triagers may read and classify it, but can move items only to boards they can independently write to.', 'pandatask' )}
                    </p>
                    <UserSelect
                        selectedUserIds={delegateIds}
                        onChange={setDelegateIds}
                        inputLabel={__( 'Search people to delegate inbox access to', 'pandatask' )}
                    />
                    {delegateIds.map(userId => (
                        <Field className="pandat69-inbox-delegate-role" label={delegateNames[userId] || __( 'Delegate', 'pandatask' )} key={userId}>
                            <Select
                                value={delegateRoles[userId] || 'contributor'}
                                onChange={event => setDelegateRoles(current => ({ ...current, [userId]: event.target.value }))}
                            >
                                <option value="contributor">{__( 'Contributor · submit only', 'pandatask' )}</option>
                                <option value="triager">{__( 'Triager · read and classify', 'pandatask' )}</option>
                            </Select>
                        </Field>
                    ))}
                    <Button variant="primary" onClick={saveDelegates} pending={replaceDelegates.isPending}>
                        {replaceDelegates.isPending ? __( 'Saving…', 'pandatask' ) : __( 'Save inbox access', 'pandatask' )}
                    </Button>
                </details>
            )}

            <TaskMoveDialog
                task={movingTask}
                isOpen={Boolean(movingTask)}
                triageMode
                onClose={() => setMovingTask(null)}
                onMoved={(movedTask, plan) => {
                    // A cross-board triage is announced by the move itself;
                    // filing on the same board has no move to announce, so
                    // say so here.
                    if (plan && plan.source_board === plan.destination_board && movedTask?.name) {
                        toast( sprintf(
                            /* translators: %s: triaged task name. */
                            __( 'Triaged “%s”.', 'pandatask' ),
                            movedTask.name
                        ) );
                    }
                }}
            />
        </section>
    );
};

export default InboxView;
