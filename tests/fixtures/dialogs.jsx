import React, { useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import { createRoot } from 'react-dom/client';
import { AppearanceProvider } from '../../src/appearance/AppearanceContext';
import Modal, { useModalControls } from '../../src/components/Modal';
import Popover from '../../src/components/ui/Popover';
import { ConfirmProvider, useConfirm } from '../../src/components/ui';
import '../../assets/scss/main.scss';

const FormActions = ({ onCancel, saveLabel = 'Save changes' }) => (
    <div className="pandat69-form-actions">
        <button type="button" className="pandat69-button" onClick={onCancel}>Cancel</button>
        <button type="submit" className="pandat69-button pandat69-button-primary">{saveLabel}</button>
    </div>
);

const SizesAndFocusDemo = () => {
    const [openSize, setOpenSize] = useState(null);
    const [firstFieldOpen, setFirstFieldOpen] = useState(false);
    const [preferredOpen, setPreferredOpen] = useState(false);
    return (
        <section aria-labelledby="dialogs-sizes-heading">
            <h2 id="dialogs-sizes-heading">Sizes and first field focus</h2>
            <button type="button" className="pandat69-button" onClick={() => setOpenSize('sm')}>Open small dialog</button>{' '}
            <button type="button" className="pandat69-button" onClick={() => setOpenSize('md')}>Open medium dialog</button>{' '}
            <button type="button" className="pandat69-button" onClick={() => setOpenSize('lg')}>Open large dialog</button>{' '}
            <button type="button" className="pandat69-button" onClick={() => setFirstFieldOpen(true)}>Open first field dialog</button>{' '}
            <button type="button" className="pandat69-button" onClick={() => setPreferredOpen(true)}>Open preferred field dialog</button>

            <Modal isOpen={openSize === 'sm'} onClose={() => setOpenSize(null)} title="Small dialog" size="sm">
                <p>Small dialog body.</p>
            </Modal>
            <Modal isOpen={openSize === 'md'} onClose={() => setOpenSize(null)} title="Medium dialog" size="md">
                <p>Medium dialog body.</p>
            </Modal>
            <Modal isOpen={openSize === 'lg'} onClose={() => setOpenSize(null)} title="Large dialog" size="lg">
                <p>Large dialog body.</p>
            </Modal>

            <Modal isOpen={firstFieldOpen} onClose={() => setFirstFieldOpen(false)} title="First field dialog">
                <form onSubmit={(event) => event.preventDefault()}>
                    <label htmlFor="dialogs-first-field">First field</label>
                    <input id="dialogs-first-field" type="text" />
                    <label htmlFor="dialogs-second-field">Second field</label>
                    <input id="dialogs-second-field" type="text" />
                    <FormActions onCancel={() => setFirstFieldOpen(false)} />
                </form>
            </Modal>

            <Modal isOpen={preferredOpen} onClose={() => setPreferredOpen(false)} title="Preferred field dialog" initialFocusSelector="#dialogs-preferred-field">
                <form onSubmit={(event) => event.preventDefault()}>
                    <label htmlFor="dialogs-earlier-field">Earlier field</label>
                    <input id="dialogs-earlier-field" type="text" />
                    <label htmlFor="dialogs-preferred-field">Preferred field</label>
                    <input id="dialogs-preferred-field" type="text" />
                    <FormActions onCancel={() => setPreferredOpen(false)} />
                </form>
            </Modal>
        </section>
    );
};

// Content that arrives after the first frame, like a lazy chunk behind Suspense.
const LateContent = () => {
    const [ready, setReady] = useState(false);
    React.useEffect(() => {
        const timer = window.setTimeout(() => setReady(true), 400);
        return () => window.clearTimeout(timer);
    }, []);
    if (!ready) return <p>Loading</p>;
    return (
        <div>
            <button type="button" className="pandat69-button pandat69-button-danger" id="dialogs-late-delete">Delete the draft</button>{' '}
            <button type="button" className="pandat69-button" id="dialogs-late-cancel">Cancel</button>
        </div>
    );
};

const LateContentDemo = () => {
    const [open, setOpen] = useState(false);
    return (
        <section aria-labelledby="dialogs-late-heading">
            <h2 id="dialogs-late-heading">Late content</h2>
            <button type="button" className="pandat69-button" onClick={() => setOpen(true)}>Open late content dialog</button>
            <Modal isOpen={open} onClose={() => setOpen(false)} title="Late content dialog" initialFocusSelector="#dialogs-late-cancel">
                <LateContent />
            </Modal>
        </section>
    );
};

const TabsDemo = () => {
    const [open, setOpen] = useState(false);
    const [tab, setTab] = useState('short');
    return (
        <section aria-labelledby="dialogs-tabs-heading">
            <h2 id="dialogs-tabs-heading">Fixed height tabs</h2>
            <button type="button" className="pandat69-button" onClick={() => setOpen(true)}>Open tabbed dialog</button>
            <Modal isOpen={open} onClose={() => setOpen(false)} title="Tabbed dialog" fixedHeight>
                <div>
                    <button type="button" className="pandat69-button" aria-pressed={tab === 'short'} onClick={() => setTab('short')}>Short tab</button>{' '}
                    <button type="button" className="pandat69-button" aria-pressed={tab === 'long'} onClick={() => setTab('long')}>Long tab</button>
                </div>
                {tab === 'short' ? (
                    <p>Short panel.</p>
                ) : (
                    <div>
                        {Array.from({ length: 30 }, (_, index) => (
                            <p key={index}>Long panel line {index + 1}</p>
                        ))}
                    </div>
                )}
                <FormActions onCancel={() => setOpen(false)} />
            </Modal>
        </section>
    );
};

const LongFormDemo = () => {
    const [open, setOpen] = useState(false);
    return (
        <section aria-labelledby="dialogs-long-heading">
            <h2 id="dialogs-long-heading">Long form with sticky footer</h2>
            <button type="button" className="pandat69-button" onClick={() => setOpen(true)}>Open long form dialog</button>
            <Modal isOpen={open} onClose={() => setOpen(false)} title="Long form dialog">
                <form onSubmit={(event) => event.preventDefault()}>
                    <p>A long form body.</p>
                    {Array.from({ length: 36 }, (_, index) => (
                        <p key={index}>Form paragraph {index + 1}</p>
                    ))}
                    <FormActions onCancel={() => setOpen(false)} />
                </form>
            </Modal>
        </section>
    );
};

const NestedInner = ({ open, onClose }) => (
    <Modal isOpen={open} onClose={onClose} title="Inner dialog" size="sm">
        <form onSubmit={(event) => event.preventDefault()}>
            <label htmlFor="dialogs-inner-field">Inner field</label>
            <input id="dialogs-inner-field" type="text" />
            <FormActions onCancel={onClose} saveLabel="Inner action" />
        </form>
    </Modal>
);

const NestedDemo = () => {
    const [open, setOpen] = useState(false);
    const [innerOpen, setInnerOpen] = useState(false);
    const [handledEscape, setHandledEscape] = useState(false);
    const [confirmResult, setConfirmResult] = useState('');
    const askConfirm = useConfirm();
    return (
        <section aria-labelledby="dialogs-nested-heading">
            <h2 id="dialogs-nested-heading">Nested dialogs</h2>
            <button type="button" className="pandat69-button" onClick={() => setOpen(true)}>Open outer dialog</button>
            <Modal isOpen={open} onClose={() => setOpen(false)} title="Outer dialog">
                <p>Outer dialog body.</p>
                <button type="button" className="pandat69-button" onClick={() => setInnerOpen(true)}>Open inner dialog</button>{' '}
                <button
                    type="button"
                    className="pandat69-button"
                    onClick={async () => {
                        const confirmed = await askConfirm({
                            title: 'Delete this draft?',
                            description: 'This draft will be permanently deleted.',
                            confirmLabel: 'Delete',
                        });
                        setConfirmResult(confirmed ? 'Confirmation accepted' : 'Confirmation cancelled');
                    }}
                >
                    Ask for confirmation
                </button>
                <div>
                    <label htmlFor="dialogs-handled-field">Handled escape field</label>
                    <input
                        id="dialogs-handled-field"
                        type="text"
                        onKeyDown={(event) => {
                            if (event.key === 'Escape') {
                                event.preventDefault();
                                event.stopPropagation();
                                setHandledEscape(true);
                            }
                        }}
                    />
                </div>
                {handledEscape && <p role="status">Escape handled inside</p>}
                {confirmResult && <p role="status">{confirmResult}</p>}
                <NestedInner open={innerOpen} onClose={() => setInnerOpen(false)} />
            </Modal>
        </section>
    );
};

const MediaDialogBody = ({ onCloseDialog }) => {
    const controls = useModalControls();
    const triggerRef = useRef(null);
    const [standInOpen, setStandInOpen] = useState(false);
    const openStandIn = (event) => {
        triggerRef.current = event.currentTarget;
        controls?.suspendDialog(event.currentTarget);
        setStandInOpen(true);
    };
    const closeStandIn = () => {
        setStandInOpen(false);
        controls?.resumeDialog(triggerRef.current);
    };
    return (
        <>
            <p>Attachment dialog body.</p>
            <button ref={triggerRef} type="button" className="pandat69-button" onClick={openStandIn}>Open media library</button>
            {standInOpen && createPortal(
                <div
                    role="dialog"
                    aria-label="Media library stand-in"
                    data-testid="media-standin"
                    style={{ position: 'fixed', inset: '48px 24px', zIndex: 160000, background: 'var(--pandatask-color-surface)', border: '1px solid var(--pandatask-color-border)', padding: '24px' }}
                >
                    <p>Media library stand-in.</p>
                    <button type="button" className="pandat69-button" onClick={closeStandIn}>Use stand-in file</button>
                    {/* The owning dialog closes while it is still suspended. */}
                    <button type="button" className="pandat69-button" onClick={onCloseDialog}>Close the attachment dialog</button>
                </div>,
                document.body,
            )}
        </>
    );
};

const MediaDemo = () => {
    const [open, setOpen] = useState(false);
    return (
        <section aria-labelledby="dialogs-media-heading">
            <h2 id="dialogs-media-heading">Media frame layering</h2>
            <button type="button" className="pandat69-button" onClick={() => setOpen(true)}>Open attachment dialog</button>
            <Modal isOpen={open} onClose={() => setOpen(false)} title="Attachment dialog">
                <MediaDialogBody onCloseDialog={() => setOpen(false)} />
            </Modal>
        </section>
    );
};

const FontDemo = () => {
    const [open, setOpen] = useState(false);
    const anchorRef = useRef(null);
    const [popoverOpen, setPopoverOpen] = useState(false);
    return (
        <section aria-labelledby="dialogs-font-heading">
            <h2 id="dialogs-font-heading">Board font in dialogs and popovers</h2>
            <button type="button" className="pandat69-button" onClick={() => setOpen(true)}>Open font dialog</button>{' '}
            <button ref={anchorRef} type="button" className="pandat69-button" aria-expanded={popoverOpen} onClick={() => setPopoverOpen((current) => !current)}>Show font popover</button>
            {popoverOpen && (
                <Popover anchorRef={anchorRef} onClose={() => setPopoverOpen(false)} label="Font popover" autoFocus={false}>
                    <p data-testid="popover-font-text" style={{ margin: '8px' }}>Popover body text.</p>
                </Popover>
            )}
            <Modal isOpen={open} onClose={() => setOpen(false)} title="Font dialog">
                <p data-testid="dialog-font-text">Dialog body text.</p>
                <h2 data-testid="dialog-heading-two">Heading two</h2>
                <h3 data-testid="dialog-heading-three">Heading three</h3>
                <div className="pandat69-task-detail-view" data-testid="task-detail-font">
                    <p>Task detail text.</p>
                </div>
            </Modal>
        </section>
    );
};

// A row that owns both its opener and its dialog, removed a moment after
// the dialog's action (as after a request): the opener is still in the page
// when the dialog closes and goes in the same commit.
const RemovableRow = ({ name, onRemove }) => {
    const [open, setOpen] = useState(false);
    return (
        <li>
            {name}{' '}
            <button type="button" className="pandat69-button" onClick={() => setOpen(true)}>Remove {name}</button>
            <Modal isOpen={open} onClose={() => setOpen(false)} title={`Remove ${name}?`} size="sm">
                <p>The row leaves with this dialog.</p>
                <button type="button" className="pandat69-button pandat69-button-primary" onClick={onRemove}>Remove row</button>
            </Modal>
        </li>
    );
};

const RemovableRowsDemo = () => {
    const [rows, setRows] = useState(['Alpha', 'Beta']);
    const remove = (name) => window.setTimeout(() => setRows((current) => current.filter((row) => row !== name)), 50);
    return (
        <section aria-labelledby="dialogs-removable-heading">
            <h2 id="dialogs-removable-heading">A row that leaves with its dialog</h2>
            <ul>{rows.map((name) => <RemovableRow key={name} name={name} onRemove={() => remove(name)} />)}</ul>
        </section>
    );
};

const Fixture = () => {
    const [owner, setOwner] = useState(null);
    return (
        <div
            ref={setOwner}
            style={{ '--pandatask-font-family': '"Board Font", serif' }}
        >
            <AppearanceProvider owner={owner}>
                <ConfirmProvider>
                    <main className="pandat69-root pandat69-container" data-testid="board">
                        <h1>Dialogs fixture</h1>
                        <SizesAndFocusDemo />
                        <LateContentDemo />
                        <TabsDemo />
                        <LongFormDemo />
                        <NestedDemo />
                        <RemovableRowsDemo />
                        <MediaDemo />
                        <FontDemo />
                    </main>
                </ConfirmProvider>
            </AppearanceProvider>
        </div>
    );
};

createRoot(document.getElementById('root')).render(<Fixture />);
