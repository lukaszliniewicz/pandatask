import { getCurrentWindow } from '@tauri-apps/api/window';
import { mount } from 'svelte';

import App from './App.svelte';
import Toolbar from './Toolbar.svelte';
import './app.css';

const target = document.getElementById('app');

if (!target) {
  throw new Error('Pandatask Capture could not find its application root.');
}

// Both windows load this page. The panel owns every draft and decision; the
// toolbar only shows its state and passes clicks on.
if (getCurrentWindow().label === 'panel') mount(App, { target });
else mount(Toolbar, { target });
