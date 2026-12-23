const fs = require('node:fs');
const path = require('node:path');
const { spawn } = require('node:child_process');

class RemoteSupport {
  constructor(api, options = {}) {
    this.api = api;
    this.invite = null;
    this.promptFn = options.promptFn || null;
    this.launchFn = options.launchFn || null;
  }

  get rustDeskPath() {
    if (process.platform !== 'win32' || !this.api.serverUrl.startsWith('https://')) return null;
    const roots = [process.env.ProgramFiles, process.env['ProgramFiles(x86)']].filter(Boolean);
    return roots.map(root => path.join(root, 'RustDesk', 'RustDesk.exe')).find(file => fs.existsSync(file)) || null;
  }

  async update(request) {
    const rustDesk = this.rustDeskPath;
    if (!rustDesk || !Number.isSafeInteger(request?.id) || request.id <= 0 || request.seconds_remaining <= 0) {
      this.invite?.controller.abort();
      this.invite = null;
      return;
    }
    if (this.invite?.id !== request.id) {
      this.invite?.controller.abort();
      this.invite = { id: request.id, controller: new AbortController() };
    }
    const invite = this.invite;
    if (invite.busy || invite.complete) return;
    invite.busy = true;
    try {
      if (invite.allow === undefined) {
        invite.allow = await this.prompt(request, invite.controller.signal);
      }
      if (invite.controller.signal.aborted || invite.allow === null) {
        invite.complete = true;
        return;
      }
      const result = await this.api.request(`/remote-support/${invite.id}/respond`, {
        method: 'POST', body: JSON.stringify({ allow: invite.allow }),
      });
      invite.complete = true;
      if (!invite.controller.signal.aborted && invite.allow && result?.status === 'approved') {
        if (typeof this.launchFn === 'function') {
          this.launchFn(rustDesk);
        } else {
          const native = spawn(rustDesk, [], { detached: true, stdio: 'ignore' });
          native.on('error', () => {});
          native.unref();
        }
      }
    } catch (error) {
      if ([401, 403, 404, 409, 422].includes(error.status)) invite.complete = true;
      throw error;
    } finally {
      invite.busy = false;
    }
  }

  prompt(request, signal) {
    if (typeof this.promptFn === 'function') {
      return this.promptFn(request, signal);
    }
    return new Promise(resolve => {
      const seconds = Math.max(1, Math.min(180, Math.floor(request.seconds_remaining)));
      const child = spawn('powershell.exe', [
        '-NoProfile', '-STA', '-File', path.join(__dirname, 'screen_consent.ps1'),
        '-RemoteSupport', '-TimeoutSeconds', String(seconds),
      ], {
        env: { ...process.env, DEVICE_AGENT_SUPPORT_REQUESTER: request.requested_by_name || 'Administrator' },
        stdio: ['ignore', 'pipe', 'ignore'], windowsHide: true, signal,
      });
      let response = '';
      child.stdout.on('data', data => { response += data.toString(); });
      const timeout = setTimeout(() => child.kill(), (seconds + 5) * 1000);
      child.on('error', () => { clearTimeout(timeout); resolve(null); });
      child.on('close', code => {
        clearTimeout(timeout);
        const decision = response.trim();
        resolve(code === 0 && ['ALLOW', 'DENY'].includes(decision) ? decision === 'ALLOW' : null);
      });
    });
  }
}

module.exports = { RemoteSupport };
