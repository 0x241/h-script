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
$jars = $roleUsers = $tickets = array();
$marker = dirname(__DIR__) . '/tpl_c/demo';
$demoMarker = 'synthetic-ticket-newticket-answer-demo';
$assert(!file_exists($marker), 'Refuse to replace an existing demo marker');
$snapshot = static fn(): array => array(
	$db->fetchRows($db->select('Tickets', '*', '1', null, 'tID')),
	$db->fetchRows($db->select('TMsg', '*', '1', null, 'mID')),
	$db->fetchRows($db->select('Opers', '*', '1', null, 'oID')),
	$db->fetchRows($db->select('Wallets', '*', '1', null, 'wuID, wcID')),
);
$original = $snapshot();
$originalIds = array_column($original[0], 'tID');
$originalMsgIds = array_column($original[1], 'mID');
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
// In /newticket, View::sendedForm('answer') expects tickets/newticket_frm_btnanswer
$answerButton = 'tickets/newticket_frm_btnanswer';
// In /newticket GET response, the rendered form has tickets/newticket_frm_btncreate
$createButton = 'tickets/newticket_frm_btncreate';
$form = static function (string $actor) use ($request, $input, $assert, $createButton): string {
	[$status, $html] = $request($actor, '/newticket');
	$assert($status === 200, 'Create form unavailable for ' . $actor);
	return $input($html, '__Cert', $createButton);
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
	$assert($htmx
		? $status === 200 && ($headers['hx-redirect'] ?? '') === $destination
		: $status === 302 && ($headers['location'] ?? '') === $destination,
		'Exact redirect mismatch: ' . $destination);
};
$multipart = static function (array $fields): array {
	$boundary = 'synthetic-ticket-newticket-answer-boundary';
	$body = '';
	foreach ($fields as $name => $value)
		$body .= '--' . $boundary . "\r\nContent-Disposition: form-data; name=\"$name\"\r\n\r\n$value\r\n";
	return array($body . '--' . $boundary . "--\r\n", 'Content-Type: multipart/form-data; boundary=' . $boundary);
};
try {
	// Seed boundary actors: level 49 (owner-only boundary) and level 50 (staff boundary)
	foreach (array('phase4-answer49' => 49, 'phase4-answer50' => 50) as $actor => $level) {
		$assert(!$db->count('Users', 'uLogin=?', array($actor)), 'Refuse to replace a boundary actor');
		$roleUsers[$actor] = (int)$db->insert('Users', array('uLogin' => $actor, 'uMail' => $actor . '@fixture.invalid',
			'uPass' => hashPassword('synthetic-phase4-password'), 'uLevel' => $level, 'uState' => 1, 'uLang' => 'en'));
		$users[$actor] = $db->fetch1Row($db->select('Users LEFT JOIN AddInfo ON auID=uID', '*', 'uID=?d', array($roleUsers[$actor])));
		$assert($roleUsers[$actor] > 0 && (int)$users[$actor]['uLevel'] === $level
			&& (int)$users[$actor]['uState'] === 1, 'Boundary actor DB role/state mismatch');
	}
	foreach ($users as $actor => $user) {
		$jars[$actor] = tempnam(sys_get_temp_dir(), 'ticket-newticket-answer-cookie-');
		if ($actor !== 'phase4-disabled') $login($actor);
	}
	$jars['anon'] = tempnam(sys_get_temp_dir(), 'ticket-newticket-answer-cookie-');
	$login('phase4-disabled');

	// Seed tickets for each active actor
	foreach ($users as $actor => $user) {
		if ($actor === 'phase4-disabled') continue;
		$tickets[$actor] = (int)$db->insert('Tickets', array('tuID' => $user['uID'], 'tTS' => '20200101000000',
			'tLTS' => '20200101000000', 'tTopic' => 'Synthetic ticket for ' . $actor,
			'tText' => 'Disposable newticket answer fixture', 'tState' => 1));
		$assert($tickets[$actor] > 0, 'Cannot seed owned ticket for ' . $actor);
		foreach (array($actor, 'phase4-admin') as $author)
			$assert((int)$db->insert('TMsg', array('mtID' => $tickets[$actor], 'muID' => $users[$author]['uID'],
				'mTS' => '20200101000000', 'mText' => 'Unread receipt sentinel')) > 0, 'Cannot seed message');
	}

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

		if ($demo) $assert(file_put_contents($marker, $demoMarker) !== false, 'Cannot enable disposable demo');
		[$status, $html] = $request('anon', '/login');
		$document = new DOMDocument();
		@$document->loadHTML($html);
		$notices = (new DOMXPath($document))->query('//div[contains(concat(" ", normalize-space(@class), " "), " border-amber-200 ")]')->length;
		$assert($status === 200 && $notices === ($demo ? 1 : 0), 'Real response demo flag mismatch');
		$unchanged('demo probe');

		$headers = array($type);
		$hx = $htmx ? array('HX-Request: true') : array();
		$headers = array_merge($headers, $hx);

		$fields = array($answerButton => '1', 'tID' => (string)$own, 'mText' => 'Synthetic authorized reply');

		// GET/PUT/DELETE cannot select the POST-only answer branch, even with
		// both conventional method overrides and a genuine form certificate.
		$cert = $form('phase4-user');
		$valid = http_build_query($fields + array('__Cert' => $cert));
		foreach (array('GET', 'PUT', 'DELETE') as $method) {
			[$status] = $request('phase4-user', '/newticket?id=' . $own . '&' . $valid . '&_method=POST', $method, $valid,
				array_merge($headers, array('X-HTTP-Method-Override: POST')));
			$assert($status === 200, 'Read-only method override control failed: ' . $method);
			$unchanged($method);
		}

		// Missing/bad/array/duplicate/foreign-session certificate:
		$cert = $form('phase4-user');
		$base = http_build_query($fields);
		$valid = $base . '&__Cert=' . $cert;
		$foreign = $form('phase4-peer');
		foreach (array(
			$base,
			$base . '&__Cert=bad',
			$base . '&__Cert[]=' . $cert,
			$valid . '&__Cert=bad',
			$base . '&__Cert=bad&__Cert=' . $cert,
			$valid . '&__Cert=' . $cert,
			$base . '&__Cert=' . $foreign
		) as $body) {
			[$status] = $request('phase4-user', '/newticket?id=' . $own, 'POST', $body, $headers);
			$assert($status === 403, 'Missing/bad/array/duplicate/foreign-session certificate accepted');
			$unchanged('CSRF');
		}

		// Browser request guards: Origin / null / cross-site
		foreach (array('Origin: https://attacker.invalid', 'Origin: null', 'Sec-Fetch-Site: cross-site') as $header) {
			[$status] = $request('phase4-user', '/newticket?id=' . $own, 'POST', $valid, array_merge($headers, array($header)));
			$assert($status === 403, 'Valid certificate bypassed browser-request guard: ' . $header);
			$unchanged('Origin/Fetch Metadata');
		}

		// Multipart array certificate:
		[$body, $contentType] = $multipart($fields + array('__Cert[]' => $cert));
		[$status] = $request('phase4-user', '/newticket?id=' . $own, 'POST', $body, array_merge(array($contentType), $hx));
		$assert($status === 403, 'Multipart array certificate accepted');
		$unchanged('multipart array');

		// Wrong form certificate scopes: /ticket close or /ticket create
		[$status, $htmlTicket] = $request('phase4-user', '/ticket?id=' . $own);
		$assert($status === 200, 'Existing own ticket unavailable');
		$closeCert = $input($htmlTicket, '__Cert', 'ticket_btnclose');
		[$status] = $request('phase4-user', '/newticket?id=' . $own, 'POST', $base . '&__Cert=' . $closeCert, $headers);
		$assert($status === 403, 'Certificate from ticket close form scope accepted');
		$unchanged('wrong scope (close)');

		[$status, $htmlTicketAdd] = $request('phase4-user', '/ticket?add');
		$assert($status === 200, 'Ticket create form unavailable');
		$ticketCreateCert = $input($htmlTicketAdd, '__Cert', 'tickets/ticket_frm_btncreate');
		[$status] = $request('phase4-user', '/newticket?id=' . $own, 'POST', $base . '&__Cert=' . $ticketCreateCert, $headers);
		$assert($status === 403, 'Certificate from ticket create form scope accepted');
		$unchanged('wrong scope (ticket create)');

		// Unauthenticated / disabled:
		foreach (array('anon', 'phase4-disabled') as $actor) {
			$redirect($request($actor, '/newticket?id=' . $own, 'POST', $valid, $headers),
				'http://fixture.invalid/login?url=' . urlencode('newticket?id=' . $own), $htmx);
			$unchanged('unauthenticated/disabled');
		}

		// Disable an already authenticated real cookie session:
		$db->update('Users', array('uState' => 0), '', 'uID=?d', array($users['phase4-peer']['uID']));
		$redirect($request('phase4-peer', '/newticket?id=' . $own, 'POST', $base . '&__Cert=' . $foreign, $headers),
			'http://fixture.invalid/login?out=inactive', $htmx);
		$unchanged('disabled after login');
		$db->update('Users', array('uState' => 1), '', 'uID=?d', array($users['phase4-peer']['uID']));
		$login('phase4-peer');
		[$status] = $request('phase4-peer', '/newticket', 'POST', $base . '&__Cert=' . $foreign, $headers);
		$assert($status === 403, 'Certificate survived session expiry and re-login');
		$unchanged('expired-session replay');

		// Unknown and already-closed targets cannot be mutated with genuine certs:
		foreach (array(0, 8, 9) as $state) {
			$token = $form($user);
			if ($state) $db->update('Tickets', array('tState' => $state), '', 'tID=?d', array($own));
			$before = $snapshot();
			$body = http_build_query(array($answerButton => '1', 'tID' => $state ? $own : 2147483647,
				'mText' => 'Must not write', '__Cert' => $token));
			$assert($request($user, '/newticket?id=' . $own, 'POST', $body, $headers)[0] === 200,
				'Invalid target did not render controller rejection');
			$assert($snapshot() === $before, 'Unknown/closed target wrote state');
			if ($state) $db->update('Tickets', array('tState' => 1), '', 'tID=?d', array($own));
			$unchanged('invalid target reset');
		}

		// Empty answer text rejected:
		$token = $form($user);
		$body = http_build_query(array($answerButton => '1', 'tID' => $own, 'mText' => '', '__Cert' => $token));
		$assert($request($user, '/newticket?id=' . $own, 'POST', $body, $headers)[0] === 200,
			'Empty answer did not render validation rejection');
		$unchanged('empty answer');

		// Roles 1, 10, 49 cannot answer peer ticket; body and query IDs deliberately disagree:
		foreach (array($user, 'phase4-manager', 'phase4-answer49') as $actor) {
			$token = $form($actor);
			$body = http_build_query(array($answerButton => '1', 'tID' => $peer,
				'mText' => 'Forged peer reply', '__Cert' => $token, 'tuID' => $users[$actor]['uID']));
			$assert($request($actor, '/newticket?id=' . $tickets[$actor], 'POST', $body, $headers)[0] === 200,
				'Peer ownership did not render rejection for ' . $actor);
			$unchanged('DB ownership denial: ' . $actor);
		}

		// Positive controls:
		// Self-answers: roles 1, 10, 49, 50, 90, 99
		// Staff answers on non-owned ticket: roles 50, 90, 99
		$cases = array();
		foreach (array($user, 'phase4-manager', 'phase4-answer49', 'phase4-answer50', 'phase4-admin', 'phase4-owner') as $actor) {
			$cases[] = array($actor, $tickets[$actor]);
		}
		foreach (array('phase4-answer50', 'phase4-admin', 'phase4-owner') as $actor) {
			$cases[] = array($actor, $peer);
		}

		foreach ($cases as [$actor, $target]) {
			$owned = $target === $tickets[$actor];
			$token = $form($actor);
			$payload = array($answerButton => '1', 'tID' => $target, '__Cert' => $token,
				'mText' => 'Synthetic authorized reply', 'muID' => $users['phase4-peer']['uID'],
				'tuID' => $users['phase4-peer']['uID'], 'mID' => 1, 'tState' => 8, 'tLTS' => '19990101000000');
			$body = http_build_query($payload);
			// Positive multipart without Origin for phase4-manager; Origin for others
			if ($actor === 'phase4-manager') {
				[$body, $contentType] = $multipart($payload);
				$positiveHeaders = array_merge(array($contentType), $hx);
			} else {
				$positiveHeaders = array_merge($headers, array('Origin: http://fixture.invalid'));
			}
			$beforeStamp = (int)date('YmdHis');
			$response = $request($actor, '/newticket?id=' . $peer, 'POST', $body, $positiveHeaders);
			$afterStamp = (int)date('YmdHis');
			$actual = $snapshot();
			$expected = $baseline;

			// Check ticket update: state 2 if owner reply, 5 if staff reply
			foreach ($expected[0] as $i => &$row) if ((int)$row['tID'] === $target) {
				$stamp = $actual[0][$i]['tLTS'];
				$assert(preg_match('/^[0-9]{14}$/D', (string)$stamp) === 1 && $stamp >= $beforeStamp && $stamp <= $afterStamp,
					'Unexpected ticket mutation timestamp');
				$row['tLTS'] = $stamp;
				$row['tState'] = $owned ? 2 : 5;
			}
			unset($row);

			// Check exactly one message inserted into TMsg:
			$assert(count($actual[1]) === count($baseline[1]) + 1, 'Answer did not add exactly one message');
			$message = end($actual[1]);
			$assert((int)$message['mID'] > (int)end($baseline[1])['mID'], 'New message identity was not fresh');
			$assert(preg_match('/^[0-9]{14}$/D', (string)$message['mTS']) === 1
				&& $message['mTS'] >= $beforeStamp && $message['mTS'] <= $afterStamp, 'Unexpected message timestamp');
			$expected[1][] = array('mID' => $message['mID'], 'mtID' => $target, 'muID' => (int)$users[$actor]['uID'],
				'mTS' => $message['mTS'], 'mText' => $payload['mText'], 'mRTS' => null);

			$assert($actual === $expected, 'Authorized ' . $actor . ' /newticket answer changed unexpected rows/fields');

			// /newticket unconditionally calls View::showInfo with $ticket_link . "?id=$ticket_id",
			// which redirects via goToURL (HTTP 302 Location or HTMX 200 HX-Redirect).
			$redirect($response, 'http://fixture.invalid/ticket?id=' . $target, $htmx);

			// One-time replay denial:
			$assert($request($actor, '/newticket?id=' . $peer, 'POST', $body, $positiveHeaders)[0] === 403
				&& $snapshot() === $expected, 'One-time answer replay accepted or wrote state');

			// Reset DB to baseline
			foreach ($baseline[0] as $row) if ((int)$row['tID'] === $target) {
				$db->update('Tickets', array('tState' => $row['tState'], 'tLTS' => $row['tLTS']), '', 'tID=?d', array($target));
			}
			$db->query('DELETE FROM TMsg WHERE mID=?d', array($message['mID']));
			$unchanged('positive control reset');
		}

		if ($demo) $assert(unlink($marker), 'Cannot disable disposable demo');
		echo $context . ' passed (' . ($checks - $start) . " assertions).\n";
	}
	echo "Ticket newticket answer HTTP tests passed ($checks assertions; /newticket answer via create-form certificate, demo OFF/ON, HTTP/HTMX, disposable DB only).\n";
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
	echo "Ticket newticket answer cleanup passed (4 assertions).\n";
}
