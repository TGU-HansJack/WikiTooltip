<?php
if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

require_once __DIR__ . '/Store.php';

/**
 * WikiTooltip
 *
 * @package WikiTooltip
 * @author 寒士杰克
 * @version 0.1.0
 * @link https://www.hansjack.com
 */
class WikiTooltip_Plugin implements Typecho_Plugin_Interface
{
    private const VERSION = '0.1.0';
    private static $footerRendered = false;
    private static $configCache = null;

    public static function activate()
    {
        WikiTooltip_Store::ensureReady();

        Helper::addAction('wikitooltip', 'WikiTooltip_Action');
        try {
            Helper::addPanel(3, 'WikiTooltip/manage.php', _t('WikiTooltip'), _t('WikiTooltip'), 'administrator');
        } catch (Throwable $e) {
            Helper::addPanel(3, 'WikiTooltip/manage.php', _t('WikiTooltip'), _t('WikiTooltip'), 'administrator');
        }
        Typecho_Plugin::factory('Widget_Abstract_Contents')->contentEx = ['WikiTooltip_Plugin', 'filterContent'];
        Typecho_Plugin::factory('Widget_Abstract_Contents')->excerptEx = ['WikiTooltip_Plugin', 'filterContent'];
        Typecho_Plugin::factory('Widget_Archive')->footer = ['WikiTooltip_Plugin', 'renderFooter'];

        return _t('WikiTooltip 已启用');
    }

    public static function deactivate()
    {
        Helper::removeAction('wikitooltip');
        Helper::removePanel(3, 'WikiTooltip/manage.php');
        self::$configCache = null;
    }

    public static function config(Typecho_Widget_Helper_Form $form)
    {
        echo '<p>功能清单：<code>' . htmlspecialchars(__DIR__ . '/FEATURES.md', ENT_QUOTES, 'UTF-8') . '</code></p>';

        $form->addInput(new Typecho_Widget_Helper_Form_Element_Checkbox('siteEnabled', ['1' => _t('启用 WikiTooltip')], ['1'], _t('总开关')));
        $form->addInput(new Typecho_Widget_Helper_Form_Element_Checkbox('enableTagCard', ['1' => _t('标签百科卡片')], ['1'], _t('标签卡片')));
        $form->addInput(new Typecho_Widget_Helper_Form_Element_Checkbox('enableAutoKeyword', ['1' => _t('自动关键词匹配')], ['1'], _t('自动匹配')));
        $form->addInput(new Typecho_Widget_Helper_Form_Element_Checkbox('enablePostPreview', ['1' => _t('文章链接预览')], ['1'], _t('文章预览')));
        $form->addInput(new Typecho_Widget_Helper_Form_Element_Checkbox('enableLinkPreview', ['1' => _t('外链参考预览')], ['1'], _t('外链预览')));
        $form->addInput(new Typecho_Widget_Helper_Form_Element_Checkbox('enableMarkdownSyntax', ['1' => _t('Markdown 扩展语法')], ['1'], _t('Markdown')));
        $form->addInput(new Typecho_Widget_Helper_Form_Element_Checkbox('enableRecommendations', ['1' => _t('标签相关推荐')], ['1'], _t('相关推荐')));
        $form->addInput(new Typecho_Widget_Helper_Form_Element_Checkbox('enableLongPress', ['1' => _t('移动端长按触发')], ['1'], _t('移动端')));
        $form->addInput(new Typecho_Widget_Helper_Form_Element_Checkbox('enableDarkMode', ['1' => _t('深色模式适配')], ['1'], _t('主题适配')));
        $form->addInput(new Typecho_Widget_Helper_Form_Element_Checkbox('enableStats', ['1' => _t('记录点击统计（可选）')], [], _t('统计')));

        $form->addInput(new Typecho_Widget_Helper_Form_Element_Text('contentSelector', null, '', _t('正文选择器'), _t('留空自动识别')));
        $form->addInput(new Typecho_Widget_Helper_Form_Element_Text('maxMatchPerWord', null, '1', _t('单词匹配上限'), _t('每个词每页最多匹配次数')));
        $form->addInput(new Typecho_Widget_Helper_Form_Element_Text('keywordLimit', null, '24', _t('关键词上限'), _t('每页自动匹配最大词数')));
        $form->addInput(new Typecho_Widget_Helper_Form_Element_Text('tagRelatedLimit', null, '5', _t('相关推荐数量')));
        $form->addInput(new Typecho_Widget_Helper_Form_Element_Text('cacheTtl', null, '86400', _t('缓存 TTL（秒）')));
        $form->addInput(new Typecho_Widget_Helper_Form_Element_Text('prewarmLimit', null, '5', _t('预热数量')));
        $form->addInput(new Typecho_Widget_Helper_Form_Element_Text('linkFetchTimeout', null, '2', _t('外链抓取超时（秒）')));

        $form->addInput(new Typecho_Widget_Helper_Form_Element_Text('excludeCids', null, '', _t('排除 CID'), _t('逗号分隔，如 12,34')));
        $form->addInput(new Typecho_Widget_Helper_Form_Element_Textarea('excludePaths', null, '', _t('排除路径'), _t('每行一个关键词，命中 REQUEST_URI 即禁用')));
        $form->addInput(new Typecho_Widget_Helper_Form_Element_Textarea('excludeKeywords', null, '', _t('排除关键词'), _t('每行一个或逗号分隔')));
        $form->addInput(new Typecho_Widget_Helper_Form_Element_Textarea(
            'excludeContainers',
            null,
            '',
            _t('排除容器（CSS Selector）'),
            _t("每行一个 CSS Selector，命中后该容器内不绑定链接预览/词条提示。\n示例：\narticle.post-card .post-card-cover\narticle.post-card .entry-meta\narticle.post-card .more")
        ));

        $form->addInput(new Typecho_Widget_Helper_Form_Element_Textarea(
            'manualTerms',
            null,
            "Typecho|一款简洁灵活的 PHP 博客系统。|https://typecho.org/usr/themes/default/screenshot.png|https://typecho.org|Typecho",
            _t('自定义词条'),
            _t('一行一个：词语|说明(支持基础 HTML)|图片URL|链接URL|显示标题')
        ));

        $form->addInput(new Typecho_Widget_Helper_Form_Element_Textarea(
            'tagProfiles',
            null,
            '',
            _t('标签资料覆盖'),
            _t('一行一个：标签名(或 slug)|简介|封面图URL')
        ));
    }

    public static function personalConfig(Typecho_Widget_Helper_Form $form)
    {
    }

    public static function getConfig(): array
    {
        if (is_array(self::$configCache)) {
            return self::$configCache;
        }

        $defaults = [
            'siteEnabled' => true,
            'enableTagCard' => true,
            'enableAutoKeyword' => true,
            'enablePostPreview' => true,
            'enableLinkPreview' => true,
            'enableMarkdownSyntax' => true,
            'enableRecommendations' => true,
            'enableLongPress' => true,
            'enableDarkMode' => true,
            'enableStats' => false,
            'contentSelector' => '',
            'maxMatchPerWord' => 1,
            'keywordLimit' => 24,
            'tagRelatedLimit' => 5,
            'cacheTtl' => 86400,
            'prewarmLimit' => 5,
            'linkFetchTimeout' => 2.0,
            'excludeCids' => '',
            'excludePaths' => '',
            'excludeKeywords' => '',
            'excludeContainers' => '',
            'manualTerms' => '',
            'tagProfiles' => '',
        ];

        try {
            $raw = Helper::options()->plugin('WikiTooltip')->toArray();
            if (!is_array($raw)) {
                $raw = [];
            }
        } catch (Throwable $e) {
            $raw = [];
        }

        $cfg = array_merge($defaults, $raw);
        $cfg['siteEnabled'] = self::checkboxEnabled($cfg['siteEnabled'] ?? null);
        $cfg['enableTagCard'] = self::checkboxEnabled($cfg['enableTagCard'] ?? null);
        $cfg['enableAutoKeyword'] = self::checkboxEnabled($cfg['enableAutoKeyword'] ?? null);
        $cfg['enablePostPreview'] = self::checkboxEnabled($cfg['enablePostPreview'] ?? null);
        $cfg['enableLinkPreview'] = self::checkboxEnabled($cfg['enableLinkPreview'] ?? null);
        $cfg['enableMarkdownSyntax'] = self::checkboxEnabled($cfg['enableMarkdownSyntax'] ?? null);
        $cfg['enableRecommendations'] = self::checkboxEnabled($cfg['enableRecommendations'] ?? null);
        $cfg['enableLongPress'] = self::checkboxEnabled($cfg['enableLongPress'] ?? null);
        $cfg['enableDarkMode'] = self::checkboxEnabled($cfg['enableDarkMode'] ?? null);
        $cfg['enableStats'] = self::checkboxEnabled($cfg['enableStats'] ?? null);

        $cfg['contentSelector'] = self::cut((string) ($cfg['contentSelector'] ?? ''), 500);
        $cfg['maxMatchPerWord'] = max(1, min(5, (int) ($cfg['maxMatchPerWord'] ?? 1)));
        $cfg['keywordLimit'] = max(1, min(150, (int) ($cfg['keywordLimit'] ?? 24)));
        $cfg['tagRelatedLimit'] = max(1, min(12, (int) ($cfg['tagRelatedLimit'] ?? 5)));
        $cfg['cacheTtl'] = max(60, min(30 * 86400, (int) ($cfg['cacheTtl'] ?? 86400)));
        $cfg['prewarmLimit'] = max(0, min(20, (int) ($cfg['prewarmLimit'] ?? 5)));
        $cfg['linkFetchTimeout'] = max(0.6, min(5.0, (float) ($cfg['linkFetchTimeout'] ?? 2.0)));

        $cfg['excludeCidSet'] = self::parseIdSet((string) ($cfg['excludeCids'] ?? ''));
        $cfg['excludePathList'] = self::parsePathList((string) ($cfg['excludePaths'] ?? ''));
        $cfg['excludeKeywordSet'] = self::parseWordSet((string) ($cfg['excludeKeywords'] ?? ''));
        $cfg['excludeContainerList'] = self::parseSelectorList((string) ($cfg['excludeContainers'] ?? ''));
        $cfg['manualTermMap'] = self::parseManualTerms((string) ($cfg['manualTerms'] ?? ''));
        $cfg['tagProfileMap'] = self::parseTagProfiles((string) ($cfg['tagProfiles'] ?? ''));

        self::$configCache = $cfg;
        return $cfg;
    }

    public static function filterContent($text, $widget, $lastResult)
    {
        $html = empty($lastResult) ? $text : $lastResult;
        if (!is_string($html) || $html === '' || self::isAdminRequest()) {
            return $html;
        }

        $cfg = self::getConfig();
        if (empty($cfg['siteEnabled']) || empty($cfg['enableMarkdownSyntax'])) {
            return $html;
        }
        if (strpos($html, '{{tip:') === false && strpos($html, '{{tooltip:') === false) {
            return $html;
        }

        $pattern = '/\{\{(?:tip|tooltip):([^|}]+)\|([^}|]+)(?:\|([^}|]*))?(?:\|([^}|]*))?\}\}/u';
        $result = preg_replace_callback($pattern, function ($m) {
            $term = self::cut(trim((string) ($m[1] ?? '')), 120);
            $summary = self::sanitizeSummaryHtml((string) ($m[2] ?? ''), 1200);
            $image = self::sanitizeUrl((string) ($m[3] ?? ''), true);
            $url = self::sanitizeUrl((string) ($m[4] ?? ''), false);
            if ($term === '' || $summary === '') {
                return (string) ($m[0] ?? '');
            }

            $payload = [
                'kind' => 'term',
                'title' => $term,
                'summary' => $summary,
                'image' => $image,
                'url' => $url,
                'meta' => [],
                'items' => [],
            ];

            $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if (!is_string($json) || $json === '') {
                return (string) ($m[0] ?? '');
            }

            $inline = self::base64UrlEncode($json);
            return '<span class="wtt-inline-term" data-wtt-kind="term" data-wtt-key="'
                . htmlspecialchars($term, ENT_QUOTES, 'UTF-8')
                . '" data-wtt-inline="'
                . htmlspecialchars($inline, ENT_QUOTES, 'UTF-8')
                . '">'
                . htmlspecialchars($term, ENT_QUOTES, 'UTF-8')
                . '</span>';
        }, $html);

        return is_string($result) ? $result : $html;
    }

    public static function renderFooter($archive): void
    {
        if (self::isAdminRequest() || self::$footerRendered) {
            return;
        }

        $cfg = self::getConfig();
        if (empty($cfg['siteEnabled']) || self::isRequestExcluded($archive, $cfg)) {
            return;
        }

        $isSingle = is_object($archive) && method_exists($archive, 'is') && $archive->is('single');
        // In list/archive pages, Widget_Archive may keep the last loop item's cid.
        // Treat cid as "page context" only for single views to avoid wrong previews.
        $cid = $isSingle ? max(0, (int) ($archive->cid ?? 0)) : 0;
        $type = strtolower((string) ($archive->type ?? ''));

        $keywords = [];
        if (!empty($cfg['enableAutoKeyword']) && $isSingle && $cid > 0 && in_array($type, ['post', 'page'], true)) {
            $keywords = self::collectAutoKeywords($cid, $cfg);
        }

        $manualTerms = self::buildManualTermBootstrap((array) ($cfg['manualTermMap'] ?? []));
        $security = Typecho_Widget::widget('Widget_Security');
        $actionUrl = (string) $security->getIndex('/action/wikitooltip');
        $pluginUrl = rtrim((string) Helper::options()->pluginUrl, '/') . '/WikiTooltip';

        $bootstrap = [
            'version' => self::VERSION,
            'actionUrl' => $actionUrl,
            'siteUrl' => (string) (Helper::options()->siteUrl ?? ''),
            'siteHost' => self::getSiteHost(),
            'cid' => $cid,
            'page' => [
                'isSingle' => $isSingle ? 1 : 0,
                'type' => $type,
                'title' => (string) ($archive->title ?? ''),
                'permalink' => (string) ($archive->permalink ?? ''),
            ],
            'config' => [
                'contentSelector' => (string) ($cfg['contentSelector'] ?? ''),
                'enableTagCard' => !empty($cfg['enableTagCard']) ? 1 : 0,
                'enableAutoKeyword' => !empty($cfg['enableAutoKeyword']) ? 1 : 0,
                'enablePostPreview' => !empty($cfg['enablePostPreview']) ? 1 : 0,
                'enableLinkPreview' => !empty($cfg['enableLinkPreview']) ? 1 : 0,
                'enableLongPress' => !empty($cfg['enableLongPress']) ? 1 : 0,
                'enableDarkMode' => !empty($cfg['enableDarkMode']) ? 1 : 0,
                'enableStats' => !empty($cfg['enableStats']) ? 1 : 0,
                'maxMatchPerWord' => (int) ($cfg['maxMatchPerWord'] ?? 1),
                'prewarmLimit' => (int) ($cfg['prewarmLimit'] ?? 5),
                'excludeContainers' => array_values((array) ($cfg['excludeContainerList'] ?? [])),
                'longPressMs' => 520,
            ],
            'keywords' => array_values($keywords),
            'manualTerms' => $manualTerms,
            'excludeKeywords' => array_values(array_keys((array) ($cfg['excludeKeywordSet'] ?? []))),
        ];

        $json = json_encode(
            $bootstrap,
            JSON_UNESCAPED_UNICODE
            | JSON_UNESCAPED_SLASHES
            | JSON_HEX_TAG
            | JSON_HEX_AMP
            | JSON_HEX_APOS
            | JSON_HEX_QUOT
        );
        if ($json === false) {
            return;
        }

        self::$footerRendered = true;

        echo '<link rel="stylesheet" href="'
            . htmlspecialchars($pluginUrl . '/assets/wikitooltip.css?v=' . self::VERSION, ENT_QUOTES, 'UTF-8')
            . '">';
        echo '<div id="wtt-root" class="wtt-root"></div>';
        echo '<script type="application/json" id="wikitooltip-bootstrap">' . $json . '</script>';
        echo '<script src="'
            . htmlspecialchars($pluginUrl . '/assets/wikitooltip.js?v=' . self::VERSION, ENT_QUOTES, 'UTF-8')
            . '"></script>';
    }

    private static function collectAutoKeywords(int $cid, array $cfg): array
    {
        $words = [];
        foreach (self::getPostTagNames($cid) as $tag) {
            $k = self::cut(trim((string) $tag), 120);
            if ($k !== '') {
                $words[$k] = $k;
            }
        }

        foreach ((array) ($cfg['manualTermMap'] ?? []) as $term => $row) {
            $k = self::cut(trim((string) $term), 120);
            if ($k !== '') {
                $words[$k] = $k;
            }
        }

        $exclude = (array) ($cfg['excludeKeywordSet'] ?? []);
        foreach ($words as $k => $_) {
            if (isset($exclude[self::wordKey($k)])) {
                unset($words[$k]);
            }
        }

        $list = array_values($words);
        usort($list, function ($a, $b) {
            return self::wordLength($b) <=> self::wordLength($a);
        });
        return array_slice($list, 0, (int) ($cfg['keywordLimit'] ?? 24));
    }

    private static function buildManualTermBootstrap(array $map): array
    {
        $out = [];
        $count = 0;
        foreach ($map as $term => $row) {
            if (!is_array($row)) {
                continue;
            }
            $name = self::cut((string) $term, 120);
            if ($name === '') {
                continue;
            }
            $out[$name] = [
                'kind' => 'term',
                'title' => self::cut((string) ($row['title'] ?? $name), 120),
                'summary' => self::sanitizeSummaryHtml((string) ($row['summary'] ?? ''), 1200),
                'image' => self::sanitizeUrl((string) ($row['image'] ?? ''), true),
                'url' => self::sanitizeUrl((string) ($row['url'] ?? ''), false),
                'meta' => [],
                'items' => [],
            ];
            $count++;
            if ($count >= 200) {
                break;
            }
        }
        return $out;
    }

    private static function getPostTagNames(int $cid): array
    {
        if ($cid <= 0) {
            return [];
        }

        $out = [];
        try {
            $db = Typecho_Db::get();
            $rows = $db->fetchAll(
                $db->select('table.metas.name')
                    ->from('table.metas')
                    ->join('table.relationships', 'table.relationships.mid = table.metas.mid')
                    ->where('table.relationships.cid = ?', $cid)
                    ->where('table.metas.type = ?', 'tag')
            );
            foreach ((array) $rows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $name = self::cut(trim((string) ($row['name'] ?? '')), 120);
                if ($name !== '') {
                    $out[$name] = $name;
                }
            }
        } catch (Throwable $e) {
        }

        return array_values($out);
    }

    private static function isRequestExcluded($archive, array $cfg): bool
    {
        $isSingle = is_object($archive) && method_exists($archive, 'is') && $archive->is('single');
        $cid = $isSingle ? max(0, (int) ($archive->cid ?? 0)) : 0;
        if ($isSingle && $cid > 0 && isset($cfg['excludeCidSet'][(string) $cid])) {
            return true;
        }

        $uri = strtolower((string) ($_SERVER['REQUEST_URI'] ?? ''));
        if ($uri !== '') {
            foreach ((array) ($cfg['excludePathList'] ?? []) as $pathToken) {
                $token = strtolower(trim((string) $pathToken));
                if ($token !== '' && strpos($uri, $token) !== false) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function parseManualTerms(string $raw): array
    {
        $map = [];
        foreach (preg_split('/\r\n|\r|\n/', $raw) ?: [] as $line) {
            $line = trim((string) $line);
            if ($line === '' || strpos($line, '#') === 0) {
                continue;
            }

            $parts = explode('|', $line);
            $term = self::cut(trim((string) ($parts[0] ?? '')), 120);
            if ($term === '') {
                continue;
            }

            $summary = self::sanitizeSummaryHtml((string) ($parts[1] ?? ''), 1200);
            $image = self::sanitizeUrl((string) ($parts[2] ?? ''), true);
            $url = self::sanitizeUrl((string) ($parts[3] ?? ''), false);
            $title = self::cut(trim((string) ($parts[4] ?? $term)), 120);
            if ($summary === '') {
                $summary = $term;
            }

            $map[$term] = [
                'title' => $title === '' ? $term : $title,
                'summary' => $summary,
                'image' => $image,
                'url' => $url,
            ];
        }
        return $map;
    }

    private static function parseTagProfiles(string $raw): array
    {
        $map = [];
        foreach (preg_split('/\r\n|\r|\n/', $raw) ?: [] as $line) {
            $line = trim((string) $line);
            if ($line === '' || strpos($line, '#') === 0) {
                continue;
            }

            $parts = explode('|', $line);
            $name = self::cut(trim((string) ($parts[0] ?? '')), 120);
            if ($name === '') {
                continue;
            }

            $map[$name] = [
                'summary' => self::sanitizeSummaryHtml((string) ($parts[1] ?? ''), 1000),
                'image' => self::sanitizeUrl((string) ($parts[2] ?? ''), true),
            ];
        }
        return $map;
    }

    private static function parseIdSet(string $raw): array
    {
        $set = [];
        foreach (preg_split('/[\s,]+/', $raw) ?: [] as $token) {
            $token = trim((string) $token);
            if ($token !== '' && ctype_digit($token)) {
                $set[(string) ((int) $token)] = 1;
            }
        }
        return $set;
    }

    private static function parsePathList(string $raw): array
    {
        $list = [];
        foreach (preg_split('/[\r\n,]+/', $raw) ?: [] as $token) {
            $token = trim((string) $token);
            if ($token !== '') {
                $list[] = self::cut($token, 180);
            }
        }
        return array_values(array_unique($list));
    }

    private static function parseSelectorList(string $raw): array
    {
        $list = [];
        foreach (preg_split('/\r\n|\r|\n/', $raw) ?: [] as $line) {
            $line = trim((string) $line);
            if ($line === '' || strpos($line, '#') === 0) {
                continue;
            }
            $list[] = self::cut($line, 240);
        }
        return array_values(array_unique($list));
    }

    private static function parseWordSet(string $raw): array
    {
        $set = [];
        foreach (preg_split('/[\r\n,]+/', $raw) ?: [] as $token) {
            $token = self::cut(trim((string) $token), 120);
            if ($token !== '') {
                $set[self::wordKey($token)] = 1;
            }
        }
        return $set;
    }

    private static function sanitizeSummaryHtml(string $html, int $maxLen = 1200): string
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

    private static function sanitizeUrl(string $url, bool $allowRelative): string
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

    private static function getSiteHost(): string
    {
        $siteUrl = (string) (Helper::options()->siteUrl ?? '');
        $host = (string) (parse_url($siteUrl, PHP_URL_HOST) ?? '');
        return strtolower(trim($host));
    }

    private static function isAdminRequest(): bool
    {
        return defined('__TYPECHO_ADMIN__') && __TYPECHO_ADMIN__;
    }

    private static function checkboxEnabled($value): bool
    {
        if (is_array($value)) {
            return !empty($value);
        }
        if (is_bool($value)) {
            return $value;
        }
        $v = strtolower(trim((string) $value));
        return in_array($v, ['1', 'true', 'yes', 'on'], true);
    }

    private static function wordLength(string $word): int
    {
        if (function_exists('mb_strlen')) {
            return (int) mb_strlen($word, 'UTF-8');
        }
        return strlen($word);
    }

    private static function wordKey(string $word): string
    {
        $word = trim($word);
        if (function_exists('mb_strtolower')) {
            return (string) mb_strtolower($word, 'UTF-8');
        }
        return strtolower($word);
    }

    private static function base64UrlEncode(string $raw): string
    {
        $base = base64_encode($raw);
        return is_string($base) ? rtrim(strtr($base, '+/', '-_'), '=') : '';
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
