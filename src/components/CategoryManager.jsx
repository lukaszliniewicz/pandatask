import React, { useEffect, useRef, useState } from 'react';
import { useFocusAfterRemoval } from '../utils/focusNeighbour';
import { useCategories } from '../hooks/useCategories';
import { useCategoryMutations } from '../hooks/useCategoryMutations';
import { useTaskStatuses } from '../hooks/useTaskStatuses';
import Button from './ui/Button';
import TextInput from './ui/TextInput';
import Field from './ui/Field';
import { useConfirm, useToast } from './ui';
import { memberErrorMessage } from '../utils';
import { __, _n, sprintf } from '@wordpress/i18n';

const CategoryManager = () => {
    const { data: categories = [], isLoading, isError, refetch } = useCategories();
    const { canManage, isLoading: loadingPermissions, isError: permissionsError, refetch: retryPermissions } = useTaskStatuses();
    const { createCategory, deleteCategory, updateCategory, seedCategories } = useCategoryMutations();
    const askConfirm = useConfirm();
    const toast = useToast();
    const [name, setName] = useState('');
    const [draft, setDraft] = useState(null);
    const [error, setError] = useState('');
    const [notice, setNotice] = useState('');
    const containerRef = useRef(null);
    const createInputRef = useRef(null);
    const renameInputRef = useRef(null);
    const editReturnPendingRef = useRef(false);
    const pendingDeleteRef = useRef(null);
    const { remember, restore } = useFocusAfterRemoval(containerRef);
    const busy = [createCategory, deleteCategory, updateCategory, seedCategories].some(mutation => mutation.isPending);

    // Opening a rename replaces its button: focus the field. Closing it
    // (save, cancel or Escape) returns focus to the row Rename button.
    useEffect(() => {
        if (draft) {
            renameInputRef.current?.focus();
        } else if (editReturnPendingRef.current) {
            editReturnPendingRef.current = false;
            restore();
        }
    }, [draft, restore]);

    // After a removal settles, focus a neighbouring row action.
    useEffect(() => {
        const pending = pendingDeleteRef.current;
        if (!pending || busy) return;
        if (categories.length < pending.countBefore) {
            pendingDeleteRef.current = null;
            restore();
        }
    }, [categories.length, busy, restore]);

    const cancelDraft = () => {
        editReturnPendingRef.current = true;
        setDraft(null);
    };
    const perform = async action => {
        setError(''); setNotice('');
        try { await action(); }
        catch (err) { setError(memberErrorMessage(err, __( 'The category change could not be saved. Try again.', 'pandatask' ))); }
    };
    if (isLoading || loadingPermissions) return <p role="status">{__( 'Loading categories…', 'pandatask' )}</p>;
    if (isError || permissionsError) return <p role="alert">{__( 'Categories could not be loaded.', 'pandatask' )}{' '}<Button onClick={() => { refetch(); retryPermissions(); }}>{__( 'Try again', 'pandatask' )}</Button></p>;
    return <div ref={containerRef} className="pandat69-category-manager">
        <p className="pandat69-ui-field-hint">{__( 'Categories describe what a task is about and are shared by this board.', 'pandatask' )}</p>
        {!canManage && <p className="pandat69-ui-field-hint">{__( 'Only board managers can change these.', 'pandatask' )}</p>}
        {error && <p role="alert" className="pandat69-ui-field-error"><span>{error}</span></p>}
        {notice && <p role="status">{notice}</p>}
        <ul className="pandat69-settings-list">
            {categories.map(category => <li key={category.id}>
                {draft?.id === category.id ? <form className="pandat69-settings-edit" onSubmit={event => {
                    event.preventDefault();
                    perform(async () => { await updateCategory.mutateAsync({ id: draft.id, name: draft.name.trim() }); editReturnPendingRef.current = true; setDraft(null); });
                }}>
                    <TextInput ref={renameInputRef} aria-label={__( 'Category name', 'pandatask' )} value={draft.name} maxLength={80} required onChange={event => setDraft({ ...draft, name: event.target.value })} onKeyDown={event => {
                        if (event.key === 'Escape') {
                            event.preventDefault();
                            event.stopPropagation();
                            cancelDraft();
                        }
                    }} />
                    <Button pending={busy} onClick={cancelDraft}>{__( 'Cancel', 'pandatask' )}</Button>
                    <Button type="submit" pending={busy} disabled={!draft.name.trim()}>{__( 'Save', 'pandatask' )}</Button>
                </form> : <>
                    <strong className="pandat69-settings-name">{category.name}</strong>
                    {canManage && <span className="pandat69-settings-actions">
                        <Button pending={busy} disabled={Boolean(draft)} onClick={event => { remember(event.currentTarget, 'li'); setDraft({ ...category }); }}>{__( 'Rename', 'pandatask' )}<span className="pandat69-visually-hidden"> {category.name}</span></Button>
                        <Button pending={busy} disabled={Boolean(draft)} onClick={async event => {
                            remember(event.currentTarget, 'li');
                            if (await askConfirm({ title: sprintf(
                                    /* translators: %s: category name. */
                                    __( 'Delete “%s”?', 'pandatask' ),
                                    category.name
                                ), description: __( 'Tasks and notes will be kept, with their category cleared. This cannot be undone.', 'pandatask' ), confirmLabel: __( 'Delete', 'pandatask' ), tone: 'danger' })) {
                                pendingDeleteRef.current = { countBefore: categories.length };
                                try {
                                    await deleteCategory.mutateAsync(category.id);
                                    toast( sprintf(
                                        /* translators: %s: category name. */
                                        __( 'Deleted category “%s”.', 'pandatask' ),
                                        category.name
                                    ) );
                                } catch (err) {
                                    pendingDeleteRef.current = null;
                                    setError(memberErrorMessage(err, __( 'The category could not be deleted. Try again.', 'pandatask' )));
                                }
                            }
                        }}>{__( 'Delete', 'pandatask' )}<span className="pandat69-visually-hidden"> {category.name}</span></Button>
                    </span>}
                </>}
            </li>)}
        </ul>
        {!categories.length && <p>{__( 'No task categories yet.', 'pandatask' )}</p>}
        {canManage && <>
            <form className="pandat69-settings-create" onSubmit={event => {
                event.preventDefault();
                // Success clears the name and disables the focused Add
                // button; keep focus on the stable name field instead.
                createInputRef.current?.focus();
                perform(async () => { await createCategory.mutateAsync(name.trim()); setName(''); });
            }}>
                <Field label={__( 'New task category', 'pandatask' )}>
                    {({ id: controlId }) => (
                        <div className="pandat69-settings-edit">
                            <TextInput ref={createInputRef} id={controlId} value={name} onChange={event => setName(event.target.value)} maxLength={80} required placeholder={__( 'e.g. Community outreach', 'pandatask' )} />
                            <Button variant="primary" type="submit" pending={busy} disabled={!name.trim()}>{__( 'Add category', 'pandatask' )}</Button>
                        </div>
                    )}
                </Field>
            </form>
            <div className="pandat69-category-defaults">
                <p className="pandat69-ui-field-hint">{__( 'Suggested categories: Administration, Communications, Events, Governance, Research, and Technology.', 'pandatask' )}</p>
                <Button pending={busy} onClick={() => perform(async () => {
                    const result = await seedCategories.mutateAsync();
                    setNotice(result.created_count ? sprintf(
                        /* translators: %d: number of suggested categories added. */
                        _n( 'Added %d suggested category.', 'Added %d suggested categories.', result.created_count, 'pandatask' ),
                        result.created_count
                    ) : __( 'All suggested categories are already available.', 'pandatask' ));
                })}>{seedCategories.isPending ? __( 'Adding…', 'pandatask' ) : __( 'Add suggested categories', 'pandatask' )}</Button>
            </div>
        </>}
    </div>;
};
export default CategoryManager;
