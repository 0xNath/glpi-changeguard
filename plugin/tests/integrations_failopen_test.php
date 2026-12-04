<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

use GlpiPlugin\Changeguard\Config;
use GlpiPlugin\Changeguard\Integrations\ApprovalFlowAdapter;
use GlpiPlugin\Changeguard\Integrations\DynatraceClient;
use GlpiPlugin\Changeguard\Integrations\HiveAdapter;
use GlpiPlugin\Changeguard\Integrations\RealtimeAdapter;
use GlpiPlugin\Changeguard\Integrations\SiemBridgeAdapter;

$t = new TestRunner('integrations_failopen_test');

$t->test('DynatraceClient fails open on network exception, HTTP 500, and malformed JSON', function (): void {
    $throwing = new DynatraceClient(
        enabled: true,
        baseUrl: 'https://dt.example.com',
        apiToken: 'dt0c01.secret',
        transport: static function (): array {
            throw new \RuntimeException('Connection timed out');
        }
    );
    $res1 = $throwing->fetchProblemsForEntities(['HOST-1234']);
    assertFalse($res1['available']);
    assertSame(0, $res1['open_count']);
    assertSame([], $res1['problems']);

    $http500 = new DynatraceClient(
        enabled: true,
        baseUrl: 'https://dt.example.com',
        apiToken: 'dt0c01.secret',
        transport: static fn (): array => ['status' => 503, 'body' => 'Service Unavailable']
    );
    $res2 = $http500->fetchProblemsForEntities(['HOST-1234']);
    assertFalse($res2['available']);
    assertSame('Dynatrace HTTP 503', $res2['error']);

    $badJson = new DynatraceClient(
        enabled: true,
        baseUrl: 'https://dt.example.com',
        apiToken: 'dt0c01.secret',
        transport: static fn (): array => ['status' => 200, 'body' => 'not-json']
    );
    $res3 = $badJson->fetchProblemsForEntities(['HOST-1234']);
    assertFalse($res3['available']);
    assertSame('Malformed Dynatrace response', $res3['error']);
});

$t->test('HiveAdapter fails open when provider throws or is disabled', function (): void {
    $throwing = new HiveAdapter(true, static function (): ?string {
        throw new \RuntimeException('LLM timeout');
    });
    assertSame(null, $throwing->generateRiskRationale(['score' => 70]));

    $disabled = new HiveAdapter(false, static fn (): string => 'Should not run');
    assertSame(null, $disabled->generateRiskRationale(['score' => 70]));
});

$t->test('ApprovalFlowAdapter, RealtimeAdapter, and SiemBridgeAdapter all fail open on exceptions', function (): void {
    $af = new ApprovalFlowAdapter(true, static function (): bool {
        throw new \RuntimeException('approvalflow down');
    });
    assertFalse($af->requestApprovalLevel(10, 'high', ['score' => 60]));

    $rt = new RealtimeAdapter(true, static function (): bool {
        throw new \RuntimeException('valkey down');
    });
    assertFalse($rt->publish('changeguard.risk_scored', ['changes_id' => 10]));

    $siem = new SiemBridgeAdapter(true, static function (): bool {
        throw new \RuntimeException('siem queue full');
    });
    assertFalse($siem->emit('changeguard.waiver.approved', 'high', ['waiver_id' => 1]));
});

$t->test('Config::normalize enforces HTTPS for Dynatrace and declares secured keys', function (): void {
    assertTrue(in_array('dynatrace_api_token', Config::securedKeys(), true));

    $normalized = Config::normalize([
        'dynatrace_base_url' => 'http://insecure.example.com',
        'default_enforcement' => 'invalid_mode',
        'dynatrace_timeout_seconds' => 999,
    ]);
    assertSame('', $normalized['dynatrace_base_url'], 'Non-HTTPS Dynatrace URL must be rejected');
    assertSame('warn', $normalized['default_enforcement']);
    assertSame(15, $normalized['dynatrace_timeout_seconds']);
});

$t->test('setup.php registers secured configs and hooks fail-open', function (): void {
    global $PLUGIN_HOOKS;
    $PLUGIN_HOOKS = [];
    plugin_init_changeguard();

    assertTrue($PLUGIN_HOOKS['csrf_compliant']['changeguard'] === true);
    assertTrue(in_array('dynatrace_api_token', $PLUGIN_HOOKS['secured_configs']['changeguard'], true));
    assertTrue(plugin_changeguard_check_prerequisites());
    assertTrue(plugin_changeguard_check_config());
});

exit($t->summary());
