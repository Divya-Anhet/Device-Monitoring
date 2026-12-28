<?php

namespace App\Console\Commands;

use App\Models\AndroidManagementEnrollment;
use App\Models\Device;
use App\Models\User;
use App\Services\AndroidManagementAuthorization;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use DomainException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class AuthorizeAndroidManagement extends Command
{
    protected $signature = 'android-management:authorize {organization} {admin-email} {device-uid}';

    protected $description = 'Bind an existing Android device and a Super Admin to a management organization';

    public function handle(AndroidManagementAuthorization $authorization): int
    {
        if (! config('android_management.enabled')) {
            $this->error('Android management is disabled.');

            return self::FAILURE;
        }

        $name = trim($this->argument('organization'));
        $admin = User::where('email', $this->argument('admin-email'))->first();
        if ($name === '' || mb_strlen($name) > 120 || ! $admin?->isSuperAdmin()) {
            $this->error('Provide an organization name of 1?120 characters and an existing Super Admin email.');

            return self::FAILURE;
        }

        try {
            DB::transaction(function () use ($admin, $name, $authorization) {
                $device = Device::where('device_uid', $this->argument('device-uid'))->lockForUpdate()->first();
                if (! $device || $device->platform !== 'android') {
                    throw new DomainException('Select an existing Android device.');
                }

                DB::table('android_management_organizations')->insertOrIgnore(['id' => (string) Str::uuid(), 'name' => $name]);
                $organizationId = DB::table('android_management_organizations')->where('name', $name)->value('id');
                $management = AndroidManagementEnrollment::find($device->id);
                if ($management && $management->organization_id !== $organizationId) {
                    throw new DomainException('This device already belongs to a different management organization.');
                }

                DB::table('android_management_memberships')->insertOrIgnore([
                    'organization_id' => $organizationId, 'user_id' => $admin->id,
                ]);
                $authorization->authorize($device, $admin, $organizationId, 'console');
            });
        } catch (DomainException|HttpExceptionInterface $error) {
            $this->error($error->getMessage());

            return self::FAILURE;
        }

        $this->info('Android management authorization saved. Issue the enrollment ticket through the dashboard.');

        return self::SUCCESS;
    }
}
