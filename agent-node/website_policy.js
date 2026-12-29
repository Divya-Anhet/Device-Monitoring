const fs = require('fs');
const path = require('path');
const registry = require('./website_policy_registry');

function compile(snapshot) {
  if (!Number.isSafeInteger(snapshot.revision) || snapshot.revision < 1 ||
      !['unrestricted', 'allowlist', 'blocklist'].includes(snapshot.mode) ||
      !Array.isArray(snapshot.rules) || snapshot.rules.length > 250) throw new Error('unsupported_rule');
  if (snapshot.mode === 'unrestricted') return { URLAllowlist: {}, URLBlocklist: {} };
  const filters = snapshot.rules.map(rule => {
    if (!rule || !/^[a-z0-9-]+(?:\.[a-z0-9-]+)+$/.test(rule.host) ||
        typeof rule.subdomains !== 'boolean' || rule.path !== null ||
        (rule.port !== null && !(Number.isInteger(rule.port) && rule.port >= 1 && rule.port <= 65535))) {
      throw new Error('unsupported_rule');
    }
    return 'https://' + (rule.subdomains ? '' : '.') + rule.host + (rule.port === null ? '' : ':' + rule.port);
  });
  const entries = values => Object.fromEntries(values.map((value, index) => [String(index + 1), value]));
  return {
    URLAllowlist: entries(snapshot.mode === 'allowlist' ? filters : []),
    URLBlocklist: entries(snapshot.mode === 'allowlist' ? ['*'] : snapshot.mode === 'blocklist' ? filters : []),
  };
}

const empty = { URLAllowlist: {}, URLBlocklist: {} };
function equal(left, right) {
  return registry.names.every(list => {
    const a = left[list];
    const b = right[list];
    return a && b && Object.keys(a).length === Object.keys(b).length &&
      Object.keys(a).every(id => a[id] === b[id]);
  });
}

class WebsitePolicy {
  constructor(directory, adapter = registry) {
    this.filename = path.join(directory, 'website-policy.json');
    this.adapter = adapter;
  }

  read() {
    try {
      return JSON.parse(fs.readFileSync(this.filename, 'utf8'));
    } catch (error) {
      if (error.code === 'ENOENT') return { revision: 0, owned: {} };
      throw error;
    }
  }

  write(state) {
    const scratch = this.filename + '.tmp';
    fs.writeFileSync(scratch, JSON.stringify(state), { mode: 0o600 });
    fs.renameSync(scratch, this.filename);
  }

  result(snapshot, status, reason) {
    return { revision: snapshot.revision, scope: 'windows_browser_registry', status, reason };
  }

  hasOwnedValues() {
    try {
      const state = this.read();
      return !!state.pending || Object.values(state.owned).some(values => !equal(values, empty));
    } catch {
      return true;
    }
  }

  transition(browser, from, to) {
    for (const list of registry.names) {
      for (const id of Object.keys(from[list])) {
        if (!(id in to[list])) this.adapter.update(browser, list, id, undefined);
      }
      for (const [id, value] of Object.entries(to[list])) {
        if (from[list][id] !== value) this.adapter.update(browser, list, id, value);
      }
    }
  }

  apply(snapshot, legacyActive = false) {
    let previous;
    try {
      previous = this.read();
    } catch {
      return this.result(snapshot, 'failed', 'storage_error');
    }
    if (!Number.isSafeInteger(snapshot.revision) || snapshot.revision < previous.revision) return null;
    if (previous.pending) return this.result(snapshot, 'conflict', 'verification_failed');
    const unrestricted = snapshot.mode === 'unrestricted';
    if (legacyActive && !unrestricted) return this.result(snapshot, 'conflict', 'external_policy');
    let desired;
    try {
      desired = compile(snapshot);
    } catch {
      return this.result(snapshot, 'unsupported', 'unsupported_rule');
    }

    let detection;
    try {
      detection = unrestricted ? [] : this.adapter.supportedBrowsers();
    } catch {
      return this.result(snapshot, 'failed', 'registry_unavailable');
    }
    if (detection.some(browser => browser.supported === false)) {
      return this.result(snapshot, 'unsupported', 'no_supported_browser');
    }
    const installed = new Set(detection.map(browser => browser.key));
    const targets = registry.browsers.filter(browser => installed.has(browser.key) || browser.key in previous.owned);
    if (!targets.length && !unrestricted) return this.result(snapshot, 'unsupported', 'no_supported_browser');

    const signature = JSON.stringify([snapshot.organization, snapshot.mode, desired]);
    if (previous.revision === snapshot.revision && previous.signature && previous.signature !== signature) {
      return this.result(snapshot, 'conflict', 'verification_failed');
    }

    const steps = [];
    const owned = {};
    try {
      for (const browser of targets) {
        const before = previous.owned[browser.key] || empty;
        if (unrestricted && equal(before, empty)) continue;
        const after = installed.has(browser.key) ? desired : empty;
        const { current, external } = this.adapter.inspect(browser);
        if ((!unrestricted && external) || !equal(current, before)) {
          return this.result(snapshot, 'conflict', 'external_policy');
        }
        if (!equal(before, after)) steps.push({ browser, before, after });
        if (!equal(after, empty)) owned[browser.key] = after;
      }
    } catch {
      return this.result(snapshot, 'failed', 'registry_unavailable');
    }

    // Journal before writes. An interrupted or partially applied transaction requires
    // administrator review instead of guessing which values still belong to the agent.
    const completed = [];
    try {
      if (steps.length) this.write({ ...previous, pending: { revision: snapshot.revision, steps } });
      for (const step of steps) {
        const { browser, before, after } = step;
        const fresh = this.adapter.inspect(browser);
        if ((!unrestricted && fresh.external) || !equal(fresh.current, before)) throw new Error();
        this.transition(browser, before, after);
        completed.push(step);
        if (!equal(this.adapter.inspect(browser).current, after)) throw new Error();
      }
      if (steps.length || previous.revision !== snapshot.revision) this.write({ revision: snapshot.revision, owned, signature });
      return this.result(snapshot, 'applied');
    } catch {
      try {
        for (const { browser, before, after } of completed.reverse()) {
          if (equal(this.adapter.inspect(browser).current, after)) this.transition(browser, after, before);
        }
        if (steps.every(({ browser, before }) => equal(this.adapter.inspect(browser).current, before))) this.write(previous);
      } catch {
        // Retain the journal for manual recovery.
      }
      return this.result(snapshot, 'failed', 'verification_failed');
    }
  }
}

module.exports = { WebsitePolicy, compile };
