const assert = require('assert');
const fs = require('fs');
const os = require('os');
const path = require('path');
const { ScreenManager } = require('./screen_manager');
const { SessionHelperAgent } = require('./session_helper_agent');
const { validateHelperMessage } = require('./ipc_bridge');
const {
  isIgnoredOverlayWindow,
  SCREEN_CONSENT_WINDOW_TITLE,
  SCREEN_INDICATOR_WINDOW_TITLE,
} = require('./activity_helper');

async function runTests() {
  // 1. No capture before ALLOW; DENY notifies server and stops; no re-prompt on duplicate requested
  {
    let consentCalls = 0;
    let captureCalls = 0;
    const respondCalls = [];

    const mockApi = {
      respondScreenSession: async (id, allow) => {
        respondCalls.push({ id, allow });
        return { id, status: allow ? 'active' : 'denied' };
      },
      uploadScreenFrame: async () => ({ continue: true }),
      endScreenSession: async () => ({}),
    };

    const sm = new ScreenManager({
      apiClient: mockApi,
      spawnConsentFn: async () => {
        consentCalls++;
        return false; // Employee clicks DENY
      },
      spawnIndicatorFn: () => ({ pid: 50001 }),
      captureFrameFn: async () => {
        captureCalls++;
        return Buffer.from([0xff, 0xd8, 0xff, 0xd9]);
      },
      killProcessFn: () => {},
    });

    await sm.handleHeartbeat({ id: 10, status: 'requested', requested_by_name: 'Admin' });
    await sm.handleHeartbeat({ id: 10, status: 'requested', requested_by_name: 'Admin' });
    assert.strictEqual(consentCalls, 1, 'Should prompt once per denied session');
    assert.deepStrictEqual(respondCalls, [{ id: 10, allow: false }]);
    assert.strictEqual(captureCalls, 0, 'Must never capture on DENY or requested');

    // Even if server somehow sends active for denied session ID, must not capture
    await sm.handleHeartbeat({ id: 10, status: 'active', requested_by_name: 'Admin' });
    assert.strictEqual(captureCalls, 0);
  }

  // 2. ALLOW enables streaming & indicator, and stops immediately when upload returns continue=false
  {
    let consentCalls = 0;
    let captureCalls = 0;
    let indicatorSpawned = 0;
    let killedProcs = [];
    let intervalCb = null;

    const mockApi = {
      respondScreenSession: async (id, allow) => ({ id, status: allow ? 'active' : 'denied' }),
      uploadScreenFrame: async () => {
        // Second upload tells agent session ended
        return { continue: captureCalls < 2 };
      },
      endScreenSession: async () => ({}),
    };

    const sm = new ScreenManager({
      apiClient: mockApi,
      spawnConsentFn: async () => {
        consentCalls++;
        return true; // ALLOW
      },
      spawnIndicatorFn: () => {
        indicatorSpawned++;
        return { pid: 60001 };
      },
      captureFrameFn: async () => {
        captureCalls++;
        return Buffer.from([0xff, 0xd8, 0xff, 0xd9]);
      },
      killProcessFn: (p) => killedProcs.push(p),
      setIntervalFn: (fn) => {
        intervalCb = fn;
        return 123;
      },
      clearIntervalFn: () => {
        intervalCb = null;
      },
      setTimeoutFn: () => 456,
      clearTimeoutFn: () => {},
    });

    await sm.handleHeartbeat({
      id: 20,
      status: 'requested',
      requested_by_name: 'Admin',
      frame_interval: 2,
      max_duration: 900,
    });

    // Wait a tick for initial captureAndUpload
    await new Promise((r) => setTimeout(r, 20));
    assert.strictEqual(consentCalls, 1);
    assert.strictEqual(indicatorSpawned, 1);
    assert.strictEqual(captureCalls, 1);
    assert.strictEqual(sm.activeSessionId, 20);

    // Duplicate active heartbeat must not restart indicator
    await sm.handleHeartbeat({ id: 20, status: 'active', requested_by_name: 'Admin' });
    assert.strictEqual(indicatorSpawned, 1);

    // Trigger next frame -> continue=false -> must stop & kill indicator
    await sm.captureAndUpload(20);
    assert.strictEqual(captureCalls, 2);
    assert.strictEqual(sm.activeSessionId, null);
    assert.strictEqual(killedProcs.length, 1);
    assert.strictEqual(intervalCb, null);
  }

  // 3. Shutdown cleanup and max_duration hard stop
  {
    const endedReasons = [];
    let timeoutCb = null;
    let killedProcs = [];

    const mockApi = {
      respondScreenSession: async (id, allow) => ({ id, status: allow ? 'active' : 'denied' }),
      uploadScreenFrame: async () => ({ continue: true }),
      endScreenSession: async (id, reason) => {
        endedReasons.push({ id, reason });
        return {};
      },
    };

    const sm = new ScreenManager({
      apiClient: mockApi,
      spawnConsentFn: async () => true,
      spawnIndicatorFn: () => ({ pid: 70001 }),
      captureFrameFn: async () => Buffer.from([0xff, 0xd8, 0xff, 0xd9]),
      killProcessFn: (p) => killedProcs.push(p),
      setIntervalFn: () => 111,
      clearIntervalFn: () => {},
      setTimeoutFn: (fn) => {
        timeoutCb = fn;
        return 222;
      },
      clearTimeoutFn: () => {},
    });

    await sm.handleHeartbeat({ id: 30, status: 'requested', max_duration: 5 });
    assert.strictEqual(sm.activeSessionId, 30);

    // Trigger max_duration callback
    timeoutCb();
    await new Promise((r) => setTimeout(r, 20));
    assert.strictEqual(sm.activeSessionId, null);
    assert.deepStrictEqual(endedReasons, [{ id: 30, reason: 'max_duration' }]);

    // Now test shutdown while active
    await sm.handleHeartbeat({ id: 31, status: 'requested', max_duration: 5 });
    assert.strictEqual(sm.activeSessionId, 31);
    await sm.shutdown();
    assert.strictEqual(sm.activeSessionId, null);
    assert.deepStrictEqual(endedReasons[1], { id: 31, reason: 'agent_stopped' });
    assert.ok(killedProcs.length >= 2);
  }

  // 4. Overlapping capture guard & recovery after transient failure
  {
    let inFlight = 0;
    let maxConcurrent = 0;
    let uploads = 0;
    let releaseFirst = null;

    const mockApi = {
      respondScreenSession: async () => ({ id: 40, status: 'active' }),
      uploadScreenFrame: async () => {
        uploads++;
        if (uploads === 1) {
          const err = new Error('HTTP 500 Internal Server Error');
          err.status = 500;
          throw err;
        }
        return { continue: true, httpStatus: 200, frame_count: uploads };
      },
      endScreenSession: async () => ({}),
    };

    const sm = new ScreenManager({
      apiClient: mockApi,
      spawnConsentFn: async () => true,
      spawnIndicatorFn: () => ({ pid: 80001 }),
      captureFrameFn: () =>
        new Promise((resolve) => {
          inFlight++;
          maxConcurrent = Math.max(maxConcurrent, inFlight);
          if (!releaseFirst) {
            releaseFirst = () => {
              inFlight--;
              resolve(Buffer.from([0xff, 0xd8, 0xff, 0xd9]));
            };
          } else {
            inFlight--;
            resolve(Buffer.from([0xff, 0xd8, 0xff, 0xd9]));
          }
        }),
      killProcessFn: () => {},
      setIntervalFn: () => 333,
      clearIntervalFn: () => {},
      setTimeoutFn: () => 444,
      clearTimeoutFn: () => {},
    });

    await sm.handleHeartbeat({ id: 40, status: 'requested' });
    // Second call while first capture is still in flight must be skipped
    const overlapped = sm.captureAndUpload(40);
    assert.strictEqual(maxConcurrent, 1, 'Capture must never overlap');
    releaseFirst();
    await overlapped;
    await new Promise((r) => setTimeout(r, 20));
    assert.strictEqual(sm.activeSessionId, 40, 'Session must survive transient 500 error');
    assert.strictEqual(sm.isCapturing, false, 'isCapturing must reset in finally');

    await sm.captureAndUpload(40);
    assert.strictEqual(uploads, 2, 'Subsequent upload succeeds after transient error');
    await sm.shutdown();
  }

  // Standing approval survives a restart for the same scope and Stop revokes it.
  {
    const baseDir = fs.mkdtempSync(path.join(os.tmpdir(), 'screen-approval-test-'));
    const scope = 'a'.repeat(64);
    const otherScope = 'b'.repeat(64);
    const responses = [];
    const ended = [];
    let promptCount = 0;
    let captureCount = 0;
    const options = {
      baseDir,
      apiClient: {
        respondScreenSession: async (id, allowed, mode) => responses.push([id, allowed, mode]),
        endScreenSession: async (id, reason) => ended.push([id, reason]),
        uploadScreenFrame: async () => ({ continue: true }),
      },
      spawnConsentFn: async () => {
        promptCount++;
        return promptCount === 1 ? 'remember' : false;
      },
      spawnIndicatorFn: () => ({ ready: Promise.resolve(true) }),
      captureFrameFn: async () => {
        captureCount++;
        return Buffer.from([0xff, 0xd8, 0xff, 0xd9]);
      },
      killProcessFn: () => {},
      setIntervalFn: () => 1,
      clearIntervalFn: () => {},
      setTimeoutFn: () => 1,
      clearTimeoutFn: () => {},
    };

    try {
      const first = new ScreenManager(options);
      await first.handleHeartbeat({ id: 50, status: 'requested', approval_scope: scope });
      await first.shutdown();

      const restarted = new ScreenManager(options);
      await restarted.handleHeartbeat({ id: 51, status: 'requested', approval_scope: scope });
      assert.strictEqual(promptCount, 1);
      await restarted.handleEmployeeStop(51);
      await restarted.handleHeartbeat({ id: 52, status: 'requested', approval_scope: scope });
      await restarted.handleHeartbeat({ id: 53, status: 'requested', approval_scope: otherScope });
      assert.strictEqual(promptCount, 3);
      assert.deepStrictEqual(responses, [
        [50, true, 'interactive'],
        [51, true, 'standing'],
        [52, false, undefined],
        [53, false, undefined],
      ]);
      assert.deepStrictEqual(ended.slice(-1), [[51, 'employee_stopped']]);

      const noIndicator = new ScreenManager({ ...options, spawnIndicatorFn: () => ({ ready: Promise.resolve(false) }) });
      noIndicator.saveStandingApproval(scope);
      await noIndicator.handleHeartbeat({ id: 54, status: 'requested', approval_scope: scope });
      assert.strictEqual(captureCount, 2, 'The agent never captures without a visible indicator');
      assert.deepStrictEqual(ended.slice(-1), [[54, 'indicator_unavailable']]);
    } finally {
      const approvalFile = path.join(baseDir, 'screen_view_approval');
      if (fs.existsSync(approvalFile)) fs.unlinkSync(approvalFile);
      fs.rmdirSync(baseDir);
    }
  }

  // The Windows service receives valid consent and the helper waits for the server.
  {
    const helper = new SessionHelperAgent({ sessionId: 1, username: 'test-user' });
    const messages = [];
    let prompts = 0;
    let indicators = 0;
    let allow = true;
    helper.send = (message) => {
      assert.strictEqual(validateHelperMessage(JSON.stringify(message)).ok, true);
      messages.push(message);
      return true;
    };
    const manager = helper.screenManager;
    manager.spawnConsentFn = async (requester, timeout) => {
      prompts++;
      assert.strictEqual(requester, 'QA Admin');
      assert.strictEqual(timeout, 17);
      return allow;
    };
    manager.spawnIndicatorFn = () => { indicators++; return {}; };
    manager.captureFrameFn = async () => Buffer.from([0xff, 0xd8, 0xff, 0xd9]);
    manager.killProcessFn = () => {};
    manager.setIntervalFn = () => 1;
    manager.clearIntervalFn = () => {};
    manager.setTimeoutFn = () => 1;
    manager.clearTimeoutFn = () => {};
    const request = { type: 'screen_request', screen_session_id: 60, requires_consent: true, requested_by_name: 'QA Admin', consent_timeout: 17 };

    await helper.handleDirective({ ...request, status: 'requested' });
    await helper.handleDirective({ ...request, status: 'requested' });
    assert.strictEqual(prompts, 1, 'A pending approval is retried without another prompt');
    assert.strictEqual(indicators, 0);
    assert.deepStrictEqual(messages.map(({ decision, consent_mode }) => [decision, consent_mode]), [
      ['allow', 'interactive'], ['allow', 'interactive'],
    ]);
    await helper.handleDirective({ ...request, status: 'active' });
    assert.strictEqual(indicators, 1);
    const frame = messages.at(-1);
    assert.strictEqual(frame.type, 'screen_frame');
    assert.strictEqual(manager.isCapturing, true, 'A pipe write is not a server upload result');
    helper.handleDirective({ ...frame, type: 'screen_frame_result', http_status: 200, frame_count: 1 });
    await new Promise(setImmediate);
    assert.strictEqual(manager.isCapturing, false);
    await helper.handleDirective({ type: 'screen_stop' });
    await helper.handleDirective({ ...request, status: 'requested' });
    assert.strictEqual(prompts, 1, 'An intervening stop does not permit a second prompt for the same request');

    allow = false;
    await helper.handleDirective({ ...request, screen_session_id: 61, status: 'requested' });
    assert.strictEqual(messages.at(-1).decision, 'deny');
    await helper.handleDirective({ ...request, screen_session_id: 61, status: 'active' });
    assert.strictEqual(indicators, 1, 'Denial still prevents viewing');
    await helper.handleDirective({ type: 'screen_stop' });

    await helper.handleDirective({ ...request, screen_session_id: 62, status: 'requested', requires_consent: false });
    assert.strictEqual(prompts, 2);
    assert.strictEqual(messages.at(-1).consent_mode, 'admin_bypass');
    assert.strictEqual(indicators, 1, 'The service still waits for server confirmation');
    await helper.handleDirective({ type: 'screen_stop' });
  }

  // Window tracker ignores consent & indicator titles
  assert.strictEqual(isIgnoredOverlayWindow('powershell.exe', SCREEN_CONSENT_WINDOW_TITLE), true);
  assert.strictEqual(isIgnoredOverlayWindow('powershell.exe', SCREEN_INDICATOR_WINDOW_TITLE), true);
  assert.strictEqual(isIgnoredOverlayWindow('chrome.exe', 'Dashboard'), false);

  console.log('ALL SCREEN MANAGER UNIT TESTS PASSED');
}

runTests().catch((err) => {
  console.error('SCREEN MANAGER TEST FAILED:', err);
  process.exit(1);
});
