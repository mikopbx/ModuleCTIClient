<?php
// PT-1159: независимый корень служебных кредов и решения о ротации nats_password.
// Запуск: php tests/ServiceSecretTest.php
namespace {
spl_autoload_register(function ($name) {
    $prefix = 'Modules\\ModuleCTIClient\\Lib\\';
    if (strpos($name, $prefix) === 0) { require dirname(__DIR__) . '/Lib/' . substr($name, strlen($prefix)) . '.php'; }
});

use Modules\ModuleCTIClient\Lib\ServiceRoleCredentials;
use Modules\ModuleCTIClient\Lib\ServiceSecret;

$failures = array();
function expectSame($expected, $actual, string $name, array &$failures): void
{
    if ($expected !== $actual) { $failures[] = $name . ': expected ' . var_export($expected, true) . ', got ' . var_export($actual, true); }
}

// generate: 64 hex, каждый раз новый.
$a = ServiceSecret::generate();
if (!preg_match('/^[a-f0-9]{64}$/D', $a) || $a === ServiceSecret::generate()) { $failures[] = 'generate: not fresh 64 hex'; }

// ensure: контракт NatsPassword::ensure.
expectSame('keep', ServiceSecret::ensure(' keep ', function () { throw new \Exception('persist must not run'); }), 'ensure keeps current', $failures);
$persisted = null;
$generated = ServiceSecret::ensure('', function (string $value) use (&$persisted): bool { $persisted = $value; return true; });
if (!preg_match('/^[a-f0-9]{64}$/D', $generated) || $persisted !== $generated) { $failures[] = 'ensure: generated value not persisted'; }
foreach (array('false' => false, 'null' => null, 'one' => 1) as $label => $result) {
    try {
        ServiceSecret::ensure('', function () use ($result) { return $result; });
        $failures[] = "ensure persist=$label: no exception";
    } catch (\RuntimeException $e) {
    }
}

// needsNatsRotation: только strict и слабый (не 64 hex) непустой пароль.
expectSame(true, ServiceSecret::needsNatsRotation(md5('x'), 'strict'), 'rotation md5 strict', $failures);
expectSame(false, ServiceSecret::needsNatsRotation(md5('x'), 'legacy_compatible'), 'rotation md5 legacy', $failures);
expectSame(false, ServiceSecret::needsNatsRotation(str_repeat('a', 64), 'strict'), 'rotation 64hex strict', $failures);
expectSame(false, ServiceSecret::needsNatsRotation('', 'strict'), 'rotation empty strict', $failures);
expectSame(true, ServiceSecret::needsNatsRotation(md5('x'), null), 'rotation md5 null mode', $failures);
expectSame(true, ServiceSecret::needsNatsRotation(str_repeat('A', 64), 'strict'), 'rotation uppercase hex', $failures);

// shouldRotateOnSave: только legacy_compatible → strict.
expectSame(true, ServiceSecret::shouldRotateOnSave('legacy_compatible', 'strict'), 'save legacy->strict', $failures);
expectSame(false, ServiceSecret::shouldRotateOnSave('strict', 'strict'), 'save strict->strict', $failures);
expectSame(false, ServiceSecret::shouldRotateOnSave('strict', 'legacy_compatible'), 'save strict->legacy', $failures);
expectSame(false, ServiceSecret::shouldRotateOnSave(null, 'strict'), 'save null->strict', $failures);

// rotation: новый nats_password, owner id туннеля сохраняется.
$rotated = ServiceSecret::rotation('old', '');
expectSame(ServiceSecret::tunnelOwnerId('old'), $rotated['tunnel_owner_id'], 'rotation derives owner id', $failures);
if (!preg_match('/^[a-f0-9]{64}$/D', $rotated['nats_password']) || $rotated['nats_password'] === 'old') { $failures[] = 'rotation: nats_password not new 64 hex'; }
expectSame('keep', ServiceSecret::rotation('old', 'keep')['tunnel_owner_id'], 'rotation keeps owner id', $failures);
expectSame(substr(hash('sha256', 'cti-tunnel-owner-v1|old'), 0, 32), ServiceSecret::tunnelOwnerId('old'), 'tunnelOwnerId formula', $failures);

// currentTunnelOwnerId: логика getRemoteTunnelOwnerId (сохранённый → trim(nats) → fallback seed).
expectSame('kept', ServiceSecret::currentTunnelOwnerId(' kept ', 'nats', 'seed'), 'owner id: stored wins', $failures);
expectSame(ServiceSecret::tunnelOwnerId('nats'), ServiceSecret::currentTunnelOwnerId('', ' nats ', 'seed'), 'owner id: trimmed nats', $failures);
expectSame(ServiceSecret::tunnelOwnerId('ModuleCTIClient|/opt/mikopbx-cti'),
    ServiceSecret::currentTunnelOwnerId('', ' ', 'ModuleCTIClient|/opt/mikopbx-cti'), 'owner id: fallback seed', $failures);

// applyRotation: действующий owner id передаётся как есть.
$model = (object)array('nats_password' => 'old', 'tunnel_owner_id' => '');
ServiceSecret::applyRotation($model, 'effective-owner');
if ($model->tunnel_owner_id !== 'effective-owner' || !preg_match('/^[a-f0-9]{64}$/D', $model->nats_password)) { $failures[] = 'applyRotation'; }

// upgrade (installDB): md5 + strict → корень, ротация, owner id.
$weak = md5('2019-03-01 12:00:00:000000');
$owner = ServiceSecret::currentTunnelOwnerId('', $weak, 'ModuleCTIClient|/opt/mikopbx-cti');
$model = (object)array('nats_password' => $weak, 'security_mode' => 'strict', 'service_secret' => '', 'tunnel_owner_id' => '');
ServiceSecret::upgrade($model, $owner);
if (!preg_match('/^[a-f0-9]{64}$/D', $model->service_secret)) { $failures[] = 'upgrade strict: service_secret not created'; }
if ($model->nats_password === $weak || !preg_match('/^[a-f0-9]{64}$/D', $model->nats_password)) { $failures[] = 'upgrade strict: nats_password not rotated'; }
expectSame(ServiceSecret::tunnelOwnerId($weak), $model->tunnel_owner_id, 'upgrade strict: owner id', $failures);
// md5 + legacy → меняется только service_secret.
$model = (object)array('nats_password' => $weak, 'security_mode' => 'legacy_compatible', 'service_secret' => null, 'tunnel_owner_id' => '');
ServiceSecret::upgrade($model, $owner);
if (!preg_match('/^[a-f0-9]{64}$/D', $model->service_secret) || $model->nats_password !== $weak || $model->tunnel_owner_id !== '') {
    $failures[] = 'upgrade legacy: only service_secret must change';
}
// 64 hex + strict + есть корень → без изменений.
$before = array('nats_password' => str_repeat('a', 64), 'security_mode' => 'strict', 'service_secret' => str_repeat('c', 64), 'tunnel_owner_id' => '');
$model = (object)$before;
ServiceSecret::upgrade($model, 'owner');
expectSame($before, (array)$model, 'upgrade strong strict: unchanged', $failures);

// upgradeForInstall: owner id считается так же, как в installDB (stored → nats → fallback seed).
$seed = 'ModuleCTIClient|/opt/mikopbx-cti';
$model = (object)array('nats_password' => $weak, 'security_mode' => 'strict', 'service_secret' => '', 'tunnel_owner_id' => '');
ServiceSecret::upgradeForInstall($model, $seed);
expectSame(ServiceSecret::tunnelOwnerId($weak), $model->tunnel_owner_id, 'upgradeForInstall: owner id from old nats', $failures);
if ($model->nats_password === $weak || !preg_match('/^[a-f0-9]{64}$/D', $model->service_secret)) { $failures[] = 'upgradeForInstall: not upgraded'; }

// mergeOldSettings (transferOldSettings): старая строка m_ModuleCTIClient не откатывает ротацию.
// Свежая строка installDB: уже ротированный nats_password и корень; старая — md5 и ключи без service_secret.
$fresh = static function (string $mode) {
    return (object)array('nats_password' => str_repeat('d', 64), 'security_mode' => $mode, 'service_secret' => str_repeat('e', 64),
        'tunnel_owner_id' => '', 'remote_bin_dir' => '', 'database' => '');
};
$seedFor = static function ($merged) { return 'ModuleCTIClient|' . ($merged->remote_bin_dir !== '' ? $merged->remote_bin_dir : '/opt/mikopbx-cti'); };
$old = array('nats_password' => $weak, 'security_mode' => 'strict', 'database' => 'old-db', 'unknown_column' => 'x');
$model = $fresh('strict');
ServiceSecret::mergeOldSettings($model, $old, $seedFor);
if ($model->nats_password === $weak || !preg_match('/^[a-f0-9]{64}$/D', $model->nats_password)) { $failures[] = 'merge strict: weak old nats_password restored'; }
expectSame(ServiceSecret::tunnelOwnerId($weak), $model->tunnel_owner_id, 'merge strict: owner id from copied old nats_password', $failures);
expectSame(str_repeat('e', 64), $model->service_secret, 'merge strict: service_secret kept', $failures);
expectSame('old-db', $model->database, 'merge strict: other fields copied', $failures);
if (property_exists($model, 'unknown_column')) { $failures[] = 'merge: foreign column copied'; }
// legacy_compatible: старый nats_password нужен старым клиентам — сохраняется.
$old['security_mode'] = 'legacy_compatible';
$model = $fresh('strict');
ServiceSecret::mergeOldSettings($model, $old, $seedFor);
expectSame($weak, $model->nats_password, 'merge legacy: old nats_password kept for legacy clients', $failures);
expectSame('', $model->tunnel_owner_id, 'merge legacy: owner id untouched', $failures);
// Старая строка без security_mode — версия без переключателя: legacy_compatible, пароль сохранён, owner id не тронут.
unset($old['security_mode']);
$model = $fresh('strict');
ServiceSecret::mergeOldSettings($model, $old, $seedFor);
expectSame('legacy_compatible', $model->security_mode, 'merge without old mode: legacy_compatible', $failures);
expectSame($weak, $model->nats_password, 'merge without old mode: old nats_password kept', $failures);
expectSame('', $model->tunnel_owner_id, 'merge without old mode: owner id untouched', $failures);
// Уже сохранённый tunnel_owner_id важнее.
$model = $fresh('strict'); $model->tunnel_owner_id = 'kept-owner';
ServiceSecret::mergeOldSettings($model, array('nats_password' => $weak), $seedFor);
expectSame('kept-owner', $model->tunnel_owner_id, 'merge: stored owner id kept', $failures);
// Пустая старая таблица (fetchOne вернул false/[]): это новая установка, strict не превращается в legacy.
foreach (array('empty array' => array(), 'false row' => array(false)) as $label => $emptyOld) {
    $model = $fresh('strict');
    ServiceSecret::mergeOldSettings($model, $emptyOld, $seedFor);
    expectSame('strict', $model->security_mode, "merge $label: stays strict", $failures);
    expectSame(str_repeat('d', 64), $model->nats_password, "merge $label: nats_password untouched", $failures);
}

// Склейка: пустая старая таблица удаляется без слияния.
$setupSource = (string)file_get_contents(dirname(__DIR__) . '/Setup/PbxExtensionSetup.php');
if (!preg_match('/function transferOldSettings\(\).*?empty\(\$oldSettings\).*?dropTable\(.m_ModuleCTIClient.\).*?return;.*?ServiceSecret::mergeOldSettings\(/s', $setupSource)) {
    $failures[] = 'transferOldSettings: empty old table must be dropped and return before mergeOldSettings';
}

// Склейка: transferOldSettings обязан вызывать mergeOldSettings, а не копировать поля сам.
$setup = (string)file_get_contents(dirname(__DIR__) . '/Setup/PbxExtensionSetup.php');
if (!preg_match('/function transferOldSettings\(\).*?ServiceSecret::mergeOldSettings\(.*?->save\(\)/s', $setup)) {
    $failures[] = 'transferOldSettings does not call ServiceSecret::mergeOldSettings before save()';
}

// Склейка installDB: проба схемы до создания схемы, режим решён до upgradeForInstall.
if (!preg_match('/function installDB\(\).*?probeExistingSettings\(\).*?createSettingsTableByModelsAnnotations\(\).*?SecurityMode::modeForUpgrade\(.*?ServiceSecret::upgradeForInstall\(/s', $setup)) {
    $failures[] = 'installDB: probe / modeForUpgrade order is wrong';
}
// Проба: подключение БД модуля регистрируется до getReadConnection, сбой пробы не валит установку.
if (!preg_match('/function probeExistingSettings\(\).*?try \{.*?recreateModulesDBConnections\(\).*?getReadConnection\(\).*?describeColumns\(.*?\} catch \([\\\\]Throwable \$\w+\) \{.*?sysLogMsg\(.*?return \[.rowExisted. => false, .hadModeColumn. => false\];/s', $setup)) {
    $failures[] = 'probeExistingSettings: recreateModulesDBConnections must precede getReadConnection inside try/catch';
}

// Креды интеграции 1С: от service_secret, не от nats_password.
expectSame(null, ServiceRoleCredentials::integration(''), 'integration empty root', $failures);
$root = str_repeat('c', 64);
$integration = ServiceRoleCredentials::integration($root);
expectSame(array(
    'nats_user' => '1c-integration',
    'nats_pass' => hash('sha256', $root . ':1c-integration'),
    'http_key' => hash('sha256', $root . ':1c-http'),
), $integration, 'integration values', $failures);
foreach (array(md5('x'), str_repeat('a', 64), 'nats') as $nats) {
    if ($integration['nats_pass'] === hash('sha256', $nats . ':1c-integration')
        || $integration['http_key'] === hash('sha256', $nats . ':1c-http')) {
        $failures[] = "integration derived from nats_password $nats";
    }
}
expectSame(hash('sha256', $root . ':authd'), ServiceRoleCredentials::authd($root), 'authd', $failures);

if ($failures) { throw new \Exception(implode("\n", $failures)); }
echo "PASS ServiceSecret generate/ensure/rotation decisions, upgrade, owner id, integration and authd from service_secret\n";
}
