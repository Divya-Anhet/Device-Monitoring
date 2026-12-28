const { v4: uuidv4 } = require('uuid');
const logger = require('./logger');
const queue = require('./queue');
const { formatDateTime } = require('./date_helper');
const {
  FIELD_LIMITS,
  truncateString,
  extractProcessName,
  isIgnoredSystemProcess,
  isIgnoredOverlayWindow,
  normalizeActivity,
} = require('./activity_helper');
const { flushActivityQueue } = require('./activity_uploader');

class WindowTracker {
  constructor(apiClient) {
    this.api = apiClient;
    this.activeWinModule = null;
    this.currentActivity = null;
    this.lastObservationAt = 0;
    this.pollInterval = null;
    this.uploadInterval = null;
    this.isUploading = false;
  }

  async init() {
    try {
      this.activeWinModule = await import('active-win');
      logger.info('active-win library loaded successfully');
    } catch (err) {
      logger.warn('Failed to dynamically import active-win', err.message);
    }
  }

  async pollActiveWindow(currentUsername) {
    if (!this.activeWinModule || typeof this.activeWinModule.activeWindow !== 'function') {
      return;
    }

    try {
      const win = await this.activeWinModule.activeWindow();
      const now = new Date();
      this.lastObservationAt = now.getTime();

      if (!win) {
        // Window could be null if desktop is locked or screensaver is on
        this.closeCurrentActivity(now);
        return;
      }

      const appName = truncateString(win.owner?.name || win.title || 'Unknown App', FIELD_LIMITS.app_name);
      const processName = truncateString(
        extractProcessName(win.owner),
        FIELD_LIMITS.process_name
      );
      const windowTitle = truncateString(win.title || appName, FIELD_LIMITS.window_title);
      const windowsUsername = truncateString(currentUsername, FIELD_LIMITS.windows_username);

      if (
        isIgnoredSystemProcess(processName) ||
        isIgnoredSystemProcess(appName) ||
        isIgnoredOverlayWindow(processName, windowTitle)
      ) {
        this.closeCurrentActivity(now);
        return;
      }

      // Check if window or app changed
      if (
        !this.currentActivity ||
        this.currentActivity.app_name !== appName ||
        this.currentActivity.window_title !== windowTitle
      ) {
        // Close prior activity
        this.closeCurrentActivity(now);

        // Start new activity
        this.currentActivity = normalizeActivity({
          client_event_id: uuidv4(),
          type: 'app_focus',
          windows_username: windowsUsername,
          app_name: appName,
          process_name: processName,
          window_title: windowTitle,
          started_at: formatDateTime(now),
          ended_at: null,
          duration_seconds: null,
        });
      }
    } catch (err) {
      this.lastObservationAt = 0;
      logger.debug('Error polling active window (non-fatal)', err.message);
    }
  }

  foregroundObservation(now = Date.now()) {
    const activity = this.currentActivity;
    if (!activity || now - this.lastObservationAt > 12000) return null;
    return { app_name: activity.app_name, window_title: activity.window_title, started_at: activity.started_at };
  }

  closeCurrentActivity(endDate = new Date()) {
    if (!this.currentActivity) return;

    const startDate = new Date(this.currentActivity.started_at);
    const durationSeconds = Math.max(0, Math.round((endDate.getTime() - startDate.getTime()) / 1000));

    // Only record if duration was at least 1 second
    if (durationSeconds >= 1) {
      this.currentActivity.ended_at = formatDateTime(endDate);
      this.currentActivity.duration_seconds = durationSeconds;
      queue.push(normalizeActivity(this.currentActivity));
      logger.debug(`Closed app focus: [${this.currentActivity.app_name}] - ${durationSeconds}s`);
    }

    this.currentActivity = null;
  }

  start(getCurrentUsername) {
    // Poll every 3 seconds
    this.pollInterval = setInterval(async () => {
      await this.pollActiveWindow(getCurrentUsername());
    }, 3000);

    // Upload batch every 15 seconds
    this.uploadInterval = setInterval(async () => {
      await this.flushQueue();
    }, 15000);
  }

  async flushQueue() {
    if (this.isUploading || queue.size() === 0) return;

    this.isUploading = true;
    try {
      await flushActivityQueue(this.api, queue);
    } finally {
      this.isUploading = false;
    }
  }

  stop() {
    if (this.pollInterval) clearInterval(this.pollInterval);
    if (this.uploadInterval) clearInterval(this.uploadInterval);
    this.closeCurrentActivity(new Date());
  }
}

module.exports = WindowTracker;
