const extension = () => globalThis.browser ?? globalThis.chrome;

// Firefox uses promises; Chromium's callbacks surface errors through lastError.
export function browserCall(area, method, ...args) {
  const ext = extension();
  const target = area.split('.').reduce((value, key) => value?.[key], ext);
  if (!target?.[method]) return Promise.reject(new Error('This browser does not expose the required extension API.'));
  if (globalThis.browser) return Promise.resolve(target[method](...args));
  return new Promise((resolve, reject) => {
    target[method](...args, (value) => {
      const error = ext.runtime?.lastError;
      if (error) reject(new Error(error.message));
      else resolve(value);
    });
  });
}

export const storageGet = (keys) => browserCall('storage.local', 'get', keys);
export const storageSet = (values) => browserCall('storage.local', 'set', values);
export const storageRemove = (keys) => browserCall('storage.local', 'remove', keys);
export const getSettings = async () => (await storageGet(['pandataskSettings'])).pandataskSettings || {};

function normalizeSiteUrl(value) {
  let url;
  try { url = new URL(String(value || '').trim()); }
  catch { throw new Error('Enter the full WordPress site URL, such as https://example.org.'); }
  const local = ['localhost', '127.0.0.1'].includes(url.hostname);
  if (url.protocol !== 'https:' && !(url.protocol === 'http:' && local)) {
    throw new Error('Use HTTPS for your site. HTTP is supported only for localhost development.');
  }
  if (url.username || url.password || url.search || url.hash) {
    throw new Error('Use the WordPress site URL without a login, query string or fragment.');
  }
  return url.href.replace(/\/+$/, '');
}

export function validateSettings(settings) {
  const siteUrl = normalizeSiteUrl(settings.siteUrl);
  const username = String(settings.username || '').trim();
  const appPassword = String(settings.appPassword || '').replace(/\s+/g, '');
  if (!username || username.includes(':') || !appPassword) {
    throw new Error('Enter your WordPress username and a dedicated Application Password. The username cannot contain a colon.');
  }
  return { siteUrl, username, appPassword };
}

const sitePermissionOrigins = (siteUrl) => {
  const url = new URL(normalizeSiteUrl(siteUrl));
  // Firefox match patterns cannot contain a port. Fetch still uses the exact URL.
  return [`${url.protocol}//${url.hostname}/*`];
};

// Call directly from the submit handler, before its first await (user gesture).
export const requestSitePermission = (siteUrl) => browserCall('permissions', 'request', { origins: sitePermissionOrigins(siteUrl) });

export const revokeSitePermission = (siteUrl) => browserCall('permissions', 'remove', { origins: sitePermissionOrigins(siteUrl) });

// action.openPopup arrived in Chromium 127, the manifest minimum. Firefox is not gated by that number.
export function supportsActionOpenPopup(userAgent, hasOpenPopup) {
  if (!hasOpenPopup) return false;
  const chromium = /Chrom(?:e|ium)\/(\d+)/.exec(String(userAgent || ''));
  if (chromium && Number(chromium[1]) < 127) return false;
  return true;
}

export async function apiRequest(settings, path, { method = 'GET', body, idempotencyKey, timeoutMs = 15000 } = {}) {
  const normalized = validateSettings(settings);
  if (!path.startsWith('/') || path.startsWith('//')) throw new Error('Invalid Pandatask API path.');
  const bytes = new TextEncoder().encode(`${normalized.username}:${normalized.appPassword}`);
  const token = btoa(Array.from(bytes, (byte) => String.fromCharCode(byte)).join(''));
  const controller = new AbortController();
  const timer = setTimeout(() => controller.abort(), timeoutMs);
  try {
    const response = await fetch(`${normalized.siteUrl}/wp-json/pandatask/v1${path}`, {
      method,
      credentials: 'omit',
      redirect: 'error',
      cache: 'no-store',
      signal: controller.signal,
      headers: {
        Accept: 'application/json', Authorization: `Basic ${token}`,
        ...(body ? { 'Content-Type': 'application/json' } : {}),
        ...(idempotencyKey ? { 'Idempotency-Key': idempotencyKey } : {}),
      },
      ...(body ? { body: JSON.stringify(body) } : {}),
    });
    let payload;
    try { payload = await response.json(); }
    catch { throw new Error(`The site did not return JSON (HTTP ${response.status}). Check the WordPress site URL and Pandatask activation.`); }
    if (!response.ok) {
      const message = typeof payload?.message === 'string' ? payload.message : `Pandatask returned HTTP ${response.status}.`;
      const error = new Error(response.status === 401 ? 'Sign-in failed. Check your username and Application Password.' : message);
      error.status = response.status;
      if (typeof payload?.code === 'string') error.code = payload.code;
      throw error;
    }
    if (!payload || typeof payload !== 'object' || Array.isArray(payload)) throw new Error('The site returned an unexpected Pandatask response.');
    return payload;
  } catch (error) {
    if (controller.signal.aborted) throw new Error(method === 'GET' ? 'The connection timed out. Check the site and try again.' : 'The request timed out. Your draft is kept; retry without changing it to avoid a duplicate.');
    if (error instanceof TypeError) throw new Error('Could not reach the site. Check host access, HTTPS and the exact site URL; redirects are not followed.');
    throw error;
  } finally { clearTimeout(timer); }
}

export function writableBoards(payload) {
  if (!Array.isArray(payload.boards) || payload.boards.some((board) => !board || typeof board.id !== 'string' || !board.id || typeof board.name !== 'string')) {
    throw new Error('The site did not return a writable-board list. Check that Pandatask is active and up to date.');
  }
  return payload.boards;
}
