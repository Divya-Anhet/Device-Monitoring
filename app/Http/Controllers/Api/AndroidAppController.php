<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\AndroidAppJobs;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class AndroidAppController extends Controller
{
    public function sync(Request $request, AndroidAppJobs $jobs): \Illuminate\Http\JsonResponse
    {
        $this->check($request);

        return response()->json(['command' => $jobs->poll($request->attributes->get('device'))])
            ->header('Cache-Control', 'no-store, private');
    }

    public function download(Request $request, int $command, AndroidAppJobs $jobs): \Symfony\Component\HttpFoundation\BinaryFileResponse
    {
        $this->check($request);

        return $jobs->download($request->attributes->get('device'), $command);
    }

    public function result(Request $request, int $command, AndroidAppJobs $jobs): \Illuminate\Http\Response
    {
        $this->check($request);
        $data = $request->validate([
            'reason' => ['required', Rule::in(['verified', 'integrity', 'protected', 'installer', 'interactive_required', 'state_mismatch'])],
            'installed' => ['required', 'boolean'], 'signer_matches' => ['required', 'boolean'],
            'version_code' => ['present', 'nullable', 'integer', 'min:1'],
            'suspended' => ['present', 'nullable', 'boolean'],
        ]);
        if ($data['suspended'] !== null) {
            $data['suspended'] = (bool) $data['suspended'];
        }
        $jobs->result($request->attributes->get('device'), $command, $data);

        return response()->noContent();
    }

    private function check(Request $request): void
    {
        abort_unless(config('android_management.enabled') && config('android_management.policies_enabled')
            && config('android_management.enterprise_apps_enabled'), 404);
        abort_unless($request->isSecure(), 403);
    }
}

