const { spawn } = require('child_process');
const path = require('path');
const logger = require('./logger');

class AppScanner {
  constructor(apiClient) {
    this.api = apiClient;
    this.syncInterval = null;
  }

  async scan() {
    return new Promise((resolve) => {
      const scriptPath = path.join(__dirname, 'get_installed_apps.ps1');

      const child = spawn('powershell.exe', [
        '-NoProfile',
        '-ExecutionPolicy', 'Bypass',
        '-File', scriptPath,
      ], {
        stdio: ['ignore', 'pipe', 'pipe'],
      });

      let stdout = '';
      child.stdout.on('data', (chunk) => {
        stdout += chunk.toString();
      });

      child.on('close', (code) => {
        if (code !== 0 || !stdout.trim()) {
          logger.warn(`Failed to scan installed apps, powershell exited with code ${code}`);
          return resolve([]);
        }

        try {
          const apps = JSON.parse(stdout.trim());
          resolve(Array.isArray(apps) ? apps : [apps]);
        } catch (err) {
          logger.error('Failed to parse installed apps JSON', err.message);
          resolve([]);
        }
      });

      child.on('error', (err) => {
        logger.error('Error launching get_installed_apps.ps1', err.message);
        resolve([]);
      });
    });
  }

  async sync() {
    try {
      logger.info('Scanning installed Windows applications from registry...');
      const apps = await this.scan();
      if (apps.length > 0) {
        logger.info(`Found ${apps.length} installed applications. Synchronizing with server...`);
        const res = await this.api.syncApplications(apps);
        logger.info(`Installed applications synchronized successfully: ${res.total_installed} items`);
      } else {
        logger.warn('No applications returned from scan');
      }
    } catch (err) {
      logger.error('Failed to sync installed applications with server', err.message);
    }
  }

  start() {
    // Run initial sync after 5 seconds
    setTimeout(() => {
      this.sync();
    }, 5000);

    // Run every 30 minutes (30 * 60 * 1000)
    this.syncInterval = setInterval(() => {
      this.sync();
    }, 30 * 60 * 1000);
  }

  stop() {
    if (this.syncInterval) clearInterval(this.syncInterval);
  }
}

module.exports = AppScanner;
