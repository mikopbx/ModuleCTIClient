<?php

namespace Modules\ModuleCTIClient\Lib;

/**
 * PT-1159: независимый корень служебных кредов (service_secret) и ротация nats_password.
 *
 * Пароли ролей (authd, 1c-integration, 1c-http, роли демонов) выводятся из service_secret,
 * а не из nats_password: на обновлённых установках nats_password мог быть md5(date)
 * и утекать в старых кодах автонастройки.
 */
final class ServiceSecret
{
    public static function generate(): string
    {
        return bin2hex(random_bytes(32));
    }

    /** Контракт NatsPassword::ensure: пусто → новый корень, $persist !== true → RuntimeException. */
    public static function ensure(string $current, callable $persist): string
    {
        $current = trim($current);
        if ($current !== '') { return $current; }
        $generated = self::generate();
        if ($persist($generated) !== true) {
            throw new \RuntimeException('Cannot persist service secret');
        }
        return $generated;
    }

    /** Слабый (не 64 hex) непустой nats_password в strict меняется при обновлении модуля. */
    public static function needsNatsRotation(string $natsPassword, ?string $securityMode): bool
    {
        return SecurityMode::normalize($securityMode) === SecurityMode::STRICT
            && $natsPassword !== ''
            && !preg_match('/^[a-f0-9]{64}$/D', $natsPassword);
    }

    /** Переход legacy_compatible → strict отзывает nats_password, известный старым клиентам. */
    public static function shouldRotateOnSave(?string $oldMode, string $newMode): bool
    {
        return SecurityMode::normalize($oldMode) === SecurityMode::LEGACY && $newMode === SecurityMode::STRICT;
    }

    /**
     * Новые значения полей модели при ротации. Owner id туннеля VPS фиксируется до смены
     * nats_password, иначе блокировка reverse-forward на VPS сочтёт АТС чужой.
     */
    public static function rotation(string $currentNats, string $currentOwnerId): array
    {
        return [
            'nats_password' => self::generate(),
            'tunnel_owner_id' => $currentOwnerId !== '' ? $currentOwnerId : self::tunnelOwnerId($currentNats),
        ];
    }

    /** Несекретный owner id блокировки туннеля VPS (формула getRemoteTunnelOwnerId). */
    public static function tunnelOwnerId(string $seed): string
    {
        return substr(hash('sha256', 'cti-tunnel-owner-v1|' . $seed), 0, 32);
    }
}
