<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

use HScript\Template\View;
use HScript\Update\ConfiguratorRouteRegistry;

require_once dirname(__DIR__) . '/vendor/autoload.php';

function cfgPasswordAssert(bool $ok, string $message): void
{
	if (!$ok) throw new RuntimeException($message);
}

function cfgRun(string $root, array $args, string $input, int $expected = 0): string
{
	$process = proc_open([PHP_BINARY, ...$args], [0 => ['pipe', 'r'], 1 => ['pipe', 'w']], $pipes,
		$root, ['OBSERVABILITY_LOG_PATH' => $root . '/events.ndjson']);
	cfgPasswordAssert(is_resource($process), 'Cannot start isolated PHP fixture');
	fwrite($pipes[0], $input);
	fclose($pipes[0]);
	$output = stream_get_contents($pipes[1]);
	fclose($pipes[1]);
	cfgPasswordAssert(proc_close($process) === $expected, 'Unexpected configurator exit code');
	return $output;
}

// Controllers exit after dispatch. Run each request in a fresh CLI process, without a server or DB.
function cfgRequest(string $root, string $route, bool|string $logged, array $post = [], string $lang = 'en',
	?string $method = null, ?string $origin = null): array
{
	$worker = <<<'PHP'
	[$route, $logged, $_POST, $lang, $method, $origin] = json_decode(stream_get_contents(STDIN), true, 16, JSON_THROW_ON_ERROR);
	$_SERVER['REQUEST_METHOD'] = $method ?? ($_POST ? 'POST' : 'GET');
	if ($origin !== null) $_SERVER['HTTP_ORIGIN'] = $origin;
	$_SERVER['SERVER_NAME'] = 'fixture.invalid';
	$_GET = $route === '' ? [] : [$route => '1'];
	require $argv[1];
	ini_set('error_log', getcwd() . '/errors.log');
	session_save_path(getcwd());
	startSessionSafely();
	$_cfg = ['cfg_link' => '_cfg'];
	$_SESSION['cfg_lang'] = $lang;
	if ($logged) $_SESSION['cfg_logged'] = $logged === true ? 1 : $logged;
	$_SESSION['_cfg_csrf'] = str_repeat('a', 64);
	ob_start();
	register_shutdown_function(static function () {
		if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
		if (!session_start(['read_and_close' => true])) exit(1);
		echo json_encode([http_response_code(), !empty($_SESSION['cfg_logged']), isset($_SESSION['_cfg_csrf']),
			ob_get_clean(), $_SESSION['cfg_lang'], array_map('basename', get_included_files())], JSON_THROW_ON_ERROR);
	});
	require 'module/_config/index.php';
	PHP;
	return json_decode(cfgRun($root, ['-r', $worker, dirname(__DIR__) . '/vendor/autoload.php'],
		json_encode([$route, $logged, $post, $lang, $method, $origin], JSON_THROW_ON_ERROR)), true, 16, JSON_THROW_ON_ERROR);
}

$fixture = dirname(__DIR__) . '/logs/configurator-' . bin2hex(random_bytes(8));
$dir = $fixture . '/module/_config';
$path = $dir . '/pass';
cfgPasswordAssert(mkdir($dir, 0700, true), 'Cannot create configurator fixture');
try {
	foreach (['index', 'translations', 'login', 'pass', 'setup', 'hub', 'database_state', 'password', 'prepare-password', '_header', '_footer'] as $file)
		copy(dirname(__DIR__) . "/module/_config/$file.php", "$dir/$file.php");
	mkdir($fixture . '/lang', 0700);
	foreach (['en', 'ru'] as $lang)
		copy(dirname(__DIR__) . "/lang/$lang.json", "$fixture/lang/$lang.json");

	cfgPasswordAssert(ConfiguratorRouteRegistry::get('pass')['access'] === ConfiguratorRouteRegistry::AUTHENTICATED_MAINTENANCE,
		'Password change must require authentication');
	$hubRoute = ConfiguratorRouteRegistry::get('hub');
	cfgPasswordAssert($hubRoute['access'] === ConfiguratorRouteRegistry::AUTHENTICATED_MAINTENANCE
		&& $hubRoute['methods'] === ['GET', 'POST'] && $hubRoute['mutates_server_state'] === true,
		'Hub must require authenticated maintenance');
	$csrf = ['csrf' => str_repeat('a', 64)];
	$original = 'synthetic-first-passphrase';
	$next = 'synthetic-second-passphrase';
	$login = ['bLogin' => '1', 'pass' => $original];
	$change = ['bSave' => '1', 'newPass' => $next, 'confirmPass' => $next];
	$blocked = static function (string $route, bool $logged, array $post = [], string $lang = 'en') use ($fixture): void {
		[$code, $access, $token, $body] = cfgRequest($fixture, $route, $logged, $post, $lang);
		$message = View::translationReadBundledFile($lang)['configurator.index.configurator_protection_is_temporarily_unavailable'];
		cfgPasswordAssert($code === 503 && !$access && !$token && $body === $message, "Unprepared route: $route");
	};
	$blocked('login', false);
	$blocked('login', false, $login + $csrf);
	foreach (['', ...ConfiguratorRouteRegistry::keys()] as $route) $blocked($route, true);
	$blocked('pass', true, $change + $csrf, 'ru');
	$blocked('setup', true, ['bSave' => '1'] + $csrf);
	$blocked('login', true, ['cfg_preference' => 'theme', 'value' => 'light'] + $csrf);
	cfgPasswordAssert(!file_exists($path) && !file_exists($fixture . '/_config.php'), 'Web request initialized configuration');
	mkdir($path);
	$blocked('setup', true);
	rmdir($path);
	foreach (['', " \n", 'plaintext', '$2y$10$broken', '$argon2id$v=19$m=65536,t=4,p=1$short'] as $invalid) {
		file_put_contents($path, $invalid);
		$blocked('pass', true, $change + $csrf);
		cfgPasswordAssert(file_get_contents($path) === $invalid, 'Web request replaced invalid credentials');
	}
	unlink($path);

	$prepare = ['module/_config/prepare-password.php'];
	cfgRun($fixture, $prepare, " \n", 64);
	cfgPasswordAssert(!file_exists($path), 'Empty password provisioned');
	cfgPasswordAssert(cfgRun($fixture, $prepare, "$original\n") === '', 'Preparation produced output');
	$hash = file_get_contents($path);
	cfgPasswordAssert((fileperms($path) & 0777) === 0600 && password_verify($original, $hash), 'Invalid prepared file');
	cfgRun($fixture, $prepare, $next, 73);
	cfgRequest($fixture, 'pass', false, $change + $csrf + ['currentPass' => $original]);
	cfgPasswordAssert(file_get_contents($path) === $hash, 'Existing password overwritten');
	cfgPasswordAssert(!cfgRequest($fixture, 'login', false, $login)[1], 'Login without CSRF');
	cfgPasswordAssert(!cfgRequest($fixture, 'login', false, ['pass' => $next] + $login + $csrf)[1], 'Wrong password accepted');
	cfgPasswordAssert(cfgRequest($fixture, 'login', false, $login + $csrf)[1], 'Locally prepared login failed');

	// Preserve the shared Docker file and upgrade a legacy credential only after verification.
	rename($path, $fixture . '/shared-pass');
	symlink($fixture . '/shared-pass', $path);
	file_put_contents($path, md5('fixture.invalid' . $original));
	[, $access, $token] = cfgRequest($fixture, 'login', false, $login + $csrf);
	$hash = file_get_contents($path);
	cfgPasswordAssert($access && !$token && password_verify($original, $hash), 'Legacy login or upgrade failed');
	$current = ['currentPass' => $original];
	$session = hash('sha256', $hash);
	// Stop at the real dispatcher, before any installation or maintenance work.
	foreach (ConfiguratorRouteRegistry::all() as $route => $entry) {
		[$code, $access, $token, , , $files] = cfgRequest($fixture, $route, $session, $csrf, 'en', 'PUT');
		cfgPasswordAssert($code === 405 && $access && $token && !in_array("$route.php", $files, true),
			"Unexpected method accepted by $route");
		if ($route === 'login') continue;
		[$code, $access, $token, , , $files] = cfgRequest($fixture, $route, false, $csrf);
		cfgPasswordAssert($code === 302 && !$access && $token && !in_array("$route.php", $files, true), "Anonymous dispatch to $route");
	}
	foreach (['ru' => 'en', 'en' => 'ru'] as $lang => $other) {
		$preference = ['cfg_preference' => 'lang', 'value' => $other];
		foreach ([false, $session] as $identity) {
			foreach ([[], ['csrf' => ['invalid']], ['csrf' => str_repeat('b', 64)]] as $bad) {
				[$code, , $token, , $saved] = cfgRequest($fixture, 'login', $identity, $preference + $bad, $lang);
				cfgPasswordAssert($code === 403 && $token && $saved === $lang, 'Invalid preference token');
			}
			[$code, , $token, , $saved] = cfgRequest($fixture, 'login', $identity, $preference + $csrf,
				$lang, 'POST', 'https://other.invalid');
			cfgPasswordAssert($code === 403 && $token && $saved === $lang, 'Cross-origin preference');
			[$code, , $token, , $saved] = cfgRequest($fixture, 'login', $identity, $preference + $csrf,
				$lang, 'POST', 'http://fixture.invalid');
			cfgPasswordAssert($code === 303 && !$token && $saved === $other, 'Valid preference failed');
		}
	}
	[$code, , $token, , , $files] = cfgRequest($fixture, 'setup', $session, ['bSave' => '1'] + $csrf,
		'en', 'POST', 'https://other.invalid');
	cfgPasswordAssert($code === 302 && $token && in_array('setup.php', $files, true) && !file_exists($fixture . '/_config.php'),
		'Cross-origin setup was not refused');

	$save = ['telemetry_settings_btnsave' => '1'];
	$send = ['telemetry_send_btnsend' => '1'];
	foreach ([$save, $send] as $command) {
		foreach ([[], ['csrf' => ['invalid']], ['csrf' => str_repeat('b', 64)]] as $bad) {
			[$code, , $token, , , $files] = cfgRequest($fixture, 'hub', $session, $command + $bad);
			cfgPasswordAssert($code === 403 && $token && !in_array('database_state.php', $files, true),
				'Hub accepted a missing or invalid token');
		}
		[$code, , $token] = cfgRequest($fixture, 'hub', $session, $command + $csrf, 'en', 'POST', 'https://other.invalid');
		cfgPasswordAssert($code === 403 && $token, 'Hub accepted a foreign Origin');
		[$code, , , $body, , $files] = cfgRequest($fixture, 'hub', $session, $command + $csrf);
		cfgPasswordAssert($code === 503 && !in_array('dbinit.php', $files, true)
			&& !str_contains($body, 'name="telemetry_send"'), 'Hub ran before installation was ready');
	}
	foreach ([[], $save + $send, $send + ['share_public_stats' => '1'], $save + ['share_public_stats' => ['1']],
		$save + ['share_public_stats' => '0'], $save + ['Telemetry_InstallationID' => 'invalid']] as $invalid) {
		[$code, , $token, , , $files] = cfgRequest($fixture, 'hub', $session, $invalid + $csrf);
		cfgPasswordAssert($code === 400 && !$token && !in_array('database_state.php', $files, true),
			'Malformed Hub mutation reached the database or did not consume CSRF');
	}

	cfgPasswordAssert(!cfgRequest($fixture, 'pass', true, $change + $current + $csrf)[1], 'Legacy session still valid');
	foreach ([$change + $current, $change + $csrf, ['currentPass' => 'wrong'] + $change + $csrf,
		['confirmPass' => 'wrong'] + $change + $current + $csrf] as $post) {
		cfgRequest($fixture, 'pass', $session, $post);
		cfgPasswordAssert(file_get_contents($path) === $hash, 'Invalid change modified password');
	}
	[, $access, $token] = cfgRequest($fixture, 'pass', $session, $change + $current + $csrf);
	cfgPasswordAssert($access && !$token && is_link($path) && password_verify($next, file_get_contents($fixture . '/shared-pass')),
		'Authenticated password change failed');
	cfgPasswordAssert(!cfgRequest($fixture, 'pass', $session)[1], 'Old session survived password change');
	cfgPasswordAssert(!cfgRequest($fixture, 'login', false, $login + $csrf)[1], 'Previous password still accepted');
	cfgPasswordAssert(cfgRequest($fixture, 'login', false, ['pass' => $next] + $login + $csrf)[1], 'Saved password cannot be read');
} finally {
	$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($fixture, FilesystemIterator::SKIP_DOTS),
		RecursiveIteratorIterator::CHILD_FIRST);
	foreach ($files as $file) {
		if ($file->isLink() || !$file->isDir()) unlink($file->getPathname());
		else rmdir($file->getPathname());
	}
	rmdir($fixture);
}
