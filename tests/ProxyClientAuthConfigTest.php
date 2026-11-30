<?php
// PT-1166: proxy.json — аутентификация клиента proxy (:8002) через gnatsd verify, лимиты, роль proxy в service_users.
// Запуск: php tests/ProxyClientAuthConfigTest.php
namespace Phalcon\Di { class Injectable {} }
namespace MikoPBX\Core\System {
    class Util {
        static function mwMkdir($dir) { if (!is_dir($dir)) { mkdir($dir, 0700, true); } }
        static function sysLogMsg($ident, $message, $level = 4) { $GLOBALS['logged'][] = array($level, $message); }
    }
}
namespace {
spl_autoload_register(function ($name) {
    $prefix = 'Modules\\ModuleCTIClient\\Lib\\';
    if (strpos($name, $prefix) === 0) { require dirname(__DIR__) . '/Lib/' . substr($name, strlen($prefix)) . '.php'; }
});

use Modules\ModuleCTIClient\Lib\ServiceRoleCredentials;

$failures = array();
$logged = array();
function authCheck($ok, $message) { $GLOBALS['failures'][] = $ok ? null : $message; }
function authRemove($p) {
    if (!is_dir($p) || is_link($p)) { unlink($p); return; }
    foreach (scandir($p) as $f) { if ($f !== '.' && $f !== '..') { authRemove($p . '/' . $f); } } rmdir($p);
}
/**
 * Генерирует proxy.json для заданных настроек; возвращает [proxy-массив, proxy-сырой].
 * $proxyBinary — содержимое фейкового бинаря proxyd (по умолчанию с маркером PT-1166), null — бинаря нет.
 */
function authGenerateProxy($settings, $proxyBinary = 'Proxy-Authenticate cti-proxy-client-auth-v1') {
    $root = str_replace('\\', '/', sys_get_temp_dir()) . '/cti-proxy-auth-' . uniqid(); mkdir($root, 0700);
    $dirs = array();
    foreach (array('spoolDir', 'logDir', 'pidDir', 'confDir', 'binDir', 'moduleDir') as $key) { $dirs[$key] = $root . '/' . $key; mkdir($dirs[$key], 0700); }
    try {
        file_put_contents($dirs['binDir'] . '/gnatsd-cti', 'cti-device-v2 /pbx/auth/challenge/confirm allow_legacy_auth legacy_unsigned tls_port https_port security_mode service_users /pbx/proxy/verify');
        if ($proxyBinary !== null) { file_put_contents($dirs['binDir'] . '/proxyd', $proxyBinary); }
        file_put_contents($dirs['binDir'] . '/crmd', 'security_mode device enrollment required PIN authentication rate limit exceeded unknown security_mode');
        $r = new \ReflectionClass('Modules\\ModuleCTIClient\\Lib\\AmigoDaemons');
        $d = $r->newInstanceWithoutConstructor();
        $d->dirs = $dirs;
        $p = $r->getProperty('module_settings'); $p->setAccessible(true);
        $p->setValue($d, array_merge(array('debug_mode' => 0, 'nats_password' => str_repeat('a', 64)), $settings));
        $pair = $r->getProperty('tlsPair'); $pair->setAccessible(true);
        $pair->setValue($d, array('cert' => '/protected/exact/server.crt', 'key' => '/protected/exact/server.key'));
        $m = $r->getMethod('generateProxyConf'); $m->setAccessible(true); $m->invoke($d);
        $raw = file_get_contents($dirs['confDir'] . '/proxy.json');
        return array(json_decode($raw, true), $raw);
    } finally { authRemove($root); }
}

$secret = str_repeat('d', 64);
$expectedPassword = ServiceRoleCredentials::password($secret, 'proxy');

// Роль proxy — в списке ролей и в записях service_users nats.conf.
authCheck(in_array('proxy', ServiceRoleCredentials::ROLES, true), 'ROLES содержит proxy');
authCheck(strpos(ServiceRoleCredentials::natsUsersEntries($secret), ', proxy { pass: "' . $expectedPassword . '" }') !== false,
    'natsUsersEntries содержит proxy');
// nats.conf собирает service_users именно через natsUsersEntries (генерация nats.conf требует openssl — см. StrictConfigTest).
$src = file_get_contents(dirname(__DIR__) . '/Lib/AmigoDaemons.php');
authCheck(strpos($src, 'ServiceRoleCredentials::natsUsersEntries($serviceSecret)') !== false, 'nats.conf service_users строится из ролей');
authCheck(strpos($src, 'https_port: 8298') !== false, 'gnatsd слушает HTTPS 8298 (порт auth.url)');

// strict + service_secret: auth и лимиты.
list($proxy) = authGenerateProxy(array('security_mode' => 'strict', 'service_secret' => $secret));
authCheck(($proxy['security_mode'] ?? null) === 'strict', 'strict: security_mode');
authCheck(($proxy['auth'] ?? null) === array(
    'url' => 'https://127.0.0.1:8298/pbx/proxy/verify', 'user' => 'proxy', 'password' => $expectedPassword), 'strict: auth {url,user,password}');
authCheck(($proxy['max_tunnels'] ?? null) === 512 && ($proxy['max_tunnels_per_ip'] ?? null) === 64
    && ($proxy['tunnel_idle_timeout'] ?? null) === 900, 'strict: лимиты');

// strict без service_secret: auth не пишется.
list($proxy) = authGenerateProxy(array('security_mode' => 'strict', 'service_secret' => ''));
authCheck(($proxy['security_mode'] ?? null) === 'strict' && !array_key_exists('auth', $proxy), 'strict без service_secret: нет auth');

// legacy_compatible: нет auth, лимиты есть.
list($proxy, $raw) = authGenerateProxy(array('security_mode' => 'legacy_compatible', 'service_secret' => $secret));
authCheck(($proxy['security_mode'] ?? null) === 'legacy_compatible', 'legacy: security_mode');
authCheck(!array_key_exists('auth', $proxy) && strpos($raw, $expectedPassword) === false, 'legacy: нет auth и пароля в proxy.json');
authCheck(($proxy['max_tunnels'] ?? null) === 512 && ($proxy['max_tunnels_per_ip'] ?? null) === 64
    && ($proxy['tunnel_idle_timeout'] ?? null) === 900, 'legacy: лимиты');

// Старый бинарь proxy (без маркера cti-proxy-client-auth-v1) игнорирует auth: не пишем
// security_mode/auth, proxy остаётся legacy; предупреждение без секретов, лимиты остаются.
$logged = array();
list($proxy, $raw) = authGenerateProxy(array('security_mode' => 'strict', 'service_secret' => $secret), 'Proxy-Authenticate security_mode');
authCheck(!array_key_exists('security_mode', $proxy) && !array_key_exists('auth', $proxy) && strpos($raw, $expectedPassword) === false,
    'strict + старый proxy: нет security_mode и auth');
authCheck(($proxy['max_tunnels'] ?? null) === 512 && ($proxy['max_tunnels_per_ip'] ?? null) === 64
    && ($proxy['tunnel_idle_timeout'] ?? null) === 900, 'strict + старый proxy: лимиты');
authCheck(count($logged) === 1 && $logged[0][0] === LOG_WARNING && strpos($logged[0][1], 'proxyd') !== false
    && strpos($logged[0][1], $expectedPassword) === false && strpos($logged[0][1], $secret) === false, 'strict + старый proxy: одно предупреждение без секретов');
$logged = array();
list($proxy) = authGenerateProxy(array('security_mode' => 'strict', 'service_secret' => $secret), null);
authCheck(!array_key_exists('security_mode', $proxy) && !array_key_exists('auth', $proxy), 'strict + нет бинаря proxy: нет security_mode и auth');
$logged = array();
list($proxy) = authGenerateProxy(array('security_mode' => 'legacy_compatible', 'service_secret' => $secret), 'Proxy-Authenticate');
authCheck(!array_key_exists('security_mode', $proxy) && !array_key_exists('auth', $proxy) && !$logged, 'legacy + старый proxy: без security_mode и без предупреждения');

$failures = array_values(array_filter($failures));
if ($failures) { echo 'FAIL: ' . implode("\nFAIL: ", $failures) . "\n"; exit(1); }
echo "PASS ProxyClientAuthConfig\n";
}
