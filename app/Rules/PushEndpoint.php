<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A push subscription's endpoint: an https address of a known push service (config
 * webpush.endpoint_hosts). The server sends each push as a POST to this address, so anything else
 * would let a user make the server call internal hosts.
 */
class PushEndpoint implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! static::allows($value)) {
            $fail(__('This is not a push service address.'));
        }
    }

    public static function allows(string $endpoint): bool
    {
        $parts = parse_url($endpoint);

        if (! is_array($parts) || strtolower($parts['scheme'] ?? '') !== 'https'
            || isset($parts['user']) || isset($parts['pass'])
            || (isset($parts['port']) && (int) $parts['port'] !== 443)) {
            return false;
        }

        $host = strtolower(rtrim($parts['host'] ?? '', '.'));
        if ($host === '') {
            return false;
        }

        foreach ((array) config('webpush.endpoint_hosts', []) as $allowed) {
            $allowed = strtolower(trim((string) $allowed));
            if ($allowed === '') {
                continue;
            }
            if (str_starts_with($allowed, '*.')
                ? str_ends_with($host, substr($allowed, 1))
                : $host === $allowed) {
                return true;
            }
        }

        return false;
    }
}
