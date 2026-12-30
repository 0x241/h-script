<?php

declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__.'/fixtures/financial_runtime.php';

use HScript\Telemetry\{PublicStats, TelemetryClientInterface, TelemetryReporter};

financialReset();
$client = new class implements TelemetryClientInterface {
    public array $reports = [];
    public array $metrics = [
        'processed' => '11999999999999999.99999988', 'platforms' => 12, 'updated_at' => 1780000000,
        'unexpected' => 'must-not-persist',
    ];
    public function request(string $method, string $path, array $payload, string $token): array
    {
        if ($path === 'report') $this->reports[] = $payload;
        $data = $path === 'domain-verification'
            ? ['state' => 'verified', 'verified_until' => time() + 172800]
            : ['public_metrics' => $this->metrics];
        return ['ok' => true, 'status' => 200, 'data' => $data];
    }
};
$readConfig = static fn(string $prop): string =>
    (string)financialValue("SELECT Val FROM Cfg WHERE Module='Telemetry' AND Prop=" . $pdo->quote($prop));
$reporter = new TelemetryReporter($db, ['Telemetry_SharePublicStats' => 1], 'client.example.org', $client);
$stats = PublicStats::fromDepositStats([
    'zin' => '999999999999999.99999999', 'zout' => '0.00000001',
    'zin2' => ['USD' => '999999999999999.99999999'], 'zout2' => ['USD' => '0.00000001'],
], [1 => ['cCurrID' => 'USD']]);
financialAssert($reporter->report($stats)['ok'], 'Registration and daily report failed');
$payload = json_decode($readConfig('ReportPayload'), true, 32, JSON_THROW_ON_ERROR);
financialAssert($client->reports === [$payload] && $payload['schema_version'] === 2, 'Stored report differs from the sent request');
$totals = $payload['public_stats'];
financialAssert($totals['cash_in_base'] === '999999999999999.99999999' && $totals['cash_in_by_currency']['USD'] === $totals['cash_in_base'],
    'High-precision cash-in statistics changed in transit');
financialAssert($totals['cash_out_base'] === '0.00000001' && $totals['cash_out_by_currency']['USD'] === $totals['cash_out_base'],
    'Small cash-out amount lost in transit');

$cached = $readConfig('PublicMetrics');
financialAssert(json_decode($cached, true, 32, JSON_THROW_ON_ERROR) === [
    'processed' => '11999999999999999.99999988', 'processed_currency' => 'USD', 'platforms' => 12, 'updated_at' => 1780000000,
], 'Client did not cache the exact aggregate or accepted unknown fields');
foreach ([['processed' => '-1'], ['processed' => 'not-a-number'], ['platforms' => -1]] as $invalid) {
    $client->metrics = $invalid + ['processed' => '1.0', 'platforms' => 1, 'updated_at' => time()];
    $pdo->exec("UPDATE Cfg SET Val='0' WHERE Module='Telemetry' AND Prop='NetworkAttemptAt'");
    financialAssert($reporter->register(true)['ok'], 'Bad aggregate disrupted installation registration');
    financialAssert($readConfig('PublicMetrics') === $cached, 'Malformed aggregate replaced a valid cached value');
}
echo json_encode(['status' => 'passed', 'assertions' => $assertions, 'public_metrics_cache' => true], JSON_THROW_ON_ERROR) . "\n";
