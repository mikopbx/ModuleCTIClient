<?php

declare(strict_types=1);

/*
 * The module's firewall rules must open every port a remote client dials: in strict mode the Panel connects
 * to NATS over TLS on 4228 (AmigoDaemons writes "tls_port: 4228"), so a closed 4228 leaves the Panel stuck
 * after a successful PIN login. Run: php tests/FirewallRulesTest.php
 */

namespace MikoPBX\Modules\Config {
    class ConfigClass
    {
        protected $generalSettings = ['PBXRecordCalls' => '0'];
    }
}

namespace {
    require_once dirname(__DIR__) . '/Lib/CTIClientConf.php';

    $rules = (new \Modules\ModuleCTIClient\Lib\CTIClientConf())->getDefaultFirewallRules();
    $open = [];
    foreach ($rules['ModuleCTIClient']['rules'] as $rule) {
        for ($port = $rule['portfrom']; $port <= $rule['portto']; $port++) { $open[$port] = $rule['protocol']; }
    }
    $daemons = file_get_contents(dirname(__DIR__) . '/Lib/AmigoDaemons.php');
    preg_match('/tls_port:\s*(\d+)/', $daemons, $tls);
    $required = ['NATS' => 4222, 'NATS TLS (tls_port)' => (int)($tls[1] ?? 0), 'HTTPS API' => 8298, 'proxy' => 8002];
    $missing = [];
    foreach ($required as $what => $port) {
        if ($port === 0 || ($open[$port] ?? '') !== 'tcp') { $missing[] = "$what $port/tcp"; }
    }
    if ($missing) {
        fwrite(STDERR, 'Firewall rules do not open: ' . implode(', ', $missing) . "\n");
        exit(1);
    }
    echo "Firewall rules test passed\n";
}
