# 博客留言/统计后端（Serv00 版）

博客本体在 Cloudflare Pages（静态、快），这个后端跑在 Serv00 上，
只负责两件事：**文章留言** 和 **阅读统计**。数据存在 Serv00 的 MySQL 里。

为什么用 PHP：Serv00 原生支持 PHP+MySQL，没有常驻进程、不用占端口，
有人留言才运行一瞬间，512MB 内存完全够。以后搬甲骨文，这套代码原样能跑。

## Serv00 审核通过后，部署就五步

1. **建数据库**：登录 Serv00 的 DevilWEB 面板 → MySQL → 新建数据库，
   记下数据库名、用户名、密码和主机名（形如 `mysql3.serv00.com`）。
   这就是你之前问的“MySQL 实例”——相当于在数据库大楼里租了一间带锁的储物间。
2. **建网站**：面板 → WWW websites → 用你的 `用户名.serv00.net` 建一个 PHP 网站，
   记下它对应的 `public_html` 目录。
3. **上传文件**：把本目录的 `api.php`、`admin.html` 传到 `public_html`；
   `config.sample.php` 改名 `config.php`，填上第 1 步的数据库信息、
   自己编的管理口令和盐，再一起上传。`config.php` 含密码，绝不进 GitHub。
4. **验活**：浏览器打开 `https://用户名.serv00.net/api.php?action=health`，
   看到 `{"ok":true,...}` 就通了（表会自动建好，不用手动跑 schema.sql）。
5. **接上博客**：把博客 `src/config.ts` 里的 `API_BASE` 改成
   `https://用户名.serv00.net`，推送 GitHub，Cloudflare 自动重新部署，
   文章页底部就会出现留言区，页脚出现阅读数。

## 日常管理

打开 `https://用户名.serv00.net/admin.html`，输入管理口令，
可以看最近 100 条留言、通过待审核的、删掉不想要的。

## 防骚扰设计

- 蜜罐隐藏字段拦机器人；同一访客 30 秒一条、每小时最多 5 条
- 留言里链接超过 2 个先扣下待审核，其余直接显示
- 只存访客指纹哈希，不存原始 IP；留言内容前端用 textContent 渲染，防 XSS
- CORS 白名单只允许博客域名调用接口

## 接口一览

| 操作 | 方法 | 说明 |
|---|---|---|
| `api.php?action=health` | GET | 健康检查 |
| `api.php?action=comments&slug=文章slug` | GET | 读某篇文章的留言 |
| `api.php?action=comment` | POST JSON | 发留言 `{slug, nickname, content}` |
| `api.php?action=view` | POST JSON | 记一次阅读 `{path}`，返回本页/全站阅读数 |
| `api.php?action=admin_list` 等 | POST + 口令头 | 管理留言 |
