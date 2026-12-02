<?php

namespace Modules\ModuleCTIClient\Lib;

final class MessengerProvisioning
{
    /** Пустая строка отключает доступ; null означает ошибку в настройке. */
    public static function normalize($value): ?string
    {
        if (!is_string($value) || strlen($value) > 4096) {
            return null;
        }
        $entries = preg_split('/[\s,]+/', trim($value), -1, PREG_SPLIT_NO_EMPTY);
        $addresses = [];
        foreach ($entries as $entry) {
            if (filter_var($entry, FILTER_VALIDATE_IP) === false) {
                return null;
            }
            $packed = inet_pton($entry);
            if (substr($packed, 0, 12) === str_repeat("\0", 10) . "\xff\xff") {
                $packed = substr($packed, 12);
            }
            $first = ord($packed[0]);
            $second = ord($packed[1]);
            if ((strlen($packed) === 4 && ($packed === "\0\0\0\0" || $packed === "\xff\xff\xff\xff"
                    || $first === 127 || ($first === 169 && $second === 254) || ($first >= 224 && $first <= 239)))
                || (strlen($packed) === 16 && ($packed === str_repeat("\0", 16)
                    || $packed === str_repeat("\0", 15) . "\x01" || $first === 255
                    || ($first === 254 && ($second & 192) === 128)))) {
                return null;
            }
            $addresses[inet_ntop($packed)] = true;
        }
        return implode(', ', array_keys($addresses));
    }

    public static function configLines(string $binary, $allowlist, callable $getToken): string
    {
        // При обновлении PHP раньше бинаря не даём старому gnatsd незнакомые параметры.
        if (!BinaryCapabilities::containsAll($binary, ['messenger_manager_token', 'messenger_legacy_ips'])) {
            return '';
        }
        $token = $getToken();
        if (!is_string($token) || !preg_match('/\A[0-9a-f]{64}\z/', $token)) {
            return '';
        }
        $normalized = self::normalize($allowlist) ?? '';
        $addresses = $normalized === '' ? [] : explode(', ', $normalized);
        return 'messenger_manager_token: "' . $token . '"' . "\n"
            . 'messenger_legacy_ips: ' . json_encode($addresses) . "\n";
    }
}
