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
$demoMarker = 'synthetic-ticket-list-bulk-demo';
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
$adminButton = 'tickets/admin_frm_btndel';
$userButton = 'tickets_frm_btndel';
$adminForm = static function (string $actor) use ($request, $input, $assert, $adminButton): string {
	[$status, $html] = $request($actor, '/admin/tickets');
	$assert($status === 200, 'Admin ticket list unavailable for ' . $actor);
	return $input($html, '__Cert', $adminButton);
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
	$boundary = 'synthetic-ticket-list-bulk-boundary';
	$body = '';
	foreach ($fields as $name => $value) {
		if (is_array($value)) {
			foreach ($value as $k => $v) {
				$fieldName = is_int($k) ? $name . '[]' : $name . '[' . $k . ']';
				$body .= '--' . $boundary . "\r\nContent-Disposition: form-data; name=\"$fieldName\"\r\n\r\n$v\r\n";
			}
		} else {
			$body .= '--' . $boundary . "\r\nContent-Disposition: form-data; name=\"$name\"\r\n\r\n$value\r\n";
		}
	}
	return array($body . '--' . $boundary . "--\r\n", 'Content-Type: multipart/form-data; boundary=' . $boundary);
};
try {
	foreach (array('phase4-list49' => 49, 'phase4-list50' => 50) as $actor => $level) {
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
		$jars[$actor] = tempnam(sys_get_temp_dir(), 'ticket-list-bulk-cookie-');
		if ($actor !== 'phase4-disabled') $login($actor);
	}
	$jars['anon'] = tempnam(sys_get_temp_dir(), 'ticket-list-bulk-cookie-');
	$login('phase4-disabled');

	// Seed persistent sentinel tickets with messages. These sentinels ensure the
	// admin list always renders its list form, and verify untargeted preservation.
	$sentinelUser = (int)$db->insert('Tickets', array(
		'tuID' => $users['phase4-user']['uID'],
		'tTS' => '20200101000000',
		'tLTS' => '20200101000000',
		'tTopic' => 'Sentinel user ticket',
		'tText' => 'Disposable ticket list bulk test user sentinel',
		'tState' => 1
	));
	$assert($sentinelUser > 0, 'Cannot seed user sentinel ticket');
	$assert((int)$db->insert('TMsg', array(
		'mtID' => $sentinelUser,
		'muID' => $users['phase4-admin']['uID'],
		'mTS' => '20200101000000',
		'mText' => 'User sentinel message must remain untouched'
	)) > 0, 'Cannot seed user sentinel message');

	$sentinelPeer = (int)$db->insert('Tickets', array(
		'tuID' => $users['phase4-peer']['uID'],
		'tTS' => '20200101000000',
		'tLTS' => '20200101000000',
		'tTopic' => 'Sentinel peer ticket',
		'tText' => 'Disposable ticket list bulk test peer sentinel',
		'tState' => 2
	));
	$assert($sentinelPeer > 0, 'Cannot seed peer sentinel ticket');
	$assert((int)$db->insert('TMsg', array(
		'mtID' => $sentinelPeer,
		'muID' => $users['phase4-peer']['uID'],
		'mTS' => '20200101000000',
		'mText' => 'Peer sentinel message must remain untouched'
	)) > 0, 'Cannot seed peer sentinel message');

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

		// =========================================================================
		// PART 1: User route /tickets bounded source & UI contract
		// =========================================================================

		// Unauthenticated GET /tickets
		$redirect($request('anon', '/tickets', 'GET', '', $hx),
			'http://fixture.invalid/login?url=tickets', $htmx);
		$redirect($request('phase4-disabled', '/tickets', 'GET', '', $hx),
			'http://fixture.invalid/login?url=tickets', $htmx);
		$unchanged('user route unauthenticated GET');

		// Authenticated GET /tickets renders 200. The shared logout form has its
		// own certificate, but the user list issues no delete button or certificate.
		[$userGetStatus, $userGetHtml] = $request('phase4-user', '/tickets', 'GET', '', $hx);
		$assert($userGetStatus === 200, 'Authenticated user tickets list failed to render');
		$userDoc = new DOMDocument();
		@$userDoc->loadHTML($userGetHtml);
		$userXPath = new DOMXPath($userDoc);
		$assert($userXPath->query('//button[@name="' . $userButton . '"] | //input[@name="' . $userButton . '"]')->length === 0,
			'User ticket list rendered an unexpected delete button');
		$assert($userXPath->query('//input[@name="__Cert" and not(ancestor::form[.//button[@name="logout_btnlogout"]])]')->length === 0,
			'User ticket list rendered an unexpected non-logout form certificate');
		$unchanged('user route GET inspection');

		// Unauthenticated POST /tickets
		$userPayload = array('ids' => array($sentinelUser), $userButton => '1');
		$userBody = http_build_query($userPayload);
		$redirect($request('anon', '/tickets', 'POST', $userBody, $headers),
			'http://fixture.invalid/login?url=tickets', $htmx);
		$redirect($request('phase4-disabled', '/tickets', 'POST', $userBody, $headers),
			'http://fixture.invalid/login?url=tickets', $htmx);
		$unchanged('user route unauthenticated POST');

		// POST /tickets by authenticated user with foreign ticket ID:
		// Controller checks tuID=_uid(), so foreign IDs produce an empty match ($ids=[]),
		// branching to View::showInfo('*NoSelected') without DB changes.
		$foreignPayload = array('ids' => array($sentinelPeer), $userButton => '1');
		$redirect($request('phase4-user', '/tickets', 'POST', http_build_query($foreignPayload), $headers),
			'http://fixture.invalid/tickets', $htmx);
		$unchanged('user route foreign ticket ID filtered by tuID');

		// POST /tickets by authenticated user with nonexistent ID:
		$unknownPayload = array('ids' => array(2147483647), $userButton => '1');
		$redirect($request('phase4-user', '/tickets', 'POST', http_build_query($unknownPayload), $headers),
			'http://fixture.invalid/tickets', $htmx);
		$unchanged('user route unknown ticket ID filtered by tuID');

		// POST /tickets by authenticated user with own ticket ID:
		// Controller finds count($ids) > 0 and invokes View::checkFormSecurity().
		// Since tickets_frm certificate is never issued in UI, missing/bad/foreign-scoped
		// certificates are rejected with 403 Security: Wrong form certificate.
		foreach (array(
			$userBody,
			$userBody . '&__Cert=bad',
			$userBody . '&__Cert[]=' . urlencode('dummy')
		) as $csrfBody) {
			[$status, $body] = $request('phase4-user', '/tickets', 'POST', $csrfBody, $headers);
			$assert($status === 403 && str_contains($body, 'Security: Wrong form certificate'),
				'User route accepted missing/bad certificate on own ticket deletion');
			$unchanged('user route CSRF rejection');
		}

		// Foreign-scope certificate: certificate from /ticket cannot delete on /tickets
		[$ticketStatus, $ticketHtml] = $request('phase4-user', '/ticket?add');
		$assert($ticketStatus === 200, 'Ticket create form unavailable');
		$createCert = $input($ticketHtml, '__Cert', 'tickets/ticket_frm_btncreate');
		[$status, $body] = $request('phase4-user', '/tickets', 'POST', $userBody . '&__Cert=' . $createCert, $headers);
		$assert($status === 403 && str_contains($body, 'Security: Wrong form certificate'),
			'User route accepted cross-form certificate from /ticket');
		$unchanged('user route wrong form scope rejection');

		// =========================================================================
		// PART 2: Admin route /admin/tickets bulk mutation contract
		// =========================================================================

		// GET/PUT/DELETE cannot select the POST-only bulk deletion branch, even with
		// both conventional method overrides and a genuine form certificate.
		$cert = $adminForm('phase4-admin');
		$delFields = array(
			'ids' => array($sentinelUser),
			$adminButton => 'Удалить'
		);
		$valid = http_build_query($delFields + array('__Cert' => $cert));
		foreach (array('GET', 'PUT', 'DELETE') as $method) {
			[$status] = $request('phase4-admin', '/admin/tickets?' . $valid . '&_method=POST', $method, $valid,
				array_merge($headers, array('X-HTTP-Method-Override: POST')));
			$assert($status === 200, 'Read-only method override control failed');
			$unchanged($method);
		}

		// CSRF & Browser Mutation Guards on /admin/tickets:
		// Missing, bad, array, duplicate URL-encoded, and foreign-session certificates.
		$cert = $adminForm('phase4-admin');
		$base = http_build_query($delFields);
		$valid = $base . '&__Cert=' . $cert;
		$foreign = $adminForm('phase4-owner');
		foreach (array(
			$base,
			$base . '&__Cert=bad',
			$base . '&__Cert[]=' . $cert,
			$valid . '&__Cert=bad',
			$base . '&__Cert=bad&__Cert=' . $cert,
			$valid . '&__Cert=' . $cert,
			$base . '&__Cert=' . $foreign
		) as $body) {
			[$status] = $request('phase4-admin', '/admin/tickets', 'POST', $body, $headers);
			$assert($status === 403, 'Missing/bad/array/duplicate/foreign-session certificate accepted on admin bulk del');
			$unchanged('admin CSRF');
		}

		// Origin & Sec-Fetch-Site cross-site / null rejections.
		foreach (array('Origin: https://attacker.invalid', 'Origin: null', 'Sec-Fetch-Site: cross-site') as $header) {
			[$status] = $request('phase4-admin', '/admin/tickets', 'POST', $valid, array_merge($headers, array($header)));
			$assert($status === 403, 'Valid certificate bypassed browser-request guard on admin bulk del');
			$unchanged('admin Origin/Fetch Metadata');
		}

		// Multipart array certificate rejected.
		[$body, $contentType] = $multipart($delFields + array('__Cert[]' => $cert));
		[$status] = $request('phase4-admin', '/admin/tickets', 'POST', $body, array_merge(array($contentType), $hx));
		$assert($status === 403, 'Multipart array certificate accepted on admin bulk del');
		$unchanged('admin multipart array');

		// Cross-form scope: genuine certificate from /admin/ticket?add cannot mutate on /admin/tickets.
		[$adminAddStatus, $adminAddHtml] = $request('phase4-admin', '/admin/ticket?add');
		$assert($adminAddStatus === 200, 'Admin ticket create view unavailable');
		$addCert = $input($adminAddHtml, '__Cert', 'tickets/admin/ticket_frm_btncreate');
		[$status] = $request('phase4-admin', '/admin/tickets', 'POST', $base . '&__Cert=' . $addCert, $headers);
		$assert($status === 403, 'Certificate from admin create form scope accepted on admin bulk del');
		$unchanged('admin wrong scope');

		// Route authorization on /admin/tickets:
		// Rejected disabled login is unauthenticated, so both actors retain the target URL.
		foreach (array('anon', 'phase4-disabled') as $actor) {
			$dest = 'http://fixture.invalid/login?url=' . urlencode('admin/tickets');
			$redirect($request($actor, '/admin/tickets', 'POST', $valid, $headers), $dest, $htmx);
			$unchanged('admin unauthenticated del');
		}

		// Roles 1, 10, 49 are forbidden on /admin/tickets (min_level = 50) and redirected to /login.
		foreach (array('phase4-user', 'phase4-manager', 'phase4-list49') as $actor) {
			$redirect($request($actor, '/admin/tickets', 'POST', $valid, $headers),
				'http://fixture.invalid/login', $htmx);
			$unchanged('admin route role ' . $actor . ' denied');
		}

		// Disable an already authenticated real cookie session mid-session.
		$ownCert = $adminForm('phase4-list50');
		$assert($ownCert !== $foreign, 'Own role 50 certificate must differ from foreign certificate');
		$db->update('Users', array('uState' => 0), '', 'uID=?d', array($users['phase4-list50']['uID']));
		$redirect($request('phase4-list50', '/admin/tickets', 'POST', $base . '&__Cert=' . $ownCert, $headers),
			'http://fixture.invalid/login?out=inactive', $htmx);
		$unchanged('admin disabled after login');
		$db->update('Users', array('uState' => 1), '', 'uID=?d', array($users['phase4-list50']['uID']));
		$login('phase4-list50');
		[$status] = $request('phase4-list50', '/admin/tickets', 'POST', $base . '&__Cert=' . $ownCert, $headers);
		$assert($status === 403, 'Certificate survived session expiry and re-login');
		$unchanged('admin expired-session replay');

		// Unknown/nonexistent IDs selection denial:
		// Valid certificate with only nonexistent IDs selects zero rows ($ids=[]),
		// branching to View::showInfo('*NoSelected') without DB deletion.
		$cert = $adminForm('phase4-admin');
		$unknownAdminBody = http_build_query(array(
			'ids' => array(2147483647),
			$adminButton => 'Удалить',
			'__Cert' => $cert
		));
		$redirect($request('phase4-admin', '/admin/tickets', 'POST', $unknownAdminBody, $headers),
			'http://fixture.invalid/admin/tickets', $htmx);
		$unchanged('admin unknown IDs *NoSelected redirect');

		// Positive controls: permitted staff roles 50, 90, 99 delete selected tickets across owners.
		// Verifies target deletion, message deletion, untargeted ticket/message preservation,
		// Opers/Wallets financial row preservation, and one-time certificate replay denial.
		foreach (array('phase4-list50', 'phase4-admin', 'phase4-owner') as $actor) {
			// Seed a target ticket owned by phase4-user and a target ticket owned by phase4-peer
			$target1 = (int)$db->insert('Tickets', array(
				'tuID' => $users['phase4-user']['uID'],
				'tTS' => '20200201000000',
				'tLTS' => '20200201000000',
				'tTopic' => 'Positive target user ticket ' . $actor,
				'tText' => 'Disposable positive bulk delete target',
				'tState' => 1
			));
			$assert($target1 > 0, 'Cannot seed positive target ticket 1');
			$msg1 = (int)$db->insert('TMsg', array(
				'mtID' => $target1,
				'muID' => $users['phase4-user']['uID'],
				'mTS' => '20200201000000',
				'mText' => 'Positive target message 1'
			));
			$assert($msg1 > 0, 'Cannot seed positive target message 1');

			$target2 = (int)$db->insert('Tickets', array(
				'tuID' => $users['phase4-peer']['uID'],
				'tTS' => '20200201000000',
				'tLTS' => '20200201000000',
				'tTopic' => 'Positive target peer ticket ' . $actor,
				'tText' => 'Disposable positive bulk delete target peer',
				'tState' => 2
			));
			$assert($target2 > 0, 'Cannot seed positive target ticket 2');
			$msg2 = (int)$db->insert('TMsg', array(
				'mtID' => $target2,
				'muID' => $users['phase4-peer']['uID'],
				'mTS' => '20200201000000',
				'mText' => 'Positive target message 2'
			));
			$assert($msg2 > 0, 'Cannot seed positive target message 2');

			$actorCert = $adminForm($actor);
			// Mix IDs owned by two other users, plus an unknown ID for role 99.
			$selectedIds = $actor === 'phase4-owner'
				? array($target1, $target2, 2147483647)
				: array($target1, $target2);

			$payload = array(
				'ids' => $selectedIds,
				$adminButton => 'Удалить',
				'__Cert' => $actorCert
			);

			$positiveHeaders = $headers;
			if ($actor === 'phase4-list50') {
				[$body, $contentType] = $multipart($payload);
				$positiveHeaders = array_merge(array($contentType), $hx);
			} else {
				$body = http_build_query($payload);
				$positiveHeaders[] = 'Origin: http://fixture.invalid';
			}

			$response = $request($actor, '/admin/tickets', 'POST', $body, $positiveHeaders);
			$redirect($response, 'http://fixture.invalid/admin/tickets', $htmx);

			$actual = $snapshot();
			// The two targeted tickets must be completely gone
			$actualTicketIds = array_column($actual[0], 'tID');
			$actualMsgIds = array_column($actual[1], 'mID');
			$assert(!in_array($target1, $actualTicketIds, true), 'Target ticket 1 was not deleted');
			$assert(!in_array($target2, $actualTicketIds, true), 'Target ticket 2 was not deleted');
			$assert(!in_array($msg1, $actualMsgIds, true), 'Target message 1 was not deleted');
			$assert(!in_array($msg2, $actualMsgIds, true), 'Target message 2 was not deleted');

			// Untargeted sentinels must remain present and identical
			$assert(in_array($sentinelUser, $actualTicketIds, true), 'Untargeted user sentinel ticket was deleted');
			$assert(in_array($sentinelPeer, $actualTicketIds, true), 'Untargeted peer sentinel ticket was deleted');

			// Exactly baseline snapshot must be restored (since targets were seeded after baseline)
			$assert($actual === $baseline, 'Target effects or untargeted preservation mismatch on bulk del positive control');

			// Deleted targets select no rows, so identical replay redirects before CSRF.
			$redirect($request($actor, '/admin/tickets', 'POST', $body, $positiveHeaders),
				'http://fixture.invalid/admin/tickets', $htmx);
			$unchanged('admin deleted-target replay');
			// A surviving target reaches CSRF and proves the certificate was consumed.
			$replayBody = http_build_query(array('ids' => array($sentinelUser),
				$adminButton => 'Удалить', '__Cert' => $actorCert));
			[$replayStatus] = $request($actor, '/admin/tickets', 'POST', $replayBody, $headers);
			$assert($replayStatus === 403 && $snapshot() === $baseline,
				'Consumed certificate accepted on bulk delete replay');
			$unchanged('admin positive control reset ' . $actor);
		}

		// Closed targets: bulk deletion selects by ID without a tState/owner filter.
		// Keep the open-target assertions above intact and prove states 8/9 separately.
		$seedClosed = static function (int $state, string $owner, string $label) use ($db, $users, $assert): int {
			$id = (int)$db->insert('Tickets', array(
				'tuID' => $users[$owner]['uID'],
				'tTS' => '20200301000000', 'tLTS' => '20200301000000',
				'tTopic' => 'Closed bulk ' . $label,
				'tText' => 'Disposable closed bulk delete fixture', 'tState' => $state
			));
			$assert($id > 0, 'Cannot seed closed ticket ' . $label);
			$assert((int)$db->insert('TMsg', array(
				'mtID' => $id, 'muID' => $users[$owner]['uID'],
				'mTS' => '20200301000000', 'mText' => 'Closed bulk message ' . $label
			)) > 0, 'Cannot seed closed message ' . $label);
			return $id;
		};
		$closedSentinel = $seedClosed(9, 'phase4-peer', 'untouched sentinel');
		$closedBaseline = $snapshot();
		foreach (array('phase4-list50', 'phase4-admin', 'phase4-owner') as $actor) {
			$closedIds = array(
				$seedClosed(8, 'phase4-user', 'state 8 ' . $actor),
				$seedClosed(9, 'phase4-peer', 'state 9 ' . $actor)
			);
			$closedBefore = $snapshot();
			$closedFields = array('ids' => $closedIds, $adminButton => 'Удалить');
			$deniedCert = $adminForm($actor);
			$redirect($request('phase4-list49', '/admin/tickets', 'POST',
				http_build_query($closedFields + array('__Cert' => $deniedCert)), $headers),
				'http://fixture.invalid/login', $htmx);
			$assert($snapshot() === $closedBefore, 'Role 49 changed closed targets/messages or financial rows');
			// Each existing closed ID must reach CSRF, not the no-selected shortcut.
			foreach ($closedIds as $closedId) {
				$closedBase = http_build_query(array('ids' => array($closedId), $adminButton => 'Удалить'));
				foreach (array('', '&__Cert=bad') as $suffix) {
					[$status, $body] = $request($actor, '/admin/tickets', 'POST', $closedBase . $suffix, $headers);
					$assert($status === 403 && str_contains($body, 'Security: Wrong form certificate'),
						'Missing/bad certificate accepted for existing closed target ' . $closedId);
					$assert($snapshot() === $closedBefore, 'Closed-target CSRF denial changed exact snapshot');
				}
			}
			$closedCert = $adminForm($actor);
			$assert($closedCert !== $deniedCert, 'Closed positive must use a fresh genuine certificate');
			$closedBody = http_build_query($closedFields + array('__Cert' => $closedCert));
			$redirect($request($actor, '/admin/tickets', 'POST', $closedBody, $headers),
				'http://fixture.invalid/admin/tickets', $htmx);
			// Exact baseline equality proves both targets and their TMsg disappeared,
			// while the closed/open sentinels, all other rows, Opers and Wallets survived.
			$assert($snapshot() === $closedBaseline,
				'Closed states 8/9 cross-owner deletion or untouched/financial snapshot mismatch: ' . $actor);
			$redirect($request($actor, '/admin/tickets', 'POST', $closedBody, $headers),
				'http://fixture.invalid/admin/tickets', $htmx);
			$assert($snapshot() === $closedBaseline, 'Deleted closed-target replay changed exact snapshot');
			// Replay against a surviving closed row must reach CSRF and reject the
			// consumed certificate, rather than pass via the deleted-target shortcut.
			[$status, $body] = $request($actor, '/admin/tickets', 'POST', http_build_query(array(
				'ids' => array($closedSentinel), $adminButton => 'Удалить', '__Cert' => $closedCert
			)), $headers);
			$assert($status === 403 && str_contains($body, 'Security: Wrong form certificate'),
				'Consumed certificate accepted on surviving closed target');
			$assert($snapshot() === $closedBaseline, 'Consumed closed-target certificate changed exact snapshot');
		}
		$db->query('DELETE FROM TMsg WHERE mtID=?d', array($closedSentinel));
		$db->query('DELETE FROM Tickets WHERE tID=?d', array($closedSentinel));
		$unchanged('closed-target fixture cleanup');

		if ($demo) $assert(unlink($marker), 'Cannot disable disposable demo');
		echo $context . ' passed (' . ($checks - $start) . " assertions).\n";
	}
	echo "Ticket list bulk HTTP tests passed ($checks assertions; /tickets and /admin/tickets bulk mutations, demo OFF/ON, HTTP/HTMX, disposable DB only).\n";
} finally {
	$context = 'cleanup';
	if (is_file($marker) && file_get_contents($marker) === $demoMarker) unlink($marker);
	if (isset($users['phase4-list50']['uID'])) {
		$db->update('Users', array('uState' => 1), '', 'uID=?d', array($users['phase4-list50']['uID']));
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
	echo "Ticket list bulk cleanup passed (3 assertions).\n";
}
