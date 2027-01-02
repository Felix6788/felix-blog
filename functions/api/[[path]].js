// Felix 博客留言/统计后端：Cloudflare Pages Functions + D1。
// 与博客同域名部署（/api/*），无跨域问题；免费额度内运行。
// 路由：
//   GET  /api/health
//   GET  /api/comments?slug=xxx
//   POST /api/comment        { slug, nickname, content, website(蜜罐) }
//   POST /api/view           { path }
//   POST /api/admin/list     需 X-Admin-Token 头（env.ADMIN_TOKEN）
//   POST /api/admin/delete   { id }
//   POST /api/admin/approve  { id }

let schemaReady = null;

function ensureSchema(db) {
  if (!schemaReady) {
    schemaReady = db.batch([
      db.prepare(`CREATE TABLE IF NOT EXISTS comments (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        post_slug TEXT NOT NULL,
        nickname TEXT NOT NULL DEFAULT '匿名',
        content TEXT NOT NULL,
        status TEXT NOT NULL DEFAULT 'approved',
        ip_hash TEXT NOT NULL,
        created_at TEXT NOT NULL
      )`),
      db.prepare(`CREATE INDEX IF NOT EXISTS idx_comments_slug
        ON comments (post_slug, status, created_at)`),
      db.prepare(`CREATE INDEX IF NOT EXISTS idx_comments_ip
        ON comments (ip_hash, created_at)`),
      db.prepare(`CREATE TABLE IF NOT EXISTS page_views (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        path TEXT NOT NULL,
        visitor_hash TEXT NOT NULL,
        created_at TEXT NOT NULL
      )`),
      db.prepare(`CREATE INDEX IF NOT EXISTS idx_views_path
        ON page_views (path, created_at)`),
      db.prepare(`CREATE INDEX IF NOT EXISTS idx_views_visitor
        ON page_views (visitor_hash, path, created_at)`),
    ]);
  }
  return schemaReady;
}

function json(data, status = 200) {
  return new Response(JSON.stringify(data), {
    status,
    headers: { 'Content-Type': 'application/json; charset=utf-8' },
  });
}

// 以 Asia/Shanghai 格式化为 "YYYY-MM-DD HH:mm:ss"，字符串比较即时间比较
function shanghaiTime(date = new Date()) {
  const parts = new Intl.DateTimeFormat('en-CA', {
    timeZone: 'Asia/Shanghai',
    year: 'numeric', month: '2-digit', day: '2-digit',
    hour: '2-digit', minute: '2-digit', second: '2-digit',
    hour12: false,
  }).formatToParts(date);
  const p = Object.fromEntries(parts.map((x) => [x.type, x.value]));
  return `${p.year}-${p.month}-${p.day} ${p.hour}:${p.minute}:${p.second}`;
}

async function visitorHash(request, env) {
  const ip = request.headers.get('CF-Connecting-IP') || '';
  const ua = request.headers.get('User-Agent') || '';
  const salt = env.IP_SALT || 'felix-blog';
  const digest = await crypto.subtle.digest(
    'SHA-256',
    new TextEncoder().encode(`${ip}|${ua}|${salt}`),
  );
  return [...new Uint8Array(digest)]
    .map((b) => b.toString(16).padStart(2, '0'))
    .join('');
}

const SLUG_RE = /^[a-z0-9\-_\/]{1,191}$/i;

export async function onRequest(context) {
  const { request, env, params } = context;
  const route = (params.path || []).join('/');
  const method = request.method;

  if (!env.DB) return json({ error: '数据库未绑定' }, 500);
  await ensureSchema(env.DB);
  const db = env.DB;

  if (route === 'health' && method === 'GET') {
    return json({ ok: true, time: shanghaiTime() });
  }

  // ---- 读留言 ----
  if (route === 'comments' && method === 'GET') {
    const slug = (new URL(request.url).searchParams.get('slug') || '').trim();
    if (!SLUG_RE.test(slug)) return json({ error: 'slug 不合法' }, 400);
    const { results } = await db
      .prepare(`SELECT id, nickname, content, created_at FROM comments
        WHERE post_slug = ? AND status = 'approved'
        ORDER BY created_at ASC LIMIT 200`)
      .bind(slug)
      .all();
    return json({ comments: results });
  }

  const body = method === 'POST'
    ? await request.json().catch(() => ({}))
    : {};

  // ---- 发留言 ----
  if (route === 'comment' && method === 'POST') {
    if (body.website) return json({ ok: true }); // 蜜罐：机器人填了隐藏字段，假装成功
    const slug = String(body.slug || '').trim();
    const nickname = String(body.nickname || '').trim().slice(0, 30) || '匿名';
    const content = String(body.content || '').trim();
    if (!SLUG_RE.test(slug)) return json({ error: 'slug 不合法' }, 400);
    if (content.length < 2 || content.length > 1000) {
      return json({ error: '留言长度要在 2–1000 字之间' }, 400);
    }

    const ipHash = await visitorHash(request, env);
    const now = Date.now();
    // 限流：同一访客 30 秒一条、每小时最多 5 条
    const recent = await db
      .prepare('SELECT COUNT(*) AS n FROM comments WHERE ip_hash = ? AND created_at >= ?')
      .bind(ipHash, shanghaiTime(new Date(now - 30_000)))
      .first();
    if (recent.n > 0) return json({ error: '发太快了，歇半分钟再来' }, 429);
    const hourly = await db
      .prepare('SELECT COUNT(*) AS n FROM comments WHERE ip_hash = ? AND created_at >= ?')
      .bind(ipHash, shanghaiTime(new Date(now - 3_600_000)))
      .first();
    if (hourly.n >= 5) return json({ error: '一小时最多发 5 条' }, 429);

    // 链接太多先扣下待审核，其余直接显示
    const linkCount = (content.match(/https?:\/\//gi) || []).length;
    const status = linkCount > 2 ? 'pending' : 'approved';
    const createdAt = shanghaiTime();
    const inserted = await db
      .prepare(`INSERT INTO comments (post_slug, nickname, content, status, ip_hash, created_at)
        VALUES (?, ?, ?, ?, ?, ?)`)
      .bind(slug, nickname, content, status, ipHash, createdAt)
      .run();
    return json({
      ok: true,
      status,
      comment: {
        id: inserted.meta.last_row_id,
        nickname,
        content,
        created_at: createdAt,
      },
    }, 201);
  }

  // ---- 阅读统计：同一访客同一页面 30 分钟内只计一次 ----
  if (route === 'view' && method === 'POST') {
    const path = String(body.path || '').trim();
    if (!/^\/[^\s]{0,190}$/.test(path)) return json({ error: 'path 不合法' }, 400);
    const hash = await visitorHash(request, env);
    const since = shanghaiTime(new Date(Date.now() - 1_800_000));
    const seen = await db
      .prepare(`SELECT COUNT(*) AS n FROM page_views
        WHERE visitor_hash = ? AND path = ? AND created_at >= ?`)
      .bind(hash, path, since)
      .first();
    if (seen.n === 0) {
      await db
        .prepare('INSERT INTO page_views (path, visitor_hash, created_at) VALUES (?, ?, ?)')
        .bind(path, hash, shanghaiTime())
        .run();
    }
    const page = await db
      .prepare('SELECT COUNT(*) AS n FROM page_views WHERE path = ?')
      .bind(path)
      .first();
    const total = await db
      .prepare('SELECT COUNT(*) AS n FROM page_views')
      .first();
    return json({ ok: true, page_views: page.n, total_views: total.n });
  }

  // ---- 管理：列出/删除/通过留言（需要 X-Admin-Token 头） ----
  if (route.startsWith('admin/') && method === 'POST') {
    const token = request.headers.get('X-Admin-Token') || '';
    if (!env.ADMIN_TOKEN || token !== env.ADMIN_TOKEN) {
      return json({ error: '口令不对' }, 403);
    }
    if (route === 'admin/list') {
      const { results } = await db
        .prepare(`SELECT id, post_slug, nickname, content, status, created_at
          FROM comments ORDER BY created_at DESC LIMIT 100`)
        .all();
      return json({ comments: results });
    }
    const id = Number(body.id);
    if (!Number.isInteger(id) || id <= 0) return json({ error: '缺 id' }, 400);
    if (route === 'admin/delete') {
      await db.prepare('DELETE FROM comments WHERE id = ?').bind(id).run();
      return json({ ok: true });
    }
    if (route === 'admin/approve') {
      await db
        .prepare("UPDATE comments SET status = 'approved' WHERE id = ?")
        .bind(id)
        .run();
      return json({ ok: true });
    }
  }

  return json({ error: '未知操作' }, 404);
}
