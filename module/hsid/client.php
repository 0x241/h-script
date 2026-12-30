<?php
declare(strict_types=1);

// No framework dependency. HTTP handlers choose what to show after a failed call.
final class HsIdRemoteError extends RuntimeException
{
    public function __construct(int $status = 503)
    {
        $denied = in_array($status, [400, 401, 403, 409, 422], true);
        parent::__construct($denied ? 'H-Script ID declined the request' : 'H-Script ID unavailable', $denied ? 403 : 503);
    }
}

final class HsIdTransport
{
    private const PATH = '/v1/hs/dispatch';
    private const LIMIT = 8192;

    private static function configPath(mixed $path): string
    {
        if (!is_string($path) || !str_starts_with($path, '/') ||
            preg_match('~[\x00-\x1f\x7f\\\\]|//|/\.\.?(/|$)~', $path)) {
            throw new HsIdRemoteError();
        }
        $real = @realpath($path);
        if (!$real || !@is_file($real) || !@is_readable($real)) {
            throw new HsIdRemoteError();
        }
        $root = $_SERVER['DOCUMENT_ROOT'] ?? '';
        if ($root === '' && PHP_SAPI !== 'cli') {
            throw new HsIdRemoteError();
        }
        if ($root !== '') {
            $resolved = @realpath($root);
            if (!$resolved || str_starts_with($path, rtrim($root, '/').'/') ||
                str_starts_with($real, rtrim($resolved, '/').'/')) {
                throw new HsIdRemoteError();
            }
        }
        return $real;
    }

    public static function validOrigin(string $value): bool
    {
        // Canonical ASCII DNS name and optional explicit port. No userinfo or path.
        if (!preg_match('~\Ahttps://([a-z0-9.-]+\.[a-z][a-z0-9-]*)(?::([1-9][0-9]{0,4}))?\z~', $value, $m)) {
            return false;
        }
        return (int)($m[2] ?? 443) <= 65535
            && filter_var($m[1], FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false
            && !preg_match('~\.(test|localhost|local|internal|invalid|example)\z~', $m[1]);
    }

    private static function config(): array
    {
        $path = defined('HSID_CONFIG_FILE') ? constant('HSID_CONFIG_FILE') : getenv('HSID_CONFIG_FILE');
        if (!defined('HSID_CONFIG_FILE') && $path === false) {
            require_once __DIR__.'/storage.php';
            $path = HsIdStorage::configFile();
        }
        $json = @file_get_contents(self::configPath($path), false, null, 0, self::LIMIT + 1);
        if (!is_string($json) || strlen($json) > self::LIMIT) {
            throw new HsIdRemoteError();
        }
        $c = json_decode($json, true, 4);
        if (!is_array($c)) {
            throw new HsIdRemoteError();
        }
        foreach (['endpoint', 'origin', 'projectOrigin', 'clientId', 'secret'] as $key) {
            if (!is_string($c[$key] ?? null)) {
                throw new HsIdRemoteError();
            }
        }
        if (!preg_match('/\A[a-zA-Z0-9][a-zA-Z0-9._-]{0,127}\z/', $c['clientId']) ||
            !preg_match('/\A[a-f0-9]{64}\z/', $c['secret'])) {
            throw new HsIdRemoteError();
        }
        if (!str_ends_with($c['endpoint'], self::PATH) ||
            !self::validOrigin(substr($c['endpoint'], 0, -strlen(self::PATH))) ||
            !self::validOrigin($c['origin']) || !self::validOrigin($c['projectOrigin'])) {
            throw new HsIdRemoteError();
        }
        if (isset($c['caFile'])) {
            $c['caFile'] = self::configPath($c['caFile']);
        }
        return $c;
    }

    public static function origin(): string
    {
        return self::config()['origin'];
    }

    public static function projectOrigin(): string
    {
        return self::config()['projectOrigin'];
    }

    public static function matchesProject(): bool
    {
        try {
            return hsIsHttpsRequest()
                && 'https://'.strtolower((string)($_SERVER['HTTP_HOST'] ?? '')) === self::projectOrigin();
        } catch (Throwable) {
            // Local authentication remains available without a binding.
            return false;
        }
    }

    public static function dispatch(#[SensitiveParameter] array $request): array
    {
        $c = self::config();
        return self::post($c['endpoint'], $request, $c);
    }

    public static function finish(#[SensitiveParameter] array $request): array
    {
        return self::post('https://hub.h-script.com/connect/id/finish', $request, null);
    }

    private static function post(string $url, #[SensitiveParameter] array $request, #[SensitiveParameter] ?array $c): array
    {
        try {
            $body = json_encode($request, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR, 12);
            if (array_is_list($request) || strlen($body) > self::LIMIT || !function_exists('curl_init')) {
                throw new HsIdRemoteError();
            }
            $curl = curl_init($url);
            if (!$curl) {
                throw new HsIdRemoteError();
            }
            $buffer = '';
            $options = [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $body,
                CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json', 'Expect:'],
                CURLOPT_PROXY => '',
                CURLOPT_NOPROXY => '*',
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_MAXREDIRS => 0,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_SSLVERSION => CURL_SSLVERSION_TLSv1_2,
                CURLOPT_CONNECTTIMEOUT_MS => 2000,
                CURLOPT_TIMEOUT_MS => 8000,
                CURLOPT_WRITEFUNCTION => static function ($ch, #[SensitiveParameter] string $chunk) use (&$buffer): int {
                    if (strlen($buffer) + strlen($chunk) > self::LIMIT) {
                        return 0;
                    }
                    $buffer .= $chunk;
                    return strlen($chunk);
                },
            ];
            if (defined('CURLOPT_PROTOCOLS_STR')) {
                $options[CURLOPT_PROTOCOLS_STR] = 'https';
            } else {
                $options[CURLOPT_PROTOCOLS] = CURLPROTO_HTTPS;
            }
            if ($c !== null) {
                $options[CURLOPT_HTTPAUTH] = CURLAUTH_BASIC;
                $options[CURLOPT_USERPWD] = $c['clientId'].':'.$c['secret'];
            }
            if (isset($c['caFile'])) {
                $options[CURLOPT_CAINFO] = $c['caFile'];
            }
            if (!@curl_setopt_array($curl, $options)) {
                throw new HsIdRemoteError();
            }
            $ok = @curl_exec($curl);
            $status = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
            if ($status < 200 || $status >= 300) {
                throw new HsIdRemoteError($status);
            }
            $mime = (string)curl_getinfo($curl, CURLINFO_CONTENT_TYPE);
            if ($ok !== true || !preg_match('~\Aapplication/json\s*(?:;|\z)~i', $mime)
                || !str_starts_with(ltrim($buffer), '{')) {
                throw new HsIdRemoteError();
            }
            $response = json_decode($buffer, true, 12, JSON_THROW_ON_ERROR);
            if (!is_array($response) || !$response || !empty($response['error'])) {
                throw new HsIdRemoteError();
            }
            return $response;
        } catch (HsIdRemoteError $failure) {
            throw $failure;
        } catch (Throwable) {
            // Never forward upstream text, cURL diagnostics, request data or credentials.
            throw new HsIdRemoteError();
        }
    }
}

function hsIdRemote(#[SensitiveParameter] array $request): array
{
    return HsIdTransport::dispatch($request);
}

function hsIdOrigin(): string
{
    return HsIdTransport::origin();
}

function hsIdProjectOrigin(): string
{
    return HsIdTransport::projectOrigin();
}
