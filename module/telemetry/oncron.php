<?php

use HScript\Telemetry\PublicStats;
use HScript\Telemetry\TelemetryReporter;

$publicStats = null;
$telemetryConfig = $_cfg;
if (!empty($_GS['demo']))
	$telemetryConfig['Telemetry_SharePublicStats'] = 0;
if (!empty($telemetryConfig['Telemetry_SharePublicStats']))
{
	useLib('depo');
	$publicStats = PublicStats::fromDepositStats(depoGetStat(), $_currs);
}

$telemetryReporter = new TelemetryReporter(
	$db,
	$telemetryConfig,
	(string)($_GS['domain'] ?? '')
);
$telemetryReporter->report($publicStats);
