const logger = require('./logger');

class ApiClient {
  constructor(config) {
    this.serverUrl = (config.server_url || '').replace(/\/+$/, '');
    this.apiToken = config.api_token || null;
    this.deviceUid = config.device_uid || null;
  }

  setCredentials(token, uid) {
    this.apiToken = token;
    this.deviceUid = uid;
  }

  async request(endpoint, options = {}) {
    const url = `${this.serverUrl}/api/v1/devices${endpoint}`;
    const headers = {
      'Content-Type': 'application/json',
      'Accept': 'application/json',
      ...(options.headers || {}),
    };

    if (this.apiToken) {
      headers['Authorization'] = `Bearer ${this.apiToken}`;
    }

    const { timeoutMs = 15000, signal, ...fetchOptions } = options;
    const response = await fetch(url, {
      ...fetchOptions,
      headers,
      signal: signal || AbortSignal.timeout(timeoutMs),
    });

    const data = await response.json().catch(() => null);

    if (!response.ok) {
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

  async heartbeat(payload) {
    return this.request('/heartbeat', {
      method: 'POST',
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

  async syncApplications(applications) {
    return this.request('/applications', {
      method: 'POST',
      body: JSON.stringify({ applications }),
    });
  }

  async respondScreenSession(sessionId, allow) {
    return this.request(`/screen-sessions/${sessionId}/respond`, {
      method: 'POST',
      body: JSON.stringify({ allow: Boolean(allow) }),
    });
  }

  async uploadScreenFrame(sessionId, jpegBuffer) {
    return this.request(`/screen-sessions/${sessionId}/frame`, {
      method: 'POST',
      timeoutMs: 10000,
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
}

module.exports = ApiClient;
