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
     * nats_password, иначе блокировка reverse-forward на VPS сочтёт АТС чужой. $currentOwnerId —
     * действующий id (currentTunnelOwnerId); вывод из $currentNats — только запасной путь.
     */
    public static function rotation(string $currentNats, string $currentOwnerId): array
    {
        return [
            'nats_password' => self::generate(),
            'tunnel_owner_id' => $currentOwnerId !== '' ? $currentOwnerId : self::tunnelOwnerId($currentNats),
        ];
    }

    /** Применяет rotation() к модели настроек (installDB, saveAction). */
    public static function applyRotation(object $settings, string $currentOwnerId): void
    {
        $rotation = self::rotation((string)($settings->nats_password ?? ''), $currentOwnerId);
        $settings->nats_password = $rotation['nats_password'];
        $settings->tunnel_owner_id = $rotation['tunnel_owner_id'];
    }

    /**
     * Миграция при установке/обновлении (installDB): создать отсутствующий service_secret,
     * в strict сменить слабый nats_password. В legacy_compatible nats_password не трогается.
     */
    public static function upgrade(object $settings, string $currentOwnerId): void
    {
        if ((string)($settings->service_secret ?? '') === '') {
            $settings->service_secret = self::generate();
        }
        if (self::needsNatsRotation((string)($settings->nats_password ?? ''), $settings->security_mode ?? null)) {
            self::applyRotation($settings, $currentOwnerId);
        }
    }

    /**
     * upgrade() с owner id, посчитанным так же, как в installDB, из значений самой модели.
     * $fallbackSeed — moduleUniqueID|remote base dir.
     */
    public static function upgradeForInstall(object $settings, string $fallbackSeed): void
    {
        self::upgrade($settings, self::currentTunnelOwnerId(
            (string)($settings->tunnel_owner_id ?? ''),
            (string)($settings->nats_password ?? ''),
            $fallbackSeed
        ));
    }

    /**
     * transferOldSettings: копирует в $settings значения старой строки $oldSettings (только по
     * существующим полям модели), затем заново применяет upgradeForInstall: старый md5
     * nats_password не должен откатывать ротацию, сделанную в installDB. В legacy_compatible
     * старый пароль сохраняется (он нужен старым клиентам), в strict — меняется, а owner id
     * фиксируется от копируемого значения. Старая строка без security_mode (версия до переключателя)
     * считается обновлением и получает legacy_compatible. $fallbackSeedFor($settings) — seed moduleUniqueID|remote base dir
     * по значениям после копирования (remote_bin_dir тоже мог прийти из старой строки).
     */
    public static function mergeOldSettings(object $settings, array $oldSettings, callable $fallbackSeedFor): void
    {
        $keys = [];
        foreach ($settings as $key => $value) {
            $keys[] = $key;
        }
        foreach ($keys as $key) {
            if (isset($oldSettings[$key])) {
                $settings->$key = $oldSettings[$key];
            }
        }
        // Настоящая старая строка — ассоциативный массив колонок. Пустой результат fetchOne ([] или (array)false = [false])
        // строкой не считается: это новая установка, и режим по умолчанию (strict) менять нельзя.
        $hasOldRow = false;
        foreach (array_keys($oldSettings) as $key) {
            if (is_string($key)) {
                $hasOldRow = true;
                break;
            }
        }
        // Старая строка без security_mode — версия без переключателя режима: остаёмся в legacy_compatible,
        // иначе обновление ротирует nats_password и оборвёт старых клиентов.
        if ($hasOldRow && !isset($oldSettings['security_mode'])) {
            $settings->security_mode = SecurityMode::LEGACY;
        }
        self::upgradeForInstall($settings, (string)$fallbackSeedFor($settings));
    }

    /**
     * Действующий owner id туннеля VPS (логика AmigoDaemons::getRemoteTunnelOwnerId): сохранённый
     * tunnel_owner_id, иначе вывод из nats_password, а без него — из $fallbackSeed
     * (moduleUniqueID|remote base dir).
     */
    public static function currentTunnelOwnerId(string $storedOwnerId, string $natsPassword, string $fallbackSeed): string
    {
        $storedOwnerId = trim($storedOwnerId);
        if ($storedOwnerId !== '') {
            return $storedOwnerId;
        }
        $seed = trim($natsPassword);
        if ($seed === '') {
            $seed = $fallbackSeed;
        }
        return self::tunnelOwnerId($seed);
    }

    /** Несекретный owner id блокировки туннеля VPS. */
    public static function tunnelOwnerId(string $seed): string
    {
        return substr(hash('sha256', 'cti-tunnel-owner-v1|' . $seed), 0, 32);
    }
}
