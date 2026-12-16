import React from 'react';
import { __ } from '@wordpress/i18n';
import { MentionsInput, Mention } from 'react-mentions';
import { useConfig } from '../context/ConfigContext';

const MentionTextarea = ({ id, ariaLabel, value, onChange, placeholder, minHeight = 80 }) => {
    const { apiClient, boardName } = useConfig();

    const fetchUsers = async (query, callback) => {
        if (!query) {
            callback([]);
            return;
        }
        try {
            const params = new URLSearchParams();
            params.append('search', query);
            params.append('board_name', boardName);
            const response = await apiClient.get(`users`, { params });
            const suggestions = response.users.map(u => ({
                id: u.id,
                display: u.name,
                // A public handle only: login names are never shown to members.
                username: u.mention_name || u.user_nicename || '',
            }));
            callback(suggestions);
        } catch { callback([]); }
    };

    const renderSuggestion = (entry, search, highlightedDisplay) => (
        <span>
            {highlightedDisplay ?? entry.display}
            {entry.username ? ' ' : null}
            {entry.username ? (
                <span className="pandat69-ui-mention-handle">{`@${entry.username}`}</span>
            ) : null}
        </span>
    );

    // Strict styling to prevent "garbled/double text"
    const style = {
        control: {
            fontSize: 14,
            fontWeight: 'normal',
            lineHeight: '1.5', // Strict line height
            minHeight: minHeight,
        },
        '&multiLine': {
            control: {
                fontFamily: 'inherit',
                border: '1px solid var(--pandatask-color-control-border)',
                borderRadius: '4px',
            },
            highlighter: {
                padding: 10,
                border: '1px solid transparent',
                boxSizing: 'border-box', // Critical
                overflow: 'hidden',
            },
            input: {
                padding: 10,
                border: '1px solid transparent', // Match highlighter border width
                boxSizing: 'border-box', // Critical
                overflow: 'auto',
                outline: 'none',
                // Host themes may give every textarea a minimum height; the input must
                // match the highlighter exactly or it spills over the controls below.
                minHeight: 0,
                maxHeight: 'none',
            },
        },
        suggestions: {
            backgroundColor: 'var(--pandatask-color-elevated)',
            border: '1px solid var(--pandatask-color-border)',
            borderRadius: 'var(--pandatask-radius-surface, 8px)',
            fontSize: 'var(--pandatask-text-sm, 14px)',
            boxShadow: 'var(--pandatask-shadow-overlay)',
            zIndex: 'var(--pandatask-layer-popover, 200)', // Ensure it's on top of modals
            list: {
                className: 'pandat69-ui-mention-list',
                margin: 0,
                padding: 'var(--pandatask-space-1, 4px)',
                listStyleType: 'none',
                maxHeight: 'calc(var(--pandatask-control-md, 40px) * 5)',
                overflowY: 'auto',
            },
            item: {
                className: 'pandat69-ui-combobox-option',
                padding: 'var(--pandatask-space-2, 8px) var(--pandatask-space-3, 12px)',
                '&focused': { backgroundColor: 'var(--pandatask-color-selection)' },
            },
        },
    };

    return (
        <MentionsInput
            className="pandat69-mentions"
            id={id}
            aria-label={ariaLabel}
            value={value}
            onChange={(e) => onChange(e.target.value)}
            placeholder={placeholder}
            style={style}
            a11ySuggestionsListLabel={__( 'Suggested users', 'pandatask' )}
        >
            <Mention
                trigger="@"
                data={fetchUsers}
                renderSuggestion={renderSuggestion}
                markup="@[__display__](__id__) "
                style={{ backgroundColor: 'var(--pandatask-color-selection)', color: 'var(--pandatask-color-selection-text)', fontWeight: '600', position: 'relative', zIndex: 1 }}
            />
        </MentionsInput>
    );
};

export default MentionTextarea;
