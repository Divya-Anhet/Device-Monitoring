const fs = require('fs');
const path = require('path');
const logger = require('./logger');
const { formatDateTime } = require('./date_helper');
const { normalizeActivity } = require('./activity_helper');

// Fresh service installs opt into protected activity storage. Existing
// installations continue reading the queue beside the application.
const serviceDataDir = process.argv.includes('--service') && process.env.DEVICE_MONITORING_DATA_DIR;
const queueDir = serviceDataDir && fs.existsSync(path.join(serviceDataDir, 'state-layout-v1'))
  ? serviceDataDir
  : __dirname;
const DEFAULT_QUEUE_FILE = path.join(queueDir, 'offline_queue.json');
const DEFAULT_REJECTED_FILE = path.join(queueDir, 'rejected_activities.json');

class ActivityQueue {
  constructor(options = {}) {
    this.queueFile = options.queueFile || DEFAULT_QUEUE_FILE;
    this.rejectedFile = options.rejectedFile || DEFAULT_REJECTED_FILE;
    this.items = [];
    this.load();
  }

  normalizeActivity(item) {
    return normalizeActivity(item);
  }

  load() {
    try {
      if (fs.existsSync(this.queueFile)) {
        const raw = fs.readFileSync(this.queueFile, 'utf8');
        const parsed = JSON.parse(raw);
        if (Array.isArray(parsed)) {
          // Normalize dates and truncate string fields for any stuck activities
          this.items = parsed.map((item) => this.normalizeActivity(item));
          this.save();
        } else {
          this.items = [];
        }
      }
    } catch (err) {
      logger.warn('Failed to parse offline_queue.json, resetting queue', err.message);
      this.items = [];
    }
  }

  save() {
    try {
      fs.writeFileSync(this.queueFile, JSON.stringify(this.items, null, 2), 'utf8');
    } catch (err) {
      logger.error('Failed to persist offline queue', err.message);
    }
  }

  loadRejected() {
    try {
      if (fs.existsSync(this.rejectedFile)) {
        const raw = fs.readFileSync(this.rejectedFile, 'utf8');
        const parsed = JSON.parse(raw);
        return Array.isArray(parsed) ? parsed : [];
      }
    } catch (err) {
      logger.warn('Failed to parse rejected_activities.json, starting fresh', err.message);
    }
    return [];
  }

  appendRejected(entries) {
    if (!entries || entries.length === 0) return;
    try {
      const existing = this.loadRejected();
      const timestamp = formatDateTime(new Date());
      const records = entries.map((entry) => ({
        rejected_at: timestamp,
        reason: entry.reason || 'Validation failed',
        activity: entry.activity,
      }));
      existing.push(...records);
      fs.writeFileSync(this.rejectedFile, JSON.stringify(existing, null, 2), 'utf8');
    } catch (err) {
      logger.error('Failed to persist rejected_activities.json', err.message);
    }
  }

  /**
   * Move rejected items (by index within the head batch) to rejected_activities.json
   * and remove them from the active queue.
   * @param {number} batchSize
   * @param {Array<{index: number, reason: string}>} rejectedEntries
   */
  rejectFromBatch(batchSize, rejectedEntries) {
    if (!rejectedEntries || rejectedEntries.length === 0) return 0;

    const indexToReason = new Map();
    for (const entry of rejectedEntries) {
      if (entry.index >= 0 && entry.index < Math.min(batchSize, this.items.length)) {
        indexToReason.set(entry.index, entry.reason);
      }
    }

    if (indexToReason.size === 0) return 0;

    const toReject = [];
    const remainingHead = [];
    const headCount = Math.min(batchSize, this.items.length);

    for (let i = 0; i < headCount; i++) {
      if (indexToReason.has(i)) {
        toReject.push({
          activity: this.items[i],
          reason: indexToReason.get(i),
        });
      } else {
        remainingHead.push(this.items[i]);
      }
    }

    this.appendRejected(toReject);
    this.items = [...remainingHead, ...this.items.slice(headCount)];
    this.save();

    return toReject.length;
  }

  push(activity) {
    this.items.push(this.normalizeActivity(activity));
    this.save();
  }

  pushBatch(activities) {
    if (activities && activities.length > 0) {
      const normalized = activities.map((item) => this.normalizeActivity(item));
      this.items.push(...normalized);
      this.save();
    }
  }

  peek(limit = 200) {
    return this.items.slice(0, limit).map((item) => this.normalizeActivity(item));
  }

  remove(count) {
    this.items.splice(0, count);
    this.save();
  }

  size() {
    return this.items.length;
  }
}

const defaultQueue = new ActivityQueue();
defaultQueue.ActivityQueue = ActivityQueue;

module.exports = defaultQueue;
