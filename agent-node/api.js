const logger = require('./logger');
const { isAllowedServerUrl } = require('./server_config');

class ApiClient {
  constructor(config) {
    this.serverUrl = (config.server_url || '').trim().replace(/\/+$/, '');
    this.apiToken = config.api_token || null;
    this.deviceUid = config.device_uid || null;
    this.onUnauthorized = typeof config.onUnauthorized === 'function' ? config.onUnauthorized : null;
  }

  setServerUrl(url) {
    const normalized = String(url || '').trim().replace(/\/+$/, '');
    if (!isAllowedServerUrl(normalized)) {
      throw new Error(`Refusing non-HTTPS server URL: ${normalized}`);
    }
    this.serverUrl = normalized;
  }

  setOnUnauthorized(handler) {
    this.onUnauthorized = typeof handler === 'function' ? handler : null;
  }

  setCredentials(token, uid) {
    this.apiToken = token;
    this.deviceUid = uid;
  }

  async request(endpoint, options = {}) {
    if (!isAllowedServerUrl(this.serverUrl)) {
      throw new Error(`Refusing non-HTTPS server URL: ${this.serverUrl}`);
    }
    const url = endpoint.startsWith('/api/')
      ? `${this.serverUrl}${endpoint}`
      : `${this.serverUrl}/api/v1/devices${endpoint}`;
    const headers = {
      'Content-Type': 'application/json',
      'Accept': 'application/json',
      ...(options.headers || {}),
    };

    const sentToken = this.apiToken;
    if (sentToken) {
      headers['Authorization'] = `Bearer ${sentToken}`;
    }

    const { timeoutMs = 15000, signal, ...fetchOptions } = options;
    const controller = new AbortController();
    const cancel = () => controller.abort(signal.reason);
    if (signal?.aborted) cancel();
    else signal?.addEventListener('abort', cancel, { once: true });
    const timeout = setTimeout(() => {
      controller.abort(new DOMException('Request deadline exceeded', 'TimeoutError'));
    }, timeoutMs);
    let response;
    let data;
    try {
      response = await fetch(url, { ...fetchOptions, headers, signal: controller.signal });
      try {
        data = response.status === 204 ? null : await response.json();
      } catch (err) {
        if (signal?.aborted || response.ok) throw controller.signal.reason || err;
        data = null;
      }
    } finally {
      clearTimeout(timeout);
      signal?.removeEventListener('abort', cancel);
    }

    if (!response.ok) {
      if (response.status === 401 && sentToken && sentToken === this.apiToken && this.onUnauthorized) {
        Promise.resolve(this.onUnauthorized(endpoint)).catch(() => {});
      }
      const err = new Error(data?.message || `HTTP ${response.status} ${response.statusText}`);
      err.status = response.status;
      err.data = data;
      throw err;
    }

    if (data && typeof data === 'object' && !Array.isArray(data)) {
      return { ...data, httpStatus: response.status };
    }
    return data;
  }

  async enroll(payload) {
    return this.request('/enroll', {
      method: 'POST',
      body: JSON.stringify(payload),
    });
  }

  async heartbeat(payload, signal) {
    return this.request('/heartbeat', {
      method: 'POST',
      timeoutMs: 8000,
      signal,
      body: JSON.stringify(payload),
    });
  }

  async activities(activitiesBatch) {
    return this.request('/activities', {
      method: 'POST',
      body: JSON.stringify({ activities: activitiesBatch }),
    });
  }

  async commandResult(commandId, status, message) {
    return this.request(`/commands/${commandId}/result`, {
      method: 'POST',
      body: JSON.stringify({ status, message }),
    });
  }

  async offlineUnlockEvent(payload) {
    return this.request('/offline-unlock-event', {
      method: 'POST',
      body: JSON.stringify(payload),
    });
  }

  /**
   * Lightweight reachability probe using authenticated GET /api/v1/devices/status.
   * Used to enforce that offline unlock codes cannot override an admin lock when online.
   */
  async checkServerReachable(timeoutMs = 3000) {
    if (!this.serverUrl || !this.apiToken) return false;
    try {
      const response = await fetch(`${this.serverUrl}/api/v1/devices/status`, {
        method: 'GET',
        headers: {
          'Accept': 'application/json',
          'Authorization': `Bearer ${this.apiToken}`,
        },
        signal: AbortSignal.timeout(timeoutMs),
      });
      return response.status >= 200 && response.status < 500;
    } catch {
      return false;
    }
  }

  async syncApplications(applications) {
    return this.request('/applications', {
      method: 'POST',
      body: JSON.stringify({ applications }),
    });
  }

  async respondScreenSession(sessionId, allow, consentMode = 'interactive', signal) {
    return this.request(`/screen-sessions/${sessionId}/respond`, {
      method: 'POST',
      signal,
      body: JSON.stringify({ allow: Boolean(allow), consent_mode: consentMode }),
    });
  }

  async respondRemoteSession(sessionId, decision, reason = null) {
    const body = { decision };
    if (reason) body.reason = reason;
    return this.request(`/api/agent/remote-session/${sessionId}/respond`, {
      method: 'POST',
      body: JSON.stringify(body),
    });
  }

  async sendRemoteSessionCredentials(sessionId, rustdeskId, rustdeskPassword = null) {
    const body = { rustdesk_id: rustdeskId };
    if (rustdeskPassword) body.rustdesk_password = rustdeskPassword;
    return this.request(`/api/agent/remote-session/${sessionId}/credentials`, {
      method: 'POST',
      body: JSON.stringify(body),
    });
  }

  async uploadScreenFrame(sessionId, jpegBuffer, signal) {
    return this.request(`/screen-sessions/${sessionId}/frame`, {
      method: 'POST',
      timeoutMs: 8000,
      signal,
      headers: {
        'Content-Type': 'image/jpeg',
      },
      body: jpegBuffer,
    });
  }

  async endScreenSession(sessionId, reason = 'employee_stopped') {
    return this.request(`/screen-sessions/${sessionId}/end`, {
      method: 'POST',
      body: JSON.stringify({ reason }),
    });
  }

  async reportPolicyStatus(policyProfileId, version, status, settingResults = {}) {
    return this.request('/policy-status', {
      method: 'POST',
      body: JSON.stringify({
        policy_profile_id: policyProfileId,
        version,
        status,
        setting_results: settingResults,
      }),
    });
  }
}

module.exports = ApiClient;
