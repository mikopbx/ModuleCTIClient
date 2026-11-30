<?php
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
    // Стаб модели настроек: findFirst() отдаёт то, что задано в $next, save() запоминает значение.
    class ModuleCTIClient {
        public static $next = false;
        public $nats_password = '';
        public $service_secret = '';
        public $saved = false;
        static function findFirst() { return self::$next; }
        function save() { $this->saved = true; return true; }
    }
}
namespace {
define('CTI_TLS_TESTING', true);
spl_autoload_register(function ($name) {
    $prefix = 'Modules\\ModuleCTIClient\\Lib\\';
    if (strpos($name, $prefix) === 0) { require dirname(__DIR__) . '/Lib/' . substr($name, strlen($prefix)) . '.php'; }
});
if (!extension_loaded('openssl')) { echo "SKIP NatsConfEmptyPassword: OpenSSL unavailable\n"; return; }

$r = new ReflectionClass('Modules\\ModuleCTIClient\\Lib\\AmigoDaemons');
$d = $r->newInstanceWithoutConstructor();
$dir = sys_get_temp_dir() . '/cti-nats-empty-pass-' . uniqid(); mkdir($dir, 0700);
$dirs = array();
foreach (array('spoolDir','logDir','pidDir','confDir','binDir','moduleDir') as $key) { $dirs[$key] = $dir . '/' . $key; mkdir($dirs[$key], 0700); }
$d->dirs = $dirs;
$p = $r->getProperty('mikoPBXConfig'); $p->setAccessible(true); $p->setValue($d, new \MikoPBX\Core\System\MikoPBXConfig());
function invokeGenerator($object, $name) { $m = new ReflectionMethod($object, $name); $m->setAccessible(true); $m->invoke($object); }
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
    $nats = $dirs['confDir'] . '/nats.conf';
    $settings = array('cti_tls_hostname' => 'pbx.test', 'security_mode' => 'strict', 'debug_mode' => 0, 'nats_password' => '', 'auto_settings_mode' => 1, 'web_service_mode' => 0, 'saaskey' => 'synthetic');

    // Кейс 1: модель найдена, save() успешен — пароль сгенерирован и сохранён в модель.
    $model = new \Modules\ModuleCTIClient\Models\ModuleCTIClient();
    \Modules\ModuleCTIClient\Models\ModuleCTIClient::$next = $model;
    setGeneratorSettings($d, $settings);
    file_put_contents($nats, 'previous-nats');
    try { invokeGenerator($d, 'generateNatsConf'); } catch (\Throwable $e) { $failures[] = 'found: unexpected ' . get_class($e) . ': ' . $e->getMessage(); }
    $text = file_get_contents($nats);
    if (!preg_match('/nats_password: "([a-f0-9]{64})"/', $text, $m)) { $failures[] = 'found: nats_password not written to nats.conf'; }
    elseif ($model->nats_password !== $m[1] || !$model->saved) { $failures[] = 'found: model did not receive the same password'; }

    // Кейсы 2-3: модели нет (null / false) — отказ без публикации конфига.
    foreach (array('null' => null, 'false' => false) as $label => $missing) {
        \Modules\ModuleCTIClient\Models\ModuleCTIClient::$next = $missing;
        setGeneratorSettings($d, $settings);
        file_put_contents($nats, 'previous-nats');
        $message = null;
        try { invokeGenerator($d, 'generateNatsConf'); }
        catch (\RuntimeException $e) { $message = $e->getMessage(); }
        catch (\Throwable $e) { $failures[] = "$label: wrong exception " . get_class($e) . ': ' . $e->getMessage(); continue; }
        if ($message !== 'Cannot persist NATS setup password') { $failures[] = "$label: expected RuntimeException, got " . var_export($message, true); }
        if (file_get_contents($nats) !== 'previous-nats') { $failures[] = "$label: nats.conf was modified"; }
    }
    if ($failures) { throw new \Exception(implode("\n", $failures)); }
    echo "PASS NatsConfEmptyPassword\n";
} finally {
    $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $file) { $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname()); }
    rmdir($dir);
}
}
