import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { test } from 'node:test';
import { JSDOM } from 'jsdom';

const source = await readFile(new URL('../assets/js/floating-bug-reporter.js', import.meta.url), 'utf8');

function mountLauncher() {
	const dom = new JSDOM(
		'<!DOCTYPE html><body><div id="pandat69-floating-bug-reporter-root"></div></body>',
		{ url: 'https://example.test/page/', runScripts: 'outside-only' }
	);
	const { window } = dom;
	window.wp = { i18n: { __: ( text ) => `[${ text }]` } };
	window.pandatask_floating_reporter_settings = {
		fullScriptUrl: 'https://example.test/main.js',
		fullStyleUrl: 'https://example.test/main.css',
		apiSettings: {},
	};
	const captured = [];
	const released = [];
	window.Element.prototype.setPointerCapture = function (pointerId) {
		captured.push(pointerId);
	};
	window.Element.prototype.releasePointerCapture = function (pointerId) {
		released.push(pointerId);
	};
	window.eval(source);
	window.document.dispatchEvent(new window.Event('DOMContentLoaded', { bubbles: true }));
	const launcher = window.document.getElementById('pandat69-floating-bug-reporter-lite');
	const button = launcher.querySelector('button');
	assert.ok(launcher && button, 'launcher and button mount');
	assert.equal(button.title, '[Report a bug]', 'launcher title is translatable');
	assert.equal(button.getAttribute('aria-label'), '[Report a bug]', 'launcher accessible name is translatable');
	return { window, launcher, button, captured, released };
}

function pointer(window, target, type, clientX, clientY) {
	const event = new window.MouseEvent(type, { bubbles: true, cancelable: true, button: 0, clientX, clientY });
	Object.defineProperty(event, 'pointerId', { value: 7 });
	target.dispatchEvent(event);
}

test('a plain mouse click opens the reporter (SA-02)', () => {
	const { window, button, captured } = mountLauncher();
	const launcherButton = button;
	pointer(window, launcherButton, 'pointerdown', 10, 10);
	pointer(window, launcherButton, 'pointermove', 11, 10);
	pointer(window, launcherButton, 'pointerup', 11, 10);
	launcherButton.dispatchEvent(new window.MouseEvent('click', { bubbles: true, cancelable: true }));
	assert.deepEqual(captured, [], 'no pointer capture before the drag threshold');
	// mountFullReporter marks the button busy synchronously on click.
	assert.equal(launcherButton.disabled, true);
	assert.equal(launcherButton.getAttribute('aria-busy'), 'true');
});

test('dragging past the threshold captures the pointer and suppresses the click', () => {
	const { window, launcher, button, captured, released } = mountLauncher();
	pointer(window, button, 'pointerdown', 10, 10);
	pointer(window, button, 'pointermove', 40, 10);
	assert.deepEqual(captured, [7], 'pointer captured once the threshold is passed');
	assert.equal(launcher.style.left, '30px');
	pointer(window, button, 'pointerup', 40, 10);
	assert.deepEqual(released, [7], 'pointer capture released on pointerup');
	button.dispatchEvent(new window.MouseEvent('click', { bubbles: true, cancelable: true }));
	assert.equal(button.disabled, false, 'a drag does not open the reporter');
});
