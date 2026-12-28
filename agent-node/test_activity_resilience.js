const assert = require('assert');
const fs = require('fs');
const os = require('os');
const path = require('path');

const {
  FIELD_LIMITS,
  IGNORED_SYSTEM_PROCESSES,
  truncateString,
  normalizeProcessName,
  extractProcessName,
  isIgnoredSystemProcess,
  normalizeActivity,
  validateActivity,
} = require('./activity_helper');
const { ActivityQueue } = require('./queue');
const { flushActivityQueue } = require('./activity_uploader');
const WindowTracker = require('./window_tracker');
const SessionMonitor = require('./session_monitor');

async function runTests() {
  console.log('--- Testing Activity Truncation & 422 Poison-Pill Resilience ---');

  // 1. Exact Form Request limits and "..." suffix truncation
  assert.strictEqual(FIELD_LIMITS.window_title, 500);
  assert.strictEqual(FIELD_LIMITS.app_name, 255);
  assert.strictEqual(FIELD_LIMITS.process_name, 255);
  assert.strictEqual(FIELD_LIMITS.windows_username, 255);

  const longTitle = 'A'.repeat(600);
  const truncatedTitle = truncateString(longTitle, FIELD_LIMITS.window_title);
  assert.strictEqual(truncatedTitle.length, 500, 'Truncated window_title must be exactly 500 chars');
  assert.ok(truncatedTitle.endsWith('...'), 'Truncated window_title must end with "..."');
  assert.strictEqual(truncatedTitle, 'A'.repeat(497) + '...');

  const longApp = 'B'.repeat(300);
  const truncatedApp = truncateString(longApp, FIELD_LIMITS.app_name);
  assert.strictEqual(truncatedApp.length, 255, 'Truncated app_name must be exactly 255 chars');
  assert.ok(truncatedApp.endsWith('...'));
  console.log('✓ Test 1: Truncation respects exact Form Request max lengths and appends "..."');

  // Temp directory for isolated queue & rejected tests
  const tmpDir = fs.mkdtempSync(path.join(os.tmpdir(), 'dm-agent-test-'));
  const queueFile = path.join(tmpDir, 'offline_queue.json');
  const rejectedFile = path.join(tmpDir, 'rejected_activities.json');

  try {
    // 2. Rescuing existing oversized items in offline_queue.json on load without changing client_event_id
    const stuckEventId = 'keep-this-uuid-unchanged-1234';
    const stuckItems = [
      {
        client_event_id: stuckEventId,
        type: 'app_focus',
        windows_username: 'U'.repeat(280),
        app_name: 'App'.repeat(100),
        process_name: 'proc'.repeat(80),
        window_title: 'X'.repeat(2472),
        started_at: '2026-12-01T06:21:11.293Z',
        ended_at: '2026-12-01T06:21:20.293Z',
        duration_seconds: 9,
      },
    ];
    fs.writeFileSync(queueFile, JSON.stringify(stuckItems, null, 2), 'utf8');

    const testQueue = new ActivityQueue({ queueFile, rejectedFile });
    assert.strictEqual(testQueue.size(), 1, 'Rescued item must not be dropped');
    const rescued = testQueue.peek(1)[0];
    assert.strictEqual(rescued.client_event_id, stuckEventId, 'client_event_id must remain unchanged');
    assert.strictEqual(rescued.window_title.length, 500);
    assert.ok(rescued.window_title.endsWith('...'));
    assert.strictEqual(rescued.app_name.length, 255);
    assert.strictEqual(rescued.process_name.length, 255);
    assert.strictEqual(rescued.windows_username.length, 255);
    assert.ok(/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}[+-]\d{2}:\d{2}$/.test(rescued.started_at));
    assert.strictEqual(validateActivity(rescued).valid, true);
    console.log('✓ Test 2: ActivityQueue rescues oversized stuck items on load & preserves client_event_id');

    // 3. Per-item 422 rejection path (local validation catches poison pill & moves to rejected_activities.json)
    const poisonQueueFile = path.join(tmpDir, 'poison_queue.json');
    const poisonRejectedFile = path.join(tmpDir, 'poison_rejected.json');
    const poisonQueue = new ActivityQueue({ queueFile: poisonQueueFile, rejectedFile: poisonRejectedFile });

    poisonQueue.pushBatch([
      {
        client_event_id: 'valid-1',
        type: 'login',
        windows_username: 'alice',
        started_at: '2026-12-01T12:00:00+05:30',
      },
      {
        client_event_id: 'invalid-poison-pill',
        type: 'totally_invalid_type',
        windows_username: 'alice',
        started_at: '2026-12-01T12:01:00+05:30',
      },
      {
        client_event_id: 'valid-2',
        type: 'app_focus',
        windows_username: 'alice',
        app_name: 'Chrome',
        window_title: 'T'.repeat(700),
        started_at: '2026-12-01T12:02:00+05:30',
        ended_at: '2026-12-01T12:03:00+05:30',
        duration_seconds: 60,
      },
    ]);

    const uploadedBatches = [];
    const mockApi = {
      async activities(batch) {
        const badIndex = batch.findIndex((a) => a.type === 'totally_invalid_type' || a.window_title === 'FORCE_SERVER_422');
        if (badIndex !== -1) {
          const err = new Error('Validation failed');
          err.status = 422;
          err.data = {
            errors: {
              [`activities.${badIndex}.type`]: ['The selected type is invalid.'],
            },
          };
          throw err;
        }
        uploadedBatches.push(batch);
        return { accepted: batch.length, duplicates: 0 };
      },
    };

    const result = await flushActivityQueue(mockApi, poisonQueue, { logPrefix: '[Test]' });
    assert.strictEqual(result.accepted, 2, 'Remaining 2 valid items must upload');
    assert.strictEqual(result.rejected, 1, '1 invalid item must be rejected');
    assert.strictEqual(poisonQueue.size(), 0, 'Active queue must be empty after isolation');

    const rejectedRecords = JSON.parse(fs.readFileSync(poisonRejectedFile, 'utf8'));
    assert.strictEqual(rejectedRecords.length, 1);
    assert.strictEqual(rejectedRecords[0].activity.client_event_id, 'invalid-poison-pill');
    assert.ok(rejectedRecords[0].reason.includes('type must be one of'));
    assert.ok(rejectedRecords[0].rejected_at);
    console.log('✓ Test 3: Local 422 poison-pill moves unsendable item to rejected_activities.json and uploads valid items');

    // 4. Server-only 422 rejection path (passes local validation, rejected via server error index)
    poisonQueue.pushBatch([
      {
        client_event_id: 'valid-3',
        type: 'login',
        started_at: '2026-12-01T12:04:00+05:30',
      },
      {
        client_event_id: 'server-rejected-item',
        type: 'app_focus',
        window_title: 'FORCE_SERVER_422',
        started_at: '2026-12-01T12:05:00+05:30',
      },
    ]);

    const server422Result = await flushActivityQueue(mockApi, poisonQueue, { logPrefix: '[TestServer422]' });
    assert.strictEqual(server422Result.accepted, 1);
    assert.strictEqual(server422Result.rejected, 1);
    assert.strictEqual(poisonQueue.size(), 0);
    const updatedRejected = JSON.parse(fs.readFileSync(poisonRejectedFile, 'utf8'));
    assert.strictEqual(updatedRejected.length, 2);
    assert.strictEqual(updatedRejected[1].activity.client_event_id, 'server-rejected-item');
    console.log('✓ Test 4: Server-index 422 moves offending item to rejected_activities.json and uploads rest');

    // 5. WindowTracker and SessionMonitor truncate string fields, extract bare process_name, and filter system processes
    const wt = new WindowTracker(mockApi);
    wt.activeWinModule = {
      activeWindow: async () => ({
        title: 'W'.repeat(650),
        owner: { name: 'N'.repeat(300), path: 'C:\\Program Files\\App\\' + 'p'.repeat(300) + '.exe' },
      }),
    };
    const origPush = require('./queue').push;
    const pushedEvents = [];
    require('./queue').push = (item) => {
      pushedEvents.push(item);
      return item;
    };
    try {
      await wt.pollActiveWindow('U'.repeat(300));
      assert.ok(wt.currentActivity);
      assert.strictEqual(wt.currentActivity.window_title.length, 500);
      assert.strictEqual(wt.currentActivity.app_name.length, 255);
      assert.strictEqual(wt.currentActivity.process_name.length, 255);
      assert.strictEqual(wt.currentActivity.windows_username.length, 255);

      // Test bare executable extraction & no double .exe
      assert.strictEqual(
        extractProcessName({ name: 'Google Chrome', path: 'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe' }),
        'chrome.exe'
      );
      assert.strictEqual(
        extractProcessName({ name: 'Notepad.exe' }),
        'Notepad.exe'
      );
      assert.strictEqual(normalizeProcessName('SearchHost.exe.exe'), 'SearchHost.exe');

      // Test system process filtering in WindowTracker
      for (const sysProc of IGNORED_SYSTEM_PROCESSES) {
        assert.strictEqual(isIgnoredSystemProcess(sysProc), true);
      }
      wt.currentActivity = {
        client_event_id: 'prev-active-1',
        type: 'app_focus',
        app_name: 'Google Chrome',
        process_name: 'chrome.exe',
        window_title: 'Tab',
        started_at: '2026-12-01T12:00:00+05:30',
      };
      wt.activeWinModule = {
        activeWindow: async () => ({
          title: 'Windows Default Lock Screen',
          owner: { name: 'LockApp.exe', path: 'C:\\Windows\\SystemApps\\Microsoft.LockApp_cw5n1h2txyewy\\LockApp.exe' },
        }),
      };
      await wt.pollActiveWindow('thean');
      assert.strictEqual(wt.currentActivity, null, 'LockApp.exe must close prior activity and not start a new one');

      const sm = new SessionMonitor();
      sm.handleEvent({ event: 'session', type: 'logon', user: 'S'.repeat(300) });
      assert.strictEqual(pushedEvents[pushedEvents.length - 1].windows_username.length, 255);
      assert.ok(pushedEvents[pushedEvents.length - 1].windows_username.endsWith('...'));
      console.log('✓ Test 5: WindowTracker & SessionMonitor truncate, extract bare process_name, and filter system processes');
    } finally {
      require('./queue').push = origPush;
    }

    {
      const { SessionHelperAgent } = require('./session_helper_agent');
      const { validateHelperMessage } = require('./ipc_bridge');
      const helper = new SessionHelperAgent({ sessionId: 2, username: 'QA' });
      const messages = [];
      helper.send = (message) => {
        assert.strictEqual(validateHelperMessage(JSON.stringify(message)).ok, true);
        messages.push(message);
        return true;
      };
      let app = 'Notepad';
      helper.activeWinModule = { activeWindow: async () => ({ title: app, owner: { name: app, path: app + '.exe' } }) };
      await helper.pollActiveWindow();
      assert.strictEqual(messages.at(-1).activity.app_name, 'Notepad');
      helper.currentActivity._startedMs -= 4000;
      app = 'Calculator';
      await helper.pollActiveWindow();
      assert.strictEqual(messages.at(-2).type, 'activity');
      assert.strictEqual(messages.at(-2).activity.app_name, 'Notepad');
      assert.strictEqual(messages.at(-1).type, 'foreground');
      assert.strictEqual(messages.at(-1).activity.app_name, 'Calculator');
      helper.isLocked = true;
      await helper.pollActiveWindow();
      assert.strictEqual(messages.at(-1).activity, null);
      console.log('PASS: Windows foreground observations, closed usage intervals and lock clearing');
    }

    console.log('\n--- ALL ACTIVITY RESILIENCE TESTS PASSED ---');
  } finally {
    fs.rmSync(tmpDir, { recursive: true, force: true });
  }
}

runTests().catch((err) => {
  console.error('Test failed:', err);
  process.exit(1);
});
