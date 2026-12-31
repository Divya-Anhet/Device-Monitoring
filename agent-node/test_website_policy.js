const assert = require('node:assert/strict');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const { test } = require('node:test');
const { WebsitePolicy, compile } = require('./website_policy');
const { browsers } = require('./website_policy_registry');
const { legacyBlockedUrls } = require('./policy_manager');

const rule = { host: 'portal.example.test', subdomains: false, port: 443, path: null };
const policy = { revision: 8, mode: 'allowlist', rules: [rule] };

test('policy syntax preserves exact host and ports and refuses exact paths', () => {
  assert.deepEqual(compile(policy), {
    URLAllowlist: { 1: 'https://.portal.example.test:443' },
    URLBlocklist: { 1: '*' },
  });
  assert.throws(() => compile({ ...policy, rules: [{ ...rule, path: '/login' }] }), /unsupported_rule/);
  assert.deepEqual(compile({ ...policy, mode: 'unrestricted', rules: [{ ...rule, path: '/login' }] }), {
    URLAllowlist: {}, URLBlocklist: {},
  });
});

test('agent persists policy, rejects stale updates, and preserves externally modified values', t => {
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'website-policy-'));
  t.after(() => fs.rmSync(root, { recursive: true }));
  const values = new Map(browsers.map(browser => [browser.key, { URLAllowlist: {}, URLBlocklist: {} }]));
  const registry = {
    supportedBrowsers: () => browsers,
    inspect: browser => ({ current: structuredClone(values.get(browser.key)), external: false }),
    update(browser, list, id, value) {
      const entries = values.get(browser.key)[list];
      if (value === undefined) delete entries[id];
      else entries[id] = value;
    },
  };
  const agent = new WebsitePolicy(root, registry);
  const emptyLegacyProfile = { id: 1, version: 1, settings: { disable_incognito: true, blocked_urls: [' '] } };
  assert.equal(agent.apply(policy, legacyBlockedUrls(emptyLegacyProfile).length > 0).status, 'applied');
  const conflictingProfile = { settings: { blocked_urls: ['blocked.example.test'] } };
  assert.equal(agent.apply(policy, legacyBlockedUrls(conflictingProfile).length > 0).reason, 'external_policy');
  const restarted = new WebsitePolicy(root, registry);
  assert.equal(restarted.apply({ ...policy, revision: 7, mode: 'unrestricted' }), null);
  assert.equal(restarted.hasOwnedValues(), true);

  values.get(browsers[0].key).URLAllowlist[10] = 'external';
  assert.equal(restarted.apply({ ...policy, revision: 9, mode: 'unrestricted' }).status, 'conflict');
  assert.equal(values.get(browsers[0].key).URLAllowlist[10], 'external');

  delete values.get(browsers[0].key).URLAllowlist[10];
  assert.equal(restarted.apply({ ...policy, revision: 9, mode: 'unrestricted' }).status, 'applied');
  assert.equal(restarted.hasOwnedValues(), false);
  for (const current of values.values()) assert.deepEqual(current, { URLAllowlist: {}, URLBlocklist: {} });
});
