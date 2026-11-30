<?php
// PT-1159: обновлённая установка со слабым nats_password и без service_secret —
// generateNatsConf создаёт и сохраняет service_secret, а nats.conf и конфиги демонов
// получают креды ролей от него, а не от nats_password.
// Запуск: php tests/ServiceSecretMigrationTest.php
namespace Phalcon\Di { class Injectable {} }
namespace MikoPBX\Common\Models {
    class PbxExtensionModules { static function findFirstByUniqid($id) { return false; } }
    class PbxSettings { static function getValueByKey($key) { return '80'; } }
}
namespace MikoPBX\Core\System {
    class Util { static function mwMkdir($dir) { if (!is_dir($dir)) { mkdir($dir, 0700, true); } } }
    class MikoPBXConfig { function getGeneralSettings($key) { return 'synthetic-license'; } }
}
namespace Modules\ModuleCTIClient\Lib {
    class PbxCertificateSource { static function read() { return array('state' => 'absent'); } }
}
namespace Modules\ModuleCTIClient\Models {
    // Стаб модели настроек: findFirst() отдаёт $next, save() запоминает факт записи.
    class ModuleCTIClient {
        public static $next = false;
        public $nats_password = '';
        public $service_secret = '';
        public $saves = 0;
        static function findFirst() { return self::$next; }
        function save() { $this->saves++; return true; }
    }
}
namespace {
define('CTI_TLS_TESTING', true);
spl_autoload_register(function ($name) {
    $prefix = 'Modules\\ModuleCTIClient\\Lib\\';
    if (strpos($name, $prefix) === 0) { require dirname(__DIR__) . '/Lib/' . substr($name, strlen($prefix)) . '.php'; }
});
if (!extension_loaded('openssl')) { echo "SKIP ServiceSecretMigration: OpenSSL unavailable\n"; return; }

use Modules\ModuleCTIClient\Lib\ServiceRoleCredentials;

$r = new ReflectionClass('Modules\\ModuleCTIClient\\Lib\\AmigoDaemons');
$d = $r->newInstanceWithoutConstructor();
$dir = sys_get_temp_dir() . '/cti-service-secret-' . uniqid(); mkdir($dir, 0700);
$dirs = array();
foreach (array('spoolDir','logDir','pidDir','confDir','binDir','moduleDir') as $key) { $dirs[$key] = $dir . '/' . $key; mkdir($dirs[$key], 0700); }
$d->dirs = $dirs;
$p = $r->getProperty('mikoPBXConfig'); $p->setAccessible(true); $p->setValue($d, new \MikoPBX\Core\System\MikoPBXConfig());
function invokeGenerator($object, $name) { $m = new ReflectionMethod($object, $name); $m->setAccessible(true); return $m->invoke($object); }
function setGeneratorSettings($object, $settings) { $p = new ReflectionProperty($object, 'module_settings'); $p->setAccessible(true); $p->setValue($object, $settings); }

$failures = array();
try {
    file_put_contents($dirs['binDir'] . '/gnatsd-cti', 'cti-device-v2 /pbx/auth/challenge/confirm allow_legacy_auth legacy_unsigned tls_port https_port security_mode service_users /pbx/proxy/verify');
    file_put_contents($dirs['binDir'] . '/crmd', 'security_mode device enrollment required PIN authentication rate limit exceeded unknown security_mode');
    $pairDir = $dirs['moduleDir'] . '/etc/ssl';
    mkdir($pairDir, 0700, true);
    if (!\Modules\ModuleCTIClient\Lib\TlsCertificate::ensure($pairDir . '/gnatsd.crt', $pairDir . '/gnatsd.key', 'pbx.test', 0640)) {
        throw new \Exception('synthetic pair fixture');
    }
    $weakNats = md5('2019-03-01 12:00:00:000000');
    $model = new \Modules\ModuleCTIClient\Models\ModuleCTIClient();
    $model->nats_password = $weakNats;
    \Modules\ModuleCTIClient\Models\ModuleCTIClient::$next = $model;
    setGeneratorSettings($d, array('cti_tls_hostname' => 'pbx.test', 'security_mode' => 'strict', 'debug_mode' => 0,
        'nats_password' => $weakNats, 'service_secret' => '', 'auto_settings_mode' => 1, 'web_service_mode' => 0, 'saaskey' => 'synthetic'));

    invokeGenerator($d, 'generateNatsConf');
    invokeGenerator($d, 'generateCrmdConf');

    $secret = (string)$model->service_secret;
    if (!preg_match('/^[a-f0-9]{64}$/D', $secret) || $model->saves < 1) { $failures[] = 'service_secret not generated and persisted to the model'; }
    $text = (string)file_get_contents($dirs['confDir'] . '/nats.conf');
    $json = json_decode((string)file_get_contents($dirs['confDir'] . '/crm.json'), true);
    if (strpos($text, $secret) !== false) { $failures[] = 'service_secret written to nats.conf as is'; }
    if (!preg_match('/crmd \{ pass: "([a-f0-9]{64})" \}/', $text, $m)) {
        $failures[] = 'nats.conf: crmd role missing';
    } else {
        $pass = $m[1];
        if (($json['mq']['password'] ?? null) !== $pass) { $failures[] = 'crm.json mq.password differs from nats.conf crmd pass'; }
        if ($pass !== hash('sha256', $secret . ':crmd')) { $failures[] = 'crmd pass not derived from service_secret'; }
        if ($pass === hash('sha256', $weakNats . ':crmd')) { $failures[] = 'crmd pass still derived from nats_password'; }
    }
    $integration = ServiceRoleCredentials::integration($secret);
    if (!preg_match('/integration_secret: "([a-f0-9]{64})"/', $text, $m) || $integration === null || $m[1] !== $integration['http_key']) {
        $failures[] = 'integration_secret not equal to integration(service_secret).http_key';
    }
    if ($integration === null || strpos($text, '1c-integration { pass: "' . $integration['nats_pass'] . '" }') === false) {
        $failures[] = '1c-integration pass not derived from service_secret';
    }
    if (strpos($text, 'authd { pass: "' . ServiceRoleCredentials::authd($secret) . '" }') === false) {
        $failures[] = 'authd pass not derived from service_secret';
    }

    // Модели нет — отказ без публикации nats.conf (тот же контракт, что у nats_password).
    \Modules\ModuleCTIClient\Models\ModuleCTIClient::$next = null;
    setGeneratorSettings($d, array('cti_tls_hostname' => 'pbx.test', 'security_mode' => 'strict', 'debug_mode' => 0,
        'nats_password' => str_repeat('a', 64), 'service_secret' => '', 'auto_settings_mode' => 1, 'web_service_mode' => 0, 'saaskey' => 'synthetic'));
    file_put_contents($dirs['confDir'] . '/nats.conf', 'previous-nats');
    $message = null;
    try { invokeGenerator($d, 'generateNatsConf'); } catch (\RuntimeException $e) { $message = $e->getMessage(); }
    if ($message !== 'Cannot persist service secret') { $failures[] = 'missing model: expected RuntimeException, got ' . var_export($message, true); }
    if (file_get_contents($dirs['confDir'] . '/nats.conf') !== 'previous-nats') { $failures[] = 'missing model: nats.conf was modified'; }

    // Гонка: в БД уже другой service_secret (его выдал параллельный installDB/воркер) —
    // не перезаписываем и не публикуем nats.conf с иным корнем (fail-closed).
    $other = str_repeat('f', 64);
    $model = new \Modules\ModuleCTIClient\Models\ModuleCTIClient();
    $model->nats_password = str_repeat('a', 64);
    $model->service_secret = $other;
    \Modules\ModuleCTIClient\Models\ModuleCTIClient::$next = $model;
    setGeneratorSettings($d, array('cti_tls_hostname' => 'pbx.test', 'security_mode' => 'strict', 'debug_mode' => 0,
        'nats_password' => str_repeat('a', 64), 'service_secret' => '', 'auto_settings_mode' => 1, 'web_service_mode' => 0, 'saaskey' => 'synthetic'));
    file_put_contents($dirs['confDir'] . '/nats.conf', 'previous-nats');
    $message = null;
    try { invokeGenerator($d, 'generateNatsConf'); } catch (\RuntimeException $e) { $message = $e->getMessage(); }
    if ($message !== 'Cannot persist service secret') { $failures[] = 'existing secret in DB: expected RuntimeException, got ' . var_export($message, true); }
    if (file_get_contents($dirs['confDir'] . '/nats.conf') !== 'previous-nats') { $failures[] = 'existing secret in DB: nats.conf was modified'; }
    if ($model->service_secret !== $other || $model->saves !== 0) { $failures[] = 'existing secret in DB: stored service_secret was overwritten'; }

    // Owner id туннеля VPS: сохранённый tunnel_owner_id важнее вывода из nats_password.
    setGeneratorSettings($d, array('nats_password' => str_repeat('b', 64), 'tunnel_owner_id' => 'persisted-owner'));
    if (invokeGenerator($d, 'getRemoteTunnelOwnerId') !== 'persisted-owner') { $failures[] = 'tunnel_owner_id not preferred'; }
    setGeneratorSettings($d, array('nats_password' => str_repeat('b', 64), 'tunnel_owner_id' => ''));
    if (invokeGenerator($d, 'getRemoteTunnelOwnerId') !== substr(hash('sha256', 'cti-tunnel-owner-v1|' . str_repeat('b', 64)), 0, 32)) {
        $failures[] = 'legacy owner id formula changed';
    }

    if ($failures) { throw new \Exception(implode("\n", $failures)); }
    echo "PASS ServiceSecretMigration: service_secret persisted, nats.conf and crm.json roles from it, tunnel owner id stable\n";
} finally {
    $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $file) { $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname()); }
    rmdir($dir);
}
}
