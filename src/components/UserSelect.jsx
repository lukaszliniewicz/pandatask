import React, { useEffect, useId, useMemo, useRef, useState } from 'react';
import { useUsers } from '../hooks/useUsers';
import { mergeKnownUsers, selectedUsersFromKnown } from '../userSelectModel.mjs';
import { useFocusAfterRemoval } from '../utils/focusNeighbour';
import { Button, Combobox } from './ui';
import { __ } from '@wordpress/i18n';

const EMPTY_SELECTED_USER_IDS = [];

const UserSelect = ({ selectedUserIds = EMPTY_SELECTED_USER_IDS, onChange, overrideBoardName, inputLabel = __( 'Search users', 'pandatask' ) }) => {
    const [search, setSearch] = useState('');
    const [debouncedSearch, setDebouncedSearch] = useState('');
    const searchId = useId().replace(/[^a-z0-9_-]/gi, '');
    const rootRef = useRef(null);
    const focusAfterRemoval = useFocusAfterRemoval(rootRef);
    const { data: users, isLoading, isError, refetch } = useUsers(debouncedSearch, overrideBoardName, selectedUserIds);
    const [knownUsers, setKnownUsers] = useState(() => new Map());

    useEffect(() => {
        setKnownUsers((current) => mergeKnownUsers(current, users));
    }, [users]);
    const selectedUserIdSet = useMemo(
        () => new Set(selectedUserIds.map((id) => Number(id))),
        [selectedUserIds]
    );

    const handleSelect = (option) => {
        const id = parseInt(option.value, 10);
        if (selectedUserIdSet.has(id)) return;
        onChange([...selectedUserIds, id]);
    };

    // Retry a failed load, returning focus to the search input when
    // the successful retry unmounts the button (see TaskSelect).
    const handleRetryLoad = async (event) => {
        focusAfterRemoval.remember(event.currentTarget);
        const result = await refetch();
        if (result && !result.isError) {
            focusAfterRemoval.restore({ fallbackSelector: 'input[role="combobox"]', preferFallback: true });
        }
    };

    const handleRemove = (option) => {
        const id = parseInt(option.value, 10);
        onChange(selectedUserIds.filter((uid) => Number(uid) !== id));
    };

    // Derived state for display. Retained records keep chips visible while a
    // refetch is in flight or has failed; unknown ids never render a chip.
    const selectedUsersDisplay = useMemo(
        () => selectedUsersFromKnown(selectedUserIds, knownUsers, users),
        [selectedUserIds, knownUsers, users]
    );

    const options = useMemo(
        () => (users || [])
            .filter((user) => !selectedUserIdSet.has(parseInt(user.id, 10)))
            .map((user) => ({ value: user.id, label: user.name, user })),
        [selectedUserIdSet, users]
    );

    return (
        <div ref={rootRef}>
        <Combobox
            id={searchId}
            label={inputLabel}
            hideLabel
            placeholder={__( 'Search users…', 'pandatask' )}
            value={search}
            onChange={setSearch}
            open={isError ? false : undefined}
            onQueryChange={setDebouncedSearch}
            options={options}
            loading={isLoading && debouncedSearch.length > 0}
            loadingText={__( 'Searching…', 'pandatask' )}
            emptyText={__( 'No users found', 'pandatask' )}
            listLabel={__( 'User suggestions', 'pandatask' )}
            multiple
            requireQuery
            selected={selectedUsersDisplay.map((user) => ({ value: user.id, label: user.name, user }))}
            onSelect={handleSelect}
            onRemove={handleRemove}
        />
        {isError && (
            <p className="pandat69-ui-field-error" role="alert">
                {__( 'People could not be loaded.', 'pandatask' )}{' '}
                <Button onClick={(event) => { void handleRetryLoad(event); }}>{__( 'Try again', 'pandatask' )}</Button>
            </p>
        )}
        </div>
    );
};

export default UserSelect;
