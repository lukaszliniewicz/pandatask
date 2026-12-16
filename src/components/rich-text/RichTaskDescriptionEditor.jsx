import React, { useEffect, useRef, useState } from 'react';
import '../../../assets/scss/components/_rich-content.scss';
import { EditorContent, useEditor } from '@tiptap/react';
import { Bold, Italic, Heading2, Heading3, List, ListOrdered, Link as LinkIcon, Quote, Code, SquareCode, Workflow, FileInput, Upload, ChevronDown } from 'lucide-react';
import StarterKit from '@tiptap/starter-kit';
import Link from '@tiptap/extension-link';
import CodeBlock from '@tiptap/extension-code-block';
import { TableKit } from '@tiptap/extension-table';
import DOMPurify from 'dompurify';
import Modal, { useModalControls } from '../Modal';
import { Menu, MenuItem } from '../ui';
import MermaidNode from './MermaidNode';
import MermaidEditorDialog from './MermaidEditorDialog';
import {
    looksLikeHtml,
    plainTextToHtml,
} from '../../rich-content/mermaidContent.mjs';
import {
    looksLikeTaskMarkdown,
    markdownToTaskHtml,
    validateMarkdownFile,
    validateTaskDescriptionLength,
} from '../../rich-content/markdownContent.mjs';
import { formatNumber } from '../../dateFormat.mjs';
import Button from '../ui/Button';
import { __, sprintf } from '@wordpress/i18n';

const CODE_LANGUAGES = [
    ['', __( 'Plain text', 'pandatask' )],
    ['json', 'JSON'],
    ['javascript', 'JavaScript'],
    ['typescript', 'TypeScript'],
    ['php', 'PHP'],
    ['css', 'CSS'],
    ['html', 'HTML'],
    ['bash', __( 'Shell / Bash', 'pandatask' )],
    ['sql', 'SQL'],
    ['yaml', 'YAML'],
];

const canonicalizeInitialValue = (value) => {
    const text = String(value ?? '');
    if (!text) return '';
    return looksLikeHtml(text) ? text : plainTextToHtml(text);
};

const markdownToSafeHtml = (markdown) => {
    return DOMPurify.sanitize(markdownToTaskHtml(markdown), {
        USE_PROFILES: { html: true },
        ADD_ATTR: ['class'],
    });
};

const ToolbarButton = ({ active, children, label, onClick, icon: ButtonIcon }) => (
    <button
        type="button"
        className={`pandat69-rich-editor-button ${active ? 'active' : ''}`}
        aria-pressed={active}
        title={label}
        aria-label={label}
        onClick={onClick}
    >
        {ButtonIcon && <ButtonIcon size={16} strokeWidth={1.8} aria-hidden="true" />}
        {children && <span>{children}</span>}
    </button>
);

const RichTaskDescriptionEditor = ({ value, onChange, id, ariaLabel = __( 'Task description', 'pandatask' ), maxLength, disabled = false, onSlashCommand, 'aria-describedby': ariaDescribedBy, 'aria-invalid': ariaInvalid }) => {
    const validateLength = (text) => maxLength == null ? validateTaskDescriptionLength(text) : Array.from(String(text ?? '')).length <= maxLength ? null : sprintf(
        /* translators: 1: field label, 2: maximum number of characters. */
        __( '%1$s must be %2$s characters or fewer.', 'pandatask' ),
        ariaLabel,
        formatNumber(maxLength)
    );
    const [markdownDialogOpen, setMarkdownDialogOpen] = useState(false);
    const [markdownDraft, setMarkdownDraft] = useState('');
    const [markdownError, setMarkdownError] = useState('');
    const [mermaidDialogValue, setMermaidDialogValue] = useState(undefined);
    const fileInputRef = useRef(null);
    const [linkDialogOpen, setLinkDialogOpen] = useState(false);
    const [linkDraft, setLinkDraft] = useState('');
    const editorRef = useRef(null);
    const slashHandler = useRef(onSlashCommand);
    slashHandler.current = onSlashCommand;
    // The dialog this editor sits in (the task form, a note), reached the
    // same way the form's own Cancel button reaches it: Escape asks to
    // discard when the form is dirty and simply closes when it is not.
    const modalControls = useModalControls();
    const modalControlsRef = useRef(modalControls);
    modalControlsRef.current = modalControls;

    const editor = useEditor({
        editable: !disabled,
        // Lazy dialogs may suspend before committing. Create the editor after mount.
        immediatelyRender: false,
        extensions: [
            StarterKit.configure({
                codeBlock: false,
                link: false,
            }),
            Link.configure({
                openOnClick: false,
                autolink: true,
                linkOnPaste: true,
            }),
            CodeBlock.configure({
                languageClassPrefix: 'language-',
                defaultLanguage: null,
            }),
            TableKit.configure({
                table: {
                    resizable: false,
                },
            }),
            MermaidNode,
        ],
        content: canonicalizeInitialValue(value),
        onUpdate: ({ editor: currentEditor, transaction }) => {
            // Only a change to the document is an edit. TipTap also emits
            // an update from setEditable(); passing that on made a stored
            // description that TipTap serialises differently look edited,
            // so Escape on an untouched Edit dialog asked to discard.
            if (transaction && !transaction.docChanged) return;
            const nextValue = currentEditor.isEmpty ? '' : currentEditor.getHTML();
            setMarkdownError(validateLength(nextValue) || '');
            onChange(nextValue);
        },
        editorProps: {
            handleKeyDown: (view, event) => {
                // ProseMirror swallows Escape (its captureKeyDown prevents
                // the default for Enter and Esc), so the host dialog's
                // native cancel never fires from inside the editor and
                // its discard check never runs (I-22). Take that close
                // path here instead. Anything opened from the editor
                // (the toolbar menu, the link and Mermaid dialogs, a
                // slash menu) holds focus itself and handles its own
                // Escape before this handler can run, so those still
                // close innermost first.
                if (event.key === 'Escape' && !event.isComposing && !event.ctrlKey && !event.altKey && !event.metaKey) {
                    const controls = modalControlsRef.current;
                    if (!controls?.requestClose) return false;
                    controls.requestClose();
                    return true;
                }
                if (!slashHandler.current || event.key !== '/' || event.isComposing || event.ctrlKey || event.altKey || event.metaKey || !view.state.selection.empty) return false;
                const selection = view.state.selection;
                if (selection.$from.parent.type.spec.code || (selection.$from.parentOffset > 0 && !/\s/.test(selection.$from.parent.textBetween(selection.$from.parentOffset - 1, selection.$from.parentOffset)))) return false;
                const restore = (literal = '') => {
                    const current = editorRef.current;
                    if (!current || current.isDestroyed || !current.isEditable) return;
                    const position = Math.min(selection.from, current.state.doc.content.size);
                    const chain = current.chain().focus().setTextSelection(position);
                    if (literal) chain.insertContent({type: 'text', text: literal});
                    chain.run();
                };
                slashHandler.current(restore);
                return true;
            },
            handlePaste: (_view, event) => {
                const pastedText = event.clipboardData?.getData('text/plain') || '';
                const currentEditor = editorRef.current;
                if (!currentEditor || !looksLikeTaskMarkdown(pastedText)) return false;

                event.preventDefault();
                try {
                    const html = markdownToSafeHtml(pastedText);
                    const lengthError = validateLength(html);
                    if (lengthError) throw new Error(lengthError);
                    currentEditor.chain().focus().insertContent(html).run();
                    const finalHtml = currentEditor.isEmpty ? '' : currentEditor.getHTML();
                    setMarkdownError(validateLength(finalHtml) || '');
                } catch (error) {
                    setMarkdownError(error instanceof Error ? error.message : __( 'Markdown could not be imported.', 'pandatask' ));
                }
                return true;
            },
            attributes: {
                id,
                class: 'pandat69-rich-editor-content',
                role: 'textbox',
                'aria-label': ariaLabel,
                'aria-describedby': ariaDescribedBy || '',
                'aria-invalid': ariaInvalid ? 'true' : 'false',
                'aria-multiline': 'true',
            },
        },
    });

    useEffect(() => {
        if (editor && !editor.isDestroyed) editor.setEditable(!disabled, false);
    }, [editor, disabled]);

    useEffect(() => {
        if (!editor || editor.isDestroyed) return;
        editorRef.current = editor;
        const next = canonicalizeInitialValue(value);
        const current = editor.isEmpty ? '' : editor.getHTML();
        if (!editor.isFocused && next !== current) {
            editor.commands.setContent(next, { emitUpdate: false });
        }
        return () => {
            if (editorRef.current === editor) editorRef.current = null;
        };
    }, [editor, value]);

    if (!editor) return null;

    const insertMarkdown = (markdown) => {
        try {
            const html = markdownToSafeHtml(markdown);
            const lengthError = validateLength(html);
            if (lengthError) throw new Error(lengthError);
            if (html) editor.chain().focus().insertContent(html).run();
            const finalHtml = editor.isEmpty ? '' : editor.getHTML();
            setMarkdownError(validateLength(finalHtml) || '');
            return true;
        } catch (error) {
            setMarkdownError(error instanceof Error ? error.message : __( 'Markdown could not be imported.', 'pandatask' ));
            return false;
        }
    };

    const editLink = () => {
        setLinkDraft(editor.getAttributes('link').href || '');
        setLinkDialogOpen(true);
    };

    const saveLink = () => {
        const href = linkDraft.trim();
        if (!href) {
            editor.chain().focus().extendMarkRange('link').unsetLink().run();
        } else {
            editor.chain().focus().extendMarkRange('link').setLink({ href }).run();
        }
        setLinkDialogOpen(false);
    };

    const currentLanguage = editor.isActive('codeBlock') ? (editor.getAttributes('codeBlock').language || '') : '';

    return (
        <>
            <div className="pandat69-rich-editor">
                <div className="pandat69-rich-editor-toolbar" role="toolbar" aria-label={__( 'Description formatting', 'pandatask' )}>
                    <ToolbarButton icon={Bold} label={__( 'Bold', 'pandatask' )} active={editor.isActive('bold')} onClick={() => editor.chain().focus().toggleBold().run()} />
                    <ToolbarButton icon={Italic} label={__( 'Italic', 'pandatask' )} active={editor.isActive('italic')} onClick={() => editor.chain().focus().toggleItalic().run()} />
                    <ToolbarButton icon={Heading2} label={__( 'Heading 2', 'pandatask' )} active={editor.isActive('heading', { level: 2 })} onClick={() => editor.chain().focus().toggleHeading({ level: 2 }).run()} />
                    <ToolbarButton icon={Heading3} label={__( 'Heading 3', 'pandatask' )} active={editor.isActive('heading', { level: 3 })} onClick={() => editor.chain().focus().toggleHeading({ level: 3 }).run()} />
                    <ToolbarButton icon={List} label={__( 'Bulleted list', 'pandatask' )} active={editor.isActive('bulletList')} onClick={() => editor.chain().focus().toggleBulletList().run()} />
                    <ToolbarButton icon={ListOrdered} label={__( 'Numbered list', 'pandatask' )} active={editor.isActive('orderedList')} onClick={() => editor.chain().focus().toggleOrderedList().run()} />
                    <ToolbarButton icon={LinkIcon} label={__( 'Link', 'pandatask' )} active={editor.isActive('link')} onClick={editLink} />
                    <Menu
                        label={__( 'More formatting options', 'pandatask' )}
                        trigger={(
                            <button type="button" className="pandat69-rich-editor-button pandat69-rich-editor-more">
                                {__( 'More', 'pandatask' )}{' '}<ChevronDown size={14} aria-hidden="true" />
                            </button>
                        )}
                    >
                        <MenuItem icon={<Quote size={16} strokeWidth={1.8} aria-hidden="true" />} toggle checked={editor.isActive('blockquote')} aria-label={__( 'Blockquote', 'pandatask' )} onClick={() => editor.chain().focus().toggleBlockquote().run()}>{__( 'Quote', 'pandatask' )}</MenuItem>
                        <MenuItem icon={<Code size={16} strokeWidth={1.8} aria-hidden="true" />} toggle checked={editor.isActive('code')} aria-label={__( 'Inline code', 'pandatask' )} onClick={() => editor.chain().focus().toggleCode().run()}>{__( 'Inline code', 'pandatask' )}</MenuItem>
                        <MenuItem
                            icon={<SquareCode size={16} strokeWidth={1.8} aria-hidden="true" />}
                            toggle
                            checked={editor.isActive('codeBlock')}
                            aria-label={__( 'Code block', 'pandatask' )}
                            onClick={() => editor.chain().focus().toggleCodeBlock({ language: currentLanguage || null }).run()}
                        >
                            {__( 'Code block', 'pandatask' )}
                        </MenuItem>
                        <MenuItem
                            icon={<Workflow size={16} strokeWidth={1.8} aria-hidden="true" />}
                            toggle
                            checked={editor.isActive('mermaid')}
                            aria-label={editor.isActive('mermaid') ? __( 'Edit Mermaid diagram', 'pandatask' ) : __( 'Insert Mermaid diagram', 'pandatask' )}
                            onClick={() => setMermaidDialogValue(editor.isActive('mermaid') ? editor.getAttributes('mermaid') : null)}
                        >
                            {__( 'Diagram', 'pandatask' )}
                        </MenuItem>
                        <MenuItem icon={<FileInput size={16} strokeWidth={1.8} aria-hidden="true" />} aria-label={__( 'Import Markdown', 'pandatask' )} onClick={() => setMarkdownDialogOpen(true)}>{__( 'Import Markdown', 'pandatask' )}</MenuItem>
                        <MenuItem icon={<Upload size={16} strokeWidth={1.8} aria-hidden="true" />} aria-label={__( 'Upload Markdown file', 'pandatask' )} onClick={() => fileInputRef.current?.click()}>{__( 'Upload .md file', 'pandatask' )}</MenuItem>
                    </Menu>
                    <input
                        ref={fileInputRef}
                        type="file"
                        accept=".md,.markdown,text/markdown,text/plain"
                        hidden
                        onChange={async (event) => {
                            const file = event.target.files?.[0];
                            if (file) {
                                const fileError = await validateMarkdownFile(file);
                                if (fileError) {
                                    setMarkdownError(fileError);
                                } else {
                                    insertMarkdown(await file.text());
                                }
                            }
                            event.target.value = '';
                        }}
                    />
                </div>

                {markdownError && (
                    <div className="pandat69-rich-editor-error" role="alert">{markdownError}</div>
                )}

                {editor.isActive('codeBlock') && (
                    <div className="pandat69-code-language-row">
                        <label htmlFor={`${id}-code-language`}>{__( 'Code language', 'pandatask' )}</label>
                        <select
                            id={`${id}-code-language`}
                            className="pandat69-select"
                            value={currentLanguage}
                            onChange={(event) => editor.chain().focus().updateAttributes('codeBlock', { language: event.target.value || null }).run()}
                        >
                            {CODE_LANGUAGES.map(([code, label]) => <option key={code || 'plain'} value={code}>{label}</option>)}
                        </select>
                    </div>
                )}

                <EditorContent editor={editor} />
            </div>

            <Modal isOpen={linkDialogOpen} onClose={() => setLinkDialogOpen(false)} title={linkDraft ? __( 'Edit link', 'pandatask' ) : __( 'Add link', 'pandatask' )} initialFocusSelector={`#${id}-link-url`}>
                <form onSubmit={(event) => { event.preventDefault(); saveLink(); }}>
                    <label htmlFor={`${id}-link-url`}>{__( 'Link URL', 'pandatask' )}</label>
                    <input
                        id={`${id}-link-url`}
                        className="pandat69-input"
                        type="text"
                        inputMode="url"
                        value={linkDraft}
                        onChange={(event) => setLinkDraft(event.target.value)}
                        placeholder={__( 'https://example.org', 'pandatask' )}
                    />
                    <div className="pandat69-form-actions">
                        <Button onClick={() => setLinkDialogOpen(false)}>{__( 'Cancel', 'pandatask' )}</Button>
                        <Button variant="primary" type="submit" >{__( 'Save link', 'pandatask' )}</Button>
                    </div>
                </form>
            </Modal>

            <Modal isOpen={markdownDialogOpen} onClose={() => setMarkdownDialogOpen(false)} title={__( 'Import Markdown', 'pandatask' )}>
                <label htmlFor={`${id}-markdown-input`}>{__( 'Markdown', 'pandatask' )}</label>
                <textarea
                    id={`${id}-markdown-input`}
                    className="pandat69-textarea pandat69-markdown-import-input"
                    rows="14"
                    value={markdownDraft}
                    onChange={(event) => setMarkdownDraft(event.target.value)}
                    placeholder={__( 'Paste Markdown here. Mermaid fences are converted into editable diagrams.', 'pandatask' )}
                />
                <div className="pandat69-form-actions">
                    <Button onClick={() => setMarkdownDialogOpen(false)}>{__( 'Cancel', 'pandatask' )}</Button>
                    <Button variant="primary"
                        disabled={!markdownDraft.trim()}
                        onClick={() => {
                            if (insertMarkdown(markdownDraft)) {
                                setMarkdownDraft('');
                                setMarkdownDialogOpen(false);
                            }
                        }}
                    >
                        {__( 'Insert Markdown', 'pandatask' )}
                    </Button>
                </div>
            </Modal>

            {mermaidDialogValue !== undefined && (
                <MermaidEditorDialog
                    initialValue={mermaidDialogValue || undefined}
                    onClose={() => setMermaidDialogValue(undefined)}
                    onSave={(content) => {
                        if (editor.isActive('mermaid')) {
                            editor.chain().focus().updateAttributes('mermaid', content).run();
                        } else {
                            editor.chain().focus().insertContent([
                                { type: 'mermaid', attrs: content },
                                { type: 'paragraph' },
                            ]).run();
                        }
                        setMermaidDialogValue(undefined);
                    }}
                />
            )}
        </>
    );
};

export default RichTaskDescriptionEditor;
