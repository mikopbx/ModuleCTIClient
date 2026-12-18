<?php

namespace Modules\ModuleCTIClient\Lib;

final class SecurityMode
{
    public const STRICT = 'strict';
    public const LEGACY = 'legacy_compatible';

    public static function normalize(?string $value): string
    {
        return $value === self::LEGACY ? self::LEGACY : self::STRICT;
    }

    /**
     * Режим из строки настроек (toArray()). Нет ключа security_mode — legacy_compatible: так выглядит
     * строка версии без переключателя и строка при устаревшем кеше метаданных модели
     * (Redis помнит схему до обновления). Явно записанное значение — как normalize().
     */
    public static function ofSettings(array $settings): string
    {
        return array_key_exists('security_mode', $settings) ? self::normalize($settings['security_mode']) : self::LEGACY;
    }

    /**
     * Режим после установки/обновления модуля. Нет строки настроек (новая установка) или
     * строка без колонки security_mode (версия без переключателя) — legacy_compatible: режим
     * совместимости по умолчанию, strict включает только администратор. Колонка была — выбранный режим.
     */
    public static function modeForUpgrade(bool $rowExisted, bool $hadModeColumn, ?string $current): string
    {
        if (!$rowExisted || !$hadModeColumn) {
            return self::LEGACY;
        }
        return self::normalize($current);
    }

    public static function fromSubmission(?string $current, array $data, bool $fullForm): string
    {
        if (!$fullForm) { return self::normalize($current); }
        // Semantic UI отправляет unchecked-поле как false/пустую строку, а не всегда опускает его.
        $enabled = in_array($data['allow_legacy_clients'] ?? null,
            [true, 1, '1', 'on', 'true', self::LEGACY], true);
        return $enabled ? self::LEGACY : self::STRICT;
    }

    public static function allowsLegacy(?string $value): bool
    {
        return self::normalize($value) === self::LEGACY;
    }

    /**
     * Ключи nats.conf, зависящие от режима. strict запрещает legacy-подписи; legacy_compatible
     * Явно включает PIN-вход по NATS для старых Nightbird (legacy_nats_pin).
     */
    public static function natsConfigFlags(?string $value): array
    {
        if (self::allowsLegacy($value)) {
            return ['legacy_nats_pin' => 'true'];
        }
        return ['allow_legacy_auth' => 'false', 'legacy_unsigned' => 'false'];
    }
}
