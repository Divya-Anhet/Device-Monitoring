const { execFileSync } = require('child_process');
const logger = require('./logger');

const CHROME_BASE = 'HKLM\\SOFTWARE\\Policies\\Google\\Chrome';
const EDGE_BASE = 'HKLM\\SOFTWARE\\Policies\\Microsoft\\Edge';

/**
 * Build deterministic registry operations for Chrome and Edge website blocking
 * and incognito/InPrivate disablement (never modifies the hosts file).
 */
function legacyBlockedUrls(policy) {
  const urls = policy?.settings?.blocked_urls;
  return Array.isArray(urls) ? urls.map(url => String(url).trim()).filter(Boolean) : [];
}

function buildRegistryOperations(policy) {
  const settings = policy?.settings || {};
  const blockedUrls = legacyBlockedUrls(policy);
  const disableIncognito = settings.disable_incognito !== false;

  const ops = [];

  for (const base of [CHROME_BASE, EDGE_BASE]) {
    ops.push({ action: 'delete_key', key: `${base}\\URLBlocklist`, setting: 'url_blocklist' });
    blockedUrls.forEach((url, idx) => {
      ops.push({
        action: 'set',
        key: `${base}\\URLBlocklist`,
        name: String(idx + 1),
        type: 'REG_SZ',
        value: url,
        setting: 'url_blocklist',
      });
    });
  }

  // Chrome: IncognitoModeAvailability (1 = Disabled, 0 = Enabled)
  ops.push({
    action: 'set',
    key: CHROME_BASE,
    name: 'IncognitoModeAvailability',
    type: 'REG_DWORD',
    value: disableIncognito ? '1' : '0',
    setting: 'disable_incognito',
  });

  // Edge: InPrivateModeAvailability (1 = Disabled, 0 = Enabled)
  ops.push({
    action: 'set',
    key: EDGE_BASE,
    name: 'InPrivateModeAvailability',
    type: 'REG_DWORD',
    value: disableIncognito ? '1' : '0',
    setting: 'disable_incognito',
  });

  return ops;
}

function defaultExecReg(op) {
  if (op.action === 'delete_key') {
    try {
      execFileSync('reg.exe', ['delete', op.key, '/f'], { stdio: 'ignore', windowsHide: true });
    } catch {
      // Key may not exist yet
    }
    return;
  }
  execFileSync('reg.exe', ['add', op.key, '/v', op.name, '/t', op.type, '/d', String(op.value), '/f'], {
    stdio: 'pipe',
    windowsHide: true,
  });
}

class PolicyManager {
  constructor(options = {}) {
    this.api = options.apiClient;
    this.execRegFn = options.execRegFn || defaultExecReg;
    this.lastAppliedKey = null;
  }

  async applyPolicy(policy, managedWebsiteValues = false) {
    if (!policy || !policy.id || !policy.version) {
      return null;
    }

    const cacheKey = `${policy.id}:${policy.version}`;
    const ownershipKey = cacheKey + ':' + managedWebsiteValues;
    if (this.lastAppliedKey === ownershipKey) {
      return null;
    }

    const ops = buildRegistryOperations(policy);
    const settingResults = {
      url_blocklist: 'applied',
      disable_incognito: 'applied',
    };

    for (const op of ops) {
      if (managedWebsiteValues && op.setting === 'url_blocklist') {
        settingResults.url_blocklist = 'failed';
        continue;
      }
      try {
        this.execRegFn(op);
      } catch (err) {
        logger.warn(`Policy registry op failed (${op.key}\\${op.name || ''}): ${err.message}`);
        settingResults[op.setting] = 'failed';
      }
    }

    const values = Object.values(settingResults);
    const overallStatus = values.every((v) => v === 'applied')
      ? 'applied'
      : values.every((v) => v === 'failed')
        ? 'failed'
        : 'partial';

    this.lastAppliedKey = ownershipKey;

    if (this.api && typeof this.api.reportPolicyStatus === 'function') {
      await this.api.reportPolicyStatus(policy.id, policy.version, overallStatus, settingResults).catch((err) => {
        logger.warn(`Failed to report policy status: ${err.message}`);
      });
    }

    return { status: overallStatus, setting_results: settingResults, operations: ops };
  }
}

module.exports = {
  legacyBlockedUrls,
  CHROME_BASE,
  EDGE_BASE,
  buildRegistryOperations,
  PolicyManager,
};
