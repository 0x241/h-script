<?php

declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

// Real controllers/cookies, but only an explicitly opted-in disposable DB.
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
$jars = $tokens = $tickets = $seedMessages = array();
$roleUsers = array();
$marker = dirname(__DIR__) . '/tpl_c/demo';
$demoMarker = 'synthetic-ticket-receipt-demo';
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
$input = static function (string $html, string $name): string {
	$document = new DOMDocument();
	@$document->loadHTML($html);
	$node = (new DOMXPath($document))->query('//input[@name="' . $name . '"]')->item(0);
	if (!$node) throw new RuntimeException('Expected real form control is absent: ' . $name);
	return $node->getAttribute('value');
};
try {
	// These are real DB roles with ordinary cookie logins, not a mocked auth
	// context. Own the extra actors and remove them even if an assertion fails.
	foreach (array('phase4-ticket49' => 49, 'phase4-ticket50' => 50) as $login => $level) {
		$assert(!$db->count('Users', 'uLogin=?', array($login)), 'Refuse to replace an existing boundary actor');
		$roleUsers[$login] = (int)$db->insert('Users', array(
			'uLogin' => $login, 'uMail' => $login . '@fixture.invalid',
			'uPass' => hashPassword('synthetic-phase4-password'),
			'uLevel' => $level, 'uState' => 1, 'uLang' => 'en',
		));
		$users[$login] = $db->fetch1Row($db->select('Users', '*', 'uID=?d', array($roleUsers[$login])));
		$assert((int)$users[$login]['uLevel'] === $level && (int)$users[$login]['uState'] === 1, 'Boundary actor DB role/state mismatch');
	}
	foreach (array_keys($users) as $login) {
		$jars[$login] = tempnam(sys_get_temp_dir(), 'ticket-receipt-cookie-');
		[$status, $html] = $request($login, '/login');
		$assert($status === 200, 'Login form unavailable');
		[$status, , $headers] = $request($login, '/login', 'POST', http_build_query(array(
			'login_frm_btn' => '1', '__Cert' => $input($html, '__Cert'),
			'Login' => $login, 'Pass' => 'synthetic-phase4-password',
		)), array('Content-Type: application/x-www-form-urlencoded'));
		if ($login === 'phase4-disabled') {
			[$status, , $headers] = $request($login, '/cabinet');
			$assert($status === 302 && ($headers['location'] ?? '') === 'http://fixture.invalid/login?url=cabinet', 'Disabled actor did not take unauthenticated login redirect');
			continue;
		}
		$assert($status === 302, 'Synthetic cookie login failed: ' . $login);
		[$status, $html] = $request($login, '/cabinet');
		$assert($status === 200, 'Synthetic session not authenticated');
		$tokens[$login] = $input($html, 'session_csrf');
	}
	$jars['anon'] = tempnam(sys_get_temp_dir(), 'ticket-receipt-cookie-');
	// Each ticket has an unread owner message, unread staff reply, and an
	// already-read reply. This distinguishes both SQL predicates and idempotency.
	foreach (array('phase4-user', 'phase4-peer') as $login) {
		$tid = (int)$db->insert('Tickets', array('tuID' => $users[$login]['uID'], 'tTS' => '20200101000000',
			'tTopic' => 'Synthetic receipt ownership', 'tText' => 'Disposable fixture', 'tState' => 0));
		$tickets[$login] = $tid;
		foreach (array(array($login, null), array('phase4-admin', null), array('phase4-admin', '20200101000000')) as [$author, $read]) {
			$message = array('mtID' => $tid, 'muID' => $users[$author]['uID'],
				'mTS' => '20200101000000', 'mText' => 'Synthetic receipt message');
			// Omit unread timestamps to retain the schema's SQL NULL default:
			// the legacy numeric normalizer converts explicit null values to zero.
			if ($read !== null) $message['mRTS'] = $read;
			$mid = (int)$db->insert('TMsg', $message);
			$seedMessages[$mid] = $read;
		}
	}
	$baseline = $snapshot();
	$unchanged = static function (string $label) use ($snapshot, $baseline, $assert): void {
		$assert($snapshot() === $baseline, $label . ': rejected/read-only request changed ticket, message or financial rows');
	};
	$user = 'phase4-user';
	$own = $tickets[$user];
	$peer = $tickets['phase4-peer'];
	$type = 'Content-Type: application/x-www-form-urlencoded';
	// Auth/controllers/lib have no demo restriction for read_receipt. Exercise
	// the same CSRF/ownership/role predicates with demo both OFF and ON. This
	// does not assert policy for the separate create/answer/close form branches.
	foreach (array(array(false, false), array(false, true), array(true, false), array(true, true)) as [$demo, $htmx]) {
		$context = 'demo=' . ($demo ? 'ON' : 'OFF') . ' ' . ($htmx ? 'HTMX' : 'HTTP');
		$scenarioStart = $checks;
		if ($demo) $assert(file_put_contents($marker, $demoMarker) !== false, 'Cannot enable disposable receipt demo mode');
		// The login template exposes the real request's demo flag. This proves
		// that creating the file actually enabled demo, not merely a local flag.
		[$status, $html] = $request('anon', '/login');
		$document = new DOMDocument();
		@$document->loadHTML($html);
		$demoNotice = (new DOMXPath($document))->query('//div[contains(concat(" ", normalize-space(@class), " "), " border-amber-200 ")]')->length;
		$assert($status === 200 && $demoNotice === ($demo ? 1 : 0), 'Real login response demo flag mismatch');
		$unchanged('demo flag probe');
		$headers = array($type);
		if ($htmx) $headers[] = 'HX-Request: true';
		foreach (array('/ticket', '/admin/ticket') as $path) {
			$actor = $path === '/ticket' ? $user : 'phase4-admin';
			$valid = http_build_query(array('read_receipt' => $own, 'session_csrf' => $tokens[$actor]));
			foreach (array('GET', 'PUT', 'DELETE') as $method) {
				[$status] = $request($actor, $path . '?id=' . $own . '&' . $valid . '&_method=POST', $method, $valid,
					array_merge($headers, array('X-HTTP-Method-Override: POST')));
				$assert($status === 200, 'Method-override read-only control failed');
				$unchanged($path . ' ' . $method);
			}
			foreach (array('read_receipt=' . $own, 'read_receipt=' . $own . '&session_csrf=bad',
				'read_receipt=' . $own . '&session_csrf[]=' . $tokens[$actor],
				$valid . '&session_csrf=bad', 'session_csrf=bad&' . $valid,
				$valid . '&session_csrf=' . $tokens[$actor],
				http_build_query(array('read_receipt' => $own, 'session_csrf' => $tokens['phase4-peer']))) as $body) {
				[$status] = $request($actor, $path . '?id=' . $own, 'POST', $body, $headers);
				$assert($status === 403, 'Missing, malformed, duplicate or foreign-session token accepted');
				$unchanged($path . ' CSRF');
			}
			foreach (array('Origin: https://attacker.invalid', 'Origin: null', 'Sec-Fetch-Site: cross-site') as $header) {
				[$status] = $request($actor, $path . '?id=' . $own, 'POST', $valid, array_merge($headers, array($header)));
				$assert($status === 403, 'Valid token bypassed Origin/Fetch Metadata check');
				$unchanged($path . ' Origin');
			}
			[$status] = $request($actor, $path . '?id=' . $own, 'POST', http_build_query(array('read_receipt' => 2147483647, 'session_csrf' => $tokens[$actor])), $headers);
			$assert($status === 404, 'Unknown ticket accepted');
			$unchanged($path . ' unknown ticket');
		}
		// A valid token belonging to an authenticated peer must reach ownership
		// rejection, not merely fail CSRF. Both query-ID arrangements are covered.
		foreach (array($own, $peer) as $queryId) {
			[$status] = $request('phase4-peer', '/ticket?id=' . $queryId, 'POST', http_build_query(array('read_receipt' => $own, 'session_csrf' => $tokens['phase4-peer'])), $headers);
			$assert($status === 404, 'Peer with its own valid token passed DB ownership');
			$unchanged('peer ownership');
		}
		foreach (array('anon', 'phase4-disabled', $user, 'phase4-manager', 'phase4-ticket49') as $actor) {
			$body = http_build_query(array('read_receipt' => $own, 'session_csrf' => $tokens[$actor] ?? $tokens[$user]));
			[$status, , $responseHeaders] = $request($actor, '/admin/ticket?id=' . $own, 'POST', $body, $headers);
			// Unauthenticated requests preserve the exact return URI; authenticated
			// lower roles take the distinct authorization redirect without a return URI.
			$destination = 'http://fixture.invalid/login' . (in_array($actor, array('anon', 'phase4-disabled'), true)
				? '?url=' . urlencode('admin/ticket?id=' . $own) : '');
			$assert($htmx
				? $status === 200 && ($responseHeaders['hx-redirect'] ?? '') === $destination
				: $status === 302 && ($responseHeaders['location'] ?? '') === $destination, 'Unauthorized role did not take route authorization denial');
			$unchanged('admin route authorization');
		}
		foreach (array('anon', 'phase4-disabled') as $actor) {
			[$status, , $responseHeaders] = $request($actor, '/ticket?id=' . $own, 'POST', 'read_receipt=' . $own . '&session_csrf=' . $tokens[$user], $headers);
			$destination = 'http://fixture.invalid/login?url=' . urlencode('ticket?id=' . $own);
			$assert($htmx
				? $status === 200 && ($responseHeaders['hx-redirect'] ?? '') === $destination
				: $status === 302 && ($responseHeaders['location'] ?? '') === $destination, 'Unauthenticated receipt did not take login redirect with exact return URI');
			$unchanged('user route authorization');
		}
		foreach (array(array($user, '/ticket'), array('phase4-ticket50', '/admin/ticket'), array('phase4-admin', '/admin/ticket'), array('phase4-owner', '/admin/ticket')) as [$actor, $path]) {
			$body = http_build_query(array('read_receipt' => $own, 'session_csrf' => $tokens[$actor]));
			// Deliberately disagree with the body ID: authorization and mutation must
			// refer to the body ticket, never mark the unrelated query ticket read.
			[$status, $text] = $request($actor, $path . '?id=' . $peer, 'POST', $body, array_merge($headers, array('Origin: http://fixture.invalid')));
			$assert($status === 204 && $text === '', 'Authorized receipt positive control failed');
			$expected = $baseline;
			$actual = $snapshot();
			$changed = 0;
			foreach ($expected[1] as $i => &$row) {
				$eligible = (int)$row['mtID'] === $own && $row['mRTS'] === null
					&& ($path === '/ticket' ? (int)$row['muID'] !== (int)$users[$user]['uID'] : (int)$row['muID'] === (int)$users[$user]['uID']);
				if (!$eligible) continue;
				$stamp = $actual[1][$i]['mRTS'];
				$assert(is_scalar($stamp) && preg_match('/^[0-9]{14}$/D', (string)$stamp) === 1 && (string)$stamp !== '20200101000000', 'Receipt timestamp was not written');
				$row['mRTS'] = $stamp;
				$changed++;
			}
			unset($row);
			$assert($changed === 1 && $actual === $expected, 'Positive control changed more than the one eligible message receipt');
			// Cross a timestamp boundary so unconditional rewrites cannot pass.
			sleep(1);
			[$status] = $request($actor, $path . '?id=' . $peer, 'POST', $body, $headers);
			$assert($status === 204 && $snapshot() === $expected, 'Repeatable receipt rewrote state or rejected absent Origin');
			foreach ($seedMessages as $mid => $read) {
				if ($read === null) $db->query('UPDATE TMsg SET mRTS=NULL WHERE mID=?d', array($mid));
				else $db->update('TMsg', array('mRTS' => $read), '', 'mID=?d', array($mid));
			}
			$unchanged('positive control reset');
		}
		if ($demo) $assert(unlink($marker), 'Cannot disable disposable receipt demo mode');
		echo $context . ' passed (' . ($checks - $scenarioStart) . " assertions).\n";
	}
	echo "Ticket receipt HTTP tests passed ($checks assertions; ownership/CSRF/roles49+50/demo-OFF+ON/HTTP+HTMX, disposable DB only).\n";
} finally {
	$context = 'cleanup';
	if (is_file($marker) && file_get_contents($marker) === $demoMarker) unlink($marker);
	foreach ($tickets as $tid) {
		$db->query('DELETE FROM TMsg WHERE mtID=?d', array($tid));
		$db->query('DELETE FROM Tickets WHERE tID=?d', array($tid));
	}
	foreach ($jars as $jar) if (is_file($jar)) unlink($jar);
	foreach ($roleUsers as $uid) $db->query('DELETE FROM Users WHERE uID=?d', array($uid));
	$assert(!$roleUsers || !$db->count('Users', 'uID ?i', array(array_values($roleUsers))), 'Boundary actor cleanup failed');
	$assert(!file_exists($marker), 'Disposable demo marker cleanup failed');
	$assert($snapshot() === $original, 'Fixture cleanup changed pre-existing ticket/message/financial rows');
}
