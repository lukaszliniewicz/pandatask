import { useAppearanceBoundary } from '../appearance/AppearanceContext';
import React, { lazy, Suspense, useState, useEffect, useRef } from 'react';
import ReactDOM from 'react-dom';
import Modal from './Modal';
import Icon from './Icon';
import { __, sprintf } from '@wordpress/i18n';

const TaskForm = lazy(() => import('./TaskForm'));
const BUG_WIDGET_POSITION_KEY = 'pandat69_bug_widget_pos:v1';

const getSystemInfo = () => {
    const ua = navigator.userAgent;
    const screenRes = `${window.screen.width}x${window.screen.height}`;
    const viewport = `${window.innerWidth}x${window.innerHeight}`;
    return sprintf(
        /* translators: 1: browser user agent, 2: screen resolution, 3: viewport size. */
        __( '\n\n<hr><p><strong>System info:</strong><br>UA: %1$s<br>Screen: %2$s<br>Viewport: %3$s</p>', 'pandatask' ),
        ua,
        screenRes,
        viewport
    );
};

const FloatingBugReporter = ({ defaultAssigneeId, initialOpen = false }) => {
    const [isOpen, setIsOpen] = useState(Boolean(initialOpen));
    const [position, setPosition] = useState({ top: 'auto', left: 'auto', bottom: '20px', right: '20px' });
    const widgetRef = useRef(null);
    useAppearanceBoundary(widgetRef, true);
    const isDragging = useRef(false);

    useEffect(() => {
        const savedPos = localStorage.getItem(BUG_WIDGET_POSITION_KEY);
        if (savedPos) {
            try {
                const pos = JSON.parse(savedPos);
                // Ensure absolute positioning
                setPosition({ 
                    top: pos.top, 
                    left: pos.left, 
                    bottom: 'auto', 
                    right: 'auto' 
                });
            } catch {
                // A damaged saved position leaves the widget at its default.
            }
        }
    }, []);

    const handleMouseDown = (e) => {
        if (e.button !== 0) return; // Only left click
        const widget = widgetRef.current;
        if (!widget) return;

        const rect = widget.getBoundingClientRect();
        const offsetX = e.clientX - rect.left;
        const offsetY = e.clientY - rect.top;

        const handleMouseMove = (moveEvent) => {
            isDragging.current = true;
            widget.style.cursor = 'grabbing';
            document.body.style.userSelect = 'none';

            let x = moveEvent.clientX - offsetX;
            let y = moveEvent.clientY - offsetY;

            // Boundaries
            const winWidth = window.innerWidth;
            const winHeight = window.innerHeight;
            x = Math.max(0, Math.min(x, winWidth - rect.width));
            y = Math.max(0, Math.min(y, winHeight - rect.height));

            widget.style.left = `${x}px`;
            widget.style.top = `${y}px`;
            widget.style.bottom = 'auto';
            widget.style.right = 'auto';
        };

        const handleMouseUp = () => {
            widget.style.cursor = 'grab';
            document.body.style.userSelect = '';
            
            document.removeEventListener('mousemove', handleMouseMove);
            document.removeEventListener('mouseup', handleMouseUp);

            if (isDragging.current) {
                // Save position
                const currentRect = widget.getBoundingClientRect();
                localStorage.setItem(BUG_WIDGET_POSITION_KEY, JSON.stringify({
                    left: `${currentRect.left}px`,
                    top: `${currentRect.top}px`
                }));
                
                // Prevent click firing immediately
                setTimeout(() => {
                    isDragging.current = false;
                }, 50);
            }
        };

        document.addEventListener('mousemove', handleMouseMove);
        document.addEventListener('mouseup', handleMouseUp);
    };

    const handleClick = (e) => {
        if (isDragging.current) {
            e.stopPropagation();
            return;
        }
        setIsOpen(true);
    };

    return ReactDOM.createPortal(
        <>
            <div 
                ref={widgetRef}
                id="pandat69-floating-bug-reporter" 
                style={{ 
                    position: 'fixed', 
                    zIndex: 99999, 
                    cursor: 'grab',
                    ...position
                }}
            >
                <button 
                    type="button"
                    className="pandat69-floating-btn"
                    onClick={handleClick}
                    onMouseDown={handleMouseDown}
                    title={__( 'Report a bug', 'pandatask' )}
                    aria-label={__( 'Report a bug', 'pandatask' )}
                >
                    <Icon name="bug" />
                </button>
            </div>

            <Modal isOpen={isOpen} onClose={() => setIsOpen(false)} title={__( 'Report an issue', 'pandatask' )}>
                <Suspense fallback={<div className="pandat69-loading">{__( 'Loading…', 'pandatask' )}</div>}>
                    <TaskForm
                        onClose={() => setIsOpen(false)}
                        defaultTaskType="bug"
                        defaultValues={{
                            bug_url: window.location.href,
                            description: getSystemInfo(),
                            assigned_persons: defaultAssigneeId ? [parseInt(defaultAssigneeId, 10)] : []
                        }}
                    />
                </Suspense>
            </Modal>
        </>,
        document.body
    );
};

export default FloatingBugReporter;
