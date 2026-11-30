<?php
namespace Modules\ModuleCTIClient\Lib;

/**
 * Ролевые креды демонов, модуля, authd и интеграции 1С в service_users gnatsd.
 *
 * gnatsd не доверяет loopback (ssh -R туннель monitord делает процессы VPS
 * Локальными): служебные HTTP-методы требуют Basic <роль>:<пароль>. Пароль
 * Детерминированно выводится из service_secret (PT-1159: независимый корень,
 * не nats_password), поэтому переживает регенерацию конфига. NATS-подключение
 * демонов не меняется (cti-service в userinfo mq.host); mq.user/mq.password —
 * только Basic к HTTP API.
 */
final class ServiceRoleCredentials
{
    public const ROLES = ['crmd', 'amid', 'chats', 'tg', 'max', 'module', 'proxy'];

    public static function password(string $serviceSecret, string $role): string
    {
        return hash('sha256', $serviceSecret . ':' . $role);
    }

    /** Роль authd — внутренний NATS-клиент gnatsd для /pbx/auth. */
    public static function authd(string $serviceSecret): string
    {
        return self::password($serviceSecret, 'authd');
    }

    /**
     * Креды клиента 1С (NATS-роль 1c-integration и HTTP-ключ 1c-http) для
     * страницы настроек и автонастройки. null — корень ещё не создан.
     */
    public static function integration(string $serviceSecret): ?array
    {
        if ($serviceSecret === '') {
            return null;
        }
        return [
            'nats_user' => '1c-integration',
            'nats_pass' => self::password($serviceSecret, '1c-integration'),
            'http_key' => self::password($serviceSecret, '1c-http'),
        ];
    }

    /** Записи service_users для nats.conf: `, crmd { pass: "..." } , ...`. */
    public static function natsUsersEntries(string $serviceSecret): string
    {
        $entries = '';
        foreach (self::ROLES as $role) {
            $entries .= ', ' . $role . ' { pass: "' . self::password($serviceSecret, $role) . '" } ';
        }
        return $entries;
    }

    /**
     * Блок mq конфига демона. Без service_secret user/password не пишутся —
     * Демон не шлёт Basic (как со старым конфигом).
     *
     * @param string $host
     * @param string $port
     */
    public static function queue($host, $port, string $serviceSecret, string $role): array
    {
        $mq = ['host' => $host, 'port' => $port];
        if ($serviceSecret !== '') {
            $mq['user'] = $role;
            $mq['password'] = self::password($serviceSecret, $role);
        }
        return $mq;
    }

    /** CURLOPT_USERPWD роли module для чтений /security/status и /varz. */
    public static function moduleUserPwd(string $serviceSecret): ?string
    {
        return $serviceSecret === '' ? null : 'module:' . self::password($serviceSecret, 'module');
    }
}
