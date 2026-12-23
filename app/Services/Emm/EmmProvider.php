<?php

namespace App\Services\Emm;

interface EmmProvider
{
    public function name(): string;

    public function isConfigured(): bool;

    /**
     * Read-only verification of OAuth and API connectivity.
     *
     * @return array{ok: bool, message: string, device_count?: int}
     */
    public function checkConnection(): array;

    /**
     * @return array{ok: bool, devices: array<int, array<string, mixed>>, message?: string}
     */
    public function listDevices(): array;

    /**
     * @return array{ok: bool, profile_id?: string, message?: string}
     */
    public function createProfile(string $name, ?string $description = null): array;

    /**
     * @return array{ok: bool, message?: string}
     */
    public function addPasscodePayload(string $profileId, array $payload): array;

    /**
     * @return array{ok: bool, message?: string}
     */
    public function addRestrictionsPayload(string $profileId, array $payload): array;

    /**
     * @return array{ok: bool, message?: string}
     */
    public function addKioskPayload(string $profileId, array $payload): array;

    /**
     * @return array{ok: bool, message?: string}
     */
    public function publishProfile(string $profileId): array;

    /**
     * @return array{ok: bool, message?: string}
     */
    public function assignProfileToDevice(string $externalDeviceId, string $profileId): array;

    /**
     * @return array{ok: bool, message?: string}
     */
    public function assignProfileToGroup(string $externalGroupId, string $profileId): array;

    /**
     * @return array{ok: bool, groups: array<int, array<string, mixed>>, message?: string}
     */
    public function listGroups(): array;

    /**
     * @return array{ok: bool, message?: string}
     */
    public function removeProfileFromDevice(string $externalDeviceId, string $profileId): array;

    /**
     * @return array{ok: bool, profiles: array<int, array<string, mixed>>, message?: string}
     */
    public function getDeviceProfiles(string $externalDeviceId): array;

    /**
     * @param  array<int, string|int>  $appIds
     * @return array{ok: bool, message?: string}
     */
    public function installApps(string $externalDeviceId, array $appIds): array;

    /**
     * @param  array<int, string|int>  $appIds
     * @return array{ok: bool, message?: string}
     */
    public function uninstallApps(string $externalDeviceId, array $appIds): array;

    /**
     * @param  array<int, string|int>  $appGroupIds
     * @return array{ok: bool, message?: string}
     */
    public function blocklistAppsOnDevice(string $externalDeviceId, array $appGroupIds): array;

    /**
     * @param  array<int, string|int>  $appGroupIds
     * @return array{ok: bool, message?: string}
     */
    public function unblockAppsOnDevice(string $externalDeviceId, array $appGroupIds): array;

    /**
     * @return array{ok: bool, message?: string}
     */
    public function lockDevice(string $externalDeviceId): array;

    /**
     * @return array{ok: bool, message?: string}
     */
    public function wipeDevice(string $externalDeviceId, string $actionName = 'complete_wipe'): array;

    /**
     * @return array<string, array{supported: bool, status: string, note: string}>
     */
    public function supportedCapabilities(): array;
}
