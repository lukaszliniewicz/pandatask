import { invoke } from '@tauri-apps/api/core';
import { listen } from '@tauri-apps/api/event';

import type { ToolbarApi, ToolbarState } from './types';

/** The only commands the toolbar's window is allowed to call. */
export const tauriToolbarApi: ToolbarApi = {
  startWidgetDrag: () => invoke<void>('start_widget_drag'),
  setToolbarMenu: (open) => invoke<void>('set_toolbar_menu', { open }),
  setToolbarReach: (width, left) => invoke<void>('set_toolbar_reach', { width, left }),
  requestPanelAction: (action, passage) => invoke<void>('request_panel_action', { action, passage }),
  getToolbarState: () => invoke<ToolbarState | null>('get_toolbar_state'),
  onToolbarState: (handler) => listen<ToolbarState>('capture-toolbar-state', (event) => handler(event.payload)),
  onToolbarPointer: (handler) => listen<boolean>('capture-toolbar-pointer', (event) => handler(event.payload)),
  onToolbarSide: (handler) => listen<boolean>('capture-toolbar-side', (event) => handler(event.payload)),
};
