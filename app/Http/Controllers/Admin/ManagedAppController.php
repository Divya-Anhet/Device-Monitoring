<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ManagedApp;
use App\Services\AuditLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class ManagedAppController extends Controller
{
    public function index(): View
    {
        $apps = ManagedApp::whereNull('organization_id')->with('creator')->orderBy('platform')->orderBy('name')->get();

        return view('admin.apps.index', compact('apps'));
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'platform' => ['required', 'string', Rule::in(['windows', 'android'])],
            'package_id' => [
                'required',
                'string',
                'max:191',
                function (string $attribute, mixed $value, \Closure $fail) {
                    if (ManagedApp::isProtectedAgentPackage((string) $value)) {
                        $fail('The monitoring agent package cannot be added to the managed app catalog.');
                    }
                },
            ],
            'version' => ['required', 'string', 'max:60'],
            'download_url' => ['required', 'url', 'max:2048', 'regex:/^https:\/\//i'],
            'sha256' => ['required', 'string', 'size:64', 'regex:/^[a-fA-F0-9]{64}$/'],
            'silent_args' => ['nullable', 'string', 'max:255'],
        ]);

        $app = ManagedApp::create([
            'name' => trim($data['name']),
            'platform' => $data['platform'],
            'package_id' => trim($data['package_id']),
            'version' => trim($data['version']),
            'download_url' => trim($data['download_url']),
            'sha256' => strtolower($data['sha256']),
            'silent_args' => $data['silent_args'] ? trim($data['silent_args']) : null,
            'created_by' => auth()->id(),
        ]);

        AuditLogger::log('managed_app.created', $app, [
            'name' => $app->name,
            'platform' => $app->platform,
            'package_id' => $app->package_id,
            'version' => $app->version,
        ]);

        return redirect()->route('admin.apps.index')->with('status', "Managed app '{$app->name}' added to catalog.");
    }

    public function destroy(ManagedApp $managedApp): RedirectResponse
    {
        abort_unless($managedApp->organization_id === null, 404);
        $meta = [
            'name' => $managedApp->name,
            'platform' => $managedApp->platform,
            'package_id' => $managedApp->package_id,
        ];
        $name = $managedApp->name;
        $managedApp->delete();

        AuditLogger::log('managed_app.deleted', null, $meta);

        return redirect()->route('admin.apps.index')->with('status', "Managed app '{$name}' removed from catalog.");
    }
}
