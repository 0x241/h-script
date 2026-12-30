<?php
declare(strict_types=1);

// Dedicated directory per installation. A configured manual path always wins,
// including when its credentials are temporarily missing or unreadable.
final class HsIdStorage
{
    public static function automatic(): bool
    {
        return !defined('HSID_CONFIG_FILE') && getenv('HSID_CONFIG_FILE') === false;
    }

    private static function directory(bool $create = false): string
    {
        $root = @realpath((string)($_SERVER['DOCUMENT_ROOT'] ?? ''));
        if (!self::automatic() || empty($_SERVER['DOCUMENT_ROOT']) || !$root || $root === '/' ||
            $root !== dirname(__DIR__, 2)) throw new HsIdRemoteError();
        $dir = defined('HSID_PRIVATE_DIR') ? constant('HSID_PRIVATE_DIR') : getenv('HSID_PRIVATE_DIR');
        if ($dir === false) $dir = dirname($root).'/.hsid-'.basename($root);
        if (!is_string($dir) || !str_starts_with($dir, '/') || $dir === '/' ||
            str_starts_with($dir.'/', $root.'/') || str_starts_with($root.'/', $dir.'/') ||
            in_array(basename($dir), ['.', '..'], true) ||
            preg_match('~[\x00-\x1f\x7f\\\\]|//|/$~', $dir)) throw new HsIdRemoteError();
        if (!@is_dir($dir)) {
            if (@realpath(dirname($dir)) !== dirname($dir)) throw new HsIdRemoteError();
            if ($create) @mkdir($dir, 0700);
        }
        if (@file_exists($dir) || @is_link($dir)) {
            if (@realpath($dir) !== $dir || !is_dir($dir) || (fileperms($dir) & 0777) !== 0700 ||
                (function_exists('posix_geteuid') && fileowner($dir) !== posix_geteuid())) throw new HsIdRemoteError();
        } elseif ($create) {
            throw new HsIdRemoteError();
        }
        return $dir;
    }

    private static function path(string $dir, string $name): string
    {
        $path = $dir.'/'.$name;
        clearstatcache(true, $path);
        if (@is_link($path) || (@file_exists($path) && (!is_file($path) ||
            (fileperms($path) & 0777) !== 0600 || fileowner($path) !== fileowner($dir)))) throw new HsIdRemoteError();
        return $path;
    }

    public static function configFile(): string
    {
        return self::path(self::directory(), 'hsid.json');
    }

    private $lock;
    private string $dir;

    public function __construct()
    {
        $this->dir = self::directory(true);
        $old = umask(0077);
        try {
            $this->lock = @fopen(self::path($this->dir, 'pair.lock'), 'c');
            if (!$this->lock || !flock($this->lock, LOCK_EX | LOCK_NB)) throw new HsIdRemoteError();
            if (file_exists(self::configFile())) throw new HsIdRemoteError(409);
        } finally {
            umask($old);
        }
    }

    public static function pending(): ?array
    {
        $path = self::path(self::directory(), 'pending.json');
        if (!file_exists($path)) return null;
        $data = json_decode((string)@file_get_contents($path, false, null, 0, 4097), true, 4, JSON_THROW_ON_ERROR);
        if (!is_array($data) || !is_string($data['secret'] ?? null) ||
            !preg_match('/\A[0-9a-f]{64}\z/', $data['secret'])) throw new HsIdRemoteError();
        return $data;
    }

    public function write(#[SensitiveParameter] array $data, bool $activate = false): void
    {
        $target = self::path($this->dir, $activate ? 'hsid.json' : 'pending.json');
        $temp = $this->dir.'/.tmp-'.bin2hex(random_bytes(16));
        $json = json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $old = umask(0077);
        try {
            $fp = @fopen($temp, 'xb');
            if (!$fp || fwrite($fp, $json) !== strlen($json) || !fflush($fp) || !fsync($fp)) throw new HsIdRemoteError();
            fclose($fp);
            // Publish a complete file atomically. Never overwrite an active credential.
            if (!($activate ? @link($temp, $target) : @rename($temp, $target))) throw new HsIdRemoteError();
        } finally {
            if (is_file($temp)) @unlink($temp);
            umask($old);
        }
    }

    public function clear(): void
    {
        if (!@unlink(self::path($this->dir, 'pending.json'))) throw new HsIdRemoteError();
    }
}
