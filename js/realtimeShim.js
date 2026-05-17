/**
 * realtimeShim.js
 *
 * Drop-in replacement for js/websocket.js when the backend is the PHP/IIS
 * port. The Node.js build pushes live updates over a WebSocket; under IIS
 * we expose the same global surface (sendWebSocketMessage, connectWebSocket,
 * isWebSocketConnected, websocketStatusChange event) but back it with:
 *
 *   - REST writes (POST/PUT/DELETE) against /api/projects and /api/steps
 *   - A polling/long-poll loop against /api/events?since=<lastId>
 *
 * Existing managers (projectManager, todoManager, authManager) keep working
 * because the shim re-dispatches the same payloads via handleWebSocketMessage.
 */
(function (window) {
    'use strict';

    const API_BASE = '/api';
    const POLL_INTERVAL_MS_DEFAULT = 4000;
    const POLL_BACKOFF_MAX_MS = 60_000;
    const LONG_POLL_WAIT_S = 15;

    let isConnected = false;
    let csrfToken = null;
    let lastEventId = 0;
    let pollInFlight = false;
    let pollTimer = null;
    let pollBackoff = 0;
    let pollIntervalMs = POLL_INTERVAL_MS_DEFAULT;
    let useLongPoll = true;

    function dispatchStatus(connected) {
        isConnected = connected;
        updateConnectionStatus(connected ? 'connected' : 'disconnected');
        window.dispatchEvent(new CustomEvent('websocketStatusChange', {
            detail: { isConnected: connected },
        }));
    }

    function updateConnectionStatus(state) {
        const indicator = document.getElementById('connection-indicator');
        const text = document.getElementById('connection-text');
        if (indicator) {
            indicator.classList.remove('connected', 'disconnected', 'connecting');
            indicator.classList.add(state);
        }
        if (text) {
            text.textContent = state.charAt(0).toUpperCase() + state.slice(1);
        }
    }

    async function fetchAuthStatus() {
        try {
            const res = await fetch(`${API_BASE}/auth-status`, { credentials: 'include' });
            if (!res.ok) throw new Error(`auth-status ${res.status}`);
            const data = await res.json();
            if (data && data.csrfToken) {
                csrfToken = data.csrfToken;
            }
            if (typeof AuthManager !== 'undefined' && typeof AuthManager.updateAuthInfo === 'function') {
                AuthManager.updateAuthInfo({
                    authenticated: !!data.authenticated,
                    requiresAuth: !!data.requiresAuth,
                    username: data.username,
                    role: data.role,
                });
            }
            return data;
        } catch (err) {
            console.warn('auth-status failed', err);
            return null;
        }
    }

    async function fetchDashboardConfig() {
        try {
            const res = await fetch(`${API_BASE}/dashboard-config`, { credentials: 'include' });
            if (!res.ok) return;
            const cfg = await res.json();
            if (cfg && cfg.realtime && typeof cfg.realtime.pollIntervalMs === 'number') {
                pollIntervalMs = Math.max(1000, cfg.realtime.pollIntervalMs);
            }
            if (typeof ConfigManager !== 'undefined' && typeof ConfigManager.applyServerConfig === 'function') {
                ConfigManager.applyServerConfig(cfg);
            }
        } catch (err) {
            console.warn('dashboard-config failed', err);
        }
    }

    function dispatchEvent(entry) {
        if (!entry || !entry.type) return;
        if (typeof window.handleWebSocketMessage === 'function') {
            window.handleWebSocketMessage({ type: entry.type, data: entry.data, timestamp: entry.ts });
        }
    }

    async function pollOnce() {
        if (pollInFlight) return;
        pollInFlight = true;
        try {
            const url = `${API_BASE}/events?since=${lastEventId}${useLongPoll ? `&wait=${LONG_POLL_WAIT_S}` : ''}`;
            const res = await fetch(url, { credentials: 'include' });
            if (res.status === 401) {
                dispatchStatus(false);
                return;
            }
            if (!res.ok) throw new Error(`events ${res.status}`);
            const data = await res.json();
            if (Array.isArray(data.events)) {
                for (const ev of data.events) {
                    dispatchEvent(ev);
                }
            }
            if (typeof data.lastId === 'number' && data.lastId > lastEventId) {
                lastEventId = data.lastId;
            }
            pollBackoff = 0;
            if (!isConnected) {
                dispatchStatus(true);
            }
        } catch (err) {
            console.warn('event poll failed', err);
            pollBackoff = Math.min(pollBackoff ? pollBackoff * 2 : 2000, POLL_BACKOFF_MAX_MS);
            if (isConnected) {
                dispatchStatus(false);
            }
        } finally {
            pollInFlight = false;
            schedulePoll();
        }
    }

    function schedulePoll() {
        clearTimeout(pollTimer);
        const delay = pollBackoff > 0 ? pollBackoff : (useLongPoll ? 100 : pollIntervalMs);
        pollTimer = setTimeout(pollOnce, delay);
    }

    async function bootstrap() {
        updateConnectionStatus('connecting');
        await fetchDashboardConfig();
        const auth = await fetchAuthStatus();
        // Seed lastEventId from the projects endpoint so we don't replay the
        // entire history when the user first opens the page.
        try {
            const res = await fetch(`${API_BASE}/projects`, { credentials: 'include' });
            if (res.ok) {
                const body = await res.json();
                if (typeof body.lastEventId === 'number') {
                    lastEventId = body.lastEventId;
                }
            }
        } catch (err) {
            console.warn('initial projects fetch failed', err);
        }
        dispatchStatus(true);
        schedulePoll();
        return auth;
    }

    function ensureCsrf() {
        if (csrfToken) return Promise.resolve(csrfToken);
        return fetchAuthStatus().then(() => csrfToken);
    }

    async function restCall(type, data) {
        const token = await ensureCsrf();
        const headers = {
            'Content-Type': 'application/json',
            'Accept': 'application/json',
        };
        if (token) headers['X-CSRF-Token'] = token;

        let url;
        let method;
        let body;

        switch (type) {
            case 'add_project':
                url = `${API_BASE}/projects`;
                method = 'POST';
                body = data;
                break;
            case 'update_project':
                url = `${API_BASE}/projects/${encodeURIComponent(data.id)}`;
                method = 'PUT';
                body = data;
                break;
            case 'delete_project':
                url = `${API_BASE}/projects/${encodeURIComponent(data.id)}`;
                method = 'DELETE';
                body = null;
                break;
            case 'add_step':
            case 'update_step':
                url = `${API_BASE}/steps`;
                method = type === 'add_step' ? 'POST' : 'PUT';
                body = data;
                break;
            case 'delete_step':
                url = `${API_BASE}/steps/${encodeURIComponent(data.id)}?projectId=${encodeURIComponent(data.projectId)}`;
                method = 'DELETE';
                body = null;
                break;
            case 'authenticate':
            case 'request_sync':
            case 'ping':
                // No-ops in the REST world. Auth and sync are handled by
                // fetchAuthStatus()/pollOnce(); ping is replaced by long-polling.
                return { ok: true, noop: true };
            default:
                console.warn('Unsupported realtime message type:', type);
                return { ok: false, error: 'unsupported_type' };
        }

        const res = await fetch(url, {
            method,
            credentials: 'include',
            headers,
            body: body ? JSON.stringify(body) : undefined,
        });

        if (res.status === 401) {
            if (typeof OfflineManager !== 'undefined' && typeof OfflineManager.showNotification === 'function') {
                OfflineManager.showNotification('Bitte erneut anmelden.', 'error');
            }
            setTimeout(() => { window.location.href = `${API_BASE}/login?returnTo=${encodeURIComponent(window.location.pathname)}`; }, 1500);
            return { ok: false, error: 'unauthenticated' };
        }
        if (res.status === 403) {
            const payload = await res.json().catch(() => ({}));
            if (payload && payload.code === 'CSRF_FAILED') {
                csrfToken = null;
                await ensureCsrf();
            }
            if (typeof OfflineManager !== 'undefined' && typeof OfflineManager.showNotification === 'function') {
                OfflineManager.showNotification('Zugriff verweigert.', 'error');
            }
            return { ok: false, error: 'forbidden', payload };
        }
        if (!res.ok) {
            const payload = await res.json().catch(() => ({}));
            console.error('REST call failed', type, res.status, payload);
            return { ok: false, error: payload.error || 'request_failed', payload };
        }

        // Trigger an immediate poll so the originator sees its own change reflected
        // without waiting for the next interval.
        pollBackoff = 0;
        schedulePoll();
        return { ok: true };
    }

    // ----- Public surface (kept compatible with js/websocket.js) -----

    window.connectWebSocket = function connectWebSocket() {
        bootstrap();
    };

    window.isWebSocketConnected = function isWebSocketConnected() {
        return isConnected;
    };

    window.sendWebSocketMessage = function sendWebSocketMessage(type, data) {
        if (typeof OfflineManager !== 'undefined' &&
            typeof OfflineManager.isOffline === 'function' &&
            OfflineManager.isOffline() &&
            typeof OfflineManager.addOfflineChange === 'function') {
            return OfflineManager.addOfflineChange(type, data);
        }
        restCall(type, data).then((result) => {
            if (!result || result.ok) return;
            if (typeof OfflineManager !== 'undefined' &&
                typeof OfflineManager.addOfflineChange === 'function' &&
                result.error !== 'forbidden' &&
                result.error !== 'unauthenticated') {
                OfflineManager.addOfflineChange(type, data);
            }
        });
        return true;
    };

    // Some callers (websocket.js used) expose handleWebSocketMessage on
    // window. Re-export so projectManager.js and friends can find it.
    if (typeof window.handleWebSocketMessage !== 'function') {
        window.handleWebSocketMessage = function handleWebSocketMessage(message) {
            if (!message || !message.type) return;
            switch (message.type) {
                case 'add_project':
                case 'update_project':
                    if (typeof ProjectManager !== 'undefined') {
                        if (message.type === 'add_project' && typeof ProjectManager.addProject === 'function') {
                            ProjectManager.addProject(message.data);
                        } else if (typeof ProjectManager.updateProject === 'function') {
                            ProjectManager.updateProject(message.data);
                        }
                    }
                    break;
                case 'delete_project':
                    if (typeof ProjectManager !== 'undefined' && typeof ProjectManager.deleteProject === 'function') {
                        ProjectManager.deleteProject(message.data.id);
                    }
                    break;
                case 'add_step':
                case 'update_step':
                    if (typeof ProjectManager !== 'undefined' && typeof ProjectManager.applyStep === 'function') {
                        ProjectManager.applyStep(message.data);
                    } else if (typeof TodoManager !== 'undefined' && typeof TodoManager.applyStep === 'function') {
                        TodoManager.applyStep(message.data);
                    }
                    break;
                case 'delete_step':
                    if (typeof ProjectManager !== 'undefined' && typeof ProjectManager.removeStep === 'function') {
                        ProjectManager.removeStep(message.data.projectId, message.data.id);
                    }
                    break;
                default:
                    // Silently ignore unknown event types.
                    break;
            }
        };
    }

    // Stop polling when the page becomes hidden for a long time to be
    // gentle on the IIS worker process; resume immediately when visible.
    document.addEventListener('visibilitychange', () => {
        if (document.hidden) {
            clearTimeout(pollTimer);
        } else {
            schedulePoll();
        }
    });
})(window);
