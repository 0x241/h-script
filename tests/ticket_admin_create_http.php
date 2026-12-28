<?php

declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

// Real controller/cookie requests, exclusively against the opted-in disposable DB.
if (getenv('H_SCRIPT_SESSION_MUTATION_TEST') !== '1'
	|| getenv('H_SCRIPT_UPDATE_SERVICE_TEST') !== '1'
	|| getenv('DB_NAME') !== 'fixture' || getenv('DB_HOST') !== 'database:3306'
	|| getenv('APP_DOMAIN') !== 'fixture.invalid') exit(2);
require dirname(__DIR__) . '/vendor/autoload.php';

$db = new HScript\Database\Connection();
if (!$db->open(getenv('DB_HOST'), getenv('DB_NAME'), getenv('DB_USER'), getenv('DB_PASSWORD')))
	throw new RuntimeException('Disposable DB unavailable');
$checks = 0;
$context = 'setup';
$assert = static function (bool $ok, string $label) use (&$checks, &$context): void {
	if (!$ok) throw new RuntimeException($context . ': ' . $label);
	$checks++;
};
$users = $db->fetchIDRows($db->select('Users LEFT JOIN AddInfo ON auID=uID', '*', 'uLogin ?i', array(array(
	'phase4-user', 'phase4-peer', 'phase4-manager', 'phase4-admin', 'phase4-owner', 'phase4-disabled'
))), false, 'uLogin');
$assert(count($users) === 6, 'Run browser_setup.php in the disposable DB first');
foreach (array(
	'phase4-user' => array(1, 1), 'phase4-peer' => array(1, 1),
	'phase4-manager' => array(10, 1), 'phase4-admin' => array(90, 1),
	'phase4-owner' => array(99, 1), 'phase4-disabled' => array(1, 0),
) as $actor => [$level, $state]) {
	$assert(isset($users[$actor]) && (int)$users[$actor]['uLevel'] === $level,
		'Fixture role mismatch: ' . $actor);
	$assert((int)$users[$actor]['uState'] === $state, 'Fixture state mismatch: ' . $actor);
}
$jars = $roleUsers = array();
$marker = dirname(__DIR__) . '/tpl_c/demo';
$demoMarker = 'synthetic-ticket-admin-create-demo';
$assert(!file_exists($marker), 'Refuse to replace an existing demo marker');
$snapshot = static fn(): array => array(
	$db->fetchRows($db->select('Tickets', '*', '1', null, 'tID')),
	$db->fetchRows($db->select('TMsg', '*', '1', null, 'mID')),
	$db->fetchRows($db->select('Opers', '*', '1', null, 'oID')),
	$db->fetchRows($db->select('Wallets', '*', '1', null, 'wuID, wcID')),
);
$original = $snapshot();
$originalIds = array_column($original[0], 'tID');
$request = static function (string $actor, string $path, string $method = 'GET', string $body = '', array $headers = array()) use (&$jars): array {
	$curl = curl_init('http://fixture.invalid' . $path);
	$responseHeaders = array();
	curl_setopt_array($curl, array(
		CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false,
		CURLOPT_CONNECTTIMEOUT => 2, CURLOPT_TIMEOUT => 10, CURLOPT_PROXY => '',
		CURLOPT_RESOLVE => array('fixture.invalid:80:127.0.0.1'),
		CURLOPT_COOKIEFILE => $jars[$actor], CURLOPT_COOKIEJAR => $jars[$actor],
		CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $headers,
		CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$responseHeaders): int {
			$parts = explode(':', $line, 2);
			if (count($parts) === 2) $responseHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
			return strlen($line);
		},
	));
	if ($method !== 'GET') curl_setopt($curl, CURLOPT_POSTFIELDS, $body);
	$text = curl_exec($curl);
	if ($text === false) throw new RuntimeException(curl_error($curl));
	$status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
	curl_close($curl);
	return array($status, $text, $responseHeaders);
};
$input = static function (string $html, string $name, string $button = ''): string {
	$document = new DOMDocument();
	@$document->loadHTML($html);
	$scope = $button === '' ? '' : '//form[.//button[@name="' . $button . '"]]';
	$node = (new DOMXPath($document))->query($scope . '//input[@name="' . $name . '"]')->item(0);
	if (!$node) throw new RuntimeException('Expected real form control is absent: ' . $name . ($button ? ' / ' . $button : ''));
	return $node->getAttribute('value');
};
$type = 'Content-Type: application/x-www-form-urlencoded';
$button = 'tickets/admin/ticket_frm_btncreate';
$form = static function (string $actor) use ($request, $input, $assert, $button): string {
	[$status, $html] = $request($actor, '/admin/ticket?add');
	$assert($status === 200, 'Admin create form unavailable for ' . $actor);
	return $input($html, '__Cert', $button);
};
$login = static function (string $actor) use ($request, $input, $assert, $type): void {
	[$status, $html] = $request($actor, '/login');
	$assert($status === 200, 'Login form unavailable');
	[$status] = $request($actor, '/login', 'POST', http_build_query(array(
		'login_frm_btn' => '1', '__Cert' => $input($html, '__Cert'),
		'Login' => $actor, 'Pass' => 'synthetic-phase4-password',
	)), array($type));
	if ($actor === 'phase4-disabled') {
		$assert($status === 200, 'Disabled login did not render its rejection');
		[$status, , $headers] = $request($actor, '/cabinet');
		$assert($status === 302 && ($headers['location'] ?? '') === 'http://fixture.invalid/login?url=cabinet',
			'Disabled actor established an authenticated session');
		return;
	}
	$assert($status === 302, 'Synthetic cookie login failed: ' . $actor);
};
$redirect = static function (array $response, string $destination, bool $htmx) use ($assert): void {
	[$status, , $headers] = $response;
	$assert($htmx
		? $status === 200 && ($headers['hx-redirect'] ?? '') === $destination
		: $status === 302 && ($headers['location'] ?? '') === $destination, 'Exact authorization redirect mismatch: ' . $destination);
};
$multipart = static function (array $fields): array {
	$boundary = 'synthetic-ticket-admin-create-boundary';
	$body = '';
	foreach ($fields as $name => $value)
		$body .= '--' . $boundary . "\r\nContent-Disposition: form-data; name=\"$name\"\r\n\r\n$value\r\n";
	return array($body . '--' . $boundary . "--\r\n", 'Content-Type: multipart/form-data; boundary=' . $boundary);
};
try {
	foreach (array('phase4-create49' => 49, 'phase4-create50' => 50) as $actor => $level) {
		$assert(!$db->count('Users', 'uLogin=?', array($actor)), 'Refuse to replace a boundary actor');
		$roleUsers[$actor] = (int)$db->insert('Users', array(
			'uLogin' => $actor,
			'uMail' => $actor . '@fixture.invalid',
			'uPass' => hashPassword('synthetic-phase4-password'),
			'uLevel' => $level,
			'uState' => 1,
			'uLang' => 'en'
		));
		$users[$actor] = $db->fetch1Row($db->select('Users LEFT JOIN AddInfo ON auID=uID', '*', 'uID=?d', array($roleUsers[$actor])));
		$assert($roleUsers[$actor] > 0 && (int)$users[$actor]['uLevel'] === $level
			&& (int)$users[$actor]['uState'] === 1, 'Boundary actor DB role/state mismatch: ' . $actor);
	}
	foreach (array_keys($users) as $actor) {
		$jars[$actor] = tempnam(sys_get_temp_dir(), 'ticket-admin-create-cookie-');
		if ($actor !== 'phase4-disabled') $login($actor);
	}
	$jars['anon'] = tempnam(sys_get_temp_dir(), 'ticket-admin-create-cookie-');
	$login('phase4-disabled');
	$seed = (int)$db->insert('Tickets', array(
		'tuID' => $users['phase4-user']['uID'],
		'tTS' => '20200101000000',
		'tLTS' => '20200101000000',
		'tTopic' => 'Existing ownership sentinel',
		'tText' => 'Disposable admin create test',
		'tState' => 1
	));
	$assert($seed > 0, 'Cannot seed existing ticket');
	$assert((int)$db->insert('TMsg', array(
		'mtID' => $seed,
		'muID' => $users['phase4-admin']['uID'],
		'mTS' => '20200101000000',
		'mText' => 'Unread message must remain untouched'
	)) > 0, 'Cannot seed message');
	$baseline = $snapshot();
	$unchanged = static function (string $label) use ($snapshot, $baseline, $assert): void {
		$assert($snapshot() === $baseline, $label . ': ticket/message/financial rows changed');
	};
	foreach (array(array(false, false), array(false, true), array(true, false), array(true, true)) as [$demo, $htmx]) {
		$context = 'demo=' . ($demo ? 'ON' : 'OFF') . ' ' . ($htmx ? 'HTMX' : 'HTTP');
		$start = $checks;
		if ($demo) $assert(file_put_contents($marker, $demoMarker) !== false, 'Cannot enable disposable demo');
		[$status, $html] = $request('anon', '/login');
		$document = new DOMDocument();
		@$document->loadHTML($html);
		$notices = (new DOMXPath($document))->query('//div[contains(concat(" ", normalize-space(@class), " "), " border-amber-200 ")]')->length;
		$assert($status === 200 && $notices === ($demo ? 1 : 0), 'Real response demo flag mismatch');
		$headers = array($type);
		$hx = $htmx ? array('HX-Request: true') : array();
		$headers = array_merge($headers, $hx);
		$fields = array(
			$button => '1',
			'uLogin' => 'phase4-user',
			'tCat' => 'Synthetic category',
			'tTopic' => 'Synthetic admin create topic',
			'tText' => 'Synthetic admin create body'
		);
		// GET/PUT/DELETE cannot select the POST-only create branch, even with
		// both conventional method overrides and a genuine form certificate.
		$cert = $form('phase4-admin');
		$valid = http_build_query($fields + array('__Cert' => $cert));
		foreach (array('GET', 'PUT', 'DELETE') as $method) {
			[$status] = $request('phase4-admin', '/admin/ticket?add&' . $valid . '&_method=POST', $method, $valid,
				array_merge($headers, array('X-HTTP-Method-Override: POST')));
			$assert($status === 200, 'Read-only method override control failed');
			$unchanged($method);
		}
		$cert = $form('phase4-admin');
		$base = http_build_query($fields);
		$valid = $base . '&__Cert=' . $cert;
		$foreign = $form('phase4-owner');
		foreach (array(
			$base,
			$base . '&__Cert=bad',
			$base . '&__Cert[]=' . $cert,
			$valid . '&__Cert=bad',
			$base . '&__Cert=bad&__Cert=' . $cert,
			$valid . '&__Cert=' . $cert,
			$base . '&__Cert=' . $foreign
		) as $body) {
			[$status] = $request('phase4-admin', '/admin/ticket?id=' . $seed, 'POST', $body, $headers);
			$assert($status === 403, 'Missing/bad/array/duplicate/foreign-session certificate accepted');
			$unchanged('CSRF');
		}
		foreach (array('Origin: https://attacker.invalid', 'Origin: null', 'Sec-Fetch-Site: cross-site') as $header) {
			[$status] = $request('phase4-admin', '/admin/ticket?id=' . $seed, 'POST', $valid, array_merge($headers, array($header)));
			$assert($status === 403, 'Valid certificate bypassed browser-request guard');
			$unchanged('Origin/Fetch Metadata');
		}
		[$body, $contentType] = $multipart($fields + array('__Cert[]' => $cert));
		[$status] = $request('phase4-admin', '/admin/ticket?id=' . $seed, 'POST', $body, array_merge(array($contentType), $hx));
		$assert($status === 403, 'Multipart array certificate accepted');
		$unchanged('multipart array');
		// Same session, different form scope: a genuine close certificate cannot create.
		[$status, $html] = $request('phase4-admin', '/admin/ticket?id=' . $seed);
		$assert($status === 200, 'Existing ticket view unavailable');
		$closeCert = $input($html, '__Cert', 'ticket_btnclose');
		[$status] = $request('phase4-admin', '/admin/ticket?id=' . $seed, 'POST', $base . '&__Cert=' . $closeCert, $headers);
		$assert($status === 403, 'Certificate from another form scope accepted');
		$unchanged('wrong scope');
		foreach (array('anon', 'phase4-disabled') as $actor) {
			$redirect($request($actor, '/admin/ticket?id=' . $seed, 'POST', $valid, $headers),
				'http://fixture.invalid/login?url=' . urlencode('admin/ticket?id=' . $seed), $htmx);
			$unchanged('unauthenticated create');
		}
		// Real cookie route authorization: roles 1, 10, 49 are denied before controller logic.
		foreach (array('phase4-user', 'phase4-manager', 'phase4-create49') as $actor) {
			$redirect($request($actor, '/admin/ticket?id=' . $seed, 'POST', $valid, $headers),
				'http://fixture.invalid/login', $htmx);
			$unchanged('route role ' . $actor . ' denied');
		}
		// Disable an already authenticated real cookie session, not just a login
		// that was disabled beforehand. Its own previously valid cert cannot write.
		$ownCert = $form('phase4-create50');
		$assert($ownCert !== $foreign, 'Own role 50 certificate must differ from foreign owner certificate');
		$db->update('Users', array('uState' => 0), '', 'uID=?d', array($users['phase4-create50']['uID']));
		$redirect($request('phase4-create50', '/admin/ticket?id=' . $seed, 'POST', $base . '&__Cert=' . $ownCert, $headers),
			'http://fixture.invalid/login?out=inactive', $htmx);
		$unchanged('disabled after login');
		$db->update('Users', array('uState' => 1), '', 'uID=?d', array($users['phase4-create50']['uID']));
		$login('phase4-create50');
		[$status] = $request('phase4-create50', '/admin/ticket?add', 'POST', $base . '&__Cert=' . $ownCert, $headers);
		$assert($status === 403, 'Certificate survived session expiry and a new login');
		$unchanged('expired-session replay');
		// Denials with genuine certificates render controller form rejections (HTTP 200) without DB writes.
		$cert = $form('phase4-admin');
		$unknownUserBody = http_build_query(array_merge($fields, array('uLogin' => 'nonexistent-phase4-user', '__Cert' => $cert)));
		[$status] = $request('phase4-admin', '/admin/ticket?id=' . $seed, 'POST', $unknownUserBody, $headers);
		$assert($status === 200, 'Unknown target user did not render form rejection');
		$unchanged('unknown user denial');
		$cert = $form('phase4-admin');
		$inactiveUserBody = http_build_query(array_merge($fields, array('uLogin' => 'phase4-disabled', '__Cert' => $cert)));
		[$status] = $request('phase4-admin', '/admin/ticket?id=' . $seed, 'POST', $inactiveUserBody, $headers);
		$assert($status === 200, 'Inactive target user did not render form rejection');
		$unchanged('inactive user denial');
		$cert = $form('phase4-admin');
		$emptyTopicBody = http_build_query(array_merge($fields, array('tTopic' => '', '__Cert' => $cert)));
		[$status] = $request('phase4-admin', '/admin/ticket?id=' . $seed, 'POST', $emptyTopicBody, $headers);
		$assert($status === 200, 'Empty topic did not render form rejection');
		$unchanged('empty topic denial');
		$cert = $form('phase4-admin');
		$emptyTextBody = http_build_query(array_merge($fields, array('tText' => '', '__Cert' => $cert)));
		[$status] = $request('phase4-admin', '/admin/ticket?id=' . $seed, 'POST', $emptyTextBody, $headers);
		$assert($status === 200, 'Empty text did not render form rejection');
		$unchanged('empty text denial');
		// Current mMail contract is refusal, not mail-based creation: truthy mMail
		// skips uid resolution in the controller; ticketCreate -> opReadUser(null)
		// returns user_not_found. Do not infer a supported mail creator from this input.
		$mailFields = array_merge($fields, array('mMail' => 'synthetic-sender@fixture.invalid'));
		$mailCert = $form('phase4-admin');
		$mailBase = http_build_query($mailFields);
		$mailValid = $mailBase . '&__Cert=' . $mailCert;
		$mailForeign = $form('phase4-owner');
		foreach (array(
			$mailBase,
			$mailBase . '&__Cert=bad',
			$mailBase . '&__Cert[]=' . $mailCert,
			$mailValid . '&__Cert=bad',
			$mailBase . '&__Cert=bad&__Cert=' . $mailCert,
			$mailValid . '&__Cert=' . $mailCert,
			$mailBase . '&__Cert=' . $mailForeign
		) as $body) {
			[$status] = $request('phase4-admin', '/admin/ticket?add', 'POST', $body, $headers);
			$assert($status === 403, 'mMail missing/bad/array/duplicate/foreign certificate accepted');
			$unchanged('mMail CSRF');
		}
		foreach (array('Origin: https://attacker.invalid', 'Origin: null', 'Sec-Fetch-Site: cross-site') as $header) {
			[$status] = $request('phase4-admin', '/admin/ticket?add', 'POST', $mailValid, array_merge($headers, array($header)));
			$assert($status === 403, 'mMail valid certificate bypassed browser-request guard');
			$unchanged('mMail Origin/Fetch Metadata');
		}
		foreach (array('phase4-user', 'phase4-manager', 'phase4-create49') as $actor) {
			$redirect($request($actor, '/admin/ticket?add', 'POST', $mailValid, $headers),
				'http://fixture.invalid/login', $htmx);
			$unchanged('mMail route role ' . $actor . ' denied');
		}
		foreach (array('phase4-create50', 'phase4-admin', 'phase4-owner') as $actor) {
			foreach (array('phase4-user', 'nonexistent-phase4-user', 'phase4-disabled') as $targetUser) {
				// Reuse the admin certificate after the guard denials above: those
				// must not consume it. Other cases get their own genuine certificate.
				$actorCert = $actor === 'phase4-admin' && $targetUser === 'phase4-user'
					? $mailCert : $form($actor);
				$body = http_build_query(array_merge($mailFields, array('uLogin' => $targetUser, '__Cert' => $actorCert)));
				[$status, $html, $responseHeaders] = $request($actor, '/admin/ticket?add', 'POST', $body,
					array_merge($headers, array('Origin: http://fixture.invalid')));
				$assert($status === 200 && !isset($responseHeaders['location']) && !isset($responseHeaders['hx-redirect']),
					'mMail business refusal did not render in place: ' . $actor . ' / ' . $targetUser);
				$unchanged('mMail business refusal ' . $actor . ' / ' . $targetUser);
				// The current admin create template has this literal field error,
				// even for en actors; assert its actual markup, not a guessed translation.
				$document = new DOMDocument();
				@$document->loadHTML('<?xml encoding="UTF-8">' . $html);
				$xpath = new DOMXPath($document);
				$scope = '//form[.//button[@name="' . $button . '"]]';
				$assert($xpath->query($scope . '//input[@name="uLogin" and contains(concat(" ", normalize-space(@class), " "), " border-red-400 ")]')->length === 1
					&& $xpath->query($scope . '//div[contains(concat(" ", normalize-space(@class), " "), " border-red-200 ")]/span[normalize-space(.)="пользователь не найден"]')->length === 1,
					'mMail refusal omitted the actual user_not_found field error');
				[$status] = $request($actor, '/admin/ticket?add', 'POST', $body, $headers);
				$assert($status === 403, 'mMail business refusal did not consume its own certificate');
				$unchanged('mMail consumed-certificate replay');
			}
		}
		// Permitted staff roles 50, 90, 99 can create tickets on behalf of a chosen target user.
		// Forged author/identity/state/priority fields and forged existing body/query IDs are ignored.
		foreach (array('phase4-create50', 'phase4-admin', 'phase4-owner') as $actor) {
			$actorCert = $form($actor);
			$targetUser = $actor === 'phase4-admin' ? 'phase4-peer' : 'phase4-user';
			$payload = array_merge($fields, array(
				'__Cert' => $actorCert,
				'uLogin' => $targetUser,
				'tuID' => 2147483647,
				'uID' => 2147483647,
				'tID' => $seed,
				'tState' => 9,
				'tPriority' => 9,
				'tTID' => 'forged-identity',
				'tName' => 'Forged name',
				'tMail' => 'forged@fixture.invalid',
				'tTS' => '20990101000000',
				'tLTS' => '20990101000000'
			));
			$body = http_build_query($payload);
			$positiveHeaders = $headers;
			if ($actor === 'phase4-create50') {
				[$body, $contentType] = $multipart($payload);
				$positiveHeaders = array_merge(array($contentType), $hx);
			} else {
				$positiveHeaders[] = 'Origin: http://fixture.invalid';
			}
			$beforeStamp = (int)date('YmdHis');
			$response = $request($actor, '/admin/ticket?id=' . $seed, 'POST', $body, $positiveHeaders);
			$afterStamp = (int)date('YmdHis');
			$actual = $snapshot();
			$assert(count($actual[0]) === count($baseline[0]) + 1, 'Positive control did not add exactly one ticket');
			$row = end($actual[0]);
			$tid = (int)$row['tID'];
			$assert($tid > $seed && !in_array($tid, $originalIds, true), 'Created ticket identity was not fresh');
			foreach (array('tTS', 'tLTS') as $stamp)
				$assert(preg_match('/^[0-9]{14}$/D', (string)$row[$stamp]) === 1
					&& $row[$stamp] >= $beforeStamp && $row[$stamp] <= $afterStamp, 'Unexpected create timestamp');
			$expected = $baseline;
			$expected[0][] = array(
				'tID' => $tid,
				'tuID' => (int)$users[$targetUser]['uID'],
				'tTS' => $row['tTS'],
				'tTID' => '',
				'tName' => (string)($users[$targetUser]['aName'] ?? ''),
				'tMail' => $users[$targetUser]['uMail'],
				'tCat' => $fields['tCat'],
				'tTopic' => $fields['tTopic'],
				'tText' => $fields['tText'],
				'tPriority' => 1,
				'tState' => 1,
				'tLang' => 'en',
				'tLTS' => $row['tLTS']
			);
			$assert($actual === $expected, 'Positive control did not write exactly the staff-chosen target user ticket and nothing else');
			if ($htmx) {
				$assert($response[0] === 200 && str_contains($response[1], 'id="admin-ticket-panel"')
					&& $input($response[1], 'tID', 'ticket_btnclose') === (string)$tid,
					'HTMX create did not render the new admin ticket panel');
			} else {
				$redirect($response, 'http://fixture.invalid/admin/ticket?id=' . $tid, false);
			}
			[$status] = $request($actor, '/admin/ticket?id=' . $seed, 'POST', $body, $positiveHeaders);
			$assert($status === 403 && $snapshot() === $expected, 'One-time create replay wrote or was accepted');
			$db->query('DELETE FROM Tickets WHERE tID=?d', array($tid));
			$unchanged('positive control reset');
		}
		if ($demo) $assert(unlink($marker), 'Cannot disable disposable demo');
		echo $context . ' passed (' . ($checks - $start) . " assertions).\n";
	}
	echo "Ticket admin create HTTP tests passed ($checks assertions; /admin/ticket create only, demo OFF/ON, HTTP/HTMX, disposable DB only).\n";
} finally {
	$context = 'cleanup';
	if (is_file($marker) && file_get_contents($marker) === $demoMarker) unlink($marker);
	if (isset($users['phase4-create50']['uID'])) {
		$db->update('Users', array('uState' => 1), '', 'uID=?d', array($users['phase4-create50']['uID']));
	}
	foreach ($snapshot()[0] as $row) if (!in_array($row['tID'], $originalIds, true)) {
		$db->query('DELETE FROM TMsg WHERE mtID=?d', array($row['tID']));
		$db->query('DELETE FROM Tickets WHERE tID=?d', array($row['tID']));
	}
	foreach ($roleUsers as $uid) {
		$db->query('DELETE FROM AddInfo WHERE auID=?d', array($uid));
		$db->query('DELETE FROM Users WHERE uID=?d', array($uid));
	}
	foreach ($jars as $jar) if (is_file($jar)) unlink($jar);
	$assert(!$roleUsers || !$db->count('Users', 'uID ?i', array(array_values($roleUsers))), 'Boundary actor cleanup failed');
	$assert(!file_exists($marker), 'Demo marker cleanup failed');
	$assert($snapshot() === $original, 'Cleanup changed pre-existing ticket/message/financial rows');
	echo "Ticket admin create cleanup passed (3 assertions).\n";
}
