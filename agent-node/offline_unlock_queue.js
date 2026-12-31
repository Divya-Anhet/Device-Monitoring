const fs = require('fs');
const path = require('path');
const logger = require('./logger');

/**
 * Persistent queue for verified offline unlock events.
 * Flushed before heartbeat admin_locked reconciliation so server conflict detection
 * (should_relock=true) resolves lock posture cleanly without being overwritten by stale heartbeats.
 */
class OfflineUnlockQueue {
  constructor(options = {}) {
    this.baseDir = options.baseDir || __dirname;
    this.filePath = options.filePath || path.join(this.baseDir, 'offline_unlock_queue.json');
  }

  readAll() {
    try {
      if (!fs.existsSync(this.filePath)) return [];
      const parsed = JSON.parse(fs.readFileSync(this.filePath, 'utf8'));
      return Array.isArray(parsed) ? parsed : [];
    } catch (err) {
      logger.warn('Failed to parse offline_unlock_queue.json, resetting queue', err.message);
      return [];
    }
  }

  writeAll(items) {
    try {
      fs.writeFileSync(this.filePath, JSON.stringify(items, null, 2), 'utf8');
    } catch (err) {
      logger.error('Failed to persist offline_unlock_queue.json', err.message);
    }
  }

  enqueue(unlockedAtMs = Date.now(), method = 'hmac_challenge') {
    const items = this.readAll();
    const utcIso = new Date(unlockedAtMs).toISOString().replace(/\.\d{3}Z$/, 'Z');
    items.push({
      unlocked_at: utcIso,
      method,
    });
    this.writeAll(items);
  }

  size() {
    return this.readAll().length;
  }

  isEmpty() {
    return this.size() === 0;
  }

  /**
   * Uploads queued offline unlock events in FIFO order.
   * Returns true if the queue is empty/acknowledged, false if any event still awaits retry.
   */
  async flush(apiClient, lockManager) {
    let items = this.readAll();
    if (items.length === 0) return true;

    logger.info(`Flushing ${items.length} queued offline unlock event(s) before heartbeat...`);

    while (items.length > 0) {
      const head = items[0];
      try {
        const res = await apiClient.offlineUnlockEvent(head);
        items = this.readAll();
        items.shift();
        this.writeAll(items);

        if (res && res.should_relock === true) {
          logger.info('Server returned should_relock=true for offline unlock event -> re-locking immediately');
          if (lockManager) {
            await lockManager.reconcile(true, res.lock_message);
          }
        } else {
          logger.info('Offline unlock event acknowledged by server');
        }
      } catch (err) {
        const status = err?.status;
        const isPermanentClientError = status >= 400 && status < 500 && status !== 401 && status !== 429;
        if (isPermanentClientError) {
          logger.warn(`Dropping permanently rejected offline unlock event (HTTP ${status}): ${err.message}`);
          items = this.readAll();
          items.shift();
          this.writeAll(items);
          continue;
        }
        logger.warn(`Failed to upload offline unlock event; keeping queued for retry (${err.message})`);
        return false;
      }
    }

    return this.isEmpty();
  }
}

module.exports = { OfflineUnlockQueue };
