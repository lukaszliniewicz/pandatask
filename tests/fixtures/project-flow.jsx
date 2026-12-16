import React, { useRef, useState } from "react";
import { createRoot } from "react-dom/client";
import { QueryClient, QueryClientProvider } from "@tanstack/react-query";
import { ConfigProvider } from "../../src/context/ConfigContext";
import { AppearanceProvider } from "../../src/appearance/AppearanceContext";
import ProjectFlowView from "../../src/components/projects/ProjectFlowView";
import { ConfirmProvider } from "../../src/components/ui/ConfirmDialog";
import ToastProvider from "../../src/components/ui/Toast";
import "../../assets/scss/main.scss";
import "../../assets/scss/components/_projects.scss";

const task = (id, name, parent, status = "pending") => ({
  workspace_key: `task-${id}`,
  task_id: id,
  name,
  status,
  origin: "native",
  visible_in_visuals: true,
  parent_workspace_key: parent ? `task-${parent}` : null,
});
const tasks = [
  task(1, "Plan the autumn gathering", null, "in-progress"),
  task(2, "Confirm the venue", 1, "done"),
  task(3, "Send invitations", 1),
  task(4, "Prepare the programme", 1, "in-progress"),
  task(5, "Run the gathering"),
  task(6, "Welcome participants", 5),
  task(7, "Gather feedback", 5),
  task(8, "Publish the follow-up"),
  { ...task(9, "Partner briefing"), origin: "external" },
  {
    workspace_key: "restricted-reference-12",
    name: "Restricted external task",
    restricted: true,
    origin: "external",
    visible_in_visuals: true,
    status: "restricted",
  },
];
if (new URLSearchParams(window.location.search).has('custom-states')) {
  tasks[0].status = 'in-review';
  tasks[0].status_definition = {key: 'in-review', label: 'Editorial review', color: '#76628d', is_active: true};
  tasks[2].status = 'blocked';
  tasks[2].status_definition = {key: 'blocked', label: 'Waiting for approval', color: '#b44545', is_active: true};
}
const dependencies = [
  [2, 3],
  [3, 6],
  [4, 6],
  [7, 8],
  [9, 4],
].map(([from, to]) => ({
  predecessor_key: `task-${from}`,
  successor_key: `task-${to}`,
}));
dependencies.push({
  predecessor_key: "restricted-reference-12",
  successor_key: "task-1",
});
const queryClient = new QueryClient({
  defaultOptions: { queries: { retry: false }, mutations: { retry: false } },
});
const member = new URLSearchParams(window.location.search).has("member");

const Fixture = () => {
  const [mounted, setMounted] = useState(true);
  const [extra, setExtra] = useState(false);
  const [details, setDetails] = useState(null);
  const [snapshot, setSnapshot] = useState(null);
  const dialog = useRef(null);
  const [appearanceOwner, setAppearanceOwner] = useState(null);
  const request = async (route, options = {}) => {
    const response = await fetch(`/api/${route}`, {
      ...options,
      headers: {
        "Content-Type": "application/json",
        "X-Fixture-Role": member ? "member" : "admin",
      },
    });
    const data = await response.json();
    if (!response.ok)
      throw Object.assign(new Error(data.message), { status: response.status });
    if (route.includes("flow-layout")) setSnapshot(data);
    return data;
  };
  const config = {
    currentUser: { id: member ? 2 : 1 },
    apiClient: {
      get: (route, options) => request(route, options),
      post: (route, body) =>
        request(route, { method: "POST", body: JSON.stringify(body) }),
    },
  };
  return (
    <QueryClientProvider client={queryClient}>
      <ConfigProvider config={config}>
        <main
          ref={setAppearanceOwner}
          className="pandat69-root fixture-main"
        >
          <h1>Autumn gathering</h1>
          <p>
            Flow acceptance fixture · {member ? "Group member" : "Group admin"}
          </p>
          <div className="fixture-controls">
            <button type="button" onClick={() => setMounted(!mounted)}>
              {mounted ? "Leave flow" : "Return to flow"}
            </button>
            <button
              type="button"
              onClick={() =>
                queryClient.invalidateQueries({
                  queryKey: ["pandatask", "projects", "flow-layout", 17],
                })
              }
            >
              Refresh shared layout
            </button>
            <button
              type="button"
              onClick={async () => {
                await request("external-save", { method: "POST" });
              }}
            >
              Simulate another admin save
            </button>
            <button
              type="button"
              onClick={() => request("fail-next", { method: "POST" })}
            >
              Fail next save
            </button>
            <button
              type="button"
              onClick={() => request("delay-next", { method: "POST" })}
            >
              Delay next save
            </button>
            <button type="button" onClick={() => setExtra(!extra)}>
              Toggle new task
            </button>
            <a href="/?member">Open as group member</a>
          </div>
          <AppearanceProvider owner={appearanceOwner}>
            <ToastProvider>
              <ConfirmProvider>
            {mounted ? (
              <ProjectFlowView
                projectId={17}
                canManage={!member}
                tasks={extra ? [...tasks, task(11, "New workstream")] : tasks}
                dependencies={dependencies}
                onTaskAction={(action, item) => {
                  setDetails(item);
                  dialog.current.showModal();
                }}
              />
            ) : (
              <p>Another project view. Your draft stays in this session.</p>
            )}
              </ConfirmProvider>
            </ToastProvider>
          </AppearanceProvider>
          <details>
            <summary>Last server snapshot</summary>
            <pre>{JSON.stringify(snapshot, null, 2)}</pre>
          </details>
          <dialog
            className="pandat69-react-modal fixture-dialog active"
            ref={dialog}
            aria-label="Task details"
          >
            <div>
              <h2>{details?.name}</h2>
              <p>Canonical task #{details?.task_id}</p>
              <button type="button" onClick={() => dialog.current.close()}>
                Close task details
              </button>
            </div>
          </dialog>
        </main>
      </ConfigProvider>
    </QueryClientProvider>
  );
};
createRoot(document.getElementById("root")).render(<Fixture />);
