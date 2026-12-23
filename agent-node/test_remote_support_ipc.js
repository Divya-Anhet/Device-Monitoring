const assert = require('assert');
const { validateHelperMessage, ServiceSessionCoordinator } = require('./ipc_bridge');
const RustDeskManager = require('./rustdesk_manager');

async function run() {
  // 1. IPC validation for remote_consent_result
  const validAllow = validateHelperMessage(JSON.stringify({
    type: 'remote_consent_result',
    session_id: 2,
    remote_session_id: 42,
    decision: 'allow',
    channel: 'remote_session',
  }));
  assert.strictEqual(validAllow.ok, true);

  const validTimeout = validateHelperMessage(JSON.stringify({
    type: 'remote_consent_result',
    session_id: 2,
    remote_session_id: 42,
    decision: 'timeout',
    channel: 'remote_support',
  }));
  assert.strictEqual(validTimeout.ok, true);

  const invalidDecision = validateHelperMessage(JSON.stringify({
    type: 'remote_consent_result',
    session_id: 2,
    remote_session_id: 42,
    decision: 'bogus',
  }));
  assert.strictEqual(invalidDecision.ok, false);

  const invalidChannel = validateHelperMessage(JSON.stringify({
    type: 'remote_consent_result',
    session_id: 2,
    remote_session_id: 42,
    decision: 'allow',
    channel: 'unknown',
  }));
  assert.strictEqual(invalidChannel.ok, false);

  // 2. ServiceSessionCoordinator dispatches remote_consent_result
  let receivedConsent = null;
  const coordinator = new ServiceSessionCoordinator({
    emitFn: () => {},
    handlers: {
      onRemoteConsentResult: (msg) => { receivedConsent = msg; },
    },
  });
  coordinator.handleRawLine(JSON.stringify({
    type: 'remote_consent_result',
    session_id: 3,
    remote_session_id: 99,
    decision: 'allow',
    channel: 'remote_session',
  }));
  assert.strictEqual(receivedConsent?.remote_session_id, 99);
  assert.strictEqual(receivedConsent?.decision, 'allow');

  // 3. RustDeskManager: no hardcoded monitor.araza.co.in fallback
  const cleanMgr = new RustDeskManager({ apiClient: {} });
  assert.strictEqual(cleanMgr.serverHost, '');

  // 4. RustDeskManager Allow -> credentials uploaded -> banner shown -> End rotates password & hides banner
  const apiCalls = [];
  const mockApi = {
    respondRemoteSession: async (id, status, reason) => { apiCalls.push({ fn: 'respond', id, status, reason }); },
    sendRemoteSessionCredentials: async (id, rdId, pw) => { apiCalls.push({ fn: 'creds', id, rdId, hasPw: Boolean(pw) }); },
  };
  let bannerShown = false;
  let bannerHidden = false;
  let rotatedCalled = false;

  const allowMgr = new RustDeskManager({
    apiClient: mockApi,
    isMockMode: true,
    promptConsentFn: async () => 'allow',
    showBannerFn: () => { bannerShown = true; },
    hideBannerFn: () => { bannerHidden = true; },
  });
  allowMgr.rotatePassword = () => { rotatedCalled = true; };

  await allowMgr.startSession({ remote_session_id: 101, admin_name: 'Alice', requires_approval: true });
  assert.strictEqual(bannerShown, true);
  assert.strictEqual(allowMgr.activeSessionId, 101);
  assert.deepStrictEqual(apiCalls.map((c) => `${c.fn}:${c.status || c.rdId}`), [
    'respond:awaiting_approval',
    'creds:123456789',
    'respond:approved',
  ]);

  allowMgr.endActiveSession();
  assert.strictEqual(rotatedCalled, true);
  assert.strictEqual(bannerHidden, true);
  assert.strictEqual(allowMgr.activeSessionId, null);

  // 5. RustDeskManager Deny -> no credentials or banner
  const denyCalls = [];
  let denyBanner = false;
  const denyMgr = new RustDeskManager({
    apiClient: {
      respondRemoteSession: async (id, status, reason) => { denyCalls.push({ status, reason }); },
      sendRemoteSessionCredentials: async () => { throw new Error('Should not send creds on deny'); },
    },
    isMockMode: true,
    promptConsentFn: async () => 'deny',
    showBannerFn: () => { denyBanner = true; },
  });
  await denyMgr.startSession({ remote_session_id: 102, requires_approval: true });
  assert.strictEqual(denyBanner, false);
  assert.deepStrictEqual(denyCalls, [
    { status: 'awaiting_approval', reason: undefined },
    { status: 'denied', reason: 'employee_denied' },
  ]);

  // 6. RustDeskManager Timeout -> timeout reported, no credentials
  const timeoutCalls = [];
  const timeoutMgr = new RustDeskManager({
    apiClient: {
      respondRemoteSession: async (id, status, reason) => { timeoutCalls.push({ status, reason }); },
      sendRemoteSessionCredentials: async () => { throw new Error('Should not send creds on timeout'); },
    },
    isMockMode: true,
    promptConsentFn: async () => 'timeout',
  });
  await timeoutMgr.startSession({ remote_session_id: 103, requires_approval: true });
  assert.deepStrictEqual(timeoutCalls, [
    { status: 'awaiting_approval', reason: undefined },
    { status: 'timeout', reason: 'employee_timeout' },
  ]);

  // 7. Missing RustDesk -> reports failed
  const missingCalls = [];
  const missingMgr = new RustDeskManager({
    apiClient: {
      respondRemoteSession: async (id, status, reason) => { missingCalls.push({ status, reason }); },
    },
    isMockMode: false,
  });
  missingMgr.isInstalled = () => false;
  await assert.rejects(
    () => missingMgr.startSession({ remote_session_id: 104, requires_approval: true }),
    /RustDesk client is not installed/
  );
  assert.strictEqual(missingCalls[0].status, 'failed');

  // 8. Stopped RustDesk service -> reports failed after consent
  const stoppedCalls = [];
  const stoppedMgr = new RustDeskManager({
    apiClient: {
      respondRemoteSession: async (id, status, reason) => { stoppedCalls.push({ status, reason }); },
    },
    isMockMode: false,
    promptConsentFn: async () => 'allow',
  });
  stoppedMgr.isInstalled = () => true;
  stoppedMgr.ensureRunning = () => false;
  await assert.rejects(
    () => stoppedMgr.startSession({ remote_session_id: 105, requires_approval: true }),
    /RustDesk service is not running/
  );
  assert.strictEqual(stoppedCalls[stoppedCalls.length - 1].status, 'failed');

  console.log('test_remote_support_ipc.js passed');
}

run().catch((err) => {
  console.error(err);
  process.exit(1);
});
