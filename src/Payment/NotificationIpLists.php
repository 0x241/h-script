<?php

declare(strict_types=1);

namespace HScript\Payment;

use HScript\Backup\PrivateJsonFile;
use HScript\Http\ClientIp;
use RuntimeException;
use Throwable;

/** Named provider lists; remote data can contain addresses, never configuration. */
final class NotificationIpLists
{
    private const SOURCES = [
        'PAYKASSA' => [
            ['https://paykassa.pro/ips.php', 'json'],
            ['https://paykassa.pro/ips.txt', 'text'],
        ],
    ];
    private const MAX_BYTES = 8192;
    private const REFRESH_SECONDS = 21600;
    private const MAX_AGE_SECONDS = 86400;
    private const RETRY_SECONDS = 300;
    private string $path;

    public function __construct(string $directory)
    {
        if (is_link($directory) || (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)))
            throw new RuntimeException('notification_ip_storage_unavailable');
        $real = realpath($directory);
        if ($real === false) throw new RuntimeException('notification_ip_storage_unavailable');
        $this->path = $real . '/notification-ips.json';
    }

    /** Only explicitly configured trusted proxies may supply forwarded addresses. */
    public function allows(string $provider, array $server): bool
    {
        $remote = is_string($server['REMOTE_ADDR'] ?? null) ? $server['REMOTE_ADDR'] : '';
        $safe = ['REMOTE_ADDR'=>$remote];
        if (ClientIp::isTrustedProxy($remote)) {
            // Our edge must overwrite X-Forwarded-For. Other header names are
            // deliberately ignored: generic proxies may pass spoofed CF headers.
            $forwarded = $server['HTTP_X_FORWARDED_FOR'] ?? '';
            if (!is_string($forwarded) || strlen($forwarded) > 2048) return false;
            $chain = explode(',', $forwarded);
            if (count($chain) > 16) return false;
            foreach ($chain as $candidate)
                if (filter_var(trim($candidate), FILTER_VALIDATE_IP) === false) return false;
            $safe['HTTP_X_FORWARDED_FOR'] = $forwarded;
        }
        $ip = self::address(ClientIp::resolve($safe));
        return in_array($ip, $this->addresses($provider), true);
    }

    public function addresses(string $provider): array
    {
        if (!isset(self::SOURCES[$provider])) throw new RuntimeException('notification_ip_provider_unknown');
        $now = time();
        $state = $this->read();
        $entry = $state['providers'][$provider] ?? [];
        if (!$this->fresh($entry, $now, self::REFRESH_SECONDS)
            && ($entry['attempted_at'] ?? 0) <= $now - self::RETRY_SECONDS) {
            $lockPath = $this->path . '.lock';
            if (is_link($lockPath)) throw new RuntimeException('notification_ip_storage_unavailable');
            $mask = umask(0077);
            try { $lock = fopen($lockPath, 'c+b'); } finally { umask($mask); }
            if ($lock === false) throw new RuntimeException('notification_ip_storage_unavailable');
            try {
                // A concurrent refresh must never cause an unbounded callback wait.
                if (flock($lock, LOCK_EX | LOCK_NB)) {
                    $state = $this->read();
                    $entry = $state['providers'][$provider] ?? [];
                    if (!$this->fresh($entry, $now, self::REFRESH_SECONDS)
                        && ($entry['attempted_at'] ?? 0) <= $now - self::RETRY_SECONDS) {
                        $entry['attempted_at'] = $now;
                        // Persist the cooldown before I/O, including process crashes.
                        $state['providers'][$provider] = $entry;
                        PrivateJsonFile::write($this->path, $state);
                        foreach (self::SOURCES[$provider] as [$url, $format]) {
                            try {
                                $ips = self::decode(self::download($url, $format), $format);
                                $entry = ['verified_at'=>$now, 'attempted_at'=>$now, 'ips'=>$ips];
                                break;
                            } catch (Throwable) {
                                // Keep the last verified list, never accept an error page as policy.
                            }
                        }
                        $state['providers'][$provider] = $entry;
                        PrivateJsonFile::write($this->path, $state);
                    }
                    flock($lock, LOCK_UN);
                }
            } finally { fclose($lock); }
        }
        if (!$this->fresh($entry, $now, self::MAX_AGE_SECONDS))
            throw new RuntimeException('notification_ip_list_unavailable');
        return $entry['ips'];
    }

    private function fresh(array $entry, int $now, int $age): bool
    {
        return is_int($entry['verified_at'] ?? null) && $entry['verified_at'] <= $now
            && $entry['verified_at'] > $now - $age && !empty($entry['ips']);
    }

    private function read(): array
    {
        $empty = ['format'=>1, 'providers'=>[]];
        if (!file_exists($this->path) && !is_link($this->path)) return $empty;
        if (is_link($this->path) || !is_file($this->path) || filesize($this->path) > 65536)
            throw new RuntimeException('notification_ip_cache_invalid');
        try {
            $state = json_decode((string)file_get_contents($this->path), true, 16, JSON_THROW_ON_ERROR);
            if (!is_array($state) || ($state['format'] ?? null) !== 1 || !is_array($state['providers'] ?? null)) throw new RuntimeException();
            foreach ($state['providers'] as $name => $entry) {
                if (!isset(self::SOURCES[$name]) || !is_array($entry)) throw new RuntimeException();
                foreach (['verified_at','attempted_at'] as $field)
                    if (isset($entry[$field]) && (!is_int($entry[$field]) || $entry[$field] < 0 || $entry[$field] > time())) throw new RuntimeException();
                if (isset($entry['ips'])) self::validate($entry['ips']);
            }
            return $state;
        } catch (Throwable) { throw new RuntimeException('notification_ip_cache_invalid'); }
    }

    public static function decode(string $body, string $format): array
    {
        if ($body === '' || strlen($body) > self::MAX_BYTES) throw new RuntimeException('notification_ip_response_invalid');
        if ($format === 'json') {
            $object = JsonCallbackPayload::object($body); // Duplicate keys are rejected.
            if (($object->error ?? null) !== false || !isset($object->data->ips) || !is_array($object->data->ips))
                throw new RuntimeException('notification_ip_response_invalid');
            $ips = $object->data->ips;
        } elseif ($format === 'text') {
            $ips = preg_split('/\r\n|\n|\r/', trim($body));
        } else throw new RuntimeException('notification_ip_response_invalid');
        return self::validate($ips);
    }

    private static function validate(mixed $ips): array
    {
        if (!is_array($ips) || !array_is_list($ips) || count($ips) < 1 || count($ips) > 64)
            throw new RuntimeException('notification_ip_response_invalid');
        $result = [];
        foreach ($ips as $ip) {
            if (!is_string($ip) || $ip !== trim($ip) || filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) === false)
                throw new RuntimeException('notification_ip_response_invalid');
            $result[] = self::address($ip);
        }
        return array_values(array_unique($result));
    }

    private static function address(string $ip): string
    {
        $packed = @inet_pton($ip);
        if ($packed === false) return '';
        // Treat IPv4-mapped IPv6 peers as the same address, not a new allowlist entry.
        if (strlen($packed) === 16 && substr($packed, 0, 12) === str_repeat("\0", 10) . "\xff\xff")
            $packed = substr($packed, 12);
        return strtolower((string)inet_ntop($packed));
    }

    private static function download(string $url, string $format): string
    {
        $host = (string)parse_url($url, PHP_URL_HOST);
        $known = array_merge(...array_values(self::SOURCES));
        if (parse_url($url, PHP_URL_SCHEME) !== 'https' || !in_array($url, array_column($known, 0), true))
            throw new RuntimeException('notification_ip_source_invalid');
        $records = dns_get_record($host, DNS_A | DNS_AAAA);
        $addresses = [];
        foreach (is_array($records) ? $records : [] as $record) {
            $ip = $record['ip'] ?? $record['ipv6'] ?? null;
            if ($ip === null) continue;
            self::validate([$ip]); // Reject private/reserved DNS answers before connecting.
            $addresses[] = str_contains($ip, ':') ? '[' . $ip . ']' : $ip;
        }
        if (!$addresses) throw new RuntimeException('notification_ip_source_unavailable');
        $curl = curl_init();
        if ($curl === false) throw new RuntimeException('notification_ip_source_unavailable');
        $body = '';
        try {
            $options = [
                CURLOPT_URL=>$url, CURLOPT_PROXY=>'',
                CURLOPT_RESOLVE=>[$host . ':443:' . implode(',', array_unique($addresses))],
                CURLOPT_CONNECTTIMEOUT_MS=>1000, CURLOPT_TIMEOUT_MS=>2500,
                CURLOPT_FOLLOWLOCATION=>false, CURLOPT_MAXREDIRS=>0,
                CURLOPT_SSL_VERIFYPEER=>true, CURLOPT_SSL_VERIFYHOST=>2,
                CURLOPT_HTTPHEADER=>['Accept: ' . ($format === 'json' ? 'application/json' : 'text/plain')],
                CURLOPT_RETURNTRANSFER=>false, CURLOPT_HEADER=>false,
                CURLOPT_WRITEFUNCTION=>static function (mixed $handle, string $chunk) use (&$body): int {
                    if (strlen($body) + strlen($chunk) > self::MAX_BYTES) return 0;
                    $body .= $chunk;
                    return strlen($chunk);
                },
            ];
            if (defined('CURLOPT_PROTOCOLS_STR')) $options[CURLOPT_PROTOCOLS_STR] = 'https';
            else $options[CURLOPT_PROTOCOLS] = CURLPROTO_HTTPS;
            if (!curl_setopt_array($curl, $options) || curl_exec($curl) === false || curl_errno($curl) !== 0
                || curl_getinfo($curl, CURLINFO_RESPONSE_CODE) !== 200)
                throw new RuntimeException('notification_ip_source_unavailable');
            $type = strtolower(trim(explode(';', (string)curl_getinfo($curl, CURLINFO_CONTENT_TYPE))[0]));
            if ($type !== ($format === 'json' ? 'application/json' : 'text/plain'))
                throw new RuntimeException('notification_ip_response_invalid');
            return $body;
        } finally { curl_close($curl); }
    }
}
