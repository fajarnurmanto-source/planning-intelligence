/* Same-origin Laravel transport for the three existing legacy workspace consumers. */
(() => {
  'use strict';
  window.PILegacyWorkspaceFetch = async (input, init = {}) => {
    const url = new URL(input, location.href);
    const method = (init.method || 'GET').toUpperCase();
    const mutation = (method === 'POST' && /^\/api\/(?:projects|documents(?:\/[0-9a-f-]+\/versions)?|regulations|audits|document-versions\/[0-9a-f-]+\/parse)$/i.test(url.pathname))
      || (method === 'PUT' && /^\/api\/settings\/[^/]+$/.test(url.pathname));
    if (url.origin !== location.origin || !mutation) return fetch(input, init);
    const session = await fetch('/api/auth/session', {credentials:'same-origin', cache:'no-store', headers:{Accept:'application/json'}, signal:init.signal});
    if (!session.ok) throw new Error('Sesi Laravel tidak tersedia');
    const {csrf} = await session.json();
    if (typeof csrf !== 'string' || !csrf.trim()) throw new Error('Token CSRF Laravel tidak tersedia');
    const headers = new Headers(init.headers);
    headers.set('X-CSRF-TOKEN', csrf);
    return fetch(input, {...init, headers, credentials:'same-origin'});
  };
})();
