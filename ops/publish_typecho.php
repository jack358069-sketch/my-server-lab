<?php
/**
 * 一次性工具：向 Typecho 写入「项目」独立页面与一篇复盘文章。
 * 在 Typecho 容器内运行（php /app/__publish.php inspect|publish），不依赖面板登录。
 *
 * 读取 /app/config.inc.php 里的数据库配置，使用 PDO 直连；
 * 写入前把 contents/metas/relationships/fields 快照存到 /tmp（容器内）。
 * 可重复执行：按 slug 判断，已存在则更新正文与修改时间。
 */

declare(strict_types=1);

const APP_DIR = '/app';

function db(): PDO
{
    $src = file_get_contents(APP_DIR . '/config.inc.php');
    preg_match_all("/'(host|port|user|password|database)'\s*=>\s*'([^']*)'/", $src, $m);
    $cfg = array_combine($m[1], $m[2]);
    $cfg['port'] = $cfg['port'] ?? '3306';
    preg_match("/Db\('Pdo_Mysql',\s*'([^']+)'\)/", $src, $pm);
    $prefix = $pm[1] ?? 'typecho_';
    $pdo = new PDO(
        "mysql:host={$cfg['host']};port={$cfg['port']};dbname={$cfg['database']};charset=utf8mb4",
        $cfg['user'],
        $cfg['password'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
    );
    $GLOBALS['PREFIX'] = $prefix;
    return $pdo;
}

function t(string $name): string
{
    return $GLOBALS['PREFIX'] . $name;
}

function metaId(PDO $pdo, string $type, string $name, ?string $slug = null): int
{
    $st = $pdo->prepare('SELECT mid FROM ' . t('metas') . ' WHERE type = ? AND name = ? LIMIT 1');
    $st->execute([$type, $name]);
    $mid = $st->fetchColumn();
    if ($mid !== false) {
        return (int)$mid;
    }
    if ($slug === null) {
        throw new RuntimeException("分类不存在：{$name}");
    }
    $pdo->prepare('INSERT INTO ' . t('metas') . ' (name, slug, type, description, count, `order`, parent) VALUES (?, ?, ?, NULL, 0, 0, 0)')
        ->execute([$name, $slug, $type, ]);
    return (int)$pdo->lastInsertId();
}

function existingCid(PDO $pdo, string $slug, string $type): ?int
{
    $st = $pdo->prepare('SELECT cid FROM ' . t('contents') . ' WHERE slug = ? AND type = ? LIMIT 1');
    $st->execute([$slug, $type]);
    $cid = $st->fetchColumn();
    return $cid === false ? null : (int)$cid;
}

function saveContent(PDO $pdo, string $slug, string $type, string $title, string $text, int $authorId, array $extra): int
{
    $now = time();
    $cid = existingCid($pdo, $slug, $type);
    $cols = 'title, slug, created, modified, text, `order`, authorId, template, type, status, password, commentsNum, allowComment, allowPing, allowFeed, parent';
    if ($cid) {
        $st = $pdo->prepare('UPDATE ' . t('contents') . ' SET title = ?, modified = ?, text = ? WHERE cid = ?');
        $st->execute([$title, $now, $text, $cid]);
        return $cid;
    }
    $st = $pdo->prepare(
        'INSERT INTO ' . t('contents') . " ({$cols}) VALUES (?, ?, ?, ?, ?, 0, ?, NULL, ?, 'publish', NULL, 0, ?, ?, 1, 0)"
    );
    $st->execute([$title, $slug, $now, $now, $text, $authorId, $type, $extra['allowComment'], $extra['allowPing']]);
    return (int)$pdo->lastInsertId();
}

function ensureField(PDO $pdo, int $cid, string $name, string $value): void
{
    $st = $pdo->prepare('SELECT COUNT(*) FROM ' . t('fields') . ' WHERE cid = ? AND name = ?');
    $st->execute([$cid, $name]);
    if ((int)$st->fetchColumn() > 0) {
        $pdo->prepare('UPDATE ' . t('fields') . " SET str_value = ? WHERE cid = ? AND name = ?")->execute([$value, $cid, $name]);
        return;
    }
    $pdo->prepare('INSERT INTO ' . t('fields') . ' (cid, name, type, str_value, int_value, float_value) VALUES (?, ?, ?, ?, 0, 0)')
        ->execute([$cid, $name, 'str', $value]);
}

function attach(PDO $pdo, int $cid, int $mid): void
{
    $st = $pdo->prepare('SELECT COUNT(*) FROM ' . t('relationships') . ' WHERE cid = ? AND mid = ?');
    $st->execute([$cid, $mid]);
    if ((int)$st->fetchColumn() === 0) {
        $pdo->prepare('INSERT INTO ' . t('relationships') . ' (cid, mid) VALUES (?, ?)')->execute([$cid, $mid]);
        $pdo->prepare('UPDATE ' . t('metas') . ' SET count = count + 1 WHERE mid = ?')->execute([$mid]);
    }
}

function inspect(PDO $pdo): void
{
    echo "== metas ==\n";
    foreach ($pdo->query('SELECT mid, type, name, slug, count FROM ' . t('metas') . ' ORDER BY type, mid') as $row) {
        printf("%d\t%s\t%s\t%s\t%d\n", $row['mid'], $row['type'], $row['name'], $row['slug'], $row['count']);
    }
    echo "== pages ==\n";
    foreach ($pdo->query('SELECT cid, title, slug, type FROM ' . t('contents') . " WHERE type IN ('page','post') ORDER BY cid") as $row) {
        printf("%d\t%s\t%s\t%s\n", $row['cid'], $row['type'], $row['slug'], $row['title']);
        $st = $pdo->prepare('SELECT name, str_value, int_value FROM ' . t('fields') . ' WHERE cid = ?');
        $st->execute([$row['cid']]);
        foreach ($st as $f) {
            printf("    field %s = %s/%s\n", $f['name'], $f['str_value'], $f['int_value']);
        }
    }
    echo "== users / siteUrl ==\n";
    foreach ($pdo->query('SELECT uid, name, screenName FROM ' . t('users')) as $u) {
        printf("user %d %s %s\n", $u['uid'], $u['name'], $u['screenName']);
    }
    $st = $pdo->query('SELECT value FROM ' . t('options') . " WHERE name = 'siteUrl' AND user = 0");
    echo 'siteUrl=' . $st->fetchColumn() . "\n";
}

function markdownText(string $text): string
{
    // Typecho 1.2 用 <!--markdown--> 前缀判定正文是否走 Markdown 解析
    return str_starts_with($text, '<!--markdown-->') ? $text : "<!--markdown-->\n" . ltrim($text);
}

function publish(PDO $pdo): void
{
    if (!is_file(APP_DIR . '/__page.md') || !is_file(APP_DIR . '/__post.md')) {
        throw new RuntimeException('缺少 __page.md / __post.md');
    }
    $pageText = markdownText(file_get_contents(APP_DIR . '/__page.md'));
    $postText = markdownText(file_get_contents(APP_DIR . '/__post.md'));

    // 备份即将改动的表
    $snapshot = [];
    foreach (['contents', 'metas', 'relationships', 'fields'] as $name) {
        $snapshot[$name] = $pdo->query('SELECT * FROM ' . t($name))->fetchAll();
    }
    file_put_contents('/tmp/typecho-before-publish.json', json_encode($snapshot, JSON_UNESCAPED_UNICODE));
    echo "snapshot: /tmp/typecho-before-publish.json\n";

    $authorId = (int)$pdo->query('SELECT uid FROM ' . t('users') . ' ORDER BY uid LIMIT 1')->fetchColumn();

    $pageCid = saveContent($pdo, 'projects', 'page', '项目', $pageText, $authorId, ['allowComment' => 0, 'allowPing' => 0]);
    ensureField($pdo, $pageCid, 'headerDisplay', '1');
    echo "page cid={$pageCid}\n";

    $postCid = saveContent($pdo, 'backup-without-oss', 'post', '不给小服务器买 OSS：我的三层备份方案', $postText, $authorId, ['allowComment' => 1, 'allowPing' => 0]);
    ensureField($pdo, $postCid, 'imgurl', '/preset/bg/b5.svg');
    ensureField($pdo, $postCid, 'enableComment', '1');
    ensureField($pdo, $postCid, 'headerDisplay', '0');
    echo "post cid={$postCid}\n";

    $cat = metaId($pdo, 'category', '运维记录');
    attach($pdo, $postCid, $cat);
    $tagOps = metaId($pdo, 'tag', '运维', 'ops');
    attach($pdo, $postCid, $tagOps);
    $tagBak = metaId($pdo, 'tag', '备份', 'backup');
    attach($pdo, $postCid, $tagBak);

    $siteUrl = rtrim((string)$pdo->query('SELECT value FROM ' . t('options') . " WHERE name = 'siteUrl' AND user = 0")->fetchColumn(), '/');
    echo "page: {$siteUrl}/index.php/projects.html\n";
    echo "post: {$siteUrl}/index.php/archives/{$postCid}/\n";
}

$mode = $argv[1] ?? 'inspect';
$pdo = db();
if ($mode === 'publish') {
    publish($pdo);
    @unlink(APP_DIR . '/__page.md');
    @unlink(APP_DIR . '/__post.md');
    @unlink(__FILE__);
    echo "cleanup: uploaded files removed\n";
} else {
    inspect($pdo);
}
