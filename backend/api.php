<?php
// Felix 博客留言/统计后端：单文件 PHP + MySQL，专为 Serv00 这类共享主机设计。
// 没有常驻进程，有人访问才运行，512MB 内存绰绰有余。
declare(strict_types=1);
date_default_timezone_set('Asia/Shanghai');

$config = require __DIR__ . '/config.php';

// ---- CORS：只允许博客自己的域名跨域调用 ----
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if (in_array($origin, $config['allowed_origins'], true)) {
    header('Access-Control-Allow-Origin: ' . $origin);
    header('Vary: Origin');
    header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type, X-Admin-Token');
}
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(204);
    exit;
}
header('Content-Type: application/json; charset=utf-8');

function out(array $data, int $code = 200): void {
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

function body(): array {
    $raw = file_get_contents('php://input');
    $json = json_decode($raw ?: '', true);
    return is_array($json) ? $json : $_POST;
}

// ---- 数据库连接（首次运行自动建表） ----
try {
    if (!empty($config['db_dsn'])) {           // 本地测试可用 sqlite
        $pdo = new PDO($config['db_dsn']);
        $sqlite = str_starts_with($config['db_dsn'], 'sqlite:');
    } else {
        $dsn = "mysql:host={$config['db_host']};dbname={$config['db_name']};charset=utf8mb4";
        $pdo = new PDO($dsn, $config['db_user'], $config['db_pass']);
        $sqlite = false;
        $pdo->exec("SET time_zone = '+08:00'");
    }
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    if ($sqlite) {
        $pdo->exec("CREATE TABLE IF NOT EXISTS comments (
            id INTEGER PRIMARY KEY AUTOINCREMENT, post_slug TEXT NOT NULL,
            nickname TEXT NOT NULL DEFAULT '匿名', content TEXT NOT NULL,
            status TEXT NOT NULL DEFAULT 'approved', ip_hash TEXT NOT NULL,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)");
        $pdo->exec("CREATE TABLE IF NOT EXISTS page_views (
            id INTEGER PRIMARY KEY AUTOINCREMENT, path TEXT NOT NULL,
            visitor_hash TEXT NOT NULL,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)");
    } else {
        $pdo->exec("CREATE TABLE IF NOT EXISTS comments (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            post_slug VARCHAR(191) NOT NULL,
            nickname VARCHAR(30) NOT NULL DEFAULT '匿名',
            content VARCHAR(1000) NOT NULL,
            status ENUM('approved','pending') NOT NULL DEFAULT 'approved',
            ip_hash CHAR(64) NOT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_slug_status (post_slug, status, created_at),
            INDEX idx_ip_time (ip_hash, created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $pdo->exec("CREATE TABLE IF NOT EXISTS page_views (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            path VARCHAR(191) NOT NULL,
            visitor_hash CHAR(64) NOT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_path_time (path, created_at),
            INDEX idx_visitor (visitor_hash, path, created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }
} catch (Throwable $e) {
    out(['error' => '数据库连接失败'], 500);
}

// 访客指纹：只存哈希，不存原始 IP
$ipHash = hash('sha256', ($_SERVER['REMOTE_ADDR'] ?? '') . '|' .
    ($_SERVER['HTTP_USER_AGENT'] ?? '') . '|' . $config['salt']);

$action = $_GET['action'] ?? '';
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

if ($action === 'health') {
    out(['ok' => true, 'time' => date('Y-m-d H:i:s')]);
}

// ---- 读留言 ----
if ($action === 'comments' && $method === 'GET') {
    $slug = trim($_GET['slug'] ?? '');
    if (!preg_match('/^[a-z0-9\-_\/]{1,191}$/i', $slug)) out(['error' => 'slug 不合法'], 400);
    $st = $pdo->prepare("SELECT id, nickname, content, created_at FROM comments
        WHERE post_slug = ? AND status = 'approved' ORDER BY created_at ASC LIMIT 200");
    $st->execute([$slug]);
    out(['comments' => $st->fetchAll(PDO::FETCH_ASSOC)]);
}

// ---- 发留言 ----
if ($action === 'comment' && $method === 'POST') {
    $b = body();
    if (!empty($b['website'])) out(['ok' => true]);          // 蜜罐：机器人填了隐藏字段，假装成功
    $slug = trim((string)($b['slug'] ?? ''));
    $nickname = mb_substr(trim((string)($b['nickname'] ?? '')), 0, 30) ?: '匿名';
    $content = trim((string)($b['content'] ?? ''));
    if (!preg_match('/^[a-z0-9\-_\/]{1,191}$/i', $slug)) out(['error' => 'slug 不合法'], 400);
    if (mb_strlen($content) < 2 || mb_strlen($content) > 1000)
        out(['error' => '留言长度要在 2–1000 字之间'], 400);

    // 限流：同一访客 30 秒一条、每小时最多 5 条
    $st = $pdo->prepare("SELECT COUNT(*) FROM comments WHERE ip_hash = ? AND created_at >= ?");
    $st->execute([$ipHash, date('Y-m-d H:i:s', time() - 30)]);
    if ((int)$st->fetchColumn() > 0) out(['error' => '发太快了，歇半分钟再来'], 429);
    $st->execute([$ipHash, date('Y-m-d H:i:s', time() - 3600)]);
    if ((int)$st->fetchColumn() >= 5) out(['error' => '一小时最多发 5 条'], 429);

    // 链接太多先扣下待审核，其余直接显示
    $status = preg_match_all('/https?:\/\//i', $content) > 2 ? 'pending' : 'approved';
    $st = $pdo->prepare("INSERT INTO comments (post_slug, nickname, content, status, ip_hash)
        VALUES (?, ?, ?, ?, ?)");
    $st->execute([$slug, $nickname, $content, $status, $ipHash]);
    out(['ok' => true, 'status' => $status, 'comment' => [
        'id' => (int)$pdo->lastInsertId(), 'nickname' => $nickname,
        'content' => $content, 'created_at' => date('Y-m-d H:i:s'),
    ]], 201);
}

// ---- 阅读统计：同一访客同一页面 30 分钟内只计一次 ----
if ($action === 'view' && $method === 'POST') {
    $path = trim((string)(body()['path'] ?? ''));
    if (!preg_match('/^\/[^\s]{0,190}$/', $path)) out(['error' => 'path 不合法'], 400);
    $st = $pdo->prepare("SELECT COUNT(*) FROM page_views
        WHERE visitor_hash = ? AND path = ? AND created_at >= ?");
    $st->execute([$ipHash, $path, date('Y-m-d H:i:s', time() - 1800)]);
    if ((int)$st->fetchColumn() === 0) {
        $pdo->prepare("INSERT INTO page_views (path, visitor_hash) VALUES (?, ?)")
            ->execute([$path, $ipHash]);
    }
    $st = $pdo->prepare("SELECT COUNT(*) FROM page_views WHERE path = ?");
    $st->execute([$path]);
    $page = (int)$st->fetchColumn();
    $total = (int)$pdo->query("SELECT COUNT(*) FROM page_views")->fetchColumn();
    out(['ok' => true, 'page_views' => $page, 'total_views' => $total]);
}

// ---- 管理：列出/删除/通过留言（需要 X-Admin-Token 头） ----
if (str_starts_with($action, 'admin_')) {
    $token = $_SERVER['HTTP_X_ADMIN_TOKEN'] ?? '';
    if (!hash_equals($config['admin_token'], $token)) out(['error' => '口令不对'], 403);
    $b = body();
    if ($action === 'admin_list') {
        $rows = $pdo->query("SELECT id, post_slug, nickname, content, status, created_at
            FROM comments ORDER BY created_at DESC LIMIT 100")->fetchAll(PDO::FETCH_ASSOC);
        out(['comments' => $rows]);
    }
    $id = (int)($b['id'] ?? 0);
    if ($id <= 0) out(['error' => '缺 id'], 400);
    if ($action === 'admin_delete') {
        $pdo->prepare("DELETE FROM comments WHERE id = ?")->execute([$id]);
        out(['ok' => true]);
    }
    if ($action === 'admin_approve') {
        $pdo->prepare("UPDATE comments SET status = 'approved' WHERE id = ?")->execute([$id]);
        out(['ok' => true]);
    }
}

out(['error' => '未知操作'], 404);
