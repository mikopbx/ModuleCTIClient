<?php
require_once dirname(__DIR__) . '/Lib/SecurityMode.php';
use Modules\ModuleCTIClient\Lib\SecurityMode;
foreach ([null,'','strict','unknown'] as $value) {
    if (SecurityMode::normalize($value)!=='strict' || SecurityMode::allowsLegacy($value)) { throw new RuntimeException('Strict must be default'); }
}
if (!SecurityMode::allowsLegacy('legacy_compatible')) { throw new RuntimeException('Explicit compatibility rejected'); }
foreach ([
    ['strict',['allow_legacy_clients'=>'on'],true,'legacy_compatible'],
    ['legacy_compatible',[],true,'strict'],
    ['legacy_compatible',['allow_legacy_clients'=>false],true,'strict'],
    ['legacy_compatible',['allow_legacy_clients'=>''],true,'strict'],
    ['legacy_compatible',['allow_legacy_clients'=>'false'],true,'strict'],
    ['legacy_compatible',['allow_legacy_clients'=>'0'],true,'strict'],
    ['strict',['allow_legacy_clients'=>'legacy_compatible'],true,'legacy_compatible'],
    ['strict',['allow_legacy_clients'=>true],true,'legacy_compatible'],
    ['legacy_compatible',[],false,'legacy_compatible'],
] as [$current,$data,$full,$expected]) {
    if (SecurityMode::fromSubmission($current,$data,$full)!==$expected) { throw new RuntimeException('Submission mapping failed'); }
}
// legacy_nats_pin: true — только в legacy_compatible; strict и неизвестный режим его не пишут.
if (SecurityMode::natsConfigFlags('legacy_compatible') !== ['legacy_nats_pin' => 'true']) {
    throw new RuntimeException('Legacy NATS PIN switch missing in legacy_compatible');
}
foreach ([null, '', 'strict', 'unknown'] as $value) {
    if (SecurityMode::natsConfigFlags($value) !== ['allow_legacy_auth' => 'false', 'legacy_unsigned' => 'false']) {
        throw new RuntimeException('Strict NATS flags wrong');
    }
}
// modeForUpgrade: новая установка и обновление со схемы без переключателя — legacy_compatible;
// обновление со схемы, где режим уже был, сохраняет выбранный режим.
foreach ([
    [false, false, 'strict', 'legacy_compatible'],
    [false, false, null, 'legacy_compatible'],
    [false, true, 'strict', 'legacy_compatible'],
    [true, false, 'strict', 'legacy_compatible'],
    [true, false, null, 'legacy_compatible'],
    [true, true, 'strict', 'strict'],
    [true, true, 'legacy_compatible', 'legacy_compatible'],
    [true, true, null, 'strict'],
] as [$rowExisted, $hadModeColumn, $current, $expected]) {
    if (SecurityMode::modeForUpgrade($rowExisted, $hadModeColumn, $current) !== $expected) {
        throw new RuntimeException('modeForUpgrade failed: ' . var_export([$rowExisted, $hadModeColumn, $current], true));
    }
}
// Строка настроек без ключа security_mode (старая схема или устаревший кеш метаданных) — legacy, не strict.
foreach ([
    [[], 'legacy_compatible'],
    [['security_mode' => null], 'strict'],
    [['security_mode' => 'strict'], 'strict'],
    [['security_mode' => 'legacy_compatible'], 'legacy_compatible'],
] as [$row, $expected]) {
    if (SecurityMode::ofSettings($row) !== $expected) {
        throw new RuntimeException('ofSettings failed: ' . var_export($row, true));
    }
}
echo "PASS SecurityMode\n";
