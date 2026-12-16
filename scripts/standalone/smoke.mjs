/**
 * Standalone lane smoke test: drives a freshly installed WordPress (with the
 * release zip installed by run.sh) in Chromium as the admin and as an
 * ordinary member created by the lane.
 *
 * Environment (all set by scripts/standalone/run.sh):
 *   PT_SA_BASE_URL        site URL on 127.0.0.1, no trailing slash
 *   PT_SA_MODE            plain (WordPress alone) or buddypress
 *   PT_SA_BP_ORDER        BuddyPress install order label for logging (buddypress mode)
 *   PT_SA_ADMIN_USER      administrator login
 *   PT_SA_ADMIN_PASSWORD  administrator password
 *   PT_SA_MEMBER_USER     ordinary member login (Editor)
 *   PT_SA_MEMBER_PASSWORD ordinary member password
 *   PT_SA_MEMBER_NAME     ordinary member display name
 *   PT_SA_MEMBER_SLUG     ordinary member nicename (BuddyPress profile URL)
 *   PT_SA_RUN_ID          unique suffix for created content
 *   PT_SA_ARTIFACT_DIR    where failure screenshots and page dumps go
 *   PT_SA_BOARD_PATH      board shortcode page path (default /standalone-board/)
 *   PT_SA_GROUP_PATH      BuddyPress group Tasks path (buddypress mode)
 *   PANDATASK_STANDALONE_SHOTS  when "1", also sign in as the administrator
 *                         and save full-page screenshots of the wp-admin
 *                         settings page into PT_SA_ARTIFACT_DIR (plain pass
 *                         only), as settings-<light|dark>-<width>.png for
 *                         widths 1440, 390 and 360. Off by default, so CI
 *                         runs are unchanged. The dark variant first sets
 *                         the administrator colour scheme to Midnight,
 *                         the darkest core scheme, because wp-admin has no
 *                         light/dark appearance switch of its own.
 *
 * This script judges the product through the user interface only. Database
 * and installer assertions live in run.sh.
 */
import assert from 'node:assert/strict';
import { mkdir, writeFile } from 'node:fs/promises';
import path from 'node:path';
import { createRequire } from 'node:module';

const require = createRequire(import.meta.url);
const { chromium } = require('playwright');

const env = process.env;
const baseUrl = (env.PT_SA_BASE_URL || '').replace(/\/$/, '');
const mode = env.PT_SA_MODE || 'plain';
const bpOrder = env.PT_SA_BP_ORDER || '';
const label = mode === 'buddypress' && bpOrder ? `buddypress:${bpOrder}` : mode;
const runId = env.PT_SA_RUN_ID || 'local';
const boardPath = env.PT_SA_BOARD_PATH || '/standalone-board/';
const groupPath = env.PT_SA_GROUP_PATH || '/groups/standalone-test-group/tasks/';
const artifactDir = env.PT_SA_ARTIFACT_DIR || '';
const shotsEnabled = env.PANDATASK_STANDALONE_SHOTS === '1';

for (const [name, value] of Object.entries({
	PT_SA_BASE_URL: baseUrl,
	PT_SA_ADMIN_USER: env.PT_SA_ADMIN_USER,
	PT_SA_ADMIN_PASSWORD: env.PT_SA_ADMIN_PASSWORD,
	PT_SA_MEMBER_USER: env.PT_SA_MEMBER_USER,
	PT_SA_MEMBER_PASSWORD: env.PT_SA_MEMBER_PASSWORD,
	PT_SA_MEMBER_NAME: env.PT_SA_MEMBER_NAME,
})) {
	assert.ok(value, `Missing required environment variable ${name}.`);
}
assert.ok(mode === 'plain' || mode === 'buddypress', `Unknown standalone mode: ${mode}`);

const taskName = `Standalone task ${runId}`;
const commentText = `Standalone comment ${runId}`;
const noteText = `Standalone note ${runId}`;
const workTitle = `Standalone work ${runId}`;
const groupTaskName = `Standalone group task ${runId}`;

let browser;
let activePage = null;
const pageErrors = [];

function step(message) {
	console.log(`[standalone smoke:${label}] ${message}`);
}

async function rememberFailureArtifacts(error) {
	if (!artifactDir || !activePage) {
		return;
	}
	try {
		await mkdir(artifactDir, { recursive: true });
		await activePage.screenshot({ path: path.join(artifactDir, 'failure.png'), fullPage: true }).catch(() => {});
		await writeFile(path.join(artifactDir, 'failure.html'), await activePage.content()).catch(() => {});
		await writeFile(
			path.join(artifactDir, 'failure.json'),
			JSON.stringify({ error: String(error?.stack || error), pageErrors, url: activePage.url() }, null, 2),
		);
	} catch {
		// Best-effort diagnostics only; the original error is reported below.
	}
}

async function newPage(context) {
	const page = await context.newPage();
	page.setDefaultTimeout(30000);
	activePage = page;
	page.on('pageerror', (error) => pageErrors.push(error.message));
	page.on('console', (message) => {
		if (message.type() === 'error') {
			pageErrors.push(`console: ${message.text()}`);
		}
	});
	return page;
}

async function login(page, user, password) {
	await page.goto(`${baseUrl}/wp-login.php`, { waitUntil: 'domcontentloaded' });
	await page.locator('#user_login').fill(user);
	await page.locator('#user_pass').fill(password);
	await page.locator('#wp-submit').click();
	await page.waitForURL(/wp-admin\//, { timeout: 30000 });
}

async function waitForBoard(page) {
	await page.getByRole('button', { name: 'New', exact: true }).waitFor({ timeout: 30000 });
}

async function clickNewMenuItem(page, label) {
	await page.getByRole('button', { name: 'New', exact: true }).click();
	const item = page.getByRole('menuitem', { name: new RegExp(label) }).first();
	await item.waitFor({ state: 'visible', timeout: 15000 });
	await item.click();
}

async function fillFirst(locators, value, description) {
	const errors = [];
	for (const locator of locators) {
		try {
			await locator.first().waitFor({ state: 'visible', timeout: 5000 });
			await locator.first().fill(value);
			return;
		} catch (error) {
			errors.push(`${description}: ${error.message.split('\n')[0]}`);
		}
	}
	assert.fail(`Could not fill ${description}. Tried: ${errors.join('; ')}`);
}

async function createTask(page, name, { assignMember = false } = {}) {
	await clickNewMenuItem(page, 'Create task');
	const dialog = page.locator('dialog', { hasText: 'Task name' }).last();
	await dialog.waitFor({ state: 'visible', timeout: 30000 });
	await fillFirst(
		[
			dialog.getByLabel('Task name', { exact: true }),
			dialog.locator('input[name="name"]'),
			dialog.getByRole('textbox').first(),
		],
		name,
		'task name',
	);
	if (assignMember) {
		await dialog.getByRole('tab', { name: 'People & files' }).click();
		const search = dialog.getByLabel('Search people to assign').first();
		await search.waitFor({ state: 'visible', timeout: 15000 });
		await search.fill(env.PT_SA_MEMBER_NAME);
		const option = page.getByRole('option', { name: new RegExp(env.PT_SA_MEMBER_NAME) }).first();
		try {
			await option.waitFor({ state: 'visible', timeout: 15000 });
		} catch {
			await page.getByText(env.PT_SA_MEMBER_NAME, { exact: false }).last().waitFor({ state: 'visible', timeout: 15000 });
			await page.getByText(env.PT_SA_MEMBER_NAME, { exact: false }).last().click();
			await dialog.getByRole('button', { name: 'Create task', exact: true }).waitFor({ state: 'visible' });
			return name;
		}
		await option.click();
	}
	await dialog.getByRole('button', { name: 'Create task', exact: true }).click();
	await dialog.waitFor({ state: 'hidden', timeout: 30000 });
}

async function openTask(page, name) {
	const row = page.locator('[data-task-id]').filter({ hasText: name }).first();
	await row.waitFor({ state: 'visible', timeout: 30000 });
	const title = row.locator('.pandat69-compact-title, .pandat69-view-task-link, button', { hasText: name }).first();
	await title.click();
	const detail = page.getByRole('dialog', { name: 'Task details', exact: true });
	await detail.waitFor({ state: 'visible', timeout: 30000 });
	return detail;
}

async function closeDialog(page) {
	const close = page.getByRole('button', { name: 'Close modal', exact: true }).first();
	try {
		await close.waitFor({ state: 'visible', timeout: 5000 });
		await close.click();
	} catch {
		await page.keyboard.press('Escape');
	}
	await page.waitForTimeout(300);
}

async function commentAndComplete(page, name) {
	const detail = await openTask(page, name);
	// Comments live in the collapsed Discussion disclosure; the shortcut at
	// the top of the dialog opens it. Fall back to the disclosure trigger.
	await detail.getByRole('button', { name: 'Discussion', exact: true }).first().click();
	try {
		await detail.getByLabel('Add a comment').waitFor({ state: 'visible', timeout: 10000 });
	} catch {
		await detail.locator('.pandat69-discussion .pandat69-ui-disclosure-trigger').first().click();
		await detail.getByLabel('Add a comment').waitFor({ state: 'visible', timeout: 15000 });
	}
	await detail.getByLabel('Add a comment').scrollIntoViewIfNeeded();
	await detail.getByLabel('Add a comment').fill(commentText);
	await detail.getByRole('button', { name: 'Post comment', exact: true }).click();
	// The posted comment renders in the comment list; the composer textarea
	// still holds the same text until the post returns, so do not match it.
	await detail.locator('.pandat69-comment-text', { hasText: commentText }).first().waitFor({ state: 'visible', timeout: 30000 });

	await detail.getByRole('button', { name: `Task actions for ${name}`, exact: true }).click();
	await page.getByRole('menuitem', { name: 'Complete', exact: true }).click();
	const completion = page.locator('dialog', { hasText: 'Record your actual time' }).last();
	await completion.waitFor({ state: 'visible', timeout: 30000 });
	await completion.getByLabel('Not tracked', { exact: true }).check();
	await completion.getByRole('button', { name: 'Complete task', exact: true }).click();
	await completion.waitFor({ state: 'hidden', timeout: 30000 });
	// The toast message span, not the visually hidden announcer copy of it.
	await page.locator('.pandat69-ui-toast-message', { hasText: name }).first().waitFor({ state: 'visible', timeout: 15000 });
	await closeDialog(page);
}

async function captureNote(page) {
	await clickNewMenuItem(page, 'Create note');
	const dialog = page.locator('dialog', { hasText: 'Capture a note' }).last();
	await dialog.waitFor({ state: 'visible', timeout: 30000 });
	await fillFirst(
		[
			dialog.getByLabel('Note content', { exact: true }),
			dialog.getByRole('textbox', { name: 'Note content' }),
			dialog.locator('[contenteditable="true"]').first(),
		],
		noteText,
		'note content',
	);
	await dialog.getByRole('button', { name: 'Create note', exact: true }).click();
	await page.getByText(/Saved to notes only you can see|Saved to the board/).first().waitFor({ state: 'visible', timeout: 30000 });
	await closeDialog(page);

	// The saved note is listed on the board's Notes tab.
	const notesTab = page.getByRole('tab', { name: 'Notes', exact: true }).first();
	try {
		await notesTab.waitFor({ state: 'visible', timeout: 10000 });
		await notesTab.click();
	} catch {
		try {
			await page.getByRole('button', { name: 'Notes', exact: true }).first().click();
		} catch {
			await page.getByText('Notes', { exact: true }).first().click();
		}
	}
	await page.getByText(noteText, { exact: false }).first().waitFor({ state: 'visible', timeout: 30000 });
}

async function logWork(page) {
	await clickNewMenuItem(page, 'Log work');
	const dialog = page.locator('dialog', { hasText: 'Work type' }).last();
	await dialog.waitFor({ state: 'visible', timeout: 30000 });
	await dialog.getByLabel('Title', { exact: true }).fill(workTitle);
	await dialog.getByRole('button', { name: 'Log work', exact: true }).click();
	await page.locator('.pandat69-ui-toast-message', { hasText: workTitle }).first().waitFor({ state: 'visible', timeout: 30000 });
	await dialog.waitFor({ state: 'hidden', timeout: 15000 }).catch(() => {});
}

async function baseFlow(page) {
	step('opening the board page');
	await page.goto(`${baseUrl}${boardPath}`, { waitUntil: 'domcontentloaded' });
	await waitForBoard(page);

	step(`creating task “${taskName}”`);
	await createTask(page, taskName);
	await page.locator('[data-task-id]').filter({ hasText: taskName }).first().waitFor({ state: 'visible', timeout: 30000 });

	step('commenting on and completing the task');
	await commentAndComplete(page, taskName);

	step('capturing a note');
	await captureNote(page);

	step('logging a work entry');
	await logWork(page);
}

async function buddyPressFlow(browser) {
	step('opening the BuddyPress group Tasks tab as the administrator');
	const adminContext = await browser.newContext();
	const adminPage = await newPage(adminContext);
	await login(adminPage, env.PT_SA_ADMIN_USER, env.PT_SA_ADMIN_PASSWORD);
	const adminGroupResponse = await adminPage.goto(`${baseUrl}${groupPath}`, { waitUntil: 'domcontentloaded' });
	const adminGroupStatus = adminGroupResponse ? adminGroupResponse.status() : 0;
	assert.equal(adminGroupStatus, 200, `Group Tasks tab as the administrator answered HTTP ${adminGroupStatus} instead of 200.`);
	step('group Tasks tab as the administrator answered HTTP 200');
	await waitForBoard(adminPage);

	step(`creating and assigning group task “${groupTaskName}”`);
	await createTask(adminPage, groupTaskName, { assignMember: true });
	await adminPage.locator('[data-task-id]').filter({ hasText: groupTaskName }).first().waitFor({ state: 'visible', timeout: 30000 });
	await adminContext.close();

	step('checking the assignment notification as the member');
	const memberSlug = env.PT_SA_MEMBER_SLUG || env.PT_SA_MEMBER_USER;
	const memberContext = await browser.newContext();
	const memberPage = await newPage(memberContext);
	await login(memberPage, env.PT_SA_MEMBER_USER, env.PT_SA_MEMBER_PASSWORD);
	await memberPage.goto(`${baseUrl}/members/${memberSlug}/notifications/`, { waitUntil: 'domcontentloaded' });
	const notification = memberPage.locator('.notification-description').filter({ hasText: /assigned you to task/ }).first();
	await notification.waitFor({ state: 'visible', timeout: 30000 });
	await notification.getByText(groupTaskName, { exact: false }).waitFor({ state: 'visible', timeout: 30000 });

	step('opening the group Tasks tab as the member');
	const memberGroupResponse = await memberPage.goto(`${baseUrl}${groupPath}`, { waitUntil: 'domcontentloaded' });
	const memberGroupStatus = memberGroupResponse ? memberGroupResponse.status() : 0;
	assert.equal(memberGroupStatus, 200, `Group Tasks tab as the member answered HTTP ${memberGroupStatus} instead of 200.`);
	step('group Tasks tab as the member answered HTTP 200');
	await waitForBoard(memberPage);
	await memberPage.locator('[data-task-id]').filter({ hasText: groupTaskName }).first().waitFor({ state: 'visible', timeout: 30000 });
	await memberContext.close();
}

async function captureSettingsShots(browser) {
	if (!shotsEnabled || mode !== 'plain') {
		return;
	}
	if (!artifactDir) {
		step('settings screenshots requested but PT_SA_ARTIFACT_DIR is not set; skipping');
		return;
	}
	step('capturing wp-admin settings page screenshots as the administrator');
	await mkdir(artifactDir, { recursive: true });
	const settingsUrl = `${baseUrl}/wp-admin/admin.php?page=pandatask-settings`;
	const widths = [1440, 390, 360];

	async function captureVariant(scheme, colorScheme) {
		for (const width of widths) {
			const context = await browser.newContext({
				viewport: { width, height: 900 },
				colorScheme,
			});
			const page = await newPage(context);
			await login(page, env.PT_SA_ADMIN_USER, env.PT_SA_ADMIN_PASSWORD);
			await page.goto(settingsUrl, { waitUntil: 'domcontentloaded' });
			await page.getByRole('heading', { name: 'Pandatask settings' }).waitFor({ state: 'visible', timeout: 30000 });
			await page.waitForTimeout(500);
			const file = path.join(artifactDir, `settings-${scheme}-${width}.png`);
			await page.screenshot({ path: file, fullPage: true });
			step(`settings screenshot saved: ${file}`);
			await context.close();
		}
	}

	// Light first, with the default admin colour scheme. The dark variant
	// then switches the administrator to the Midnight colour scheme.
	await captureVariant('light', 'light');

	const setupContext = await browser.newContext({ viewport: { width: 1440, height: 900 }, colorScheme: 'dark' });
	const setupPage = await newPage(setupContext);
	await login(setupPage, env.PT_SA_ADMIN_USER, env.PT_SA_ADMIN_PASSWORD);
	await setupPage.goto(`${baseUrl}/wp-admin/profile.php`, { waitUntil: 'domcontentloaded' });
	const midnight = setupPage.locator('input[name="admin_color"][value="midnight"]');
	try {
		await midnight.check({ timeout: 10000 });
	} catch {
		await setupPage.locator('label[for="admin_color_midnight"]').click();
	}
	await setupPage.locator('#submit').click();
	await setupPage.getByRole('heading', { name: 'Profile' }).waitFor({ state: 'visible', timeout: 30000 });
	await setupContext.close();

	await captureVariant('dark', 'dark');
}

async function signedOutFlow(browser) {
	step('visiting the board signed out');
	const context = await browser.newContext();
	const page = await newPage(context);
	const rejected = [];
	page.on('response', (response) => {
		if (response.status() === 401 || response.status() === 403) {
			rejected.push(`${response.status()} ${response.url()}`);
		}
	});
	await page.goto(`${baseUrl}${boardPath}`, { waitUntil: 'networkidle', timeout: 60000 }).catch(async () => {
		await page.waitForTimeout(5000);
	});
	await page.getByText('Sign in to view this board.').waitFor({ state: 'visible', timeout: 30000 });
	assert.equal(await page.getByRole('button', { name: 'New', exact: true }).count(), 0, 'Signed-out visit shows the board New button.');
	assert.equal(await page.getByRole('button', { name: 'Board settings', exact: true }).count(), 0, 'Signed-out visit shows the board settings button.');
	assert.deepEqual(rejected, [], 'Signed-out visit caused 401 or 403 requests.');

	if (mode === 'buddypress') {
		step('visiting the group Tasks tab signed out');
		rejected.length = 0;
		const navigationResponses = [];
		const onResponse = (response) => {
			if (response.request().isNavigationRequest()) {
				navigationResponses.push({
					status: response.status(),
					url: response.url(),
					location: response.headers().location || '',
				});
			}
		};
		page.on('response', onResponse);
		try {
			await page.goto(`${baseUrl}${groupPath}`, { waitUntil: 'domcontentloaded', timeout: 60000 }).catch(() => {});
		} finally {
			page.off('response', onResponse);
		}
		await page.waitForTimeout(3000);
		assert.deepEqual(rejected, [], 'Signed-out group visit caused 401 or 403 requests.');
		const finalUrl = page.url();
		assert.match(finalUrl, /\/wp-login\.php/, `Signed-out group Tasks visit did not redirect to the login page (ended at ${finalUrl}).`);
		assert.match(finalUrl, /action=bpnoaccess/, `Signed-out group Tasks redirect did not carry the BuddyPress no-access action (ended at ${finalUrl}).`);
		const redirect = navigationResponses.find((response) => response.status >= 300 && response.status < 400);
		assert.ok(redirect, `Signed-out group Tasks visit did not answer with a redirect (navigation: ${JSON.stringify(navigationResponses)}).`);
		const redirectTarget = redirect.location || redirect.url;
		assert.match(redirectTarget, /\/wp-login\.php/, `Signed-out group Tasks redirect went to ${redirectTarget} instead of the login page.`);
		assert.match(redirectTarget, /action=bpnoaccess/, `Signed-out group Tasks redirect did not carry action=bpnoaccess (went to ${redirectTarget}).`);
	}
	await context.close();
}

try {
	browser = await chromium.launch({ headless: true, args: ['--disable-gpu', '--disable-dev-shm-usage'] });

	step('signing in as the ordinary member and running the base flow');
	const memberContext = await browser.newContext();
	const memberPage = await newPage(memberContext);
	await login(memberPage, env.PT_SA_MEMBER_USER, env.PT_SA_MEMBER_PASSWORD);
	await baseFlow(memberPage);
	await memberContext.close();

	if (mode === 'buddypress') {
		await buddyPressFlow(browser);
	}

	await signedOutFlow(browser);

	await captureSettingsShots(browser);

	if (pageErrors.length) {
		console.log(`[standalone smoke:${label}] browser errors observed (reported, not a failure):\n${pageErrors.join('\n')}`);
	}
	console.log(`[standalone smoke:${label}] PASS`);
} catch (error) {
	await rememberFailureArtifacts(error);
	console.error(`[standalone smoke:${label}] FAIL: ${error?.stack || error}`);
	if (artifactDir) {
		console.error(`[standalone smoke:${label}] failure artifacts: ${artifactDir}`);
	}
	process.exitCode = 1;
} finally {
	await browser?.close().catch(() => {});
}
