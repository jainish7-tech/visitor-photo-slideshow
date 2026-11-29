// The only module that talks HTTP. Pages never call fetch directly.

export class ApiError extends Error {
  constructor({ status, code, message, fields, retryAfter }) {
    super(message);
    Object.assign(this, { status, code, fields, retryAfter });
  }
}

async function request(url, { method = 'GET', json, form, signal } = {}) {
  const headers = { 'X-Requested-With': 'fetch' }; // CSRF guard checked by the server
  let body;
  if (json !== undefined) {
    headers['Content-Type'] = 'application/json';
    body = JSON.stringify(json);
  } else if (form) {
    body = form;
  }

  let res;
  try {
    res = await fetch(url, { method, headers, body, signal, credentials: 'same-origin', cache: 'no-store' });
  } catch (err) {
    if (err.name === 'AbortError') throw err;
    throw new ApiError({ status: 0, code: 'NETWORK', message: "Can't reach the server." });
  }

  if (res.status === 204) return null;
  let data = null;
  try { data = await res.json(); } catch { /* non-JSON error page */ }

  if (!res.ok) {
    throw new ApiError({
      status: res.status,
      code: data?.code ?? 'ERROR',
      message: data?.message ?? 'Something went wrong.',
      fields: data?.fields,
      retryAfter: Number(res.headers.get('Retry-After')) || undefined,
    });
  }
  return data;
}

/* Kiosk */
export function uploadPhotos({ name, last4, consent, files }) {
  const form = new FormData();
  form.append('name', name);
  if (last4) form.append('last4', last4);
  form.append('consent', consent ? 'true' : 'false');
  files.forEach((file) => form.append('files[]', file));
  return request('api/upload.php', { method: 'POST', form });
}
export const findMyPhotos = ({ name, last4 }) =>
  request('api/my-photos.php', { method: 'POST', json: { name, last4 } });
export const deleteMyPhotos = ({ name, last4, photoIds }) =>
  request('api/my-photos.php', { method: 'DELETE', json: { name, last4, photoIds } });

/* Display */
export const getFeed = (signal) => request('api/feed.php', { signal });
export const advanceFeed = (jobId) => request('api/advance.php', { method: 'POST', json: { jobId } });

/* Admin */
export const adminLogin = (pin) => request('api/admin-login.php', { method: 'POST', json: { pin } });
export const adminLogout = () => request('api/admin-logout.php', { method: 'POST', json: {} });
export const adminListPhotos = () => request('api/admin-photos.php');
export const adminDeletePhoto = (id) =>
  request(`api/admin-photos.php?id=${encodeURIComponent(id)}`, { method: 'DELETE' });

/** One friendly sentence for any error (see error mapping in the design doc). */
export function describeError(err) {
  if (!err) return '';
  if (err.status === 0) return "Can't reach the server. Check the connection and try again.";
  if (err.status === 429) return 'Too many attempts. Please wait a few minutes and try again.';
  if (err.status >= 500) return 'The server had a problem. Please try again.';
  return err.message || 'Something went wrong.';
}
