<?php

use HScript\Template\View;

require_once('module/auth.php');

View::setPage('demo', !empty($_GS['demo']));

$storedMetrics = json_decode((string)($_cfg['Telemetry_PublicMetrics'] ?? ''), true);
$publicMetrics = is_array($storedMetrics) ? $storedMetrics : array();

$currencyCount = count(HScript\Finance\CurrencyRateCatalog::currencies());
$platformCount = max(0, (int)($publicMetrics['platforms'] ?? 0));
$gatewayCount = count((new \HScript\Payment\Provider\ProviderCatalog($db))->available());
$metricForm = static function (int $count): string
{
	$language = strtolower(View::getLang());
	if (str_starts_with($language, 'ru'))
	{
		$count = abs($count);
		$mod100 = $count % 100;
		$mod10 = $count % 10;
		if ($mod10 === 1 && $mod100 !== 11)
			return 'one';
		if ($mod10 >= 2 && $mod10 <= 4 && ($mod100 < 12 || $mod100 > 14))
			return 'few';
		return 'many';
	}
	return $count === 1 ? 'one' : 'many';
};
$metricLabel = static fn(string $key, int $count): string => View::_t($key . '.' . $metricForm($count));
View::setPage('public_metrics', array(
	'platforms' => number_format($platformCount, 0, '.', ','),
	'platforms_label' => $metricLabel('home.metric.platforms', $platformCount),
	'gateways' => number_format($gatewayCount, 0, '.', ','),
	'gateways_label' => $metricLabel('home.metric.gateways', $gatewayCount),
	'currencies' => number_format($currencyCount, 0, '.', ','),
	'currencies_label' => $metricLabel('home.metric.currencies', $currencyCount),
), 0);

View::showPage();

?>
