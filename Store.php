<?php
if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

class WikiTooltip_Store
{
    private const DATA_DIR = __DIR__ . '/data';
    private const CACHE_FILE = __DIR__ . '/data/cache.json';
    private const STATS_FILE = __DIR__ . '/data/stats.json';

    public static function ensureReady(): void
    {
        self::ensureDir(self::DATA_DIR);
        self::ensureFile(self::CACHE_FILE, self::defaultCache());
        self::ensureFile(self::STATS_FILE, self::defaultStats());

        $htaccess = self::DATA_DIR . '/.htaccess';
        if (!is_file($htaccess)) {
            @file_put_contents($htaccess, "Order allow,deny\nDeny from all\n", LOCK_EX);
        }

        $index = self::DATA_DIR . '/index.html';
        if (!is_file($index)) {
            @file_put_contents($index, '', LOCK_EX);
        }
    }

    public static function cacheGet(string $key, int $ttl): ?array
    {
        $key = self::normalizeCacheKey($key);
        if ($key === '') {
            return null;
        }

        $ttl = max(1, $ttl);
        $data = self::readJson(self::CACHE_FILE, self::defaultCache());
        $items = is_array($data['items'] ?? null) ? $data['items'] : [];
        $row = is_array($items[$key] ?? null) ? $items[$key] : null;
        if ($row === null) {
            return null;
        }

        $at = (int) ($row['at'] ?? 0);
        if ($at <= 0 || (time() - $at) > $ttl) {
            return null;
        }

        $payload = $row['payload'] ?? null;
        return is_array($payload) ? $payload : null;
    }

    public static function cacheSet(string $key, array $payload): void
    {
        $key = self::normalizeCacheKey($key);
        if ($key === '') {
            return;
        }

        self::updateJson(self::CACHE_FILE, self::defaultCache(), function (array $data) use ($key, $payload) {
            if (!isset($data['items']) || !is_array($data['items'])) {
                $data['items'] = [];
            }

            $data['items'][$key] = [
                'at' => time(),
                'payload' => $payload,
            ];

            if (count($data['items']) > 1200) {
                uasort($data['items'], function ($a, $b) {
                    return (int) ($a['at'] ?? 0) <=> (int) ($b['at'] ?? 0);
                });
                $data['items'] = array_slice($data['items'], -1000, null, true);
            }

            $data['updatedAt'] = time();
            return $data;
        });
    }

    public static function trackEvent(string $kind, string $target, int $cid = 0): void
    {
        $kind = self::cut(strtolower(trim($kind)), 24);
        $target = self::cut(trim($target), 300);
        if ($kind === '' || $target === '') {
            return;
        }

        $key = $kind . '|' . strtolower($target);

        self::updateJson(self::STATS_FILE, self::defaultStats(), function (array $data) use ($key, $kind, $target, $cid) {
            if (!isset($data['events']) || !is_array($data['events'])) {
                $data['events'] = [];
            }
            if (!isset($data['recent']) || !is_array($data['recent'])) {
                $data['recent'] = [];
            }

            $row = is_array($data['events'][$key] ?? null) ? $data['events'][$key] : [
                'kind' => $kind,
                'target' => $target,
                'cid' => max(0, $cid),
                'count' => 0,
                'createdAt' => time(),
                'lastAt' => 0,
            ];

            $row['count'] = max(0, (int) ($row['count'] ?? 0)) + 1;
            $row['lastAt'] = time();
            if (max(0, $cid) > 0) {
                $row['cid'] = max(0, $cid);
            }
            $data['events'][$key] = $row;

            $data['recent'][] = [
                'kind' => $kind,
                'target' => $target,
                'cid' => max(0, $cid),
                'at' => time(),
            ];
            if (count($data['recent']) > 500) {
                $data['recent'] = array_slice($data['recent'], -300);
            }

            if (count($data['events']) > 1500) {
                uasort($data['events'], function ($a, $b) {
                    return (int) ($b['lastAt'] ?? 0) <=> (int) ($a['lastAt'] ?? 0);
                });
                $data['events'] = array_slice($data['events'], 0, 1000, true);
            }

            $data['updatedAt'] = time();
            return $data;
        });
    }

    public static function stats(int $limit = 50): array
    {
        $limit = max(1, min(1000, $limit));
        $data = self::readJson(self::STATS_FILE, self::defaultStats());
        $events = [];
        foreach ((array) ($data['events'] ?? []) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $events[] = [
                'kind' => (string) ($row['kind'] ?? ''),
                'target' => (string) ($row['target'] ?? ''),
                'cid' => max(0, (int) ($row['cid'] ?? 0)),
                'count' => max(0, (int) ($row['count'] ?? 0)),
                'lastAt' => max(0, (int) ($row['lastAt'] ?? 0)),
            ];
        }

        usort($events, function ($a, $b) {
            $c = (int) ($b['count'] ?? 0) <=> (int) ($a['count'] ?? 0);
            if ($c !== 0) {
                return $c;
            }
            return (int) ($b['lastAt'] ?? 0) <=> (int) ($a['lastAt'] ?? 0);
        });

        return [
            'updatedAt' => max(0, (int) ($data['updatedAt'] ?? 0)),
            'items' => array_slice($events, 0, $limit),
        ];
    }

    public static function recent(int $limit = 100): array
    {
        $limit = max(1, min(500, $limit));
        $data = self::readJson(self::STATS_FILE, self::defaultStats());
        $rows = [];
        foreach ((array) ($data['recent'] ?? []) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $rows[] = [
                'kind' => (string) ($row['kind'] ?? ''),
                'target' => (string) ($row['target'] ?? ''),
                'cid' => max(0, (int) ($row['cid'] ?? 0)),
                'at' => max(0, (int) ($row['at'] ?? 0)),
            ];
        }

        usort($rows, function ($a, $b) {
            return (int) ($b['at'] ?? 0) <=> (int) ($a['at'] ?? 0);
        });

        return [
            'updatedAt' => max(0, (int) ($data['updatedAt'] ?? 0)),
            'items' => array_slice($rows, 0, $limit),
        ];
    }

    private static function defaultCache(): array
    {
        return [
            'updatedAt' => time(),
            'items' => [],
        ];
    }

    private static function defaultStats(): array
    {
        return [
            'updatedAt' => time(),
            'events' => [],
            'recent' => [],
        ];
    }

    private static function normalizeCacheKey(string $key): string
    {
        $key = trim($key);
        if ($key === '') {
            return '';
        }

        if (strlen($key) > 220) {
            $key = 'h:' . md5($key);
        }

        return $key;
    }

    private static function ensureDir(string $dir): void
    {
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
    }

    private static function ensureFile(string $path, array $default): void
    {
        if (is_file($path)) {
            return;
        }
        self::writeJson($path, $default);
    }

    private static function readJson(string $path, array $default): array
    {
        if (!is_file($path)) {
            return $default;
        }

        return self::withLock($path, function ($fp) use ($default) {
            rewind($fp);
            $raw = stream_get_contents($fp);
            if (!is_string($raw) || trim($raw) === '') {
                return $default;
            }

            $data = json_decode($raw, true);
            if (!is_array($data)) {
                return $default;
            }
            return $data;
        }, $default);
    }

    private static function writeJson(string $path, array $data): void
    {
        self::withLock($path, function ($fp) use ($data) {
            $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
            if ($json === false) {
                $json = '{}';
            }

            rewind($fp);
            ftruncate($fp, 0);
            fwrite($fp, $json);
            fflush($fp);
            return true;
        }, false);
    }

    private static function updateJson(string $path, array $default, callable $updater): void
    {
        self::withLock($path, function ($fp) use ($default, $updater) {
            rewind($fp);
            $raw = stream_get_contents($fp);
            $current = is_string($raw) && trim($raw) !== '' ? json_decode($raw, true) : $default;
            if (!is_array($current)) {
                $current = $default;
            }

            $next = $updater($current);
            if (!is_array($next)) {
                $next = $current;
            }

            $json = json_encode($next, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
            if ($json === false) {
                $json = '{}';
            }

            rewind($fp);
            ftruncate($fp, 0);
            fwrite($fp, $json);
            fflush($fp);
            return true;
        }, false);
    }

    private static function withLock(string $path, callable $fn, $fallback)
    {
        $dir = dirname($path);
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }

        $fp = @fopen($path, 'c+');
        if (!$fp) {
            return $fallback;
        }

        try {
            if (!flock($fp, LOCK_EX)) {
                return $fallback;
            }
            return $fn($fp);
        } finally {
            @flock($fp, LOCK_UN);
            @fclose($fp);
        }
    }

    private static function cut(string $text, int $len): string
    {
        $text = trim(str_replace(["\r\n", "\r"], "\n", $text));
        if (function_exists('mb_substr')) {
            return (string) mb_substr($text, 0, $len);
        }
        return substr($text, 0, $len);
    }
}
