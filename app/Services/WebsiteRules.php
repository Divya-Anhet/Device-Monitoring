<?php

namespace App\Services;

use Illuminate\Validation\ValidationException;

class WebsiteRules
{
    public static function parse(string $input): array
    {
        // Require ASCII DNS names. Require administrators to enter a reviewed A-label for IDNs.
        if (! preg_match('~\Ahttps://(\*\.)?([a-z0-9.-]+)(?::([0-9]{1,5}))?(/[^?#]*)?\z~iD', trim($input), $parts)) {
            throw ValidationException::withMessages(['rules' => 'Use HTTPS with a DNS hostname, optional port and literal path.']);
        }
        $host = strtolower($parts[2]);
        $port = ($parts[3] ?? '') === '' ? null : (int) $parts[3];
        $path = $parts[4] ?? null;
        if (! filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
            || ! preg_match('/\.[a-z][a-z0-9-]*$/D', $host)
            || ($port !== null && ($port < 1 || $port > 65535))
            || ($path !== null && (! preg_match('!\A/[a-zA-Z0-9/_~.\-]*\z!D', $path)
                || preg_match('~(?:^|/)\.{1,2}(?:/|$)~', $path) || str_contains($path, '//')))) {
            throw ValidationException::withMessages(['rules' => 'Invalid hostname, port or literal path. Encoded paths and dot segments are unsupported.']);
        }

        return ['host' => $host, 'subdomains' => $parts[1] !== '', 'port' => $port, 'path' => $path];
    }

    public static function format(array $rule): string
    {
        return 'https://'.($rule['subdomains'] ? '*.' : '').$rule['host']
            .($rule['port'] !== null ? ':'.$rule['port'] : '').($rule['path'] ?? '');
    }
}
