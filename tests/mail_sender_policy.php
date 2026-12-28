<?php

namespace {
	if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
}

namespace HScript\Mail {
	// Intercept both the availability check and delivery. Never invoke an MTA.
	function ini_get(string $name)
	{
		return $name === 'sendmail_path' ? '' : \ini_get($name);
	}

	function mail($to, $subject, $body, $headers, $options): bool
	{
		$GLOBALS['nativeMail'][] = compact('to', 'headers', 'options');
		return true;
	}
}

namespace PHPMailer\PHPMailer {
	final class PHPMailer extends \stdClass
	{
		public const ENCRYPTION_SMTPS = 'ssl';
		public const ENCRYPTION_STARTTLS = 'tls';
		public static array $sent = array();
		public string $ErrorInfo = '';

		public function isSMTP() {}
		public function isHTML($enabled) {}
		public function msgHTML($message) {}
		public function setFrom($address, $name) { $this->From = $address; $this->FromName = $name; }
		public function addReplyTo($address, $name = '') { $this->reply = $address; }
		public function addAddress($address) { $this->to = $address; }
		public function send(): bool
		{
			self::$sent[] = $this;
			return true;
		}
	}
}

namespace {
	use HScript\Database\Connection;
	use HScript\Mail\Mailer;
	use HScript\Queue\JobQueue;
	use PHPMailer\PHPMailer\PHPMailer;

	require dirname(__DIR__) . '/vendor/autoload.php';
	require dirname(__DIR__) . '/module/message/lib.php';
	ini_set('error_log', '/dev/null');

	$assert = static function (bool $ok, string $reason): void {
		if (!$ok) throw new RuntimeException($reason);
	};
	$db = new class extends Connection {
		public array $jobs = array();
		public function insert($table, $values, $fields = '', $asReplace = false)
		{
			if ($table !== 'Jobs' || $values['jType'] !== 'email')
				throw new RuntimeException('Unexpected write');
			$this->jobs[] = JobQueue::decodePayload($values['jPayload']);
			return count($this->jobs);
		}
	};
	$jobQueue = new JobQueue($db);
	$nativeMail = array();
	$to = 'reader+tag@example.test';
	$reply = 'author@example.test';
	$sender = 'notice+site@example.test';
	$_GS['domain'] = 'untrusted.example.test';
	$_cfg = array('Sys_NotifyMail' => 'old@example.test', 'Sys_SiteName' => 'Example');
	$content = array('topic' => 'Subject', 'message' => 'Message');

	foreach (array('-option@example.test', 'bad name@example.test', "bad\taddress@example.test",
		"bad\0address@example.test", "bad\x7faddress@example.test", "$reply\n", "$reply\r\n",
		" $reply", "$reply ", "$reply,$to", 'unqualified', 'bad@@example.test') as $invalid)
	{
		$assert(!validMail($invalid), 'Invalid address passed validation');
		$assert(messageSend(0, $invalid, 'user', array(), 'Subject', 'Message') === 'mail_wrong', 'Invalid author');
		$assert(messageSend(0, $reply, 'mailto:' . $invalid, array(), 'Subject', 'Message') === 'to_wrong', 'Invalid mailto');
		$assert(messageThreadRecipient(array(array('mMail' => $invalid)), 1) === '', 'Invalid stored contact');
		$assert(!sendMailToUser2($to, 'NoticeToMail', $content, 'en', 'user', $invalid), 'Invalid message reply address');
		$assert(!Mailer::send($to, 'Subject', 'Message', $invalid), 'Queued invalid reply address');
		$assert(!Mailer::send($invalid, 'Subject', 'Message'), 'Queued invalid recipient');
		foreach (array('', 'smtp.example.test') as $host)
		{
			$_cfg['Mail_Host'] = $host;
			$assert(!Mailer::sendNow($to, 'Subject', 'Message', $invalid), 'Delivered invalid legacy reply address');
			$assert(!Mailer::sendNow($invalid, 'Subject', 'Message', $reply), 'Delivered invalid recipient');
		}
	}
	$assert(!validMail(array($reply)) && !validMail(null) && !validMail(''), 'Invalid type or empty address');
	$assert(messageThreadRecipient(array(array('mMail' => $reply)), 1, true) === 'mailto:' . $reply, 'Valid stored contact lost');
	$assert(messageSend(0, $reply, array(array($to)), array(), 'Subject', 'Message') === 'to_wrong', 'Nested recipient');
	$assert(!$db->jobs && !$nativeMail && !PHPMailer::$sent, 'Invalid mail reached queue or transport');

	$assert(sendMailToUser2($to, 'NoticeToMail', $content, 'en', 'user', $reply), 'Valid notification rejected');
	$payload = $db->jobs[0];
	$assert($payload['from'] === $reply && $payload['to'] === $to, 'Lost reply address or recipient');
	// The worker also receives jobs queued before a sender configuration change.
	$_cfg['Sys_NotifyMail'] = $sender;
	$deliver = static fn() => Mailer::sendNow($payload['to'], $payload['subject'], $payload['message'],
		$payload['from'], $payload['from_name']);
	$_cfg['Mail_Host'] = '';
	$assert($deliver(), 'Valid native mail rejected');
	$native = $nativeMail[0];
	$assert($native['options'] === '-f' . $sender && $native['to'] === $to, 'Incorrect native envelope');
	$assert(str_contains($native['headers'], " <$sender>\r\nReply-To: $reply\r\n")
		&& substr_count($native['headers'], $reply) === 1, 'Incorrect native From or Reply-To');
	$_cfg['Mail_Host'] = 'smtp.example.test';
	$assert($deliver(), 'Valid SMTP mail rejected');
	$smtp = PHPMailer::$sent[0];
	$assert($smtp->to === $to && $smtp->From === $sender && $smtp->Sender === $sender
		&& $smtp->reply === $reply && $smtp->FromName === 'Example', 'Incorrect SMTP sender or Reply-To');
	$assert(Mailer::sendNow($to, 'Subject', 'Message'), 'System notification rejected');
	$assert(PHPMailer::$sent[1]->reply === $sender, 'Default SMTP reply address changed');

	$_cfg = array('sys_mail' => 'setup@example.test');
	$assert(Mailer::sendNative($to, 'Subject', 'Message'), 'Configurator notification rejected');
	$assert($nativeMail[1]['options'] === '-fsetup@example.test', 'Incorrect setup sender');
	$_cfg['Sys_NotifyMail'] = "o'brien@example.test";
	$assert(!Mailer::sendNative($to, 'Subject', 'Message'), 'Unsafe native option accepted');
	putenv('APP_DOMAIN');
	foreach (array(array(), array('Sys_NotifyMail' => '-bad@example.test', 'sys_mail' => $sender)) as $_cfg)
	{
		$assert(!$deliver(), 'Missing or invalid native sender accepted');
		$_cfg['Mail_Host'] = 'smtp.example.test';
		$assert(!$deliver(), 'Missing or invalid SMTP sender accepted');
	}
	$assert(count($nativeMail) === 2 && count(PHPMailer::$sent) === 2, 'Unexpected delivery');
	putenv('APP_DOMAIN=example.test');
	$_cfg = array();
	$assert($deliver() && $nativeMail[2]['options'] === '-fsupport@example.test', 'Trusted domain fallback failed');
	$_cfg['Sys_NotifyMail'] = 'notify';
	$assert($deliver() && $nativeMail[3]['options'] === '-fnotify@example.test', 'Configured local part lost');
	$assert(\HScript\Template\View::sendMailToUser($to, 'NoticeToMail', $content, 'en'), 'System notification not queued');
	$system = end($db->jobs);
	$assert($system['from'] === '' && Mailer::sendNow($system['to'], $system['subject'], $system['message'], $system['from'], $system['from_name'])
		&& $nativeMail[4]['options'] === '-fnotify@example.test', 'System sender passed as reply address');
	$_cfg['Sys_NotifyMail'] = '-invalid';
	$assert(!$deliver(), 'Invalid local part accepted');
	putenv('APP_DOMAIN=example.test:443');
	$_cfg = array();
	$assert(!$deliver(), 'Invalid configuration used as sender domain');
	echo "Mail sender policy tests passed.\n";
}
