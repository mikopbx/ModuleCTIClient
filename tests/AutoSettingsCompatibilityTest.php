<?php
namespace MikoPBX\AdminCabinet\Controllers { class BaseController { public $request; } }
namespace Phalcon\Mvc\Model { class Resultset { const HYDRATE_ARRAYS = 1; } }
namespace MikoPBX\Common\Models {
    class LanInterfaces { static function find($options) { return array(array('ipaddr' => '192.0.2.10')); } }
}
namespace Modules\ModuleCTIClient\Models {
    class ModuleCTIClient { public $nats_password; public $service_secret; public $security_mode; }
}
namespace {
require dirname(__DIR__) . '/Lib/SecurityMode.php';
require dirname(__DIR__) . '/Lib/ServiceRoleCredentials.php';
require dirname(__DIR__) . '/App/Controllers/ModuleCTIClientController.php';
class AutoSettingsRequest { function getServerAddress() { return '192.0.2.10'; } }
$r = new \ReflectionClass('Modules\\ModuleCTIClient\\App\\Controllers\\ModuleCTIClientController');
$c = $r->newInstanceWithoutConstructor(); $c->request = new AutoSettingsRequest();
$m = $r->getMethod('autoSettingsValue'); $m->setAccessible(true);
// Код строится от кредов integration(service_secret), как в indexAction.
function autoSettings($c, $m, $data) {
    return $m->invoke($c, $data, \Modules\ModuleCTIClient\Lib\ServiceRoleCredentials::integration((string)$data->service_secret));
}
$master = 'synthetic-master-not-for-export';
// PT-1159: креды интеграции выводятся из service_secret, корень тоже не экспортируется.
$root = 'synthetic-service-secret-not-for-export';
$fixtures = array();
foreach (array('legacy_compatible', 'strict', '', 'unknown', null) as $mode) {
    $data = new \Modules\ModuleCTIClient\Models\ModuleCTIClient();
    $data->nats_password = $master; $data->service_secret = $root; $data->security_mode = $mode;
    $encoded = autoSettings($c, $m, $data);
    $json = base64_decode($encoded, true); $code = json_decode($json, true);
    if (!is_array($code) || $code['pbx'] !== 'mikopbx' || !is_array($code['ipset'])) {
        throw new \Exception('Code structure incompatible');
    }
    if (strpos($json, $master) !== false || strpos($json, $root) !== false) { throw new \Exception('Master secret exported'); }
    if (array_keys($code) !== array_values(array_filter(array('nats_login', 'nats_pass', 'http_key', 'ipset', 'pbx',
            $mode === 'legacy_compatible' ? 'nats_password' : null)))) {
        throw new \Exception('Code key order changed: ' . implode(',', array_keys($code)));
    }
    if ($code['nats_login'] !== '1c-integration'
        || $code['nats_pass'] !== hash('sha256', $root . ':1c-integration')
        || $code['http_key'] !== hash('sha256', $root . ':1c-http')) {
        throw new \Exception('Modern credentials not derived from service_secret');
    }
    if ($code['nats_pass'] === hash('sha256', $master . ':1c-integration') || $code['http_key'] === hash('sha256', $master . ':1c-http')) {
        throw new \Exception('Credentials still derived from nats_password');
    }
    if ($mode === 'legacy_compatible') {
        // Поля, которые старый BSL-parser читает без проверки существования.
        if (!isset($code['nats_password']) || $code['nats_password'] !== $code['http_key']) {
            throw new \Exception('Legacy required nats_password field missing or not scoped');
        }
        $fixtures['legacy'] = $encoded;
    } elseif (array_key_exists('nats_password', $code)) {
        throw new \Exception('Legacy field present outside explicit legacy');
    } elseif ($mode === 'strict') { $fixtures['strict'] = $encoded; }
}
// Не заданный параметр модели должен остаться strict по умолчанию.
$data = new \Modules\ModuleCTIClient\Models\ModuleCTIClient(); $data->nats_password = $master; $data->service_secret = $root;
$code = json_decode(base64_decode(autoSettings($c, $m, $data)), true);
if (array_key_exists('nats_password', $code)) { throw new \Exception('Missing mode enabled legacy'); }
// Пустой корень (до первой генерации конфигов): код не строится — на странице пустое поле,
// неполный код без кредов 1С не показывается ни в одном режиме.
foreach (array('legacy_compatible', 'strict', null) as $mode) {
    foreach (array('', null) as $emptyRoot) {
        $data = new \Modules\ModuleCTIClient\Models\ModuleCTIClient();
        $data->nats_password = $master; $data->service_secret = $emptyRoot; $data->security_mode = $mode;
        if (autoSettings($c, $m, $data) !== '') { throw new \Exception('Empty root: auto settings code must be empty'); }
    }
}
$ctl = file_get_contents(dirname(__DIR__) . '/App/Controllers/ModuleCTIClientController.php');
if (strpos($ctl, '$this->view->autoSettingsValue = $this->autoSettingsValue($settings, $integration);') === false) {
    throw new \Exception('indexAction must build the code via autoSettingsValue');
}
// Пустой корень: блок автонастроек (подпись и textarea) в шаблоне целиком под {% if autoSettingsValue != '' %}.
$view = file_get_contents(dirname(__DIR__) . '/App/Views/index.volt');
if (!preg_match("/\{% if autoSettingsValue != '' %\}\s*<div class=\"field only-auto-settings\">.*?<textarea[^>]*auto_settings_value.*?<\/textarea>\s*<\/div>\s*\{% endif %\}/s", $view)) {
    throw new \Exception('index.volt: auto settings block must be wrapped in {% if autoSettingsValue != \'\' %}');
}
if (isset($argv[1])) {
    file_put_contents($argv[1], json_encode($fixtures));
}
echo "PASS Miko actual autoconfig generator: old contract, scoped alias, strict/unknown/missing, credentials from service_secret, empty root hides code, no master\n";
}
