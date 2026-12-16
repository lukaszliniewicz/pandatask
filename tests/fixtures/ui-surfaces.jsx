import React, { useEffect, useRef, useState } from 'react';
import { createRoot } from 'react-dom/client';
import { AppearanceProvider } from '../../src/appearance/AppearanceContext';
import Icon from '../../src/components/Icon';
import Modal from '../../src/components/Modal';
import Menu, { MenuDivider, MenuItem } from '../../src/components/ui/Menu';
import Popover from '../../src/components/ui/Popover';
import { ConfirmDialog, ConfirmProvider, useConfirm, ToastProvider, useToast } from '../../src/components/ui';
import '../../assets/scss/main.scss';

const params = new URLSearchParams(window.location.search);

const MenuDemo = () => {
    const [selection, setSelection] = useState('No menu item selected');
    return (
        <section aria-labelledby="ui-menu-heading">
            <h2 id="ui-menu-heading">Menu</h2>
            <p role="status">{selection}</p>
            <Menu
                label="Task actions"
                defaultOpen
                trigger={<button type="button" className="pandat69-button">Task actions</button>}
            >
                <MenuItem icon="pencil" onClick={() => setSelection('Selected: Edit task')}>Edit task</MenuItem>
                <MenuItem icon="check" checked onClick={() => setSelection('Selected: Mark done')}>Mark done</MenuItem>
                <MenuItem icon="calendar" disabled>Export (unavailable)</MenuItem>
                <MenuItem icon="clock" hint="Record something you did" onClick={() => setSelection('Selected: Log work')}>Log work</MenuItem>
                <MenuDivider />
                <MenuItem icon="archive" onClick={() => setSelection('Selected: Archive task')}>Archive task</MenuItem>
                <MenuItem icon="file" onClick={() => setSelection('Selected: long label')}>A very long menu item label that wraps onto a second line in a narrow panel</MenuItem>
                <MenuItem icon="trash" danger onClick={() => setSelection('Selected: Delete task')}>Delete task</MenuItem>
            </Menu>
            <div style={{ minHeight: '360px' }} />
        </section>
    );
};

const PopoverDemo = () => {
    const anchorRef = useRef(null);
    // Two floating panels cannot both fit a 360 px viewport without covering
    // each other, so the popover starts closed there; it opens as normal.
    const [open, setOpen] = useState(() => window.innerWidth > 600);
    return (
        <section aria-labelledby="ui-popover-heading">
            <h2 id="ui-popover-heading">Popover</h2>
            <button ref={anchorRef} type="button" className="pandat69-button" aria-expanded={open} onClick={() => setOpen((current) => !current)}>
                Show details
            </button>
            {open && (
                <Popover anchorRef={anchorRef} onClose={() => setOpen(false)} label="Details" autoFocus={false}>
                    <p style={{ margin: '8px', maxWidth: '260px' }}>
                        Popover content for work that is not a menu. It closes with Escape or a press outside.
                    </p>
                    <button type="button" className="pandat69-button" onClick={() => setOpen(false)}>Inside popover</button>
                </Popover>
            )}
            <div style={{ minHeight: '150px' }} />
        </section>
    );
};

const ToastDemo = () => {
    const toast = useToast();
    const [undoUsed, setUndoUsed] = useState(false);
    useEffect(() => {
        toast('Task moved to Done.', { duration: 0 });
        toast('Task archived.', { duration: 0, onUndo: () => setUndoUsed(true) });
    }, [toast]);
    return (
        <section aria-labelledby="ui-toast-heading">
            <h2 id="ui-toast-heading">Toast</h2>
            <button type="button" className="pandat69-button" onClick={() => toast('Note saved.', { duration: 0 })}>Show a toast</button>{' '}
            <button type="button" className="pandat69-button" onClick={() => toast('Brief toast', { duration: 1200 })}>Show brief toast</button>
            {undoUsed && <p role="status">Undo used</p>}
        </section>
    );
};

const ConfirmDemo = () => {
    const askConfirm = useConfirm();
    const [result, setResult] = useState('No confirmation yet');
    const autoOpenedRef = useRef(false);

    const askNeutral = async () => {
        const confirmed = await askConfirm({
            title: 'Delete this draft?',
            description: 'This draft will be permanently deleted.',
            confirmLabel: 'Delete',
        });
        setResult(confirmed ? 'Neutral confirmation accepted' : 'Neutral confirmation cancelled');
    };

    const askDanger = async () => {
        const confirmed = await askConfirm({
            title: 'Discard the uploaded file?',
            description: 'The file will be removed from this task.',
            confirmLabel: 'Discard',
            tone: 'danger',
        });
        setResult(confirmed ? 'Danger confirmation accepted' : 'Danger confirmation cancelled');
    };

    useEffect(() => {
        if (autoOpenedRef.current) return;
        autoOpenedRef.current = true;
        const dialog = params.get('dialog');
        if (dialog === 'neutral') void askNeutral();
        if (dialog === 'danger') void askDanger();
        // askNeutral and askDanger read the stable askConfirm from the provider.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    return (
        <section aria-labelledby="ui-confirm-heading">
            <h2 id="ui-confirm-heading">ConfirmDialog</h2>
            <p role="status">{result}</p>
            <button type="button" className="pandat69-button" onClick={() => void askNeutral()}>Open neutral confirmation</button>{' '}
            <button type="button" className="pandat69-button" onClick={() => void askDanger()}>Open danger confirmation</button>
            <ConfirmDialog open={false} title="Closed confirmation" onConfirm={() => {}} onCancel={() => {}} />
        </section>
    );
};

const DialogMenuDemo = () => {
    const [open, setOpen] = useState(false);
    const [selection, setSelection] = useState('');
    return (
        <section aria-labelledby="ui-dialog-menu-heading">
            <h2 id="ui-dialog-menu-heading">Menu inside a dialog</h2>
            <button type="button" className="pandat69-button" onClick={() => setOpen(true)}>Open dialog with menu</button>
            {selection && <p role="status">{selection}</p>}
            <Modal isOpen={open} onClose={() => setOpen(false)} title="Dialog menu demo">
                <p>Menu opened from inside this dialog.</p>
                <Menu
                    label="Dialog actions"
                    trigger={(
                        <button type="button" className="pandat69-button">
                            <Icon name="more" /> Dialog actions
                        </button>
                    )}
                >
                    <MenuItem icon="pencil" onClick={() => setSelection('Selected: Rename thing')}>Rename thing</MenuItem>
                    <MenuItem icon="trash" danger onClick={() => setSelection('Selected: Delete thing')}>Delete thing</MenuItem>
                </Menu>
            </Modal>
        </section>
    );
};

const Fixture = () => {
    const [owner, setOwner] = useState(null);
    return (
        <div ref={setOwner}>
            <AppearanceProvider owner={owner}>
                <ToastProvider>
                    <ConfirmProvider>
                        <main className="pandat69-root pandat69-container">
                            <h1>Menu, popover, toast and confirmation fixture</h1>
                            <MenuDemo />
                            <PopoverDemo />
                            <ToastDemo />
                            <ConfirmDemo />
                            <DialogMenuDemo />
                        </main>
                    </ConfirmProvider>
                </ToastProvider>
            </AppearanceProvider>
        </div>
    );
};

createRoot(document.getElementById('root')).render(<Fixture />);
