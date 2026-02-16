<?php
if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

require_once __DIR__ . '/Store.php';
require_once __DIR__ . '/Plugin.php';

class WikiTooltip_Action extends Typecho_Widget implements Widget_Interface_Do
{
    public function execute()
    {
    }

    public function action()
    {
        $do = strtolower(trim((string) $this->request->get('do', 'card')));
        switch ($do) {
            case 'card':
                $this->resolveCard();
                return;
            case 'track':
                $this->trackEvent();
                return;
            case 'stats':
                $this->readStats();
                return;
            default:
                $this->json(false, 'Unknown action');
                return;
        }
    }

    private function resolveCard(): void
    {
        $cfg = WikiTooltip_Plugin::getConfig();
        if (empty($cfg['siteEnabled'])) {
            $this->json(false, 'disabled');
        }

        $kind = strtolower(trim((string) $this->request->get('kind', '')));
        $key = trim((string) $this->request->get('key', ''));
        $url = trim((string) $this->request->get('url', ''));
        $cid = max(0, (int) $this->request->get('cid', 0));

        switch ($kind) {
            case 'term':
                $card = $this->resolveTermCard($key, $cfg);
                break;
            case 'tag':
                $card = $this->resolveTagCard($key, $cfg);
                break;
            case 'post':
                $card = $this->resolvePostCard($url !== '' ? $url : $key, $cfg, $cid);
                break;
            case 'link':
                $card = $this->resolveLinkCard($url !== '' ? $url : $key, $cfg);
                break;
            default:
                $card = null;
                break;
        }

        if (!is_array($card)) {
            $this->json(false, 'not_found');
        }

        $this->json(true, 'ok', ['card' => $card]);
    }

    private function trackEvent(): void
    {
        $cfg = WikiTooltip_Plugin::getConfig();
        if (empty($cfg['siteEnabled']) || empty($cfg['enableStats'])) {
            $this->json(true, 'disabled');
        }

        $kind = self::cut(strtolower(trim((string) $this->request->get('kind', 'unknown'))), 24);
        $target = self::cut(trim((string) $this->request->get('target', '')), 280);
        $cid = max(0, (int) $this->request->get('cid', 0));
        if ($target === '') {
            $this->json(false, 'bad_target');
        }

        WikiTooltip_Store::trackEvent($kind, $target, $cid);
        $this->json(true, 'ok');
    }

    private function readStats(): void
    {
        $this->mustAdmin();
        $limit = max(1, min(200, (int) $this->request->get('limit', 50)));
        $this->json(true, 'ok', WikiTooltip_Store::stats($limit));
    }

    private function resolveTermCard(string $term, array $cfg): ?array
    {
        $term = self::cut(trim($term), 150);
        if ($term === '') {
            return null;
        }
        if (isset($cfg['excludeKeywordSet'][$this->wordKey($term)])) {
            return null;
        }

        $manual = $this->findManualTerm($term, (array) ($cfg['manualTermMap'] ?? []));
        if (is_array($manual)) {
            return $this->normalizeCard([
                'kind' => 'term',
                'title' => (string) ($manual['title'] ?? $term),
                'summary' => (string) ($manual['summary'] ?? ''),
                'image' => (string) ($manual['image'] ?? ''),
                'url' => (string) ($manual['url'] ?? ''),
                'meta' => [],
                'items' => [],
            ]);
        }

        if (!empty($cfg['enableTagCard'])) {
            return $this->resolveTagCard($term, $cfg);
        }
        return null;
    }

    private function resolveTagCard(string $tagKey, array $cfg): ?array
    {
        if (empty($cfg['enableTagCard'])) {
            return null;
        }

        $tagKey = self::cut(trim($tagKey), 150);
        if ($tagKey === '') {
            return null;
        }

        $cacheKey = 'card:tag:' . md5($this->wordKey($tagKey));
        $cached = WikiTooltip_Store::cacheGet($cacheKey, (int) ($cfg['cacheTtl'] ?? 86400));
        if (is_array($cached)) {
            return $this->normalizeCard($cached);
        }

        $tag = $this->findTagMeta($tagKey);
        if (!is_array($tag)) {
            return null;
        }
        $mid = max(0, (int) ($tag['mid'] ?? 0));
        if ($mid <= 0) {
            return null;
        }

        $profile = $this->findTagProfile((string) ($tag['name'] ?? ''), (string) ($tag['slug'] ?? ''), (array) ($cfg['tagProfileMap'] ?? []));
        $summary = $this->sanitizeSummaryHtml((string) ($profile['summary'] ?? ''), 1000);
        if ($summary === '') {
            $summary = $this->sanitizeSummaryHtml((string) ($tag['description'] ?? ''), 1000);
        }

        $count = $this->countTagPosts($mid);
        if ($summary === '') {
            $summary = '该标签下共收录 ' . $count . ' 篇内容。';
        }

        $items = [];
        if (!empty($cfg['enableRecommendations'])) {
            $items = $this->listPostsByTag($mid, (int) ($cfg['tagRelatedLimit'] ?? 5));
        }

        $card = $this->normalizeCard([
            'kind' => 'tag',
            'title' => (string) ($tag['name'] ?? $tagKey),
            'summary' => $summary,
            'image' => (string) ($profile['image'] ?? ''),
            'url' => $this->buildTagUrl((string) ($tag['slug'] ?? ''), (string) ($tag['name'] ?? '')),
            'meta' => [
                ['label' => '文章', 'value' => (string) $count],
            ],
            'items' => $items,
        ]);

        WikiTooltip_Store::cacheSet($cacheKey, $card);
        return $card;
    }

    private function resolvePostCard(string $url, array $cfg, int $hintCid = 0): ?array
    {
        if (empty($cfg['enablePostPreview'])) {
            return null;
        }

        $url = trim($url);
        // When url is provided (most cases), always resolve/cache by url.
        // Using the page's cid as a hint causes wrong previews on archive pages.
        $cacheToken = $url !== '' ? ('url:' . $url) : ($hintCid > 0 ? ('cid:' . $hintCid) : '');
        if ($cacheToken === '') {
            return null;
        }
        $cacheKey = 'card:post:' . md5($cacheToken);
        $cached = WikiTooltip_Store::cacheGet($cacheKey, (int) ($cfg['cacheTtl'] ?? 86400));
        if (is_array($cached)) {
            return $this->normalizeCard($cached);
        }

        $row = null;
        if ($url === '' && $hintCid > 0) {
            $row = $this->findPostByCid($hintCid);
        }
        if (!is_array($row) && $url !== '') {
            $row = $this->findPostByUrl($url);
        }
        if (!is_array($row)) {
            return null;
        }

        $card = $this->buildPostCard($row, $url);
        if (!is_array($card)) {
            return null;
        }

        WikiTooltip_Store::cacheSet($cacheKey, $card);
        return $card;
    }

    private function resolveLinkCard(string $url, array $cfg): ?array
    {
        if (empty($cfg['enableLinkPreview'])) {
            return null;
        }

        $url = $this->normalizeUrl($url);
        if ($url === '') {
            return null;
        }

        if ($this->isInternalUrl($url)) {
            if (empty($cfg['enablePostPreview'])) {
                return null;
            }
            return $this->resolvePostCard($url, $cfg, 0);
        }

        if (!$this->isSafeExternalUrl($url)) {
            return null;
        }

        $cacheKey = 'card:link:' . md5($url);
        $cached = WikiTooltip_Store::cacheGet($cacheKey, (int) ($cfg['cacheTtl'] ?? 86400));
        if (is_array($cached)) {
            return $this->normalizeCard($cached);
        }

        $host = (string) (parse_url($url, PHP_URL_HOST) ?? '');
        $preview = $this->fetchRemotePreview($url, (float) ($cfg['linkFetchTimeout'] ?? 2.0));

        $title = self::cut((string) ($preview['title'] ?? ''), 180);
        if ($title === '') {
            $title = $host !== '' ? $host : '外部链接';
        }
        $summary = $this->sanitizeSummaryHtml((string) ($preview['summary'] ?? ''), 900);
        if ($summary === '') {
            $summary = '外部参考链接，点击查看原文。';
        }

        $card = $this->normalizeCard([
            'kind' => 'link',
            'title' => $title,
            'summary' => $summary,
            'image' => (string) ($preview['image'] ?? ''),
            'url' => $url,
            'meta' => [
                ['label' => '域名', 'value' => $host],
            ],
            'items' => [],
        ]);

        WikiTooltip_Store::cacheSet($cacheKey, $card);
        return $card;
    }

    private function findTagMeta(string $tagKey): ?array
    {
        try {
            $db = Typecho_Db::get();
            if (ctype_digit($tagKey)) {
                $row = $db->fetchRow(
                    $db->select('mid', 'name', 'slug', 'description')
                        ->from('table.metas')
                        ->where('type = ?', 'tag')
                        ->where('mid = ?', (int) $tagKey)
                        ->limit(1)
                );
                if (is_array($row)) {
                    return $row;
                }
            }

            $row = $db->fetchRow(
                $db->select('mid', 'name', 'slug', 'description')
                    ->from('table.metas')
                    ->where('type = ?', 'tag')
                    ->where('name = ? OR slug = ?', $tagKey, $tagKey)
                    ->limit(1)
            );
            if (is_array($row)) {
                return $row;
            }
        } catch (Throwable $e) {
        }
        return null;
    }

    private function countTagPosts(int $mid): int
    {
        if ($mid <= 0) {
            return 0;
        }

        try {
            $db = Typecho_Db::get();
            $row = $db->fetchRow(
                $db->select(['COUNT(table.contents.cid)' => 'num'])
                    ->from('table.relationships')
                    ->join('table.contents', 'table.relationships.cid = table.contents.cid')
                    ->where('table.relationships.mid = ?', $mid)
                    ->where('table.contents.status = ?', 'publish')
                    ->where('table.contents.type = ?', 'post')
            );
            return max(0, (int) ($row['num'] ?? 0));
        } catch (Throwable $e) {
            return 0;
        }
    }

    private function listPostsByTag(int $mid, int $limit): array
    {
        $limit = max(1, min(12, $limit));
        if ($mid <= 0) {
            return [];
        }

        $items = [];
        try {
            $db = Typecho_Db::get();
            $rows = $db->fetchAll(
                $db->select('table.contents.cid', 'table.contents.title', 'table.contents.created')
                    ->from('table.relationships')
                    ->join('table.contents', 'table.relationships.cid = table.contents.cid')
                    ->where('table.relationships.mid = ?', $mid)
                    ->where('table.contents.status = ?', 'publish')
                    ->where('table.contents.type = ?', 'post')
                    ->order('table.contents.created', Typecho_Db::SORT_DESC)
                    ->limit($limit)
            );
            foreach ((array) $rows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $cid = max(0, (int) ($row['cid'] ?? 0));
                if ($cid <= 0) {
                    continue;
                }
                $items[] = [
                    'title' => self::cut((string) ($row['title'] ?? ('文章 ' . $cid)), 180),
                    'url' => $this->buildPostUrl($cid),
                    'meta' => date('Y-m-d', max(0, (int) ($row['created'] ?? 0))),
                ];
            }
        } catch (Throwable $e) {
        }
        return $items;
    }

    private function findPostByCid(int $cid): ?array
    {
        if ($cid <= 0) {
            return null;
        }

        try {
            $db = Typecho_Db::get();
            $row = $db->fetchRow(
                $db->select('cid', 'title', 'text', 'created', 'slug', 'type', 'status')
                    ->from('table.contents')
                    ->where('cid = ?', $cid)
                    ->where('status = ?', 'publish')
                    ->where('type = ? OR type = ?', 'post', 'page')
                    ->limit(1)
            );
            return is_array($row) ? $row : null;
        } catch (Throwable $e) {
            return null;
        }
    }

    private function findPostByUrl(string $url): ?array
    {
        $url = $this->normalizeUrl($url);
        if ($url === '' || !$this->isInternalUrl($url)) {
            return null;
        }

        $parts = @parse_url($url);
        if (!is_array($parts)) {
            return null;
        }

        $pathRaw = (string) ($parts['path'] ?? '');
        $pathLower = strtolower($pathRaw);
        // Avoid mis-detecting non-content pages (author/pagination/etc) as posts.
        if ($pathLower !== '') {
            if (strpos($pathLower, '/author/') !== false) {
                return null;
            }
            if (strpos($pathLower, '/tag/') !== false || strpos($pathLower, '/category/') !== false) {
                return null;
            }
            if (preg_match('#/page/\\d+/?$#', $pathLower)) {
                return null;
            }
        }

        $query = [];
        if (!empty($parts['query'])) {
            @parse_str((string) $parts['query'], $query);
        }
        foreach (['p', 'cid', 'id'] as $k) {
            if (!empty($query[$k]) && ctype_digit((string) $query[$k])) {
                $row = $this->findPostByCid((int) $query[$k]);
                if (is_array($row)) {
                    return $row;
                }
            }
        }

        $path = trim($pathRaw, '/');
        if ($path === '') {
            return null;
        }
        $segments = explode('/', $path);
        $lastSegment = trim((string) end($segments));
        $slug = $lastSegment;
        if ($slug === '') {
            return null;
        }
        $slug = preg_replace('/\.(html?|php)$/i', '', $slug);
        if (!is_string($slug) || $slug === '') {
            return null;
        }

        if (ctype_digit($slug)) {
            $row = $this->findPostByCid((int) $slug);
            if (is_array($row)) {
                return $row;
            }
        }

        try {
            $db = Typecho_Db::get();
            $row = $db->fetchRow(
                $db->select('cid', 'title', 'text', 'created', 'slug', 'type', 'status')
                    ->from('table.contents')
                    ->where('slug = ?', $slug)
                    ->where('status = ?', 'publish')
                    ->where('type = ? OR type = ?', 'post', 'page')
                    ->limit(1)
            );
            return is_array($row) ? $row : null;
        } catch (Throwable $e) {
            return null;
        }
    }

    private function buildPostCard(array $row, string $fallbackUrl = ''): ?array
    {
        $cid = max(0, (int) ($row['cid'] ?? 0));
        if ($cid <= 0) {
            return null;
        }

        $url = $this->normalizeUrl($fallbackUrl);
        if ($url === '' || !$this->isInternalUrl($url)) {
            $url = $this->buildPostUrl($cid);
        }

        $text = (string) ($row['text'] ?? '');
        $created = max(0, (int) ($row['created'] ?? 0));
        $type = strtolower((string) ($row['type'] ?? 'post'));

        return $this->normalizeCard([
            'kind' => 'post',
            'title' => self::cut((string) ($row['title'] ?? ('文章 ' . $cid)), 180),
            'summary' => $this->sanitizeSummaryHtml($this->summaryFromText($text, 190), 600),
            'image' => $this->extractCoverImage($text),
            'url' => $url,
            'meta' => [
                ['label' => '发布时间', 'value' => date('Y-m-d', $created)],
                ['label' => '类型', 'value' => $type === 'page' ? '页面' : '文章'],
            ],
            'items' => [],
        ]);
    }

    private function fetchRemotePreview(string $url, float $timeout): array
    {
        $timeout = max(0.5, min(5.0, $timeout));
        $result = ['title' => '', 'summary' => '', 'image' => ''];

        $context = stream_context_create([
            'http' => [
                'method' => 'GET',
                'timeout' => $timeout,
                'ignore_errors' => true,
                'follow_location' => 1,
                'max_redirects' => 2,
                'header' => "Accept: text/html,application/xhtml+xml\r\nUser-Agent: WikiTooltip/0.1.0\r\n",
            ],
            'ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
            ],
        ]);

        $html = @file_get_contents($url, false, $context, 0, 120000);
        if (!is_string($html) || $html === '') {
            return $result;
        }

        if (preg_match('/<title[^>]*>(.*?)<\/title>/is', $html, $m)) {
            $result['title'] = self::cut($this->decodeHtmlText((string) ($m[1] ?? '')), 180);
        }
        if (preg_match('/<meta[^>]+(?:name|property)\s*=\s*["\'](?:description|og:description)["\'][^>]*content\s*=\s*["\']([^"\']+)["\']/is', $html, $m)) {
            $result['summary'] = self::cut($this->decodeHtmlText((string) ($m[1] ?? '')), 320);
        }
        if (preg_match('/<meta[^>]+property\s*=\s*["\']og:image["\'][^>]*content\s*=\s*["\']([^"\']+)["\']/is', $html, $m)) {
            $img = $this->sanitizeUrl((string) ($m[1] ?? ''), true);
            if ($img !== '') {
                $result['image'] = $this->normalizeUrlRelativeTo($img, $url);
            }
        }

        return $result;
    }

    private function findManualTerm(string $term, array $map): ?array
    {
        if (isset($map[$term]) && is_array($map[$term])) {
            return $map[$term];
        }
        $target = $this->wordKey($term);
        foreach ($map as $name => $row) {
            if (!is_array($row)) {
                continue;
            }
            if ($this->wordKey((string) $name) === $target) {
                return $row;
            }
        }
        return null;
    }

    private function findTagProfile(string $name, string $slug, array $map): ?array
    {
        if ($name !== '' && isset($map[$name]) && is_array($map[$name])) {
            return $map[$name];
        }
        if ($slug !== '' && isset($map[$slug]) && is_array($map[$slug])) {
            return $map[$slug];
        }
        $nameKey = $this->wordKey($name);
        $slugKey = $this->wordKey($slug);
        foreach ($map as $k => $row) {
            if (!is_array($row)) {
                continue;
            }
            $key = $this->wordKey((string) $k);
            if ($key === $nameKey || ($slugKey !== '' && $key === $slugKey)) {
                return $row;
            }
        }
        return null;
    }

    private function buildPostUrl(int $cid): string
    {
        if ($cid <= 0) {
            return '';
        }
        $site = rtrim((string) (Helper::options()->siteUrl ?? ''), '/');
        return $site === '' ? '' : ($site . '/?p=' . $cid);
    }

    private function buildTagUrl(string $slug, string $name): string
    {
        $tag = trim($slug) !== '' ? trim($slug) : trim($name);
        if ($tag === '') {
            return '';
        }
        $site = rtrim((string) (Helper::options()->siteUrl ?? ''), '/');
        return $site === '' ? '' : ($site . '/tag/' . rawurlencode($tag) . '/');
    }

    private function normalizeCard(array $card): array
    {
        $kind = self::cut(strtolower((string) ($card['kind'] ?? 'term')), 20);
        if (!in_array($kind, ['term', 'tag', 'post', 'link'], true)) {
            $kind = 'term';
        }

        $meta = [];
        foreach ((array) ($card['meta'] ?? []) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $label = self::cut((string) ($row['label'] ?? ''), 40);
            $value = self::cut((string) ($row['value'] ?? ''), 180);
            if ($label === '' && $value === '') {
                continue;
            }
            $meta[] = ['label' => $label, 'value' => $value];
        }

        $items = [];
        foreach ((array) ($card['items'] ?? []) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $title = self::cut((string) ($row['title'] ?? ''), 200);
            $url = $this->sanitizeUrl((string) ($row['url'] ?? ''), false);
            if ($title === '' || $url === '') {
                continue;
            }
            $items[] = [
                'title' => $title,
                'url' => $url,
                'meta' => self::cut((string) ($row['meta'] ?? ''), 100),
            ];
        }

        return [
            'kind' => $kind,
            'title' => self::cut((string) ($card['title'] ?? ''), 220),
            'summary' => $this->sanitizeSummaryHtml((string) ($card['summary'] ?? ''), 1600),
            'image' => $this->sanitizeUrl((string) ($card['image'] ?? ''), true),
            'url' => $this->sanitizeUrl((string) ($card['url'] ?? ''), false),
            'meta' => $meta,
            'items' => $items,
        ];
    }

    private function summaryFromText(string $text, int $len = 180): string
    {
        $plain = strip_tags($text);
        $plain = $this->decodeHtmlText($plain);
        $plain = preg_replace('/\s+/u', ' ', $plain);
        if (!is_string($plain)) {
            return '';
        }
        return self::cut(trim($plain), $len);
    }

    private function extractCoverImage(string $text): string
    {
        if (preg_match('/<img[^>]+src\s*=\s*["\']([^"\']+)["\']/i', $text, $m)) {
            $u = $this->sanitizeUrl((string) ($m[1] ?? ''), true);
            if ($u !== '') {
                return $this->normalizeUrlRelativeTo($u, (string) (Helper::options()->siteUrl ?? ''));
            }
        }

        if (preg_match('/!\[[^\]]*]\(([^)\s]+)(?:\s+"[^"]*")?\)/', $text, $m)) {
            $u = $this->sanitizeUrl((string) ($m[1] ?? ''), true);
            if ($u !== '') {
                return $this->normalizeUrlRelativeTo($u, (string) (Helper::options()->siteUrl ?? ''));
            }
        }
        return '';
    }

    private function sanitizeSummaryHtml(string $html, int $maxLen = 1200): string
    {
        $html = trim(str_replace(["\r\n", "\r"], "\n", $html));
        if ($html === '') {
            return '';
        }
        $html = strip_tags($html, '<b><strong><i><em><code><a><br><p><ul><ol><li><blockquote>');
        $html = preg_replace('/\s(on[a-z]+|style)\s*=\s*("|\').*?\2/iu', '', $html);
        $html = preg_replace('/javascript\s*:/iu', '', $html);
        $html = str_replace('<script', '&lt;script', $html);
        $html = str_replace('</script', '&lt;/script', $html);
        if (!is_string($html)) {
            return '';
        }
        return self::cut($html, $maxLen);
    }

    private function sanitizeUrl(string $url, bool $allowRelative): string
    {
        $url = trim($url);
        if ($url === '') {
            return '';
        }
        if (stripos($url, 'javascript:') === 0 || stripos($url, 'data:') === 0) {
            return '';
        }
        if (preg_match('#^https?://#i', $url)) {
            return self::cut($url, 1800);
        }
        if (strpos($url, '//') === 0) {
            return 'https:' . self::cut($url, 1800);
        }
        if ($allowRelative && strpos($url, '/') === 0) {
            return self::cut($url, 1800);
        }
        return '';
    }

    private function normalizeUrl(string $url): string
    {
        $url = trim($url);
        if ($url === '') {
            return '';
        }
        if (preg_match('#^https?://#i', $url)) {
            return self::cut($url, 2000);
        }
        if (strpos($url, '//') === 0) {
            return 'https:' . self::cut($url, 2000);
        }
        if (strpos($url, '/') === 0) {
            $site = rtrim((string) (Helper::options()->siteUrl ?? ''), '/');
            return $site !== '' ? $site . $url : $url;
        }
        return '';
    }

    private function normalizeUrlRelativeTo(string $target, string $base): string
    {
        $target = trim($target);
        if ($target === '') {
            return '';
        }
        if (preg_match('#^https?://#i', $target)) {
            return $target;
        }
        if (strpos($target, '//') === 0) {
            return 'https:' . $target;
        }
        if (strpos($target, '/') === 0) {
            $site = rtrim((string) (Helper::options()->siteUrl ?? ''), '/');
            return $site !== '' ? $site . $target : $target;
        }
        $parts = @parse_url($base);
        if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            return $target;
        }
        $prefix = $parts['scheme'] . '://' . $parts['host'];
        if (!empty($parts['port'])) {
            $prefix .= ':' . $parts['port'];
        }
        $path = (string) ($parts['path'] ?? '/');
        $dir = preg_replace('#/[^/]*$#', '/', $path);
        if (!is_string($dir) || $dir === '') {
            $dir = '/';
        }
        return $prefix . $dir . ltrim($target, '/');
    }

    private function isInternalUrl(string $url): bool
    {
        $host = strtolower((string) (parse_url($url, PHP_URL_HOST) ?? ''));
        if ($host === '') {
            return true;
        }
        return $host === strtolower((string) (parse_url((string) (Helper::options()->siteUrl ?? ''), PHP_URL_HOST) ?? ''));
    }

    private function isSafeExternalUrl(string $url): bool
    {
        $parts = @parse_url($url);
        if (!is_array($parts)) {
            return false;
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if (!in_array($scheme, ['http', 'https'], true)) {
            return false;
        }
        $host = strtolower(trim((string) ($parts['host'] ?? '')));
        if ($host === '') {
            return false;
        }
        if ($this->isInternalUrl($url)) {
            return false;
        }
        if (in_array($host, ['localhost', '127.0.0.1', '::1'], true)) {
            return false;
        }
        if (substr($host, -6) === '.local' || substr($host, -4) === '.lan') {
            return false;
        }
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
        }
        return true;
    }

    private function decodeHtmlText(string $text): string
    {
        $text = html_entity_decode($text, ENT_QUOTES, 'UTF-8');
        $text = strip_tags($text);
        return trim($text);
    }

    private function wordKey(string $word): string
    {
        $word = trim($word);
        if (function_exists('mb_strtolower')) {
            return (string) mb_strtolower($word, 'UTF-8');
        }
        return strtolower($word);
    }

    private function mustAdmin(): void
    {
        $user = Typecho_Widget::widget('Widget_User');
        if (!$user->pass('administrator', true)) {
            $this->json(false, 'Forbidden');
        }
    }

    private function json(bool $ok, string $message, array $data = []): void
    {
        $payload = array_merge(['ok' => $ok, 'message' => $message], $data);
        $this->response->throwJson($payload);
        exit;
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
