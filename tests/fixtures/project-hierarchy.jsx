import React, { useState } from 'react';
import { createRoot } from 'react-dom/client';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { ConfigProvider } from '../../src/context/ConfigContext';
import ProjectsView from '../../src/components/ProjectsView';
import ProjectSidebar from '../../src/components/ProjectSidebar';
import ProjectForm from '../../src/components/ProjectForm';
import Modal from '../../src/components/Modal';
import '../../assets/scss/main.scss';
const queryClient = new QueryClient({ defaultOptions: {queries: {retry:false}, mutations:{retry:false}} });
const request = async (route, options = {}) => {
 const response = await fetch(`/api/${route}`, {...options, headers:{'Content-Type':'application/json'}});
 const data = await response.json();
 if (!response.ok) throw new Error(data.message);
 return data;
};
const config = { boardName:'group_1', currentUser:{id:1}, apiClient:{
 get:request, post:(route, body)=>request(route,{method:'POST',body:JSON.stringify(body)}), delete:(route)=>request(route,{method:'DELETE'})
}};
const Fixture = () => {
 const [selected, setSelected] = useState('all');
 const [view, setView] = useState('list');
 const [dialog, setDialog] = useState(null);
 const [sidebar, setSidebar] = useState(false);
 const mobile = window.innerWidth < 769;
 const edit = (project) => setDialog({project});
 return <QueryClientProvider client={queryClient}><ConfigProvider config={config}>
  <main className="pandat69-root pandat69-container">
   <header className="fixture-header"><h1>Autumn programme</h1><button type="button" onClick={()=>setSidebar(true)}>Browse projects</button></header>
   <div className="fixture-layout">
    <ProjectSidebar selectedProjectId={selected} onSelectProject={setSelected} onAddProject={()=>edit(null)} isOpen={!mobile || sidebar} isMobile={mobile} onClose={()=>setSidebar(false)} currentTab="projects" onTabChange={()=>{}} />
    <div className="fixture-workspace"><ProjectsView onEditProject={edit} onTaskAction={()=>{}} privateOnly={false} selectedProjectId={selected} onSelectProject={setSelected} currentProjectView={view} onProjectViewChange={setView}/></div>
   </div>
  </main>
  <Modal isOpen={!!dialog} onClose={()=>setDialog(null)} title={dialog?.project?.id ? 'Edit Project' : 'Add Project'}>{dialog && <ProjectForm project={dialog.project} onClose={()=>setDialog(null)}/>}</Modal>
 </ConfigProvider></QueryClientProvider>;
};
createRoot(document.getElementById('root')).render(<Fixture/>);
