<?php

use HScript\Application;
use HScript\Database\TransactionScope;
use HScript\Finance\WalletPortfolio;
use HScript\Telemetry\PublicStats;
use HScript\Telemetry\TelemetryReporter;
use HScript\Update\ConfiguratorCsrf;
use HScript\Update\UpdateStatusService;

// Only the configurator dispatcher validates the password-bound session and address policy.
if (empty($_SESSION['cfg_logged']) || !isset($cfgSecurity, $cfgClientIp))
{
	http_response_code(403);
	exit;
}
header('Cache-Control: no-store');
header('Referrer-Policy: same-origin');

$prefix = 'configurator.hub.';
$action = null;
if ($method === 'POST')
{
	try { ConfiguratorCsrf::consume($_POST['csrf'] ?? null); }
	catch (Throwable)
	{
		$cfgSecurity->audit('telemetry', 'blocked', $cfgClientIp, ['reason' => 'csrf']);
		http_response_code(403);
		exit;
	}

	if (($_POST['telemetry_settings_btnsave'] ?? null) === '1'
		&& !array_diff(array_keys($_POST), ['csrf', 'telemetry_settings_btnsave', 'share_public_stats'])
		&& (!array_key_exists('share_public_stats', $_POST) || $_POST['share_public_stats'] === '1'))
		$action = 'save';
	elseif (($_POST['telemetry_send_btnsend'] ?? null) === '1'
		&& !array_diff(array_keys($_POST), ['csrf', 'telemetry_send_btnsend']))
		$action = 'send';
	elseif (($_POST['hub_owner'] ?? null) === '1'
		&& !array_diff(array_keys($_POST), ['csrf', 'hub_owner', 'challenge'])
		&& is_string($_POST['challenge'] ?? null)
		&& preg_match('/^[0-9a-f]{32}$/D', $_POST['challenge']))
		$action = 'ownership';
	else
	{
		http_response_code(400);
		exit;
	}
}

require_once __DIR__ . '/database_state.php';
$domain = (string)($_GS['domain'] ?? '');
if (!UpdateStatusService::isReconciled(cfg_update_status($_cfg, $domain)))
{
	if ($action !== null) http_response_code(503);
	include __DIR__ . '/_header.php';
	echo '<aside class="rounded-lg border p-5">' . htmlspecialchars(cfg_t('configurator.lifecycle.pending_detail')) . '</aside>';
	include __DIR__ . '/_footer.php';
	return;
}

// The configurator skips module/auth.php. Load the existing identity, retry payload
// and consent before creating a reporter. A GET must never register an installation.
require_once dirname(__DIR__) . '/dbinit.php';
$settings = $db->fetchRows($db->select('Cfg', 'Module, Prop, Val',
	"Module='Telemetry' OR (Module='Demo' AND Prop='Mode')"));
if (!is_array($settings))
{
	http_response_code(503);
	exit;
}
foreach ($settings as $row)
	$_cfg[$row['Module'] . '_' . $row['Prop']] = $row['Val'];

$demo = file_exists('tpl_c/demo') || !empty($_GS['demo']) || !empty($_cfg['Demo_Mode'])
	|| in_array(strtolower(trim((string)($_cfg['demo_mode'] ?? ''))), ['1', 'true', 'yes', 'on'], true);
$share = !$demo && (bool)($_cfg['Telemetry_SharePublicStats'] ?? 1);
$_cfg['Telemetry_SharePublicStats'] = (int)$share;
if ($demo && $action === 'save')
{
	$cfgSecurity->audit('telemetry_save', 'blocked', $cfgClientIp, ['reason' => 'demo']);
	http_response_code(403);
	exit;
}

// Prove control of the configured site without exposing the installation key.
$canConfirm = $domain === 'h-script.com' && ($_SERVER['HTTP_HOST'] ?? '') === $domain
	&& hsIsHttpsRequest() && !empty($_cfg['Telemetry_InstallationID']) && !empty($_cfg['Telemetry_Token']);
$ownershipResponse = null;
$ownershipStatus = 'unknown';
$ownershipUntil = 0;
if ($canConfirm && $method === 'GET')
	[$ownershipStatus, $ownershipUntil] = TelemetryReporter::ownershipStatus($_cfg, $domain);
if ($action === 'ownership')
{
	if (!$canConfirm)
	{
		http_response_code(403);
		exit;
	}
	$ownershipResponse = substr(hash_hmac('sha256',
		'hs-owner-v1:hub.h-script.com:' . $domain . ':' . $_cfg['Telemetry_InstallationID'] . ':' . $_POST['challenge'],
		hash('sha256', $_cfg['Telemetry_Token'])), 0, 32);
	$ownershipStatus = 'pending';
	$action = null;
}
if ($action !== null)
{
	$ok = false;
	$saved = false;
	try
	{
		if ($action === 'save')
		{
			$share = isset($_POST['share_public_stats']);
			TransactionScope::run($db->link, static function () use ($db, $share): void {
				foreach (['Enabled' => 1, 'SharePublicStats' => (int)$share] as $prop => $value)
					if ($db->replace('Cfg', ['Module' => 'Telemetry', 'Prop' => $prop, 'Val' => $value]) === false)
						throw new RuntimeException('telemetry_save_failed');
			});
			$saved = true;
			$_cfg['Telemetry_Enabled'] = 1;
			$_cfg['Telemetry_SharePublicStats'] = (int)$share;
			$result = (new TelemetryReporter($db, $_cfg, $domain))->register(true);
		}
		else
		{
			$stats = null;
			if ($share)
			{
				// Use the same enabled currencies, rates and deposit totals as the daily job.
				useLib('depo');
				$totals = $db->fetchRows($db->select('Cfg', 'Module, Prop, Val',
					"(Module='Depo' AND Prop LIKE 'S%') OR (Module='Bal' AND Prop LIKE 'Rate%')"));
				$_currs = $db->fetchIDRows($db->select('Currs', 'cID, cCID, cCurrID', 'cDisabled=0', null, 'cID'), false, 'cID');
				if (!is_array($totals) || !is_array($_currs))
					throw new RuntimeException('telemetry_statistics_unavailable');
				foreach ($totals as $row)
					$_cfg[$row['Module'] . '_' . $row['Prop']] = $row['Val'];
				$_vcurrs = [];
				foreach ($_currs as $cid => $currency)
				{
					$code = ($currency['cCID'] ?? '') === 'CCT' ? WalletPortfolio::code($currency, $cid) : $currency['cCurrID'];
					$_vcurrs[$code][] = $cid;
				}
				$stats = PublicStats::fromDepositStats(depoGetStat(), $_currs);
			}
			$result = (new TelemetryReporter($db, $_cfg, $domain))->report($stats, true);
		}
		$ok = !empty($result['ok']);
		$message = match (true) {
			($result['error'] ?? '') === 'telemetry_cooldown' => $saved ? 'saved_cooldown' : 'cooldown',
			$saved => $ok ? 'saved' : 'saved_offline',
			!$ok => 'send_failed',
			!empty($result['report_deferred']) => 'deferred',
			default => 'sent',
		};
	}
	catch (Throwable)
	{
		$message = $action === 'send' ? 'send_failed' : ($saved ? 'saved_offline' : 'save_failed');
	}
	$cfgSecurity->audit('telemetry_' . $action, $ok ? 'success' : 'failed', $cfgClientIp);
	addMsg(cfg_t($prefix . $message), !$ok);
	header('Location: ?hub', true, 303);
	exit;
}

$escape = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$label = static fn(string $key): string => $escape(cfg_t($prefix . $key));
$date = static fn(int $timestamp): string => $timestamp > 0 ? gmdate('Y-m-d H:i:s', $timestamp) . ' UTC' : $label('no_data');
$lastAttempt = (int)($_cfg['Telemetry_LastAttemptAt'] ?? 0);
$lastSuccess = (int)($_cfg['Telemetry_LastSuccessAt'] ?? 0);
$status = (int)($_cfg['Telemetry_LastStatus'] ?? 0);
$state = $lastAttempt && $lastAttempt >= $lastSuccess && (!empty($_cfg['Telemetry_LastError']) || $status >= 400)
	? 'error' : (empty($_cfg['Telemetry_Registered']) || !$lastSuccess ? 'waiting' : 'connected');
$dns = (string)($_cfg['Telemetry_DnsStatus'] ?? '');
if (!in_array($dns, ['matched', 'mismatch', 'unresolved', 'invalid'], true)) $dns = 'unresolved';
$proofUntil = (int)($_cfg['Telemetry_DomainVerifiedUntil'] ?? 0);
$installationId = (string)($_cfg['Telemetry_InstallationID'] ?? '');
$csrf = $escape(ConfiguratorCsrf::token());

include __DIR__ . '/_header.php';
$siteDomain = $domain ?: (string)($_cfg['Telemetry_Domain'] ?? '');
$serviceSite = strtolower(rtrim($siteDomain, '.')) === 'h-script.com';
?>
<div class="hs-hub" hx-history="false">
	<header class="hh-site">
		<div class="hh-line">
			<i class="fa-solid fa-globe hh-icon" aria-hidden="true"></i>
			<h1 dir="auto"><?= $siteDomain !== '' ? $escape($siteDomain) : $label('no_data') ?></h1>
			<span class="hh-version">H-Script <?= $escape(Application::version()) ?></span>
		</div>
		<?php if (!$canConfirm): ?>
			<a class="hh-link" href="https://hub.h-script.com/" rel="noopener noreferrer" target="_blank" hx-boost="false">
				<?= $label('open_hub') ?><i class="fa-solid fa-arrow-up-right-from-square" aria-hidden="true"></i>
			</a>
		<?php endif ?>
	</header>

	<?php if ($canConfirm): ?>
	<section id="hh-ownership" data-ownership-status="<?= $escape($ownershipStatus) ?>"
		data-unknown="<?= $label('owner_unknown') ?>" data-retry="<?= $label('owner_retry') ?>"
		class="hh-box hh-connection" aria-labelledby="hh-proof">
		<div class="hh-line">
			<h2 id="hh-proof"><i class="fa-solid fa-shield-halved" aria-hidden="true"></i><?= $label('owner_title') ?></h2>
			<span role="status" class="hh-status hh-<?= $escape($ownershipStatus) ?>"><?= $label('owner_' . $ownershipStatus) ?></span>
		</div>
		<div class="hh-actions">
			<a class="hh-link" data-refresh-ownership href="?hub" hx-boost="false">
				<i class="fa-solid fa-rotate" aria-hidden="true"></i><?= $label('owner_refresh') ?>
			</a>
			<a class="hh-button" href="https://hub.h-script.com/admin/services?section=ownership" target="_blank" rel="noopener noreferrer" hx-boost="false">
				<?= $label('open_hub') ?><i class="fa-solid fa-arrow-up-right-from-square" aria-hidden="true"></i>
			</a>
		</div>
		<div class="hh-description" aria-live="polite">
			<?php if ($ownershipStatus === 'active'): ?>
				<p><?= $label('owner_access') ?></p>
				<p class="hh-note"><?= $label('owner_until') ?> <time datetime="<?= gmdate('c', $ownershipUntil) ?>"
					data-valid-seconds="<?= max(0, $ownershipUntil - time()) ?>"><?= $date($ownershipUntil) ?></time></p>
			<?php elseif ($ownershipStatus === 'unknown'): ?>
				<p><?= $label('owner_retry') ?></p>
			<?php endif ?>
		</div>
		<?php if ($ownershipResponse !== null): ?>
			<details class="hh-verification" open>
				<summary><?= $label('owner_result') ?><i class="fa-solid fa-chevron-down" aria-hidden="true"></i></summary>
				<div class="hh-fields">
					<input id="hh-response" type="text" readonly dir="ltr" value="<?= $escape($ownershipResponse) ?>"
						autocomplete="off" spellcheck="false" aria-label="<?= $label('owner_result') ?>" aria-describedby="hh-return">
					<button type="button" class="hh-button hh-main" data-copy-target="hh-response">
						<i class="fa-regular fa-copy" aria-hidden="true"></i><?= $label('owner_copy') ?>
					</button>
				</div>
				<p id="hh-return" data-expired="<?= $label('owner_expired') ?>"><?= $label('owner_return') ?> <?= $label('owner_pending_hint') ?></p>
			</details>
		<?php endif ?>
		<details class="hh-verify"<?= $ownershipStatus === 'inactive' ? ' open' : '' ?>>
			<?php $requestLabel = $label($ownershipResponse !== null ? 'owner_again' : 'owner_challenge'); ?>
			<summary>
				<span data-repeat="<?= $label('owner_repeat') ?>" data-request="<?= $requestLabel ?>"><?= $ownershipStatus === 'active' ? $label('owner_repeat') : $requestLabel ?></span>
				<i class="fa-solid fa-chevron-down" aria-hidden="true"></i>
			</summary>
			<form method="post" action="?hub" hx-boost="false" autocomplete="off">
				<input type="hidden" name="csrf" value="<?= $csrf ?>">
				<label for="hh-challenge"><?= $label('owner_note') ?></label>
				<div class="hh-fields">
					<input id="hh-challenge" name="challenge" type="text" required minlength="32" maxlength="32" dir="ltr"
						pattern="[a-f0-9]{32}" spellcheck="false" autocapitalize="none" placeholder="<?= $label('owner_placeholder') ?>">
					<button class="hh-button hh-main" type="submit" name="hub_owner" value="1"><?= $label('owner_generate') ?></button>
				</div>
			</form>
		</details>
	</section>
	<?php elseif (!$serviceSite): ?>
	<section class="hh-box hh-connection" aria-labelledby="hh-identity">
		<h2 id="hh-identity"><i class="fa-regular fa-user" aria-hidden="true"></i>H-Script ID</h2>
		<div class="hh-actions">
			<a class="hh-button" href="/admin/account/setup#hsid-settings" hx-boost="false">
				<?= $label('hsid_settings') ?><i class="fa-solid fa-arrow-right" aria-hidden="true"></i>
			</a>
		</div>
		<p class="hh-description"><?= $label('hsid_hint') ?></p>
	</section>
	<?php endif ?>

	<section data-telemetry aria-labelledby="hh-telemetry">
		<h2 id="hh-telemetry"><?= $label('telemetry') ?></h2>
		<div class="hh-pair hh-box">
			<section class="hh-area" data-report-state="<?= $state ?>" aria-labelledby="hh-report">
				<div class="hh-line">
					<h3 id="hh-report"><i class="fa-solid fa-tower-broadcast" aria-hidden="true"></i><?= $label('reports') ?></h3>
					<span class="hh-status hh-<?= $state ?>"><?= $label($state) ?></span>
				</div>
				<p><?= $label('purpose') ?></p>
				<dl class="hh-times">
					<div><dt><?= $label('last_success') ?></dt><dd><?= $date($lastSuccess) ?></dd></div>
					<?php if ($state === 'error'): ?>
						<div><dt><?= $label('last_attempt') ?></dt><dd><?= $date($lastAttempt) ?></dd></div>
					<?php endif ?>
				</dl>
				<form method="post" action="?hub" name="telemetry_send" hx-boost="false" class="hh-save">
					<input type="hidden" name="csrf" value="<?= $csrf ?>">
					<button type="submit" name="telemetry_send_btnsend" value="1" class="hh-button" aria-describedby="hh-send-hint">
						<i class="fa-regular fa-paper-plane" aria-hidden="true"></i><?= $label('send') ?>
					</button>
					<span class="hh-note" id="hh-send-hint"><?= $label('saved_mode') ?></span>
				</form>
			</section>
			<section class="hh-area" data-sharing="<?= $share ? 'on' : 'off' ?>" aria-labelledby="hh-sharing">
				<div class="hh-line">
					<h3 id="hh-sharing"><i class="fa-solid fa-chart-simple" aria-hidden="true"></i><?= $label('aggregate') ?></h3>
					<span class="hh-status<?= $share ? ' hh-connected' : '' ?>"><?= $label($share ? 'enabled' : 'disabled') ?></span>
				</div>
				<p id="hh-scope"><?= $label('share_explain') ?></p>
				<?php if ($demo) { ?>
					<p class="hh-locked"><i class="fa-solid fa-lock" aria-hidden="true"></i><?= $label('demo') ?></p>
				<?php } else { ?>
					<form method="post" action="?hub" name="telemetry_settings" hx-boost="false" class="hh-share-form">
						<input type="hidden" name="csrf" value="<?= $csrf ?>">
						<label class="hh-toggle">
							<input type="checkbox" name="share_public_stats" value="1" <?= $share ? 'checked' : '' ?> aria-describedby="hh-scope">
							<span><?= $label('consent') ?></span>
						</label>
						<div class="hh-save">
							<button type="submit" name="telemetry_settings_btnsave" value="1" class="hh-button hh-main"><?= $label('save_stats') ?></button>
						</div>
					</form>
				<?php } ?>
			</section>
			<details class="hh-details">
				<summary><i class="fa-solid fa-circle-info" aria-hidden="true"></i><?= $label('details') ?><i class="fa-solid fa-chevron-down" aria-hidden="true"></i></summary>
				<div class="hh-diagnostics">
					<dl class="hh-grid">
						<?php if ($state !== 'error'): ?>
							<div><dt><?= $label('last_attempt') ?></dt><dd><?= $date($lastAttempt) ?></dd></div>
						<?php endif ?>
						<div><dt><?= $label('installation_id') ?></dt><dd><?= preg_match('/^[a-f0-9]{8}-(?:[a-f0-9]{4}-){3}[a-f0-9]{12}$/D', $installationId) ? $escape($installationId) : $label('no_data') ?></dd></div>
						<div><dt><?= $label('installed') ?></dt><dd><?= $date((int)($_cfg['Telemetry_InstalledAt'] ?? 0)) ?></dd></div>
						<div><dt><?= $label('next_attempt') ?></dt><dd><?= $date((int)($_cfg['Telemetry_NextAttemptAt'] ?? 0)) ?></dd></div>
						<div><dt><?= $label('last_response') ?></dt><dd><?= $status > 0 ? 'HTTP ' . $status : $label($lastAttempt ? 'no_answer' : 'no_data') ?></dd></div>
						<div><dt><?= $label('dns_status') ?></dt><dd><?= $label('dns_' . $dns) ?></dd></div>
						<div><dt><?= $label('dns_checked') ?></dt><dd><?= $date((int)($_cfg['Telemetry_DnsCheckedAt'] ?? 0)) ?></dd></div>
						<div><dt><?= $label('domain_proof') ?></dt><dd><?= $proofUntil > time() ? $label('proof_verified') . ' ' . $date($proofUntil) : $label('proof_pending') ?></dd></div>
					</dl>
					<p><?= $label('dns_tip') ?></p>
					<dl class="hh-scope">
						<div><dt><?= $label('reports') ?></dt><dd><?= $label('technical_data') ?></dd></div>
						<div><dt><?= $label('aggregate') ?></dt><dd><?= $label('share_detail') ?></dd></div>
						<div><dt><?= $label('privacy') ?></dt><dd><?= $label('not_shared') ?></dd></div>
					</dl>
				</div>
			</details>
		</div>
	</section>
</div>
<?php include __DIR__ . '/_footer.php'; ?>
