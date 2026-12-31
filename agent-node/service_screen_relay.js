'use strict';

const logger = require('./logger');

const SCREEN_LEASE_MS = 15000;
const MAX_JPEG_BYTES = 1500000;

// Each server session is bound to the Windows helper that saw the prompt.
// Only that helper may respond, send frames or stop the bound session.
class ServiceScreenRelay {
  constructor(api, send, { leaseMs = SCREEN_LEASE_MS } = {}) {
    this.api = api;
    this.send = send;
    this.leaseMs = leaseMs;
    this.current = null;
    this.closedSessionId = null;
  }

  matches(message) {
    const current = this.current;
    return current && current.helperId === message.session_id &&
      current.id === message.screen_session_id ? current : null;
  }

  update(session, helperId) {
    const id = session?.id;
    if (this.current && (this.current.id !== id || this.current.helperId !== helperId)) {
      this.close(this.current.id === id ? 'helper_unavailable' : null);
    }
    if (!Number.isSafeInteger(id) || !helperId || this.closedSessionId === id) return;
    if (session.seconds_remaining === 0 || session.approval_seconds_remaining === 0) {
      this.close();
      return;
    }
    if (!this.current) {
      if (session.status !== 'requested') {
        this.reportEnd(id, 'helper_unavailable');
        this.closedSessionId = id;
        return;
      }
      this.current = {
        id, helperId, decision: null, status: 'requested',
        approvalScope: session.approval_scope ?? null,
        cancel: new AbortController(),
      };
    }
    const current = this.current;
    if (current.approvalScope !== (session.approval_scope ?? null)) {
      this.close('approval_scope_changed');
      return;
    }
    if (session.status === 'active' && current.decision !== 'allow') {
      this.close('helper_unavailable');
      return;
    }
    current.status = session.status;
    clearTimeout(current.lease);
    current.lease = setTimeout(() => this.close('screen_authorization_lost'), this.leaseMs);
    current.lease.unref();
    this.send({
      type: 'screen_request',
      session_id: helperId,
      screen_session_id: id,
      status: session.status,
      requested_by_name: session.requested_by_name,
      requires_consent: true,
      consent_timeout: session.approval_seconds_remaining ?? session.consent_timeout,
      frame_interval: session.frame_interval,
      max_duration: session.seconds_remaining ?? session.max_duration,
      lease_ms: this.leaseMs,
    });
  }

  async consent(message) {
    const current = this.matches(message);
    if (!current || current.status !== 'requested' || current.responseInFlight) return;
    if (message.consent_mode && message.consent_mode !== 'interactive') return;
    if (current.decision && current.decision !== message.decision) return;
    current.decision = message.decision;
    current.responseInFlight = true;
    try {
      await this.api.respondScreenSession(current.id, message.decision === 'allow', 'interactive', current.cancel.signal);
    } catch (err) {
      if (!current.cancel.signal.aborted) logger.warn('Screen consent relay failed', { http_status: err.status ?? null });
    } finally {
      current.responseInFlight = false;
    }
  }

  async frame(message) {
    const current = this.matches(message);
    const reply = (result) => this.send({
      type: 'screen_frame_result',
      session_id: message.session_id,
      screen_session_id: message.screen_session_id,
      frame_id: message.frame_id,
      ...result,
    });
    if (!current || current.status !== 'active' || current.decision !== 'allow') {
      reply({ http_status: 410, continue: false });
      return;
    }
    if (current.uploading) {
      reply({ http_status: 429, continue: true });
      return;
    }
    const bytes = Buffer.from(message.frame_base64, 'base64');
    if (bytes.length > MAX_JPEG_BYTES || bytes.length < 4 || bytes[0] !== 255 || bytes[1] !== 216 || bytes[2] !== 255) {
      reply({ http_status: 422, continue: true });
      return;
    }
    current.uploading = true;
    try {
      const result = await this.api.uploadScreenFrame(current.id, bytes, current.cancel.signal);
      if (current.cancel.signal.aborted) return;
      reply({ http_status: result?.httpStatus ?? 200, continue: result?.continue, frame_count: result?.frame_count });
      if (result?.continue === false) this.close();
    } catch (err) {
      if (current.cancel.signal.aborted) return;
      logger.warn('Screen frame relay failed', { session_id: current.id, http_status: err.status ?? null });
      reply({ http_status: err.status, continue: err.data?.continue });
      if ([403, 404, 410].includes(err.status) || err.data?.continue === false) this.close();
    } finally {
      current.uploading = false;
    }
  }

  helperStopped(message) {
    if (this.matches(message)) this.close(message.reason || 'employee_stopped');
  }

  helperLost(helperId) {
    if (this.current?.helperId === helperId) this.close('helper_unavailable');
  }

  reportEnd(id, reason) {
    this.api.endScreenSession(id, reason)
      .catch(err => logger.warn('Screen session end report failed', { session_id: id, http_status: err.status ?? null }));
  }

  close(reason = null) {
    const current = this.current;
    if (!current) return;
    this.current = null;
    this.closedSessionId = current.id;
    clearTimeout(current.lease);
    current.cancel.abort();
    this.send({ type: 'screen_stop', session_id: current.helperId, screen_session_id: current.id });
    if (reason) this.reportEnd(current.id, reason);
  }

  diagnostics() {
    return {
      relayed_session_id: this.current?.id ?? null,
      helper_session_id: this.current?.helperId ?? null,
      relay_status: this.current?.status ?? null,
    };
  }
}

module.exports = { MAX_JPEG_BYTES, SCREEN_LEASE_MS, ServiceScreenRelay };
