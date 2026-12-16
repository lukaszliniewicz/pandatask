import { useAppearanceBoundary } from '../appearance/AppearanceContext';
import React, { useEffect, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import { useProjects } from '../hooks/useProjects';
import { useConfig } from '../context/ConfigContext';
import Icon from './Icon';
import { projectHierarchyRows, projectTaskCounts } from '../projectHierarchyModel.mjs';
import Button from './ui/Button';
import { isLiveLayer } from '../utils/liveLayer';
import { __, sprintf } from '@wordpress/i18n';


const FOCUSABLE_SELECTOR = 'a[href], button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])';

const groupProjects = ( projects, isUserBoard ) => {
    if ( ! isUserBoard ) {
        return [ { key: 'projects', label: '', projects: projects || [] } ];
    }

    const sections = new Map();
    ( projects || [] ).forEach( ( project ) => {
        let key = 'other';
        let label = __( 'Other projects', 'pandatask' );
        let order = 2;

        if ( project.board_scope === 'private' ) {
            key = 'private';
            label = __( 'Private', 'pandatask' );
            order = 0;
        } else if ( project.board_scope === 'group' ) {
            key = `group-${ project.board_name }`;
            label = project.board_display_name || __( 'Group', 'pandatask' );
            order = 1;
        }

        if ( ! sections.has( key ) ) {
            sections.set( key, { key, label, order, projects: [] } );
        }
        sections.get( key ).projects.push( project );
    } );

    return Array.from( sections.values() ).sort( ( first, second ) => {
        if ( first.order !== second.order ) {
            return first.order - second.order;
        }
        return first.label.localeCompare( second.label );
    } );
};

const ProjectSidebar = ({
    selectedProjectId, onSelectProject, onAddProject,
    isOpen, isMobile, onClose,
    privateOnly = false
}) => {
    const { data: projects, isLoading } = useProjects(undefined, { privateOnly });
    const { boardName } = useConfig();
    const isUserBoard = boardName?.startsWith( 'user_' );
    const [collapsedProjects, setCollapsedProjects] = useState(new Set());
    const projectSections = groupProjects( projects, isUserBoard );
    
    const sidebarRef = useRef(null);
    const closeButtonRef = useRef(null);
    const openerRef = useRef(null);
    const onCloseRef = useRef(onClose);
    onCloseRef.current = onClose;
    useAppearanceBoundary(sidebarRef, isMobile && isOpen);

    // The narrow-container drawer is a modal dialog: opening it
    // moves focus to its close button, Tab cycles inside it, the
    // page behind is inert, Escape closes it (unless a dialog or
    // menu opened from inside it owns Escape first), and closing
    // returns focus to the button that opened it.
    useEffect(() => {
        if (!isMobile || !isOpen) {
            return undefined;
        }
        const drawer = sidebarRef.current;
        if (!drawer) {
            return undefined;
        }

        const active = document.activeElement;
        openerRef.current = active instanceof HTMLElement && active !== document.body ? active : null;

        const overlay = drawer.previousElementSibling?.classList.contains('pandat69-sidebar-overlay')
            ? drawer.previousElementSibling
            : null;
        const inerted = [];
        [...document.body.children].forEach((child) => {
            if (child !== drawer && child !== overlay && !isLiveLayer(child)) {
                inerted.push([child, child.inert]);
                child.inert = true;
            }
        });

        closeButtonRef.current?.focus({ preventScroll: true });

        const handleKeyDown = (event) => {
            if (document.querySelector('.pandat69-react-modal[open]') || document.querySelector('.pandat69-popover:popover-open')) {
                return;
            }
            if (event.key === 'Escape') {
                event.preventDefault();
                event.stopImmediatePropagation();
                onCloseRef.current?.();
                return;
            }
            if (event.key !== 'Tab') {
                return;
            }
            const controls = [...drawer.querySelectorAll(FOCUSABLE_SELECTOR)]
                .filter((element) => element.getClientRects().length > 0);
            if (!controls.length) {
                return;
            }
            const first = controls[0];
            const last = controls.at(-1);
            if (!drawer.contains(document.activeElement)) {
                event.preventDefault();
                first.focus({ preventScroll: true });
            } else if (event.shiftKey && document.activeElement === first) {
                event.preventDefault();
                last.focus({ preventScroll: true });
            } else if (!event.shiftKey && document.activeElement === last) {
                event.preventDefault();
                first.focus({ preventScroll: true });
            }
        };
        document.addEventListener('keydown', handleKeyDown);

        return () => {
            document.removeEventListener('keydown', handleKeyDown);
            [...inerted].reverse().forEach(([element, wasInert]) => {
                element.inert = wasInert;
            });
            const opener = openerRef.current;
            if (opener && document.contains(opener)) {
                opener.focus({ preventScroll: true });
            }
        };
    }, [isMobile, isOpen]);

    // On mobile, if not open, don't render at all
    if (!isOpen && isMobile) return null;

    const sidebarContent = (
        <div ref={sidebarRef} className={`pandat69-project-sidebar ${isOpen ? 'expanded' : 'collapsed'} ${isMobile ? 'is-mobile' : ''}`} {...(isMobile ? { role: 'dialog', 'aria-modal': true, 'aria-label': __( 'Projects', 'pandatask' ) } : {})}>
            <div className="pandat69-sidebar-header">
                {/* No hamburger here anymore. It lives in Header.jsx */}
                
                <div className="pandat69-sidebar-title-wrapper">
                    <h3 className="pandat69-sidebar-title">
                        {__( 'Projects', 'pandatask' )}
                    </h3>
                    <button 
                        type="button"
                        className="pandat69-add-project-mini-btn"
                        onClick={(e) => { e.stopPropagation(); onAddProject(); }}
                        title={__( 'Create project', 'pandatask' )}
                        aria-label={__( 'Create project', 'pandatask' )}
                    >
                        <Icon name="plus" />
                    </button>
                </div>
                
                {isMobile && (
                    <Button ref={closeButtonRef} size="sm" iconOnly label={__( 'Close menu', 'pandatask' )} className="pandat69-icon-button close-mobile" onClick={onClose} aria-label={__( 'Close menu', 'pandatask' )}>
                        <Icon name="x" />
                    </Button>
                )}
            </div>

            <div className="pandat69-sidebar-content">
                <ul className="pandat69-sidebar-list">

                    <li>
                        <button
                            type="button"
                            className={`pandat69-sidebar-item ${selectedProjectId === 'all' ? 'active' : ''}`}
                            onClick={() => { onSelectProject('all'); if(isMobile) onClose(); }}
                            aria-pressed={selectedProjectId === 'all'}
                        >
                            <Icon name="list-todo" />
                            <span className="pandat69-sidebar-label">{__( 'All tasks', 'pandatask' )}</span>
                        </button>
                    </li>
                    
                    <li>
                        <button
                            type="button"
                            className={`pandat69-sidebar-item ${selectedProjectId === 'none' ? 'active' : ''}`}
                            onClick={() => { onSelectProject('none'); if(isMobile) onClose(); }}
                            aria-pressed={selectedProjectId === 'none'}
                        >
                            <Icon name="flag" />
                            <span className="pandat69-sidebar-label">{__( 'No project', 'pandatask' )}</span>
                        </button>
                    </li>

                    <li className="pandat69-sidebar-divider"></li>

                    {isLoading && (isOpen || isMobile) && <li className="pandat69-sidebar-loading" style={{padding:'10px'}}>{__( 'Loading…', 'pandatask' )}</li>}

                    {projectSections.map((section) => (
                        <React.Fragment key={section.key}>
                            {section.label && (
                                <li className="pandat69-sidebar-section-heading">{section.label}</li>
                            )}
                            {projectHierarchyRows(section.projects).filter(({ ancestors }) => !ancestors.some((ancestor) => collapsedProjects.has(Number(ancestor.id)))).map(({ project, depth, path, children }) => {
                                const isSelected = String(selectedProjectId) === String(project.id);

                                return (
                                    <li key={project.id} className="pandat69-sidebar-project-node" style={{'--project-depth': Math.min(depth, 6)}}>
                                        {children.length > 0 && (isOpen || isMobile) && <button type="button" className="pandat69-project-branch-toggle" aria-label={sprintf(
                                            /* translators: 1: Expand or Collapse, 2: project name. */
                                            __( '%1$s %2$s', 'pandatask' ),
                                            collapsedProjects.has(Number(project.id)) ? __( 'Expand', 'pandatask' ) : __( 'Collapse', 'pandatask' ),
                                            project.name
                                        )} aria-expanded={!collapsedProjects.has(Number(project.id))} onClick={() => setCollapsedProjects((previous) => { const next = new Set(previous); if (next.has(Number(project.id))) next.delete(Number(project.id)); else next.add(Number(project.id)); return next; })}><Icon name={collapsedProjects.has(Number(project.id)) ? 'chevron-right' : 'chevron-down'} size={14} /></button>}
                                        <button
                                            type="button"
                                            className={`pandat69-sidebar-item ${isSelected ? 'active' : ''}`}
                                            onClick={() => {
                                                onSelectProject(isSelected ? 'all' : project.id);
                                                if(isMobile) onClose();
                                            }}
                                            aria-pressed={isSelected}
                                            title={path}
                                        >
                                            <Icon name="folder" />
                                            <span className="pandat69-sidebar-item-content">
                                                <span className="pandat69-sidebar-label">{project.name}</span>
                                                {(isOpen || isMobile) && project.deadline && (
                                                    <span className="pandat69-sidebar-project-deadline">{sprintf(
                                                        /* translators: %s: project deadline date. */
                                                        __( 'Due: %s', 'pandatask' ),
                                                        project.deadline
                                                    )}</span>
                                                )}
                                            </span>
                                            {(isOpen || isMobile) && projectTaskCounts(project).open > 0 && (
                                                <span className="pandat69-sidebar-count">{projectTaskCounts(project).open}</span>
                                            )}
                                        </button>
                                    </li>
                                );
                            })}
                        </React.Fragment>
                    ))}
                </ul>
            </div>
        </div>
    );

    if (isMobile) {
        return createPortal(
            <>
                {isOpen && (
                    <button
                        type="button"
                        className="pandat69-sidebar-overlay"
                        onClick={onClose}
                        aria-label={__( 'Close project menu', 'pandatask' )}
                    />
                )}
                {sidebarContent}
            </>,
            document.body
        );
    }

    return sidebarContent;
};

export default ProjectSidebar;
