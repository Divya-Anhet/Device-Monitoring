<?php

namespace App\Services;

use App\Models\AuditLog;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Request;

class AuditLogger
{
    /**
     * Write an audit log entry.
     *
     * @param string $action
     * @param Model|array|null $target
     * @param array $meta
     * @return AuditLog
     */
    public static function log(string $action, mixed $target = null, array $meta = []): AuditLog
    {
        $userId = Auth::id();
        $ip = Request::ip();

        $targetType = null;
        $targetId = null;

        if ($target instanceof Model) {
            $targetType = get_class($target);
            $targetId = $target->getKey();
        } elseif (is_array($target)) {
            $targetType = $target['type'] ?? null;
            $targetId = $target['id'] ?? null;
        }

        return AuditLog::create([
            'user_id' => $userId,
            'action' => $action,
            'target_type' => $targetType,
            'target_id' => $targetId,
            'ip_address' => $ip,
            'meta' => ! empty($meta) ? $meta : null,
            'created_at' => now(),
        ]);
    }
}
