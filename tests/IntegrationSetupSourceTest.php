<?php
// Частичный POST /pbx/setup от ключа интеграции 1С (gnatsd ставит
// X-CTI-Setup-Source: integration) пишет только 8 полей мастера автонастройки.
// Запуск: php tests/IntegrationSetupSourceTest.php
namespace MikoPBX\Modules\Models {
    class ModulesModelsBase implements \IteratorAggregate {
        public static $record;
        public static $saved = 0;
        public static function findFirst() { return self::$record; }
        public function getIterator(): \Traversable { return new \ArrayIterator(get_object_vars($this)); }
        public function toArray() { return get_object_vars($this); }
        public function save() { ++self::$saved; self::$record = $this; return true; }
    }
}
namespace MikoPBX\AdminCabinet\Controllers {
    class BaseController { public $request; public $flash; public $view; public $translation; public $di; public $session; }
    class SessionController { const SESSION_ID = 'test-session'; }
}
namespace MikoPBX\Common\Providers {
    class AclProvider { const SERVICE_NAME = 'acl'; }
}
namespace Modules\ModuleCTIClient\Lib {
    class AmigoDaemons {
        public function getActiveRemoteMigrationServices() { return array(); }
        public function getRemoteServices() { return array(); }
        public function getRoutedRemoteServices() { return array(); }
        public function getRemoteServicesFromSettings($settings) { return array(); }
        public static function remoteBaseDirFromSetting($dir) { return $dir === '/srv/cti/' ? '/srv/cti' : '/opt/mikopbx-cti'; }
    }
}
namespace {
    require dirname(__DIR__) . '/Lib/CrmTypes.php';
    require dirname(__DIR__) . '/Lib/MessengerProvisioning.php';
    require dirname(__DIR__) . '/Lib/SecurityMode.php';
    require dirname(__DIR__) . '/Lib/ServiceSecret.php';
    require dirname(__DIR__) . '/Lib/TlsCertificateInspector.php';
    require dirname(__DIR__) . '/Models/ModuleCTIClient.php';
    require dirname(__DIR__) . '/App/Controllers/ModuleCTIClientController.php';

    class SetupSourceRequest {
        private $data;
        private $server;
        public function __construct($data, $server) { $this->data = $data; $this->server = $server; }
        public function isPost() { return true; }
        public function getPost() { return $this->data; }
        public function getServer($name) { return isset($this->server[$name]) ? $this->server[$name] : null; }
    }
    class SetupSourceFlash {
        public $errors = array();
        public function error($message) { $this->errors[] = $message; }
        public function success($message) {}
    }
    class SetupSourceTranslation { public function _($key) { return $key; } }
    function setupSourceAssert($condition, $message) { if (!$condition) { throw new \RuntimeException($message); } }

    /** @return array{0: \Modules\ModuleCTIClient\Models\ModuleCTIClient, 1: array, 2: object} */
    function setupSourceSave(array $post, $source, array $stored = array(), bool $guiAdmin = false) {
        $record = new \Modules\ModuleCTIClient\Models\ModuleCTIClient();
        $record->id = '1';
        $record->crm_type = '1c';
        $record->security_mode = 'strict';
        $record->remote_host = 'stored.example';
        $record->cti_tls_hostname = 'pbx.test';
        $record->database = 'old-db';
        $record->debug_mode = '0';
        foreach ($stored as $key => $value) { $record->$key = $value; }
        $before = $record->toArray();
        \MikoPBX\Modules\Models\ModulesModelsBase::$record = $record;
        \MikoPBX\Modules\Models\ModulesModelsBase::$saved = 0;
        $controller = new \Modules\ModuleCTIClient\App\Controllers\ModuleCTIClientController();
        $server = $source === null ? array() : array('HTTP_X_CTI_SETUP_SOURCE' => $source);
        $controller->request = new SetupSourceRequest($post, $server);
        $controller->flash = new SetupSourceFlash();
        $controller->view = new \stdClass();
        $controller->translation = new SetupSourceTranslation();
        $controller->di = new class {
            public function has($name) { return false; }
            public function get($name) { return $this; }
            public function isAllowed($role, $resource, $action) { return $role === 'admin'; }
        };
        $controller->session = new class($guiAdmin) {
            private $guiAdmin;
            public function __construct(bool $guiAdmin) { $this->guiAdmin = $guiAdmin; }
            public function get($name) { return $this->guiAdmin ? ['role' => 'admin'] : null; }
        };
        $controller->saveAction();
        return array(\MikoPBX\Modules\Models\ModulesModelsBase::$record, $before, $controller);
    }

    function setupSourceChanged(array $before, $record) {
        $changed = array();
        foreach ($record->toArray() as $key => $value) {
            if (!array_key_exists($key, $before) || $before[$key] !== $value) { $changed[] = $key; }
        }
        sort($changed);
        return $changed;
    }

    $forged = array('remote_host' => 'evil.example', 'security_mode' => 'legacy_compatible',
        'allow_legacy_clients' => 'on', 'crm_type' => 'none', 'cti_full_form' => '1', 'debug_mode' => 'on',
        'remote_whatsapp' => 'on', 'cti_tls_hostname' => 'evil.example', 'nats_password' => 'x',
        'messenger_legacy_ips' => '192.0.2.99');

    $tests = array();
    $tests['integrationSourceWritesOnlyDatabase'] = function () use ($forged) {
        list($record, $before, $controller) = setupSourceSave($forged + array('database' => 'new-db'), 'integration');
        setupSourceAssert($controller->view->success === true && !$controller->flash->errors,
            'forged fields ignored silently');
        $changed = setupSourceChanged($before, $record);
        setupSourceAssert($changed === array('database'), 'only database changed, got: ' . implode(',', $changed));
        setupSourceAssert($record->database === 'new-db', 'database saved');
    };
    $tests['integrationSourceWritesWizardFields'] = function () use ($forged) {
        $wizard = array('auto_settings_mode' => 'on', 'web_service_mode' => 'on', 'server1chost' => 'crm.example',
            'server1cport' => '443', 'server1c_scheme' => 'https', 'database' => 'base', 'login' => 'WebService',
            'secret' => 'wizard-secret');
        list($record, $before, $controller) = setupSourceSave($forged + $wizard, 'integration');
        $changed = setupSourceChanged($before, $record);
        $expected = array('database', 'login', 'secret', 'server1c_scheme', 'server1chost', 'server1cport',
            'web_service_mode');
        setupSourceAssert($changed === $expected, 'wizard fields only, got: ' . implode(',', $changed));
        setupSourceAssert($record->web_service_mode === '1' && $record->auto_settings_mode === '1'
            && $record->server1cport === '443' && $record->secret === 'wizard-secret',
            'wizard values normalized as before');
        setupSourceAssert($record->security_mode === 'strict' && $record->crm_type === '1c'
            && $record->remote_host === 'stored.example' && $record->cti_tls_hostname === 'pbx.test',
            'protected fields kept');
    };
    $tests['fullAdminFormUnchanged'] = function () {
        $post = array('cti_full_form' => '1', 'allow_legacy_clients' => 'on', 'crm_type' => 'none',
            'database' => 'admin-db', 'remote_host' => 'admin.example');
        list($record, $before, $controller) = setupSourceSave($post, null);
        setupSourceAssert($controller->view->success === true, 'admin form saved');
        setupSourceAssert($record->security_mode === 'legacy_compatible' && $record->crm_type === 'none'
            && $record->database === 'admin-db' && $record->remote_host === 'admin.example',
            'full form writes all fields');
    };
    $tests['otherSourceValueKeepsLegacyPartialPost'] = function () {
        list($record, $before, $controller) = setupSourceSave(array('crm_type' => 'none', 'database' => 'x'), 'admin');
        setupSourceAssert($record->crm_type === 'none' && $record->database === 'x',
            'non-integration source is not filtered');
    };

    $tests['messengerLegacyIpsIsMappedByPhalcon'] = function () {
        $property = new \ReflectionProperty(\Modules\ModuleCTIClient\Models\ModuleCTIClient::class, 'messenger_legacy_ips');
        setupSourceAssert(strpos((string)$property->getDocComment(), '@Column(') !== false,
            'новая настройка должна входить в схему БД и метаданные Phalcon');
    };
    $tests['messengerLegacyIpsRequireGuiSessionAndAcl'] = function () {
        $stored = ['messenger_legacy_ips' => '192.0.2.5'];
        $post = ['cti_full_form' => '1', 'messenger_legacy_ips' => '192.0.2.10, 192.0.2.10'];
        list($record) = setupSourceSave($post, null, $stored);
        setupSourceAssert($record->messenger_legacy_ips === '192.0.2.5', 'POST без GUI не меняет список');
        list($record) = setupSourceSave($post, null, $stored, true);
        setupSourceAssert($record->messenger_legacy_ips === '192.0.2.10', 'GUI сохраняет канонический список');
        list($record, , $controller) = setupSourceSave(['messenger_legacy_ips' => '192.0.2.0/24'], null, $stored, true);
        setupSourceAssert(!$controller->view->success && $record->messenger_legacy_ips === '192.0.2.5',
            'GUI не сохраняет некорректный список');
        list($record) = setupSourceSave(['messenger_legacy_ips' => ''], null, $stored, true);
        setupSourceAssert($record->messenger_legacy_ips === '', 'GUI очищает список');
    };

    // PT-1159: legacy_compatible → strict меняет nats_password, owner id туннеля фиксируется.
    $weakNats = md5('2019-03-01 12:00:00:000000');
    $tests['legacyToStrictRotatesNatsPassword'] = function () use ($weakNats) {
        list($record, $before, $controller) = setupSourceSave(array('cti_full_form' => '1'), null,
            array('security_mode' => 'legacy_compatible', 'nats_password' => $weakNats, 'service_secret' => str_repeat('c', 64)));
        setupSourceAssert($controller->view->success === true && $record->security_mode === 'strict', 'switched to strict');
        setupSourceAssert(preg_match('/^[a-f0-9]{64}$/D', $record->nats_password) === 1, 'nats_password rotated to 64 hex');
        setupSourceAssert($record->tunnel_owner_id === \Modules\ModuleCTIClient\Lib\ServiceSecret::tunnelOwnerId($weakNats),
            'tunnel owner id persisted from the old nats_password');
        setupSourceAssert($record->service_secret === str_repeat('c', 64), 'service_secret not rotated');
    };
    $tests['legacyToStrictKeepsPersistedOwnerId'] = function () use ($weakNats) {
        list($record) = setupSourceSave(array('cti_full_form' => '1'), null,
            array('security_mode' => 'legacy_compatible', 'nats_password' => $weakNats, 'tunnel_owner_id' => 'kept-owner'));
        setupSourceAssert($record->nats_password !== $weakNats && $record->tunnel_owner_id === 'kept-owner', 'owner id kept');
    };
    $tests['legacyToStrictWithoutNatsUsesFallbackSeed'] = function () {
        list($record) = setupSourceSave(array('cti_full_form' => '1'), null,
            array('security_mode' => 'legacy_compatible', 'nats_password' => '', 'tunnel_owner_id' => '', 'remote_bin_dir' => '/srv/cti/'));
        setupSourceAssert($record->tunnel_owner_id === \Modules\ModuleCTIClient\Lib\ServiceSecret::tunnelOwnerId('ModuleCTIClient|/srv/cti'),
            'owner id from moduleUniqueID|remote base dir, as getRemoteTunnelOwnerId');
    };
    $tests['strictSaveDoesNotRotateOrWriteSecrets'] = function () use ($weakNats) {
        $post = array('cti_full_form' => '1', 'nats_password' => 'x', 'service_secret' => 'forged', 'tunnel_owner_id' => 'forged');
        list($record) = setupSourceSave($post, null,
            array('nats_password' => $weakNats, 'service_secret' => str_repeat('c', 64), 'tunnel_owner_id' => ''));
        setupSourceAssert($record->nats_password === $weakNats && $record->service_secret === str_repeat('c', 64)
            && $record->tunnel_owner_id === '', 'strict save keeps secrets and ignores form values');
        list($record) = setupSourceSave(array('cti_full_form' => '1', 'allow_legacy_clients' => 'on'), null,
            array('nats_password' => $weakNats));
        setupSourceAssert($record->security_mode === 'legacy_compatible' && $record->nats_password === $weakNats,
            'strict -> legacy does not rotate');
    };

    $failures = 0;
    foreach ($tests as $name => $test) {
        try { $test(); echo 'PASS ' . $name . "\n"; }
        catch (\Throwable $e) { ++$failures; echo 'FAIL ' . $name . ': ' . $e->getMessage() . "\n"; }
    }
    exit($failures ? 1 : 0);
}
