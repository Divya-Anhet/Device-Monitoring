const fs = require('fs');
const path = require('path');
const logger = require('./logger');

const FALLBACK_SERVER_URL = 'https://deicemonitoring.duckdns.org';

function normalizeUrl(url) {
  if (typeof url !== 'string') return '';
  return url.trim().replace(/\/+$/, '');
}

function isAllowedServerUrl(url) {
  const normalized = normalizeUrl(url);
  if (!normalized) return false;
  try {
    const parsed = new URL(normalized);
    if (parsed.protocol === 'https:') return true;
    if (parsed.protocol === 'http:' && ['localhost', '127.0.0.1'].includes(parsed.hostname.toLowerCase())) {
      return true;
    }
    return false;
  } catch {
    return false;
  }
}

/**
 * Load default server_url baked into build_config.json during packaging / installer creation.
 */
function loadBuildConfig(baseDir = __dirname) {
  const buildConfigPath = path.join(baseDir, 'build_config.json');
  try {
    if (fs.existsSync(buildConfigPath)) {
      return JSON.parse(fs.readFileSync(buildConfigPath, 'utf8'));
    }
  } catch (err) {
    logger.warn('Failed to parse build_config.json', err.message);
  }
  return {};
}

/**
 * Resolve effective Monitoring Server URL in strict precedence:
 * 1. Developer env override (DEVICE_MONITORING_SERVER_URL or SERVER_URL)
 * 2. Saved config.json server_url (from enrollment / local config)
 * 3. Build-time build_config.json server_url (baked by installer / packager)
 * 4. Hardcoded production fallback (https://deicemonitoring.duckdns.org)
 */
function resolveServerUrl({ config = {}, baseDir = __dirname, env = process.env } = {}) {
  const envOverride = normalizeUrl(env.DEVICE_MONITORING_SERVER_URL || env.SERVER_URL || '');
  if (envOverride) {
    return { url: envOverride, source: 'env' };
  }

  const savedUrl = normalizeUrl(config?.server_url || '');
  if (savedUrl) {
    return { url: savedUrl, source: 'config' };
  }

  const buildCfg = loadBuildConfig(baseDir);
  const buildUrl = normalizeUrl(buildCfg?.server_url || '');
  if (buildUrl) {
    return { url: buildUrl, source: 'build_config' };
  }

  return { url: FALLBACK_SERVER_URL, source: 'fallback' };
}

module.exports = {
  FALLBACK_SERVER_URL,
  normalizeUrl,
  isAllowedServerUrl,
  loadBuildConfig,
  resolveServerUrl,
};
