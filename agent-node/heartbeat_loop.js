'use strict';

const { performance } = require('node:perf_hooks');
const logger = require('./logger');

// One timer and one request. Recompute the next due time from the interval in
// the most recent response, including after a slow request.
class HeartbeatLoop {
  constructor(send, { intervalSeconds = 10, onFailure = () => {} } = {}) {
    this.send = send;
    this.onFailure = onFailure;
    this.intervalMs = intervalSeconds * 1000;
    this.timer = null;
    this.request = null;
    this.running = false;
    this.failures = 0;
  }

  setIntervalSeconds(value) {
    const seconds = Number(value);
    if (!Number.isFinite(seconds) || seconds < 1 || seconds > 3600) return;
    const intervalMs = seconds * 1000;
    if (intervalMs === this.intervalMs) return;
    this.intervalMs = intervalMs;
    logger.info('Heartbeat interval updated', { interval_seconds: seconds });
  }

  start() {
    if (this.running) return;
    this.running = true;
    if (!this.request) void this.tick();
  }

  stop() {
    this.running = false;
    clearTimeout(this.timer);
    this.timer = null;
    this.request?.abort();
  }

  async tick() {
    if (!this.running || this.request) return;
    const request = new AbortController();
    this.request = request;
    const started = performance.now();
    logger.debug('Heartbeat started');
    try {
      await this.send(request.signal);
      if (request.signal.aborted) return;
      logger.debug('Heartbeat completed', { duration_ms: Math.round(performance.now() - started) });
      if (this.failures) logger.info('Heartbeat recovered', { failed_attempts: this.failures });
      this.failures = 0;
    } catch (err) {
      if (!request.signal.aborted) {
        this.failures++;
        logger.warn('Heartbeat failed', {
          duration_ms: Math.round(performance.now() - started),
          http_status: err?.status ?? null,
          error: ['AbortError', 'TimeoutError'].includes(err?.name) ? err.name : 'request_failed',
        });
        try { this.onFailure(err); } catch { logger.warn('Heartbeat failure handler failed'); }
      }
    } finally {
      this.request = null;
      if (this.running) {
        const elapsed = performance.now() - started;
        // After a request exceeds its interval, allow prompt recovery without a tight retry loop.
        const delay = Math.max(250, this.intervalMs - elapsed);
        this.timer = setTimeout(() => {
          this.timer = null;
          void this.tick();
        }, delay);
      }
    }
  }
}

module.exports = { HeartbeatLoop };
