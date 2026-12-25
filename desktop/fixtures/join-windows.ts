import type { CaptureApi, ToolbarAction, ToolbarApi, ToolbarState } from '../src/lib/types';

/** Passes messages between the panel and the toolbar the way the native side does. */
export function joinWindows(
  api: CaptureApi,
  toolbarCommands: Partial<ToolbarApi> = {},
): { panel: CaptureApi; toolbar: ToolbarApi } {
  let state: ToolbarState | null = null;
  let show: ((next: ToolbarState) => void) | null = null;
  let act: ((action: ToolbarAction, passage?: number) => void) | null = null;
  return {
    panel: {
      ...api,
      publishToolbarState: async (next) => { state = next; show?.(next); },
      onToolbarAction: async (handler) => { act = handler; return () => { act = null; }; },
    },
    toolbar: {
      startWidgetDrag: () => api.startWidgetDrag(),
      setToolbarMenu: async () => undefined,
      setToolbarReach: async () => undefined,
      onToolbarPointer: async () => () => undefined,
      onToolbarSide: async () => () => undefined,
      requestPanelAction: async (action, passage) => { act?.(action, passage); },
      getToolbarState: async () => state,
      onToolbarState: async (handler) => { show = handler; return () => { show = null; }; },
      ...toolbarCommands,
    },
  };
}
