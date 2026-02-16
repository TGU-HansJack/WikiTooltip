<?php
if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

include 'common.php';
include 'header.php';
include 'menu.php';

require_once __DIR__ . '/Store.php';
require_once __DIR__ . '/Plugin.php';

$user->pass('administrator');
WikiTooltip_Store::ensureReady();

$limit = max(10, min(1000, (int) $request->get('limit', 200)));
$stats = WikiTooltip_Store::stats($limit);
$items = is_array($stats['items'] ?? null) ? $stats['items'] : [];
$updatedAt = (int) ($stats['updatedAt'] ?? 0);
$recent = WikiTooltip_Store::recent(160);
$recentItems = is_array($recent['items'] ?? null) ? $recent['items'] : [];

function wtt_h($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function wtt_time(int $ts): string
{
    return $ts > 0 ? date('Y-m-d H:i:s', $ts) : '-';
}
?>

<style>
.wtt-admin, .wtt-admin *{box-sizing:border-box}
.wtt-admin{--bg:#f6f9ff;--card:#fff;--line:#dfe7f5;--text:#223049;--muted:#5c6b84;--primary:#2557d6;color:var(--text)}
.wtt-stack{display:flex;flex-direction:column;gap:14px;padding:18px}
.wtt-banner{padding:14px 16px;border:1px solid var(--line);border-radius:12px;background:linear-gradient(130deg,#f9fbff,#eef3ff)}
.wtt-banner h2{margin:0 0 4px;font-size:18px}
.wtt-banner p{margin:0;color:var(--muted);font-size:13px;line-height:1.7}
.wtt-grid{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:12px}
.wtt-card{background:var(--card);border:1px solid var(--line);border-radius:12px;padding:14px;box-shadow:0 1px 2px rgba(35,72,164,.06)}
.wtt-k{font-size:12px;color:var(--muted)}
.wtt-v{font-size:22px;font-weight:700;line-height:1.2;margin-top:4px}
.wtt-title{font-size:15px;font-weight:700;margin:0 0 10px}
.wtt-table{width:100%;border-collapse:collapse}
.wtt-table th,.wtt-table td{border-bottom:1px solid rgba(223,231,245,.9);padding:10px 8px;text-align:left;font-size:13px;vertical-align:top}
.wtt-table th{background:rgba(246,249,255,.7);font-weight:700;color:var(--muted)}
.wtt-badge{display:inline-block;padding:2px 8px;border-radius:999px;background:rgba(37,87,214,.08);color:var(--primary);font-size:12px}
.wtt-code{font-family:ui-monospace,SFMono-Regular,Menlo,Monaco,Consolas,"Liberation Mono","Courier New",monospace;font-size:12px;background:rgba(37,87,214,.08);padding:2px 6px;border-radius:6px;overflow-wrap:anywhere;word-break:break-word}
</style>

<main>
    <div class="wtt-admin container">
        <div class="wtt-stack">
            <section class="wtt-banner">
                <h2>WikiTooltip 日志面板</h2>
                <p>用于查看 Tooltip 触发统计（需在插件设置中开启“统计”开关）。</p>
            </section>

            <section class="wtt-grid">
                <div class="wtt-card">
                    <div class="wtt-k">更新时间</div>
                    <div class="wtt-v"><?php echo wtt_h($updatedAt > 0 ? date('Y-m-d H:i', $updatedAt) : '-'); ?></div>
                </div>
                <div class="wtt-card">
                    <div class="wtt-k">统计条目</div>
                    <div class="wtt-v"><?php echo (int) count($items); ?></div>
                </div>
                <div class="wtt-card">
                    <div class="wtt-k">当前展示上限</div>
                    <div class="wtt-v"><?php echo (int) $limit; ?></div>
                </div>
            </section>

            <section class="wtt-card">
                <h3 class="wtt-title">触发统计（Top）</h3>
                <table class="wtt-table">
                    <thead>
                    <tr>
                        <th style="width:90px;">类型</th>
                        <th style="width:90px;">次数</th>
                        <th style="width:160px;">最近时间</th>
                        <th>目标</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php if (empty($items)): ?>
                        <tr><td colspan="4">暂无数据（请先在插件设置中开启“统计”，再去前台触发几个卡片）。</td></tr>
                    <?php else: ?>
                        <?php foreach ($items as $row): ?>
                            <tr>
                                <td><span class="wtt-badge"><?php echo wtt_h((string) ($row['kind'] ?? '')); ?></span></td>
                                <td><?php echo (int) ($row['count'] ?? 0); ?></td>
                                <td><?php echo wtt_h(wtt_time((int) ($row['lastAt'] ?? 0))); ?></td>
                                <td><span class="wtt-code"><?php echo wtt_h((string) ($row['target'] ?? '')); ?></span></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                    </tbody>
                </table>
            </section>

            <section class="wtt-card">
                <h3 class="wtt-title">最近触发（Log）</h3>
                <table class="wtt-table">
                    <thead>
                    <tr>
                        <th style="width:160px;">时间</th>
                        <th style="width:90px;">类型</th>
                        <th style="width:80px;">CID</th>
                        <th>目标</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php if (empty($recentItems)): ?>
                        <tr><td colspan="4">暂无数据</td></tr>
                    <?php else: ?>
                        <?php foreach ($recentItems as $row): ?>
                            <tr>
                                <td><?php echo wtt_h(wtt_time((int) ($row['at'] ?? 0))); ?></td>
                                <td><span class="wtt-badge"><?php echo wtt_h((string) ($row['kind'] ?? '')); ?></span></td>
                                <td><?php echo (int) ($row['cid'] ?? 0) > 0 ? (int) ($row['cid'] ?? 0) : '-'; ?></td>
                                <td><span class="wtt-code"><?php echo wtt_h((string) ($row['target'] ?? '')); ?></span></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                    </tbody>
                </table>
            </section>
        </div>
    </div>
</main>

<?php include 'footer.php'; ?>
