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
$users = $db->fetchIDRows($db->select('Users', '*', 'uLogin ?i', array(array(
	'phase4-user', 'phase4-peer', 'phase4-manager', 'phase4-admin', 'phase4-owner', 'phase4-disabled'
))), false, 'uLogin');
$assert(count($users) === 6, 'Run browser_setup.php in the disposable DB first');
foreach (array('phase4-user' => array(1, 1), 'phase4-peer' => array(1, 1),
	'phase4-manager' => array(10, 1), 'phase4-admin' => array(90, 1),
	'phase4-owner' => array(99, 1), 'phase4-disabled' => array(1, 0)) as $actor => [$level, $state]) {
	$assert((int)$users[$actor]['uLevel'] === $level && (int)$users[$actor]['uState'] === $state,
		'Fixture role/state mismatch: ' . $actor);
}
$jars = $roleUsers = $tickets = array();
$marker = dirname(__DIR__) . '/tpl_c/demo';
$demoMarker = 'synthetic-ticket-answer-close-demo';
$assert(!file_exists($marker), 'Refuse to replace an existing demo marker');
$snapshot = static fn(): array => array(
	$db->fetchRows($db->select('Tickets', '*', '1', null, 'tID')),
	$db->fetchRows($db->select('TMsg', '*', '1', null, 'mID')),
	$db->fetchRows($db->select('Opers', '*', '1', null, 'oID')),
	$db->fetchRows($db->select('Wallets', '*', '1', null, 'wuID, wcID')),
);
$original = $snapshot();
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
	if (!$node) throw new RuntimeException('Expected real form control is absent: ' . $name . ' / ' . $button);
	return $node->getAttribute('value');
};
$type = 'Content-Type: application/x-www-form-urlencoded';
$button = static fn(string $path, string $action): string => $action === 'close' ? 'ticket_btnclose'
	: ($path === '/ticket' ? 'tickets/ticket' : 'tickets/admin/ticket') . '_frm_btnanswer';
$form = static function (string $actor, string $path, int $id, string $action) use ($request, $input, $button, $assert): string {
	[$status, $html] = $request($actor, $path . '?id=' . $id);
	$assert($status === 200, 'Real ticket form unavailable: ' . $actor . ' ' . $path);
	$assert($input($html, 'tID', $button($path, $action)) === (string)$id, 'Form ticket ID mismatch');
	return $input($html, '__Cert', $button($path, $action));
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
			'Disabled login established an authenticated session');
	} else {
		$assert($status === 302, 'Synthetic cookie login failed: ' . $actor);
		$assert($request($actor, '/cabinet')[0] === 200, 'Cookie session is not authenticated');
	}
};
$redirect = static function (array $response, string $destination, bool $htmx) use ($assert): void {
	[$status, , $headers] = $response;
	$assert($htmx ? $status === 200 && ($headers['hx-redirect'] ?? '') === $destination
		: $status === 302 && ($headers['location'] ?? '') === $destination, 'Exact redirect mismatch: ' . $destination);
};
$multipart = static function (array $fields): array {
	$boundary = 'synthetic-ticket-answer-close-boundary';
	$body = '';
	foreach ($fields as $name => $value)
		$body .= '--' . $boundary . "\r\nContent-Disposition: form-data; name=\"$name\"\r\n\r\n$value\r\n";
	return array($body . '--' . $boundary . "--\r\n", 'Content-Type: multipart/form-data; boundary=' . $boundary);
};
try {
	foreach (array('phase4-answer49' => 49, 'phase4-answer50' => 50) as $actor => $level) {
		$assert(!$db->count('Users', 'uLogin=?', array($actor)), 'Refuse to replace a boundary actor');
		$roleUsers[$actor] = (int)$db->insert('Users', array('uLogin' => $actor, 'uMail' => $actor . '@fixture.invalid',
			'uPass' => hashPassword('synthetic-phase4-password'), 'uLevel' => $level, 'uState' => 1, 'uLang' => 'en'));
		$users[$actor] = $db->fetch1Row($db->select('Users', '*', 'uID=?d', array($roleUsers[$actor])));
		$assert($roleUsers[$actor] > 0 && (int)$users[$actor]['uLevel'] === $level
			&& (int)$users[$actor]['uState'] === 1, 'Boundary actor DB role/state mismatch');
	}
	foreach ($users as $actor => $user) {
		$jars[$actor] = tempnam(sys_get_temp_dir(), 'ticket-answer-close-cookie-');
		$login($actor);
		if ($actor === 'phase4-disabled') continue;
		$tickets[$actor] = (int)$db->insert('Tickets', array('tuID' => $user['uID'], 'tTS' => '20200101000000',
			'tLTS' => '20200101000000', 'tTopic' => 'Synthetic ticket for ' . $actor,
			'tText' => 'Disposable answer/close fixture', 'tState' => 1));
		$assert($tickets[$actor] > 0, 'Cannot seed owned ticket');
		foreach (array($actor, 'phase4-admin') as $author)
			$assert((int)$db->insert('TMsg', array('mtID' => $tickets[$actor], 'muID' => $users[$author]['uID'],
				'mTS' => '20200101000000', 'mText' => 'Unread receipt sentinel')) > 0, 'Cannot seed unread message');
	}
	$jars['anon'] = tempnam(sys_get_temp_dir(), 'ticket-answer-close-cookie-');
	$baseline = $snapshot();
	$unchanged = static function (string $label) use ($snapshot, $baseline, $assert): void {
		$assert($snapshot() === $baseline, $label . ': ticket/message/financial rows changed');
	};
	$user = 'phase4-user';
	$own = $tickets[$user];
	$peer = $tickets['phase4-peer'];
	foreach (array(array(false, false), array(false, true), array(true, false), array(true, true)) as [$demo, $htmx]) {
		$context = 'demo=' . ($demo ? 'ON' : 'OFF') . ' ' . ($htmx ? 'HTMX' : 'HTTP');
		$start = $checks;
		// Neither controller/library restricts answer/close in demo mode.
		if ($demo) $assert(file_put_contents($marker, $demoMarker) !== false, 'Cannot enable disposable demo');
		[$status, $html] = $request('anon', '/login');
		$document = new DOMDocument();
		@$document->loadHTML($html);
		$notices = (new DOMXPath($document))->query('//div[contains(concat(" ", normalize-space(@class), " "), " border-amber-200 ")]')->length;
		$assert($status === 200 && $notices === ($demo ? 1 : 0), 'Real response demo flag mismatch');
		$unchanged('demo probe');
		$hx = $htmx ? array('HX-Request: true') : array();
		$headers = array_merge(array($type), $hx);
		foreach (array('/ticket', '/admin/ticket') as $path) foreach (array('answer', 'close') as $action) {
			$actor = $path === '/ticket' ? $user : 'phase4-admin';
			$fields = array($button($path, $action) => '1', 'tID' => $own, 'mText' => 'Synthetic authorized reply');
			$cert = $form($actor, $path, $own, $action);
			$valid = http_build_query($fields + array('__Cert' => $cert));
			foreach (array('GET', 'PUT', 'DELETE') as $method) {
				[$status] = $request($actor, $path . '?id=' . $own . '&' . $valid . '&_method=POST', $method, $valid,
					array_merge($headers, array('X-HTTP-Method-Override: POST')));
				$assert($status === 200, 'Read-only method override control failed');
				$unchanged($path . ' ' . $action . ' ' . $method);
			}
			$cert = $form($actor, $path, $own, $action);
			$base = http_build_query($fields);
			$valid = $base . '&__Cert=' . $cert;
			$foreign = $form($path === '/ticket' ? 'phase4-peer' : 'phase4-owner', $path, $peer, $action);
			foreach (array($base, $base . '&__Cert=bad', $base . '&__Cert[]=' . $cert,
				$valid . '&__Cert=bad', $base . '&__Cert=bad&__Cert=' . $cert,
				$valid . '&__Cert=' . $cert, $base . '&__Cert=' . $foreign) as $body) {
				[$status] = $request($actor, $path . '?id=' . $own, 'POST', $body, $headers);
				$assert($status === 403, 'Missing/bad/array/duplicate/foreign certificate accepted: ' . $path . ' ' . $action);
				$unchanged('CSRF');
			}
			foreach (array('Origin: https://attacker.invalid', 'Origin: null', 'Sec-Fetch-Site: cross-site') as $header) {
				$assert($request($actor, $path . '?id=' . $own, 'POST', $valid, array_merge($headers, array($header)))[0] === 403,
					'Valid certificate bypassed Origin/Fetch Metadata guard');
				$unchanged('Origin/Fetch Metadata');
			}
			[$body, $contentType] = $multipart($fields + array('__Cert[]' => $cert));
			$assert($request($actor, $path . '?id=' . $own, 'POST', $body, array_merge(array($contentType), $hx))[0] === 403,
				'Multipart array certificate accepted');
			$unchanged('multipart array');
			$wrong = $form($actor, $path, $own, $action === 'answer' ? 'close' : 'answer');
			$assert($request($actor, $path . '?id=' . $own, 'POST', $base . '&__Cert=' . $wrong, $headers)[0] === 403,
				'Certificate from the other form scope accepted');
			$unchanged('wrong form');
			foreach (array('anon', 'phase4-disabled') as $denied) {
				$redirect($request($denied, $path . '?id=' . $own, 'POST', $valid, $headers),
					'http://fixture.invalid/login?url=' . urlencode(ltrim($path, '/') . '?id=' . $own), $htmx);
				$unchanged('unauthenticated/disabled');
			}
			if ($path === '/admin/ticket') foreach (array($user, 'phase4-manager', 'phase4-answer49') as $denied) {
				$token = $form($denied, '/ticket', $tickets[$denied], $action);
				$redirect($request($denied, $path . '?id=' . $own, 'POST', $base . '&__Cert=' . $token, $headers),
					'http://fixture.invalid/login', $htmx);
				$unchanged('staff route roles 1/10/49 denied');
			}
			// Unknown and already-closed targets cannot be mutated with genuine certs.
			foreach (array(0, 8, 9) as $state) {
				$token = $form($actor, $path, $own, $action);
				if ($state) $db->update('Tickets', array('tState' => $state), '', 'tID=?d', array($own));
				$before = $snapshot();
				$body = http_build_query(array($button($path, $action) => '1', 'tID' => $state ? $own : 2147483647,
					'mText' => 'Must not write', '__Cert' => $token));
				$assert($request($actor, $path . '?id=' . $own, 'POST', $body, $headers)[0] === 200,
					'Invalid target did not render controller rejection');
				$assert($snapshot() === $before, 'Unknown/closed target wrote state');
				if ($state) $db->update('Tickets', array('tState' => 1), '', 'tID=?d', array($own));
				$unchanged('invalid target reset');
			}
			if ($action === 'answer') {
				$token = $form($actor, $path, $own, $action);
				$body = http_build_query(array($button($path, $action) => '1', 'tID' => $own, 'mText' => '', '__Cert' => $token));
				$assert($request($actor, $path . '?id=' . $own, 'POST', $body, $headers)[0] === 200,
					'Empty answer did not render validation rejection');
				$unchanged('empty answer');
			}
		}
		// Genuine owner-form tokens must not authorize another owner's ticket at
		// roles 1/10/49; query and body IDs deliberately disagree.
		foreach (array($user, 'phase4-manager', 'phase4-answer49') as $actor) foreach (array('answer', 'close') as $action) {
			$token = $form($actor, '/ticket', $tickets[$actor], $action);
			$body = http_build_query(array($button('/ticket', $action) => '1', 'tID' => $peer,
				'mText' => 'Forged peer reply', '__Cert' => $token, 'tuID' => $users[$actor]['uID']));
			$assert($request($actor, '/ticket?id=' . $tickets[$actor], 'POST', $body, $headers)[0] === 200,
				'Peer ownership did not render rejection');
			$unchanged('DB ownership');
		}
		// Level 50 is enough to answer, NOT enough to close another owner's ticket.
		foreach (array('/ticket', '/admin/ticket') as $path) {
			$token = $form('phase4-answer50', $path, $path === '/ticket' ? $tickets['phase4-answer50'] : $own, 'close');
			$body = http_build_query(array('ticket_btnclose' => '1', 'tID' => $own, '__Cert' => $token));
			$assert($request('phase4-answer50', $path . '?id=' . $tickets['phase4-answer50'], 'POST', $body, $headers)[0] === 200,
				'Level 50 non-owner close did not render rejection');
			$unchanged('level 50 close boundary');
		}
		foreach (array('answer', 'close') as $action) {
			$token = $form('phase4-peer', '/ticket', $peer, $action);
			$body = http_build_query(array($button('/ticket', $action) => '1', 'tID' => $peer,
				'mText' => 'Disabled after login', '__Cert' => $token));
			$db->update('Users', array('uState' => 0), '', 'uID=?d', array($users['phase4-peer']['uID']));
			$redirect($request('phase4-peer', '/ticket?id=' . $peer, 'POST', $body, $headers),
				'http://fixture.invalid/login?out=inactive', $htmx);
			$unchanged('disabled after login');
			$db->update('Users', array('uState' => 1), '', 'uID=?d', array($users['phase4-peer']['uID']));
			$login('phase4-peer');
			$assert($request('phase4-peer', '/ticket?id=' . $peer, 'POST', $body, $headers)[0] === 403,
				'Certificate survived session expiry and re-login');
			$unchanged('stale session certificate');
		}
		$cases = array();
		foreach (array($user, 'phase4-manager', 'phase4-answer49', 'phase4-answer50', 'phase4-admin', 'phase4-owner') as $actor)
			foreach (array('answer', 'close') as $action) $cases[] = array($actor, '/ticket', $tickets[$actor], $action);
		foreach (array('phase4-answer50', 'phase4-admin', 'phase4-owner') as $actor) {
			$cases[] = array($actor, '/admin/ticket', $own, 'answer');
			// The library's staff authorization also applies through /ticket;
			// rendering that non-owned ticket still redirects to the create page.
			$cases[] = array($actor, '/ticket', $own, 'answer');
			if ((int)$users[$actor]['uLevel'] >= 90) {
				$cases[] = array($actor, '/admin/ticket', $own, 'close');
				$cases[] = array($actor, '/ticket', $own, 'close');
			}
		}
		$cases[] = array('phase4-answer50', '/admin/ticket', $tickets['phase4-answer50'], 'close');
		foreach ($cases as [$actor, $path, $target, $action]) {
			$owned = $target === $tickets[$actor];
			$token = $form($actor, $path, $path === '/ticket' ? $tickets[$actor] : $target, $action);
			$payload = array($button($path, $action) => '1', 'tID' => $target, '__Cert' => $token,
				'mText' => 'Synthetic authorized reply', 'muID' => $users['phase4-peer']['uID'],
				'tuID' => $users['phase4-peer']['uID'], 'mID' => 1, 'tState' => 8, 'tLTS' => '19990101000000');
			$body = http_build_query($payload);
			$positiveHeaders = array_merge($headers, array('Origin: http://fixture.invalid'));
			if ($actor === 'phase4-manager') {
				[$body, $contentType] = $multipart($payload);
				$positiveHeaders = array_merge(array($contentType), $hx);
			}
			$beforeStamp = (int)date('YmdHis');
			$response = $request($actor, $path . '?id=' . $peer, 'POST', $body, $positiveHeaders);
			$afterStamp = (int)date('YmdHis');
			$actual = $snapshot();
			$expected = $baseline;
			foreach ($expected[0] as $i => &$row) if ((int)$row['tID'] === $target) {
				$stamp = $actual[0][$i]['tLTS'];
				$assert(preg_match('/^[0-9]{14}$/D', (string)$stamp) === 1 && $stamp >= $beforeStamp && $stamp <= $afterStamp,
					'Unexpected ticket mutation timestamp');
				$row['tLTS'] = $stamp;
				$row['tState'] = $action === 'close' ? 9 : ($owned ? 2 : 5);
			}
			unset($row);
			if ($action === 'answer') {
				$assert(count($actual[1]) === count($baseline[1]) + 1, 'Answer did not add exactly one message');
				$message = end($actual[1]);
				$assert((int)$message['mID'] > (int)end($baseline[1])['mID'], 'New message identity was not fresh');
				$assert(preg_match('/^[0-9]{14}$/D', (string)$message['mTS']) === 1
					&& $message['mTS'] >= $beforeStamp && $message['mTS'] <= $afterStamp, 'Unexpected message timestamp');
				$expected[1][] = array('mID' => $message['mID'], 'mtID' => $target, 'muID' => (int)$users[$actor]['uID'],
					'mTS' => $message['mTS'], 'mText' => $payload['mText'], 'mRTS' => null);
			}
			$assert($actual === $expected, 'Authorized ' . $actor . ' ' . $path . ' ' . $action . ' changed unexpected rows/fields');
			if (!$htmx) $redirect($response, 'http://fixture.invalid' . $path . '?id=' . $target, false);
			elseif ($path === '/ticket' && !$owned) $redirect($response, 'http://fixture.invalid/ticket?add', true);
			else $assert($response[0] === 200 && str_contains($response[1], 'id="' . ($path === '/ticket' ? 'ticket-panel' : 'admin-ticket-panel') . '"')
				&& str_contains($response[1], 'Synthetic ticket for ' . ($owned ? $actor : $user)), 'HTMX did not render the body-ID ticket');
			$assert($request($actor, $path . '?id=' . $peer, 'POST', $body, $positiveHeaders)[0] === 403
				&& $snapshot() === $expected, 'One-time answer/close replay accepted or wrote state');
			foreach ($baseline[0] as $row) if ((int)$row['tID'] === $target)
				$db->update('Tickets', array('tState' => $row['tState'], 'tLTS' => $row['tLTS']), '', 'tID=?d', array($target));
			if ($action === 'answer') $db->query('DELETE FROM TMsg WHERE mID=?d', array($message['mID']));
			$unchanged('positive control reset');
		}
		if ($demo) $assert(unlink($marker), 'Cannot disable disposable demo');
		echo $context . ' passed (' . ($checks - $start) . " assertions).\n";
	}
	echo "Ticket answer/close HTTP tests passed ($checks assertions; bounded /ticket and /admin/ticket cases, demo OFF/ON, HTTP/HTMX, disposable DB only).\n";
} finally {
	$context = 'cleanup';
	if (is_file($marker) && file_get_contents($marker) === $demoMarker) unlink($marker);
	$db->update('Users', array('uState' => $users['phase4-peer']['uState']), '', 'uID=?d', array($users['phase4-peer']['uID']));
	foreach ($tickets as $tid) {
		$db->query('DELETE FROM TMsg WHERE mtID=?d', array($tid));
		$db->query('DELETE FROM Tickets WHERE tID=?d', array($tid));
	}
	foreach ($roleUsers as $uid) $db->query('DELETE FROM Users WHERE uID=?d', array($uid));
	foreach ($jars as $jar) if (is_file($jar)) unlink($jar);
	$assert(!$roleUsers || !$db->count('Users', 'uID ?i', array(array_values($roleUsers))), 'Boundary actor cleanup failed');
	$assert((int)$db->fetch1($db->select('Users', 'uState', 'uID=?d', array($users['phase4-peer']['uID'])))
		=== (int)$users['phase4-peer']['uState'], 'Disabled-after-login actor was not restored');
	$assert(!file_exists($marker), 'Demo marker cleanup failed');
	$assert($snapshot() === $original, 'Cleanup changed pre-existing ticket/message/financial rows');
	echo "Ticket answer/close cleanup passed (4 assertions).\n";
}
