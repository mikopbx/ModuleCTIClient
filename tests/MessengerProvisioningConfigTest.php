<?php

use Modules\ModuleCTIClient\Lib\MessengerProvisioning;

require_once __DIR__ . '/../Lib/BinaryCapabilities.php';
$source = __DIR__ . '/../Lib/MessengerProvisioning.php';
if (!is_file($source)) {
    fwrite(STDERR, "FAIL: messenger provisioning settings unavailable\n");
    exit(1);
}
require_once $source;

function checkMessenger($actual, $expected): void
{
    if ($actual !== $expected) {
        throw new RuntimeException('Unexpected messenger provisioning settings');
    }
}

checkMessenger(MessengerProvisioning::normalize(" 192.0.2.10,\n2001:db8:0::1,::ffff:192.0.2.10 "), '192.0.2.10, 2001:db8::1');
checkMessenger(MessengerProvisioning::normalize('192.168.1.12'), '192.168.1.12');
checkMessenger(MessengerProvisioning::normalize(''), '');
foreach (['192.0.2.1/32', '127.0.0.1', '::ffff:127.0.0.2', '::1', '::', '0.0.0.0', 'fe80::1',
    '169.254.1.2', '224.0.0.4', 'example.com', '192.0.2.1:8298', ['192.0.2.1']] as $invalid) {
    checkMessenger(MessengerProvisioning::normalize($invalid), null);
}
$fixture = tempnam(sys_get_temp_dir(), 'gnatsd');
try {
    $calls = 0;
    $token = str_repeat('a', 64);
    $getToken = function () use (&$calls, $token): string { $calls++; return $token; };
    file_put_contents($fixture, 'old gnatsd');
    checkMessenger(MessengerProvisioning::configLines($fixture, '192.0.2.10', $getToken), '');
    checkMessenger($calls, 0);
    file_put_contents($fixture, 'messenger_manager_token messenger_legacy_ips');
    checkMessenger(MessengerProvisioning::configLines($fixture, '192.0.2.10', $getToken), '');
    checkMessenger($calls, 0);
    file_put_contents($fixture, 'messenger_manager_token legacy_1c_ips');
    checkMessenger(
        MessengerProvisioning::configLines($fixture, null, $getToken),
        'messenger_manager_token: "' . $token . '"' . "\nlegacy_1c_ips: []\n"
    );
    checkMessenger(
        MessengerProvisioning::configLines($fixture, '192.0.2.10, 2001:db8::1', $getToken),
        'messenger_manager_token: "' . $token . '"' . "\nlegacy_1c_ips: [\"192.0.2.10\",\"2001:db8::1\"]\n"
    );
    checkMessenger(strpos(MessengerProvisioning::configLines($fixture, '127.0.0.1', $getToken), '127.0.0.1'), false);
} finally {
    unlink($fixture);
}
echo "PASS messenger provisioning legacy settings and config publication\n";
