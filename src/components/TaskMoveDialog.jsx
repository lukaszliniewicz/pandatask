import '../../assets/scss/components/_inbox.scss';
import React, { useEffect, useId, useMemo, useRef, useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { useConfig } from '../context/ConfigContext';
import { useUserBoards } from '../hooks/useUserBoards';
import { useProjects } from '../hooks/useProjects';
import { useCategories } from '../hooks/useCategories';
import { useTaskLifecycleMutations } from '../hooks/useTaskLifecycle';
import {
    buildDestinationOptions,
    getBoardLabel,
    getIncompatibilityList,
    getMoveDisabledReason,
    getPlanFromError,
} from '../taskMoveModel.mjs';
import Modal from './Modal';
import Icon from './Icon';
import Button from './ui/Button';
import { Checkbox, Combobox, Field, Select } from './ui';
import { memberErrorMessage } from '../utils';
import { __ } from '@wordpress/i18n';

const BOARD_SEARCH_LIMIT = 20;

// The content is mounted only while the dialog is open (Modal renders nothing
// when closed), so every opening starts from empty state: no destination, no
// plan, no error. A stale plan from the previous opening can never be on screen,
// not even for one render, and "Move task" cannot be enabled by it.
const TaskMoveDialogContent = ({ task, onClose, onMoved, destinationInputId, triageMode = false }) => {
    const isOpen = true;
    const config = useConfig();
    const { apiClient, currentUser } = config;
    const { previewMove, moveTask } = useTaskLifecycleMutations();
    const [query, setQuery] = useState('');
    const [debouncedQuery, setDebouncedQuery] = useState('');
    const [destinationBoard, setDestinationBoard] = useState(null);
    // Triage (from the Inbox) also files the item under a project and a
    // category on the destination board, in the same dialog.
    const [projectId, setProjectId] = useState('');
    const [categoryId, setCategoryId] = useState('');
    const [mode, setMode] = useState('strict');
    const [plan, setPlan] = useState(null);
    const [error, setError] = useState('');
    const previewRequestRef = useRef(0);
    const previewMutateRef = useRef(previewMove.mutate);
    previewMutateRef.current = previewMove.mutate;
    const destinationIdRef = useRef('');
    destinationIdRef.current = destinationBoard?.id || '';
    const reasonId = useId().replace(/[^a-zA-Z0-9_-]/g, '');
    const projectHintId = useId().replace(/[^a-zA-Z0-9_-]/g, '');

    // No config value carries the administrator flag yet, so fall back to
    // the site metadata endpoint (GET /meta, is_administrator). The result
    // only ever gates the scope=all search below; without it, scope=all is
    // never requested.
    const configuredAdministrator =
        config.isAdministrator ??
        config.is_administrator ??
        currentUser?.isAdministrator ??
        currentUser?.is_administrator;
    const metaQuery = useQuery({
        queryKey: ['pandatask-site-meta', currentUser?.id ?? 'me'],
        queryFn: ({ signal }) => apiClient.get('meta', { signal }),
        enabled: Boolean(isOpen && configuredAdministrator === undefined),
        staleTime: 5 * 60 * 1000,
    });
    const isAdministrator = Boolean(
        configuredAdministrator ?? metaQuery.data?.is_administrator
    );

    const mineBoardsQuery = useUserBoards({
        search: debouncedQuery,
        limit: BOARD_SEARCH_LIMIT,
        enabled: isOpen,
    });
    const otherBoardsQuery = useUserBoards({
        search: debouncedQuery,
        scope: 'all',
        limit: BOARD_SEARCH_LIMIT,
        enabled: isOpen && isAdministrator && debouncedQuery.trim().length > 0,
    });

    const destinationOptions = useMemo(
        () =>
            buildDestinationOptions(
                mineBoardsQuery.data || [],
                otherBoardsQuery.data || [],
                // Triage may also file the item on the board it already
                // sits on, classified by project and category.
                triageMode ? '' : task?.board_name || ''
            ),
        [mineBoardsQuery.data, otherBoardsQuery.data, task?.board_name, triageMode]
    );

    const destinationBoardId = destinationBoard?.id || '';
    const projectsQuery = useProjects(destinationBoardId, {
        enabled: triageMode && Boolean(destinationBoardId),
    });
    const categoriesQuery = useCategories(destinationBoardId || '', {
        enabled: triageMode && Boolean(destinationBoardId),
    });
    const destinationProjects = projectsQuery.data || [];
    const destinationCategories = categoriesQuery.data || [];

    useEffect(() => {
        setProjectId('');
        setCategoryId('');
    }, [destinationBoardId]);

    const movePayload = () => ({
        destination_board: destinationBoard.id,
        mode,
        ...(triageMode
            ? { project_id: Number(projectId || 0), category_id: Number(categoryId || 0) }
            : {}),
    });

    useEffect(() => {
        if (!isOpen || !task?.id || !destinationBoard?.id) return undefined;
        const request = ++previewRequestRef.current;
        const destinationId = destinationBoard.id;
        const isCurrent = () =>
            previewRequestRef.current === request &&
            destinationIdRef.current === destinationId;
        setPlan(null);
        setError('');
        previewMutateRef.current(
            {
                taskId: task.id,
                data: {
                    destination_board: destinationBoard.id,
                    mode,
                    ...(triageMode
                        ? { project_id: Number(projectId || 0), category_id: Number(categoryId || 0) }
                        : {}),
                },
            },
            {
                onSuccess: response => {
                    if (isCurrent()) {
                        setPlan(response?.plan ?? null);
                    }
                },
                onError: err => {
                    if (!isCurrent()) return;
                    const errorPlan = getPlanFromError(err);
                    if (errorPlan) {
                        setPlan(errorPlan);
                        setError('');
                    } else {
                        setError(memberErrorMessage(err, __( 'Could not check the move.', 'pandatask' )));
                    }
                },
            }
        );
        return () => {
            previewRequestRef.current += 1;
        };
    }, [isOpen, task?.id, destinationBoard, mode, triageMode, projectId, categoryId]);

    const handleDestinationTextChange = text => {
        setQuery(text);
        if (destinationBoard && text !== getBoardLabel(destinationBoard)) {
            setDestinationBoard(null);
        }
    };

    const handleDestinationSelect = option => {
        if (option?.board) {
            setDestinationBoard(option.board);
        }
    };

    const move = async () => {
        if (!destinationBoard || !plan?.can_move || moveTask.isPending) return;
        setError('');
        try {
            const response = await moveTask.mutateAsync({
                taskId: task.id,
                data: movePayload(),
            });
            onMoved?.(response.task, response.plan);
            onClose();
        } catch (err) {
            const errorPlan = getPlanFromError(err);
            if (errorPlan) {
                setPlan(errorPlan);
                setError('');
            } else {
                setError(memberErrorMessage(err, __( 'Could not move the task.', 'pandatask' )));
            }
        }
    };

    const incompatibilities = getIncompatibilityList(plan);
    const planReason = memberErrorMessage({ message: plan?.reason }, '');
    const disabledReason = getMoveDisabledReason({
        destinationBoard,
        isMoving: moveTask.isPending,
        plan,
        hasError: Boolean(error),
    });

    return (
        <div className="pandat69-form pandat69-move-task-dialog">
            <p className="pandat69-move-task-name">{task.name}</p>
            <div className="pandat69-form-field">
                <Combobox
                    id={destinationInputId}
                    label={__( 'Destination board', 'pandatask' )}
                    placeholder={__( 'Search boards', 'pandatask' )}
                    value={query}
                    onChange={handleDestinationTextChange}
                    onQueryChange={setDebouncedQuery}
                    options={destinationOptions}
                    loading={mineBoardsQuery.isFetching || otherBoardsQuery.isFetching}
                    loadingText={__( 'Loading boards…', 'pandatask' )}
                    emptyText={__( 'No boards found', 'pandatask' )}
                    listLabel={__( 'Destination boards', 'pandatask' )}
                    listPlacement="inline"
                    renderOption={option =>
                        option.group === 'heading' ? (
                            <strong>{option.label}</strong>
                        ) : (
                            option.label
                        )
                    }
                    onSelect={handleDestinationSelect}
                />
            </div>
            {triageMode && (
                <>
                    <Field label={__( 'Project', 'pandatask' )}>
                        <Select
                            value={projectId}
                            onChange={event => setProjectId(event.target.value)}
                            disabled={!destinationBoard}
                            aria-describedby={destinationBoard ? undefined : projectHintId}
                        >
                            <option value="">{__( 'No project', 'pandatask' )}</option>
                            {destinationProjects.map(project => (
                                <option key={project.id} value={project.id}>{project.name}</option>
                            ))}
                        </Select>
                    </Field>
                    <Field label={__( 'Category', 'pandatask' )}>
                        <Select
                            value={categoryId}
                            onChange={event => setCategoryId(event.target.value)}
                            disabled={!destinationBoard}
                            aria-describedby={destinationBoard ? undefined : projectHintId}
                        >
                            <option value="">{__( 'No category', 'pandatask' )}</option>
                            {destinationCategories.map(category => (
                                <option key={category.id} value={category.id}>{category.name}</option>
                            ))}
                        </Select>
                    </Field>
                    {!destinationBoard && (
                        <p id={projectHintId} className="pandat69-ui-field-hint">{__( 'Choose a destination board first.', 'pandatask' )}</p>
                    )}
                    {destinationBoard && (projectsQuery.isLoading || categoriesQuery.isLoading) && (
                        <p className="pandat69-ui-field-hint" role="status">{__( 'Loading projects and categories…', 'pandatask' )}</p>
                    )}
                    {destinationBoard && (projectsQuery.isError || categoriesQuery.isError) && (
                        <div className="pandat69-form-message pandat69-error" role="alert">{__( 'Could not load the projects and categories for this board.', 'pandatask' )}</div>
                    )}
                </>
            )}
            <Checkbox
                label={__( 'Clear details the destination does not have', 'pandatask' )}
                description={__( 'Task identity, history, comments, attachments, work records and follow-up lineage are preserved.', 'pandatask' )}
                checked={mode === 'reset_incompatible'}
                onChange={event => {
                    setMode(event.target.checked ? 'reset_incompatible' : 'strict');
                }}
            />

            {mineBoardsQuery.isError && (
                <div className="pandat69-form-message pandat69-error" role="alert">{__( 'Could not load the boards.', 'pandatask' )}</div>
            )}
            {plan && (
                <div className={`pandat69-move-preview ${plan.can_move ? 'is-valid' : 'has-conflicts'}`}>
                    <strong>{plan.can_move ? __( 'Ready to move', 'pandatask' ) : __( 'Move needs attention', 'pandatask' )}</strong>
                    {planReason && <p>{planReason}</p>}
                    {incompatibilities.length > 0 && (
                        <ul>
                            {incompatibilities.map((entry, index) => (
                                <li key={`${entry.severity}-${index}`}>
                                    <Icon
                                        name={entry.severity === 'note' ? 'circle-check' : 'circle-alert'}
                                        size={16}
                                    />{' '}
                                    <span className="pandat69-visually-hidden">
                                        {entry.severity === 'note' ? __( 'Note.', 'pandatask' ) : __( 'Stops the move.', 'pandatask' )}{' '}
                                    </span>
                                    {entry.message}
                                </li>
                            ))}
                        </ul>
                    )}
                </div>
            )}
            {error && <div className="pandat69-form-message pandat69-error" role="alert">{error}</div>}
            <div className="pandat69-form-actions">
                {disabledReason && (
                    <p id={reasonId} className="pandat69-ui-field-hint">{disabledReason}</p>
                )}
                <Button onClick={onClose}>{__( 'Cancel', 'pandatask' )}</Button>
                <Button
                    variant="primary"
                    onClick={move}
                    disabled={!plan?.can_move}
                    pending={moveTask.isPending}
                    busy={moveTask.isPending}
                    aria-describedby={disabledReason ? reasonId : undefined}
                >
                    {triageMode ? __( 'Move to board', 'pandatask' ) : __( 'Move task', 'pandatask' )}
                </Button>
            </div>
        </div>
    );
};

const TaskMoveDialog = ({ task, isOpen, onClose, onMoved, triageMode = false }) => {
    const destinationInputId = useId().replace(/[^a-zA-Z0-9_-]/g, '');
    if (!task) return null;
    return (
        <Modal
            isOpen={isOpen}
            onClose={onClose}
            title={triageMode ? __( 'Triage item', 'pandatask' ) : __( 'Move task', 'pandatask' )}
            initialFocusSelector={`#${destinationInputId}`}
        >
            <TaskMoveDialogContent
                key={task.id}
                task={task}
                onClose={onClose}
                onMoved={onMoved}
                destinationInputId={destinationInputId}
                triageMode={triageMode}
            />
        </Modal>
    );
};

export default TaskMoveDialog;
