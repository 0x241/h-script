<?php

namespace HScript\Mail;

use HScript\Queue\JobQueue;
use HScript\Util\StringHelper;
use PDOException;
use PHPMailer\PHPMailer\PHPMailer;
use Throwable;

/**
 * Sends mail immediately or dispatches it through the database job queue.
 */
final class Mailer
{
	private static string $lastError = '';

	public static function lastError(): string
	{
		return self::$lastError;
	}

	/**
	 * Queue a message. A positive result means the job was accepted.
	 * The legacy $from field carries the optional Reply-To address.
	 */
	public static function send(
		string $to,
		string $subject,
		string $message,
		string $from = '',
		string $fromName = ''
	): bool {
		global $jobQueue;

		self::$lastError = '';
		if (!self::validMessage($to, $message, $from))
			return false;
		if (!($jobQueue instanceof JobQueue))
			return self::fail('Email queue is not initialized');
		try
		{
			return $jobQueue->dispatch('email', array(
				'to' => $to,
				'subject' => $subject,
				'message' => $message,
				// Keep the existing job format. This address is only a Reply-To.
				'from' => $from,
				'from_name' => $fromName,
			)) > 0;
		}
		catch (Throwable $e)
		{
			// InnoDB may have aborted the financial transaction. Its owner must
			// stop all later effects and retry the whole request with the same key.
			if ($e instanceof PDOException && ($e->getCode() === '40001'
				|| in_array((int)($e->errorInfo[1] ?? 0), array(1205, 1213), true))) throw $e;
			return self::fail('Unable to queue email: ' . $e->getMessage());
		}
	}

	/**
	 * Submit via SMTP or the local mail transport using the configured sender.
	 * A different valid $from sets Reply-To only.
	 */
	public static function sendNow(
		string $to,
		string $subject,
		string $message,
		string $from = '',
		string $fromName = ''
	): bool {
		global $_cfg;

		self::$lastError = '';
		$host = trim((string)($_cfg['Mail_Host'] ?? ''));
		if ($host === '')
			return self::sendNative($to, $subject, $message, $from, $fromName);

		if (!self::validMessage($to, $message, $from))
			return false;
		$sender = self::configuredSender();
		if ($sender === '')
			return self::fail('Sender address is not configured or invalid');
		$customReply = $from !== '' && $from !== $sender;
		if ($fromName === '' || $customReply)
			$fromName = self::siteName();

		$port = (int)($_cfg['Mail_Port'] ?? 0);
		$port = $port > 0 ? $port : 25;
		$username = trim((string)($_cfg['Mail_Username'] ?? ''));
		$password = (string)($_cfg['Mail_Password'] ?? '');
		if (($username === '') !== ($password === ''))
			return self::fail('SMTP username and password must either both be configured or both be empty');

		try
		{
			$mail = new PHPMailer(true);
			$mail->isSMTP();
			$mail->SMTPAuth = $username !== '';
			$mail->SMTPSecure = self::smtpEncryption($_cfg['Mail_Secure'] ?? '', $port);
			$mail->SMTPAutoTLS = $mail->SMTPSecure !== '';
			$mail->Host = $host;
			$mail->Port = $port;
			$mail->Timeout = 15;
			$mail->Username = $username;
			$mail->Password = $password;
			$mail->setFrom($sender, $fromName);
			$mail->Sender = $sender;
			$mail->Subject = $subject;
			$mail->msgHTML(self::styledMessage($subject, $message));
			$mail->AltBody = EmailTemplate::plainText($message);
			$mail->addReplyTo($customReply ? $from : $sender, $customReply ? '' : $fromName);
			$mail->addAddress($to);
			$mail->isHTML(true);
			$mail->CharSet = 'utf-8';
			$mail->send();
			return true;
		}
		catch (Throwable $e)
		{
			$error = isset($mail) && $mail->ErrorInfo !== '' ? $mail->ErrorInfo : $e->getMessage();
			return self::fail('SMTP delivery failed: ' . $error);
		}
	}

	/**
	 * Send via the local mail transport using the configured envelope sender.
	 * A different valid $from sets Reply-To only.
	 */
	public static function sendNative(
		string $to,
		string $subject,
		string $message,
		string $from = '',
		string $fromName = ''
	): bool {
		self::$lastError = '';
		if (!self::validMessage($to, $message, $from))
			return false;
		$sender = self::configuredSender();
		// PHP passes the fifth mail() argument to the local mail program.
		if (!preg_match('/\A[a-zA-Z0-9._+-]+@[a-zA-Z0-9.-]+\z/', $sender))
			return self::fail('Sender address is not configured or invalid');
		$customReply = $from !== '' && $from !== $sender;
		if ($fromName === '' || $customReply)
			$fromName = self::siteName();

		$sendmailPath = trim((string)ini_get('sendmail_path'));
		$sendmailBinary = preg_split('/\s+/', $sendmailPath)[0] ?? '';
		if (DIRECTORY_SEPARATOR === '/' && str_starts_with($sendmailBinary, '/') && !is_executable($sendmailBinary))
			return self::fail('Native PHP mail transport is unavailable: ' . $sendmailBinary . ' does not exist; configure SMTP in the mail settings');

		$fromHeader = self::encodeHeader($fromName) . " <$sender>";
		$replyHeader = $customReply ? "Reply-To: $from" . HS2_NL : '';
		$boundary = 'hs-' . bin2hex(random_bytes(12));
		$mimeBody = '--' . $boundary . "\r\n"
			. "Content-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
			. chunk_split(base64_encode(EmailTemplate::plainText($message)), 76, "\r\n")
			. '--' . $boundary . "\r\n"
			. "Content-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
			. chunk_split(base64_encode(self::styledMessage($subject, $message)), 76, "\r\n")
			. '--' . $boundary . "--\r\n";
		$nativeError = '';
		set_error_handler(static function (int $severity, string $error) use (&$nativeError): bool
		{
			$nativeError = $error;
			return true;
		});
		try
		{
			$result = mail(
				$to,
				self::encodeHeader($subject),
				$mimeBody,
				'Content-Type: multipart/alternative; boundary="' . $boundary . '"' . HS2_NL
					. "From: $fromHeader" . HS2_NL
					. $replyHeader
					. 'MIME-Version: 1.0' . HS2_NL,
				'-f' . $sender
			);
		}
		catch (Throwable $e)
		{
			$nativeError = $e->getMessage();
			$result = false;
		}
		finally
		{
			restore_error_handler();
		}
		if (!$result)
			return self::fail('Native PHP mail delivery failed' . ($nativeError !== '' ? ': ' . $nativeError : ''));
		return true;
	}

	private static function styledMessage(string $subject, string $message): string
	{
		global $_GS;

		return EmailTemplate::render(
			$subject,
			$message,
			self::siteName(),
			(string)($_GS['root_url'] ?? '')
		);
	}

	private static function siteName(): string
	{
		global $_GS, $_cfg;

		return trim((string)($_cfg['Sys_SiteName'] ?? $_GS['site_name'] ?? '')) ?: 'H-Script';
	}

	private static function smtpEncryption($secure, int $port): string
	{
		return (string)StringHelper::valueIf(
			$secure,
			$port === 465 ? PHPMailer::ENCRYPTION_SMTPS : PHPMailer::ENCRYPTION_STARTTLS,
			''
		);
	}

	private static function fail(string $message): bool
	{
		$message = trim(preg_replace('/\s+/', ' ', $message));
		self::$lastError = mb_substr($message, 0, 1000, 'UTF-8');
		error_log('[mail] ' . self::$lastError);
		return false;
	}

	private static function encodeHeader(string $value): string
	{
		return '=?UTF-8?B?' . base64_encode($value) . '?=';
	}

	private static function validMessage(string $to, string $message, string $replyTo): bool
	{
		if (!\validMail($to) || $message === '')
			return self::fail('Invalid email recipient or empty message');
		if ($replyTo !== '' && !\validMail($replyTo))
			return self::fail('Invalid reply address');
		return true;
	}

	private static function configuredSender(): string
	{
		global $_cfg;

		$sender = $_cfg['Sys_NotifyMail'] ?? '';
		if ($sender === '')
			$sender = $_cfg['sys_mail'] ?? '';
		// Legacy installations may configure only the mailbox. Never use the request Host.
		if (is_string($sender) && !str_contains($sender, '@')) {
			$domain = getenv('APP_DOMAIN');
			if (!is_string($domain) || !filter_var($domain, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME))
				return '';
			$sender = ($sender === '' ? 'support' : $sender) . '@' . $domain;
		}
		return \validMail($sender) ? $sender : '';
	}
}
