const fs = require('fs');
const path = require('path');
const logger = require('./logger');
const { formatDateTime } = require('./date_helper');

const QUEUE_FILE = path.join(__dirname, 'offline_queue.json');

class ActivityQueue {
  constructor() {
    this.items = [];
    this.load();
  }

  normalizeActivity(item) {
    if (!item || typeof item !== 'object') return item;
    if (item.started_at) {
      item.started_at = formatDateTime(item.started_at);
    }
    if (item.ended_at) {
      item.ended_at = formatDateTime(item.ended_at);
    }
    return item;
  }

  load() {
    try {
      if (fs.existsSync(QUEUE_FILE)) {
        const raw = fs.readFileSync(QUEUE_FILE, 'utf8');
        const parsed = JSON.parse(raw);
        if (Array.isArray(parsed)) {
          // Normalize any existing activities in offline_queue.json to Y-m-d\TH:i:sP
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
      fs.writeFileSync(QUEUE_FILE, JSON.stringify(this.items, null, 2), 'utf8');
    } catch (err) {
      logger.error('Failed to persist offline queue', err.message);
    }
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

module.exports = new ActivityQueue();
