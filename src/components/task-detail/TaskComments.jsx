import React, { useEffect, useId, useRef, useState } from 'react';
import { useCommentMutations } from '../../hooks/useCommentMutations';
import { useFocusAfterRemoval } from '../../utils/focusNeighbour';
import Icon from '../Icon';
import MentionTextarea from '../MentionTextarea';
import { useConfirm, useToast } from '../ui';
import { renderCommentText } from './taskDetailFormatters';
import RichTaskDescription from '../rich-text/RichTaskDescription';
import Button from '../ui/Button';
import { __, sprintf } from '@wordpress/i18n';

const TaskComments = ({ task, embedded = false }) => {
    const { addComment, deleteComment, updateComment } = useCommentMutations(task.id);
    const askConfirm = useConfirm();
    const toast = useToast();
    const [newComment, setNewComment] = useState('');
    const [editingCommentId, setEditingCommentId] = useState(null);
    const [editCommentText, setEditCommentText] = useState('');
    const fieldPrefix = useId();
    const sectionRef = useRef(null);
    const commentRefs = useRef(new Map());
    const pendingScrollRef = useRef(null);
    const pendingDeleteRef = useRef(null);
    const editReturnPendingRef = useRef(false);
    const { remember, restore } = useFocusAfterRemoval(sectionRef);

    // Opening an inline edit replaces its buttons: focus the field.
    useEffect(() => {
        if (editingCommentId !== null) {
            document.getElementById(`${fieldPrefix}-edit-${editingCommentId}`)?.focus();
        } else if (editReturnPendingRef.current) {
            editReturnPendingRef.current = false;
            restore({ listSelector: 'li', focusSelector: '[data-comment-edit]' });
        }
    }, [editingCommentId, fieldPrefix, restore]);

    // A just-posted comment can sit below the fold of a long discussion
    // list: scroll it into view inside the list once it appears, without
    // moving focus away from the composer (B-16).
    useEffect(() => {
        const pending = pendingScrollRef.current;
        if (!pending || addComment.isPending) return;
        const comments = task.comments || [];
        if (comments.length <= pending.countBefore) return;
        pendingScrollRef.current = null;
        const targetId = pending.id && comments.some((comment) => Number(comment.id) === Number(pending.id))
            ? pending.id
            : comments[comments.length - 1]?.id;
        commentRefs.current.get(targetId)?.scrollIntoView({ block: 'nearest' });
    }, [task.comments, addComment.isPending]);

    // After a delete settles, focus the edit button on the neighbouring
    // comment instead of dropping to <body>.
    useEffect(() => {
        const pending = pendingDeleteRef.current;
        if (!pending || deleteComment.isPending) return;
        if ((task.comments?.length || 0) < pending.countBefore) {
            pendingDeleteRef.current = null;
            restore({ listSelector: 'li', focusSelector: '[data-comment-edit]' });
        }
    }, [task.comments, deleteComment.isPending, restore]);

    const handleAddComment = async (event) => {
        event.preventDefault();
        if (!newComment.trim() || addComment.isPending) return;
        remember(event.nativeEvent.submitter);
        try {
            const created = await addComment.mutateAsync(newComment);
            pendingScrollRef.current = { id: created?.id ?? null, countBefore: task.comments?.length || 0 };
            setNewComment('');
            // The Post button is disabled while sending, which drops
            // focus; return it to the composer for the next comment.
            const composer = document.getElementById(`${fieldPrefix}-new`);
            if (composer) composer.focus();
            else restore('textarea');
        } catch {
            toast( __( 'Failed to add comment.', 'pandatask' ) );
            window.requestAnimationFrame(() => restore());
        }
    };

    const handleDeleteComment = async (commentId, trigger = null) => {
        if (deleteComment.isPending) return;
        const confirmed = await askConfirm({
            title: __( 'Delete this comment?', 'pandatask' ),
            description: __( 'This permanently deletes the comment. It cannot be restored.', 'pandatask' ),
            confirmLabel: __( 'Delete', 'pandatask' ),
            tone: 'danger',
        });
        if (!confirmed) return;
        if (trigger) remember(trigger, 'li');
        pendingDeleteRef.current = { countBefore: task.comments?.length || 0 };
        try {
            await deleteComment.mutateAsync(commentId);
            toast( __( 'Comment deleted.', 'pandatask' ) );
        } catch {
            pendingDeleteRef.current = null;
            toast( __( 'Failed to delete comment.', 'pandatask' ) );
            window.requestAnimationFrame(() => restore());
        }
    };

    const startEditComment = (comment, trigger = null) => {
        if (trigger) remember(trigger, 'li');
        setEditCommentText(comment.comment_text);
        setEditingCommentId(comment.id);
    };

    const cancelEditComment = () => {
        editReturnPendingRef.current = true;
        setEditingCommentId(null);
    };

    const handleUpdateComment = async (commentId) => {
        if (!editCommentText.trim() || updateComment.isPending) return;
        try {
            await updateComment.mutateAsync({ commentId, commentText: editCommentText });
            editReturnPendingRef.current = true;
            setEditingCommentId(null);
            setEditCommentText('');
        } catch {
            toast( __( 'Failed to update comment.', 'pandatask' ) );
        }
    };

    return (
        <section ref={sectionRef} className="pandat69-view-modal-comments" aria-label={embedded ? __( 'Discussion', 'pandatask' ) : undefined} aria-labelledby={embedded ? undefined : `${fieldPrefix}-heading`}>
            {!embedded && <h3 id={`${fieldPrefix}-heading`}>{__( 'Discussion', 'pandatask' )}</h3>}
            <ul className="pandat69-comment-list">
                {task.comments?.length > 0 ? (
                    task.comments.map((comment) => (
                        <li key={comment.id} className="pandat69-comment-item" data-comment-id={comment.id} ref={(element) => {
                            if (element) commentRefs.current.set(comment.id, element);
                            else commentRefs.current.delete(comment.id);
                        }}>
                            <div className="pandat69-comment-avatar">
                                <img src={comment.user_avatar_url} alt="" width="40" height="40" loading="lazy" decoding="async" />
                            </div>
                            <div className="pandat69-comment-content">
                                <div className="pandat69-comment-meta">
                                    <span className="pandat69-comment-author">{comment.user_name}</span>
                                    <span className="pandat69-comment-date">{comment.created_at_formatted}</span>
                                </div>
                                {editingCommentId === comment.id ? (
                                    <div
                                        className="pandat69-comment-edit-form"
                                        onKeyDown={(event) => {
                                            // Mention suggestions handle Escape
                                            // themselves and stop it here; with
                                            // no list open, Escape cancels the edit.
                                            if (event.key === 'Escape') {
                                                event.preventDefault();
                                                event.stopPropagation();
                                                cancelEditComment();
                                            }
                                        }}
                                    >
                                        <label className="pandat69-visually-hidden" htmlFor={`${fieldPrefix}-edit-${comment.id}`}>
                                            {sprintf(
                                                /* translators: %s: comment author name. */
                                                __( 'Edit comment by %s', 'pandatask' ),
                                                comment.user_name
                                            )}
                                        </label>
                                        <MentionTextarea
                                            id={`${fieldPrefix}-edit-${comment.id}`}
                                            ariaLabel={sprintf(
                                                /* translators: %s: comment author name. */
                                                __( 'Edit comment by %s', 'pandatask' ),
                                                comment.user_name
                                            )}
                                            value={editCommentText}
                                            onChange={setEditCommentText}
                                        />
                                        <div className="pandat69-comment-edit-actions">
                                            <Button onClick={() => handleUpdateComment(comment.id)} disabled={updateComment.isPending}>{__( 'Save', 'pandatask' )}</Button>
                                            <Button onClick={cancelEditComment} disabled={updateComment.isPending}>{__( 'Cancel', 'pandatask' )}</Button>
                                        </div>
                                    </div>
                                ) : (
                                    <>
                                        {comment.comment_html_rendered ? (
                                            <RichTaskDescription className="pandat69-comment-text" html={comment.comment_html_rendered} />
                                        ) : (
                                            <div className="pandat69-comment-text">{renderCommentText(comment.comment_text)}</div>
                                        )}
                                        {comment.can_manage && (
                                            <div className="pandat69-comment-actions">
                                                <Button size="sm" iconOnly data-comment-edit label={sprintf(
                                                    /* translators: %s: comment author name. */
                                                    __( 'Edit comment by %s', 'pandatask' ),
                                                    comment.user_name
                                                )} className="pandat69-icon-button" aria-label={sprintf(
                                                    /* translators: %s: comment author name. */
                                                    __( 'Edit comment by %s', 'pandatask' ),
                                                    comment.user_name
                                                )} onClick={(event) => startEditComment(comment, event.currentTarget)}><Icon name="pencil" /></Button>
                                                <Button variant="danger" size="sm" iconOnly label={sprintf(
                                                    /* translators: %s: comment author name. */
                                                    __( 'Delete comment by %s', 'pandatask' ),
                                                    comment.user_name
                                                )} className="pandat69-icon-button" aria-label={sprintf(
                                                    /* translators: %s: comment author name. */
                                                    __( 'Delete comment by %s', 'pandatask' ),
                                                    comment.user_name
                                                )} onClick={(event) => handleDeleteComment(comment.id, event.currentTarget)} disabled={deleteComment.isPending}><Icon name="trash" /></Button>
                                            </div>
                                        )}
                                    </>
                                )}
                            </div>
                        </li>
                    ))
                ) : (
                    <li className="pandat69-no-comments">{__( 'No comments yet.', 'pandatask' )}</li>
                )}
            </ul>

            <form className="pandat69-add-comment-form" onSubmit={handleAddComment}>
                <label htmlFor={`${fieldPrefix}-new`}>{__( 'Add a comment', 'pandatask' )}</label>
                <MentionTextarea
                    id={`${fieldPrefix}-new`}
                    ariaLabel={__( 'Add a comment', 'pandatask' )}
                    placeholder={__( 'Use @ to mention someone', 'pandatask' )}
                    value={newComment}
                    onChange={setNewComment}
                />
                <div className="pandat69-form-actions">
                    <Button variant="primary" type="submit" className="pandat69-add-comment-btn" disabled={addComment.isPending}>
                        {addComment.isPending ? __( 'Sending…', 'pandatask' ) : __( 'Post comment', 'pandatask' )}
                    </Button>
                </div>
            </form>
        </section>
    );
};

export default TaskComments;
