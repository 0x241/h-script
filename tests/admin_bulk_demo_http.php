<?php

declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

// Explicit opt-in, installed disposable app only. Never use an operator DB.
if (getenv('H_SCRIPT_SESSION_MUTATION_TEST') !== '1'
	|| getenv('H_SCRIPT_UPDATE_SERVICE_TEST') !== '1'
	|| getenv('DB_NAME') !== 'fixture' || getenv('DB_HOST') !== 'database:3306'
	|| getenv('APP_DOMAIN') !== 'fixture.invalid') exit(2);
require dirname(__DIR__) . '/vendor/autoload.php';

$db = new HScript\Database\Connection();
if (!$db->open(getenv('DB_HOST'), getenv('DB_NAME'), getenv('DB_USER'), getenv('DB_PASSWORD')))
	throw new RuntimeException('Disposable DB unavailable');
$checks = 0;
$assert = static function (bool $ok, string $label) use (&$checks): void {
	if (!$ok) throw new RuntimeException($label);
	$checks++;
};
$users = $db->fetchIDRows($db->select('Users', '*', 'uLogin ?i', array(array(
	'phase4-user', 'phase4-peer', 'phase4-manager', 'phase4-admin', 'phase4-owner'
))), false, 'uLogin');
$assert(count($users) === 5, 'Run browser_setup.php in the disposable DB first');
$targets = array((int)$users['phase4-user']['uID'], (int)$users['phase4-peer']['uID']);
$targetRows = static fn(): array => $db->fetchRows($db->select('Users', '*', 'uID ?i', array($targets), 'uID'));
$before = $targetRows();
$financialRows = static fn(): array => array(
	$db->fetchRows($db->select('Opers', '*', '1', null, 'oID')),
	$db->fetchRows($db->select('Wallets', '*', '1', null, 'wuID, wcID')),
);
$financialBefore = $financialRows();
$marker = dirname(__DIR__) . '/tpl_c/demo';
$assert(!file_exists($marker), 'Refuse to replace an existing demo marker');
$jars = array();
$request = static function (string $jar, string $path, ?array $form = null, array $headers = array()): array {
	$curl = curl_init('http://fixture.invalid' . $path);
	$responseHeaders = array();
	curl_setopt_array($curl, array(
		CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false,
		CURLOPT_CONNECTTIMEOUT => 2, CURLOPT_TIMEOUT => 10, CURLOPT_PROXY => '',
		CURLOPT_RESOLVE => array('fixture.invalid:80:127.0.0.1'),
		CURLOPT_COOKIEFILE => $jar, CURLOPT_COOKIEJAR => $jar,
		CURLOPT_HTTPHEADER => $headers,
		CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$responseHeaders): int {
			$parts = explode(':', $line, 2);
			if (count($parts) === 2) $responseHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
			return strlen($line);
		},
	));
	if ($form !== null) curl_setopt_array($curl, array(CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($form)));
	$text = curl_exec($curl);
	if ($text === false) throw new RuntimeException(curl_error($curl));
	$status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
	curl_close($curl);
	return array($status, $text, $responseHeaders);
};
$formFields = static function (string $html, string $selector): array {
	$document = new DOMDocument();
	@$document->loadHTML($html);
	$xpath = new DOMXPath($document);
	$form = $xpath->query($selector)->item(0);
	if (!$form) throw new RuntimeException('Expected real form is absent: ' . $selector);
	$fields = array();
	foreach ($xpath->query('.//input[@type="hidden"] | .//button[@name]', $form) as $input)
		$fields[$input->getAttribute('name')] = $input->getAttribute('value');
	return $fields;
};
$bulk = static function (string $jar) use ($request, $formFields, $assert): array {
	[$status, $html] = $request($jar, '/admin/account/users');
	$assert($status === 200, 'Administrator bulk form unavailable');
	$fields = $formFields($html, '//form[.//button[contains(@name,"_btnsetgroup")]]');
	$fields = array_filter($fields, static fn($key) => $key === '__Cert' || str_ends_with($key, '_btnsetgroup'), ARRAY_FILTER_USE_KEY);
	$assert(isset($fields['__Cert']) && count($fields) === 2, 'Expected one bulk action and its certificate');
	return $fields;
};
$unchanged = static function () use ($targetRows, &$before, $financialRows, $financialBefore, $assert): void {
	$assert($targetRows() === $before, 'Rejected request changed a target user row');
	$assert($financialRows() === $financialBefore, 'Bulk request changed financial rows');
};
try {
	foreach (array('phase4-user', 'phase4-manager', 'phase4-admin', 'phase4-owner') as $login) {
		$jar = tempnam(sys_get_temp_dir(), 'bulk-demo-cookie-');
		$jars[$login] = $jar;
		[$status, $html] = $request($jar, '/login');
		$assert($status === 200, 'Login form unavailable');
		$fields = $formFields($html, '//form[@name="login_frm"]');
		[$status] = $request($jar, '/login', array_replace($fields, array('Login' => $login, 'Pass' => 'synthetic-phase4-password')));
		$assert($status === 302, 'Synthetic cookie login failed: ' . $login);
		[$status] = $request($jar, '/cabinet');
		$assert($status === 200, 'Synthetic session not authenticated');
	}
	// Login legitimately rotates persisted session fields on the target user.
	// Only compare mutations against the post-login baseline.
	$before = $targetRows();
	$bulkAction = array_diff_key($bulk($jars['phase4-admin']), array('__Cert' => true));
	// Demo mode is a local file in this throwaway container, not a production
	// config edit. Fetch real form certificates after enabling it.
	$assert(file_put_contents($marker, 'synthetic-bulk-demo') !== false, 'Cannot enable disposable demo mode');
	foreach (array(false, true) as $htmx) {
		$headers = $htmx ? array('HX-Request: true') : array();
		$fields = $bulk($jars['phase4-admin']);
		$submission = $fields + array('ids' => $targets, 'Group' => 'synthetic-demo-replay-group');
		[$status] = $request($jars['phase4-admin'], '/admin/account/users', $submission, $headers);
		$assert($status === 403, 'Role 90 bypassed demo restriction');
		$unchanged();
		// Remove the policy denial before replaying the identical body: otherwise
		// a second demo rejection would not prove certificate consumption.
		$assert(unlink($marker), 'Cannot disable disposable demo mode');
		[$status] = $request($jars['phase4-admin'], '/admin/account/users', $submission, $headers);
		$assert($status === 403, 'Rejected demo certificate replay accepted outside demo mode');
		$unchanged();
		// Change only the certificate. A successful write by the same role proves
		// the old certificate, not demo mode or authorization, blocked the replay.
		$fresh = $bulk($jars['phase4-admin']);
		[$status] = $request($jars['phase4-admin'], '/admin/account/users', array_replace($submission, array('__Cert' => $fresh['__Cert'])), $headers);
		$assert($status === ($htmx ? 200 : 302), 'Fresh administrator certificate failed outside demo mode');
		$expected = $before;
		foreach ($expected as &$row) $row['uGroup'] = $submission['Group'];
		unset($row);
		$assert($targetRows() === $expected, 'Fresh certificate control did not change exactly the selected groups');
		$assert($financialRows() === $financialBefore, 'Fresh certificate control changed financial rows');
		foreach ($before as $row) $db->update('Users', array('uGroup' => $row['uGroup']), '', 'uID=?d', array($row['uID']));
		$unchanged();
		$assert(file_put_contents($marker, 'synthetic-bulk-demo') !== false, 'Cannot re-enable disposable demo mode');
	}
	// Isolate route authorization from both demo policy and form validation.
	// These roles cannot obtain an admin certificate. Deliberately omit it for
	// every actor: the administrator reaches the certificate guard, lower roles
	// must instead take the earlier authorization-denial redirect to /login.
	$assert(unlink($marker), 'Cannot disable demo mode for route authorization checks');
	$roleSubmission = $bulkAction + array('ids' => $targets, 'Group' => 'forged-role-group');
	$csrfFailure = 'Security: Wrong form certificate';
	[$status, $body, $responseHeaders] = $request($jars['phase4-admin'], '/admin/account/users', $roleSubmission);
	$assert($status === 403 && str_contains($body, $csrfFailure) && !isset($responseHeaders['location']), 'Administrator control did not reach certificate validation');
	$unchanged();
	foreach (array('phase4-user', 'phase4-manager') as $login) {
		[$status] = $request($jars[$login], '/cabinet');
		$assert($status === 200, 'Lower-role session is not authenticated');
		[$status, $body, $responseHeaders] = $request($jars[$login], '/admin/account/users', $roleSubmission);
		$assert($status === 302 && ($responseHeaders['location'] ?? '') === 'http://fixture.invalid/login'
			&& !str_contains($body, $csrfFailure), 'Lower role did not take route authorization denial before certificate validation');
		$unchanged();
	}
	$assert(file_put_contents($marker, 'synthetic-bulk-demo') !== false, 'Cannot restore demo mode for owner control');
	// Positive owner control proves this is the intended role-dependent demo
	// policy, not an unavailable route or permanently broken mutation.
	$ownerFields = $bulk($jars['phase4-owner']);
	[$status] = $request($jars['phase4-owner'], '/admin/account/users', $ownerFields + array('ids' => $targets, 'Group' => 'synthetic-owner-demo-group'));
	$assert($status === 302, 'Owner demo exception failed');
	$expected = $before;
	foreach ($expected as &$row) $row['uGroup'] = 'synthetic-owner-demo-group';
	unset($row);
	$assert($targetRows() === $expected, 'Owner control changed fields other than the selected groups');
	$assert($financialRows() === $financialBefore, 'Owner control changed financial rows');
	echo "Admin bulk demo HTTP tests passed ($checks assertions; real session cookies/controller, disposable DB only).\n";
} finally {
	if (is_file($marker) && file_get_contents($marker) === 'synthetic-bulk-demo') unlink($marker);
	foreach ($before as $row) $db->update('Users', array('uGroup' => $row['uGroup']), '', 'uID=?d', array($row['uID']));
	foreach ($jars as $jar) if (is_file($jar)) unlink($jar);
}
