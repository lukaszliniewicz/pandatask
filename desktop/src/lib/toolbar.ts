import { invoke } from '@tauri-apps/api/core';
import { listen } from '@tauri-apps/api/event';

import type { ToolbarApi, ToolbarState } from './types';

/** The only commands the toolbar's window is allowed to call. */
export const tauriToolbarApi: ToolbarApi = {
  primeSelectionSource: () => invoke<void>('prime_selection_source'),
  forgetSelectionSource: () => invoke<void>('forget_selection_source'),
  startWidgetDrag: () => invoke<void>('start_widget_drag'),
  setToolbarMenu: (open) => invoke<void>('set_toolbar_menu', { open }),
  requestPanelAction: (action) => invoke<void>('request_panel_action', { action }),
  getToolbarState: () => invoke<ToolbarState | null>('get_toolbar_state'),
  onToolbarState: (handler) => listen<ToolbarState>('capture-toolbar-state', (event) => handler(event.payload)),
};
