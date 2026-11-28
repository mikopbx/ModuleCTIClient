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
echo "PASS ServiceSecret generate/ensure/rotation decisions, integration and authd from service_secret\n";
}
