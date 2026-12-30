<?php

declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

if (getenv('H_SCRIPT_SESSION_MUTATION_TEST') !== '1' || getenv('H_SCRIPT_UPDATE_SERVICE_TEST') !== '1'
	|| getenv('DB_NAME') !== 'fixture' || getenv('DB_HOST') !== 'database:3306'
	|| getenv('APP_DOMAIN') !== 'fixture.invalid' || getenv('REDIS_ENABLED') !== '0') exit(2);
$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';
require $root . '/module/_config.php';
$cases = require __DIR__ . '/fixtures/mutation_cases.php';
$db = new HScript\Database\Connection();
if (!$db->open(getenv('DB_HOST'), getenv('DB_NAME'), getenv('DB_USER'), getenv('DB_PASSWORD')))
	throw new RuntimeException('Disposable DB unavailable');

$checks = 0;
$context = 'fixture';
$assert = static function (bool $ok, string $message) use (&$checks, &$context): void {
	if (!$ok) throw new RuntimeException("$context: $message");
	$checks++;
};
$actors = array('user' => 1, 'manager' => 10, 'admin' => 90, 'owner' => 99, 'disabled' => 1, 'peer' => 1);
$users = array();
foreach ($actors as $actor => $level)
{
	$user = $db->fetch1Row($db->select('Users', 'uID,uLevel,uState,uLang,uTheme', 'uLogin=?', array('phase4-' . $actor)));
	$assert($user && (int)$user['uLevel'] === $level && (int)$user['uState'] === (int)($actor !== 'disabled'), $actor);
	$users[$actor] = $user;
}
$base = 'http://fixture.invalid';
$clients = array();
$request = static function (string $actor, string $path, ?array $fields = null, bool $hx = false,
	array $headers = array(), ?string $method = null) use (&$clients, $base): array {
	if (!isset($clients[$actor]))
	{
		$clients[$actor] = curl_init();
		curl_setopt_array($clients[$actor], array(
			CURLOPT_COOKIEFILE => '', CURLOPT_PROXY => '', CURLOPT_RETURNTRANSFER => true,
			CURLOPT_FOLLOWLOCATION => false, CURLOPT_CONNECTTIMEOUT => 2, CURLOPT_TIMEOUT => 10,
			CURLOPT_RESOLVE => array('fixture.invalid:80:127.0.0.1'),
		));
	}
	$curl = $clients[$actor];
	if ($hx) $headers[] = 'HX-Request: true';
	$result = array();
	curl_setopt_array($curl, array(
		CURLOPT_URL => $base . '/' . $path, CURLOPT_HTTPHEADER => $headers,
		CURLOPT_CUSTOMREQUEST => $method ?? ($fields === null ? 'GET' : 'POST'),
		CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$result): int {
			$pair = explode(':', $line, 2);
			if (count($pair) === 2) $result[strtolower(trim($pair[0]))] = trim($pair[1]);
			return strlen($line);
		},
	));
	if ($fields === null) curl_setopt($curl, CURLOPT_HTTPGET, true);
	else curl_setopt($curl, CURLOPT_POSTFIELDS, http_build_query($fields));
	$text = curl_exec($curl);
	if ($text === false) throw new RuntimeException(curl_error($curl));
	return array(curl_getinfo($curl, CURLINFO_RESPONSE_CODE), $text, $result);
};
$redirect = static function (array $response, bool $hx, string $target) use ($assert, $base): void {
	[$status, , $headers] = $response;
	$assert($status === ($hx ? 200 : 302) && ($headers[$hx ? 'hx-redirect' : 'location'] ?? '') === "$base/$target"
		&& !isset($headers[$hx ? 'location' : 'hx-redirect']), "expected redirect to $target, got $status");
};
$input = static function (string $html, string $name, string $scope = ''): string {
	$doc = new DOMDocument();
	@$doc->loadHTML($html, LIBXML_NONET);
	$field = (new DOMXPath($doc))->query($scope . '//input[@name="' . $name . '"]')->item(0);
	if (!$field || !$field->getAttribute('value')) throw new RuntimeException("Missing form field $name");
	return $field->getAttribute('value');
};
$tokens = array();
foreach ($actors as $actor => $level)
{
	[$status, $html] = $request($actor, 'login');
	$assert($status === 200, 'login page');
	$response = $request($actor, 'login', array('login_frm_btn' => '1', 'Login' => 'phase4-' . $actor,
		'Pass' => 'synthetic-phase4-password', '__Cert' => $input($html, '__Cert', '//form[@name="login_frm"]')));
	if ($actor === 'disabled')
	{
		$assert($response[0] === 200, 'disabled login');
		$redirect($request($actor, 'cabinet'), false, 'login?url=cabinet');
		continue;
	}
	$assert($response[0] === 302, "$actor login");
	[$status, $html] = $request($actor, 'cabinet');
	$assert($status === 200, "$actor cookie");
	$tokens[$actor] = $input($html, 'session_csrf');
}

$marker = $root . '/tpl_c/demo';
$assert(!file_exists($marker), 'unexpected demo marker');
$tag = 'synthetic-route-' . bin2hex(random_bytes(6));
$ids = $settings = array();
$tables = array('News' => 'nID', 'FAQ' => 'fID', 'Calend' => 'cID', 'Review' => 'oID',
	'Jobs' => 'jID', 'Msg' => 'mID', 'MBox' => 'bID');
$snapshot = static function () use ($tables, $db): array {
	$data = array();
	foreach ($tables + array('Opers' => 'oID', 'Wallets' => 'wuID,wcID', 'Deps' => 'dID',
		'Plans' => 'pID', 'Cfg' => 'Module,Prop', 'Tickets' => 'tID', 'TMsg' => 'mID') as $table => $order)
		$data[$table] = $db->fetchRows($db->select($table, '*', '1', null, $order));
	$data['Users'] = $db->fetchRows($db->select('Users', 'uID,uState,uLevel,uGroup,uLang,uTheme', '1', null, 'uID'));
	$data['AddInfo'] = $db->fetchRows($db->select('AddInfo', 'auID,aMenuPins', '1', null, 'auID'));
	return $data;
};
$original = $snapshot();
try
{
	// Exercise enabled controller branches without submitting any financial data.
	foreach (array('Msg' => 'Mode', 'Depo' => 'ChargeMode') as $module => $property)
	{
		$settings[$module] = array($property, $db->fetch1Row($db->select('Cfg', '*',
			'Module=? and Prop=?', array($module, $property))));
		$db->replace('Cfg', array('Module' => $module, 'Prop' => $property, 'Val' => 2));
	}
	foreach (array(
		'News' => array('nTopic' => $tag), 'FAQ' => array('fQuestion' => $tag, 'fHidden' => 1),
		'Calend' => array('cYear' => 2001, 'cMonth' => 1, 'cDay' => 1), 'Review' => array('oText' => $tag),
		'Jobs' => array('jType' => 'fixture', 'jPayload' => '{}', 'jState' => 9),
		'Msg' => array('mTopic' => $tag, 'mText' => $tag, 'muID' => $users['admin']['uID'], 'mAttn' => 9),
	) as $table => $row)
	{
		$ids[$table] = (int)$db->insert($table, $row);
		$assert($ids[$table] > 0, $table);
	}
	$ids['MBox'] = (int)$db->insert('MBox', array('bmID' => $ids['Msg'], 'buID' => $users['user']['uID'],
		'buID2' => $users['admin']['uID']));
	$assert($ids['MBox'] > 0, 'MBox');
	$baseline = $snapshot();
	foreach (array(false, true) as $demo)
	{
		if ($demo) $assert(file_put_contents($marker, $tag) !== false, 'demo marker');
		$context = 'telemetry access';
		foreach (array(false, true) as $hx)
			foreach (array('anon', 'disabled', 'user', 'manager', 'admin', 'owner') as $actor)
				foreach (array(null, ['telemetry_settings_btnsave' => '1'], ['telemetry_send_btnsend' => '1']) as $fields)
				{
					$assert($request($actor, 'admin/setup/telemetry', $fields, $hx)[0] === 404, 'retired admin route');
					$redirect($request($actor, '_cfg?hub', $fields, $hx), $hx, '_cfg?login');
				}
		$assert($snapshot() === $baseline, 'telemetry changed without configurator access');
		foreach ($cases as $route => $case)
		{
			[$level, $kind] = $case;
			if (str_starts_with($kind, 'ticket-')) continue; // Dedicated action suites.
			$context = $route . ($demo ? ' demo' : ' normal');
			$path = $_rwlinks[$route][0];
			if ($route === 'review') $path = ($demo ? 'ru/' : 'en/') . $path . '/';
			if ($route === 'review/admin/review') $path .= '?add';
			$button = $case[2] ?? null;
			$body = match ($kind) {
				'pin' => array('pin_action' => 'pin', 'pin_item' => 'overview'),
				'bulk' => array('ids' => array($ids[$button]), $route . '_frm_btndel' => '1'),
				'financial-bulk' => array('ids' => array(0)) + ($button ? array($button => '1') : array()),
				'editor', 'oauth' => array(),
				default => array($button => '1'),
			};
			foreach (array(false, true) as $hx)
			{
				foreach (array('anon', 'disabled', 'user', 'manager', 'admin', 'owner') as $actor)
				{
					$guest = $actor === 'anon' || $actor === 'disabled';
					$response = $request($actor, $path, $kind === 'oauth' ? null : $body, $hx);
					[$status, $text, $headers] = $response;
					if ($guest && $level > 0 && $kind !== 'editor')
						$redirect($response, $hx, 'login?url=' . urlencode($path));
					elseif ((!$guest && $actors[$actor] < $level) || ($guest && $kind === 'editor'))
						$redirect($response, $hx, 'login');
					elseif ($kind === 'oauth')
						$redirect($response, $hx, $_rwlinks['balance/admin/currs'][0]); // No configured YM in fixture.
					elseif ($demo && $route === 'system/admin/setup_api' && $actor === 'admin')
						$redirect($response, $hx, $path); // Demo refusal precedes certificate validation.
					else
					{
						$assert($status === 403 && !isset($headers['location']) && !isset($headers['hx-redirect']),
							"$actor missing credential, got $status");
						if ($kind === 'editor') $assert(isset(json_decode($text, true)['error']), 'editor JSON');
						elseif ($kind !== 'pin')
							$assert(str_contains($text, str_starts_with($kind, 'financial')
								? 'Security: Wrong financial form token' : 'Security: Wrong form certificate'), "$actor wrong guard");
					}
				}
				if ($kind === 'oauth') continue;
				$actor = $level >= 50 ? 'owner' : 'user';
				if (in_array($kind, array('message', 'financial-receipt', 'preference'), true))
				{
					$repeat = $kind === 'preference' ? array('lang' => 'ru') : array('read_receipt' => 2147483647);
					foreach (array(null, $tokens['peer'], array($tokens[$actor])) as $bad)
						$assert($request($actor, $path, $repeat + array('session_csrf' => $bad), $hx)[0] === 403, 'receipt/preference token');
					$assert($request($actor, $path, $repeat + array('session_csrf' => $tokens[$actor]), $hx,
						array('Origin: https://other.invalid'))[0] === 403, 'foreign Origin with valid session token');
					if ($kind !== 'preference')
						$assert($request($actor, $path, $repeat + array('session_csrf' => $tokens[$actor]), $hx)[0] === 404, 'unknown receipt');
				}
				if ($kind === 'editor')
				{
					$assert($request($actor, $path, null, $hx)[0] === 405, 'editor method');
					continue;
				}
				if (str_starts_with($kind, 'financial'))
				{
					$body['session_csrf'] = $tokens[$actor];
					$assert($request($actor, $path, $body, $hx)[0] === 400, 'missing submission key');
					$body['financial_key'] = str_repeat('a', 48);
				}
				if ($kind !== 'pin')
					foreach (array('invalid', array('invalid')) as $bad)
						$assert($request($actor, $path, $body + array('__Cert' => $bad), $hx)[0] === 403, 'invalid certificate');
				$body['session_csrf'] = $tokens[$actor];
				$assert($request($actor, $path, $body, $hx, array('Origin: https://other.invalid'))[0] === 403,
					'cross-origin refusal');
				unset($body['session_csrf'], $body['financial_key']);
			}
			$assert($snapshot() === $baseline, 'rejection changed persistent data');
		}
		if ($demo)
		{
			// Reach the shared setup demo guard with a real, otherwise valid form.
			$context = 'news settings demo';
			foreach (array(false, true) as $hx)
			{
				$path = $_rwlinks['news/admin/setup'][0];
				[$status, $html] = $request('admin', $path);
				$assert($status === 200, 'settings form');
				$cert = $input($html, '__Cert', '//form[@name="news/admin/setup_frm"]');
				$fields = array('news/admin/setup_frm_btn' => '1', '__Cert' => $cert, 'ShowCount' => '11');
				$assert($request('admin', $path, $fields, $hx, array('Origin: null'))[0] === 403, 'origin');
				$redirect($request('admin', $path, $fields, $hx), $hx, $path);
				$assert($snapshot() === $baseline && $request('admin', $path, $fields, $hx)[0] === 403,
					'demo guard or consumed certificate');
			}
			$assert(unlink($marker), 'remove demo marker');
		}
	}

	$context = 'stateless';
	$apiError = static function (string $route, string $method, int $expected, string $code, array $headers = array())
		use ($assert, $request, $_rwlinks): void {
		[$status, $text] = $request('owner', $_rwlinks['api/v1/' . $route][0],
			$method === 'POST' ? array() : null, false, $headers, $method);
		$assert($status === $expected && (json_decode($text, true)['error']['code'] ?? null) === $code,
			"$route $method expected $code, got $status");
	};
	// A site owner cookie confers no API rights. The synthetic bearer is read-only.
	$repository = new HScript\Http\ApiTokenRepository($db);
	$issued = $repository->issue((int)$users['peer']['uID'], $tag, array('user:read'));
	$bearer = array('Authorization: Bearer ' . $issued['token']);
	foreach (array('deposit', 'withdraw') as $action)
	{
		$apiError($action, 'POST', 401, 'authentication_required');
		$apiError($action, 'POST', 403, 'insufficient_scope', $bearer);
		$apiError($action, 'PUT', 405, 'method_not_allowed', $bearer);
	}
	$assert(!$repository->revoke($issued['id'], (int)$users['user']['uID']), 'foreign token revocation');
	$assert($repository->revoke($issued['id'], (int)$users['peer']['uID']), 'own token revocation');
	foreach (array('deposit', 'withdraw') as $action)
		$apiError($action, 'POST', 401, 'invalid_token', $bearer);

	$ingestion = array('installations/register', 'installations/report', 'installations/domain-verification');
	foreach ($ingestion as $action) $apiError($action, 'POST', 503, 'ingestion_disabled');
	// The throwaway collector has no installations. Stop at method or bearer
	// validation, before reading any payload or attempting domain verification.
	$assert(!$db->count('Cfg', 'Module=? and Prop=?', array('telemetry', 'ingestion_enabled')), 'unexpected collector setting');
	$settings['telemetry'] = array('ingestion_enabled', null);
	$db->insert('Cfg', array('Module' => 'telemetry', 'Prop' => 'ingestion_enabled', 'Val' => 1));
	foreach ($ingestion as $action)
	{
		$apiError($action, 'GET', 405, 'method_not_allowed');
		$apiError($action, 'POST', 401, 'invalid_token');
	}
	$db->delete('Cfg', 'Module=? and Prop=?', array('telemetry', 'ingestion_enabled'));
	unset($settings['telemetry']);
	$assert($snapshot() === $baseline, 'stateless refusal changed persistent data');

	$context = 'message owner';
	$receipt = array('read_receipt' => $ids['MBox']);
	$assert($request('peer', 'message', $receipt + array('session_csrf' => $tokens['peer']))[0] === 404
		&& $snapshot() === $baseline, 'foreign receipt');
	$receipt['session_csrf'] = $tokens['user'];
	$assert($request('user', 'message', $receipt)[0] === 204, 'own receipt');
	$read = $snapshot();
	$assert((int)end($read['MBox'])['bRTS'] > 0 && $request('user', 'message', $receipt, true)[0] === 204
		&& $snapshot() === $read, 'receipt persistence or replay');

	$context = 'preferences';
	$assert($request('user', 'interface', array('session_csrf' => $tokens['user'], 'lang' => 'invalid'))[0] === 400
		&& $snapshot() === $read, 'invalid preference');
	foreach (array('ru', 'en') as $lang)
	{
		$hx = $lang === 'ru';
		$body = array('lang' => $lang, 'url' => 'cabinet', 'uID' => $users['peer']['uID']);
		if ($hx)
			$body['session_csrf'] = $tokens['user'];
		else
		{
			[$status, $html] = $request('user', 'interface');
			$assert($status === 200, 'interface form');
			$body += array('system_frm_btn' => '1', '__Cert' => $input($html, '__Cert', '//form[@name="system_frm"]'));
			$assert($request('user', 'interface', $body, false, array('Origin: https://other.invalid'))[0] === 403,
				'foreign Origin with live certificate');
		}
		$redirect($request('user', 'interface', $body, $hx, array('Origin: ' . $base)), $hx, 'cabinet');
		if (!$hx) $assert($request('user', 'interface', $body)[0] === 403, 'interface certificate replay');
		$assert($db->fetch1($db->select('Users', 'uLang', 'uID=?d', array($users['user']['uID']))) === $lang
			&& $db->fetch1($db->select('Users', 'uLang', 'uID=?d', array($users['peer']['uID']))) === $users['peer']['uLang'],
			'preference persisted to wrong account');
		[$status, $html] = $request('user', 'cabinet');
		$assert($status === 200 && str_contains($html, '<html lang="' . $lang . '"')
			&& $input($html, 'session_csrf') === $tokens['user'], 'reread preferences');
	}

	$context = 'disabled after login';
	$managerId = (int)$users['manager']['uID'];
	$db->update('Users', array('uState' => 0), '', 'uID=?d', array($managerId));
	$redirect($request('manager', 'interface', array('session_csrf' => $tokens['manager'], 'lang' => 'ru'), true),
		true, 'login?out=inactive');
	$assert($db->fetch1($db->select('Users', 'uLang', 'uID=?d', array($managerId))) === $users['manager']['uLang'],
		'inactive account changed language');
}
finally
{
	if (isset($managerId)) $db->update('Users', array('uState' => 1), '', 'uID=?d', array($managerId));
	if (is_file($marker) && file_get_contents($marker) === $tag) unlink($marker);
	if (isset($issued)) $db->delete('ApiTokens', 'atID=?d and atName=?', array($issued['id'], $tag));
	foreach (array_reverse($ids, true) as $table => $id)
		if ($id > 0) $db->delete($table, '?#=?d', array($tables[$table], $id));
	foreach ($settings as $module => [$property, $row])
	{
		if ($row) $db->replace('Cfg', $row);
		else $db->delete('Cfg', 'Module=? and Prop=?', array($module, $property));
	}
	$db->update('Users', array('uLang' => $users['user']['uLang']), '', 'uID=?d', array($users['user']['uID']));
	$assert(!file_exists($marker) && $snapshot() === $original, 'fixture cleanup');
}
echo "Route HTTP contracts passed ($checks assertions).\n";
