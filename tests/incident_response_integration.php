<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

use HScript\Database\Connection;
use HScript\Recovery\RecoveryDrillVerifier;
use HScript\Http\ApiTokenRepository;

if (getenv('H_SCRIPT_UPDATE_SERVICE_TEST') !== '1' || getenv('DB_NAME') !== 'fixture') throw new RuntimeException('Disposable database required');
$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';
$db = new Connection();
if (!$db->open(getenv('DB_HOST'),getenv('DB_NAME'),getenv('DB_USER'),getenv('DB_PASSWORD'))) throw new RuntimeException('Fixture unavailable');
$owners = array();
$started = microtime(true);
$repository = new ApiTokenRepository($db);
function incidentAssert(bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); }
function incidentCli(array $arguments): array
{
	$process = proc_open(array_merge(array(PHP_BINARY,dirname(__DIR__) . '/bin/api-token.php'),$arguments),
		array(0=>array('pipe','r'),1=>array('pipe','w'),2=>array('pipe','w')),$pipes,dirname(__DIR__),getenv());
	if (!is_resource($process)) throw new RuntimeException('CLI unavailable');
	fclose($pipes[0]); $output=stream_get_contents($pipes[1]); fclose($pipes[1]);
	$error=stream_get_contents($pipes[2]); fclose($pipes[2]); $exit=proc_close($process);
	return array($exit, $output, $error);
}
try
{
	foreach (array('affected','unaffected') as $name)
		$owners[] = (int)$db->insert('Users',array('uLogin'=>'incident_' . $name,'uMail'=>'incident_' . $name . '@fixture.invalid','uPass'=>hashPassword('synthetic-incident-only'),'uLevel'=>10,'uState'=>1));
	[$affected,$unaffected] = $owners;
	$old = $repository->issue($affected, 'old', array('user:read'));
	$other = $repository->issue($unaffected, 'unaffected', array('user:read'));
	(new RecoveryDrillVerifier(''))->verifyApplicationState($db);

	// A legacy account and its API tokens remain ordinary client data after upgrade.
	[$exit,$out,$error] = incidentCli(array('stop-collector-consumer', (string)$affected, '--confirm-consumer=' . $affected));
	incidentAssert($exit === 2 && $out === '' && !str_contains($error, 'stop-collector-consumer'), 'Retired server command still available');
	incidentAssert($repository->authenticate($old['token'], '192.0.2.1') !== null, 'Retired command changed user state');

	[$exit,$out,$error] = incidentCli(array('list', (string)$affected));
	incidentAssert($exit === 0 && $error === '' && !str_contains($out, $old['token']), 'Listing API tokens failed or exposed a secret');
	$tokens = json_decode($out, true, 32, JSON_THROW_ON_ERROR)['tokens'];
	incidentAssert(count($tokens) === 1 && (int)$tokens[0]['atID'] === $old['id'], 'API token owner mismatch');
	$replacement = $repository->issue($affected, 'replacement', array('user:read'));
	incidentAssert(!$repository->revoke($old['id'], $unaffected), 'Cross-account revocation succeeded');
	[$exit,$out,$error] = incidentCli(array('revoke', (string)$old['id'], (string)$affected));
	incidentAssert($exit === 0 && $error === '' && json_decode($out, true, 32, JSON_THROW_ON_ERROR)['revoked'] === true,
		'Ordinary CLI revocation failed');
	incidentAssert($repository->authenticate($old['token'], '192.0.2.1') === null, 'Revoked token still valid');
	incidentAssert($repository->authenticate($replacement['token'], '192.0.2.1') !== null, 'Replacement token rejected');
	incidentAssert($repository->authenticate($other['token'], '192.0.2.2') !== null, 'Unrelated token affected');
	echo json_encode(array('drill'=>'client_api_rotation','environment'=>'disposable','status'=>'passed',
		'checked_at'=>gmdate('Y-m-d\TH:i:s\Z'),'duration_ms'=>(int)round((microtime(true)-$started)*1000)),JSON_THROW_ON_ERROR) . PHP_EOL;
}
finally
{
	foreach ($owners as $id) { $db->delete('ApiTokens','atuID=?d',array($id)); $db->delete('Users','uID=?d',array($id)); }
}
