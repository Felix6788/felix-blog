# Felix 的小站

用 [Astro](https://astro.build) 搭建的个人博客，零成本部署。

## 本地运行

```bash
npm install
npm run dev     # 本地预览 http://localhost:4321
npm run build   # 构建到 dist/
```

## 写新文章

在 `src/content/posts/` 新建 `.md` 文件：

```markdown
---
title: 文章标题
description: 一句话简介
pubDate: 2027-01-02
tags: [随笔]
---

正文用 Markdown 写。
```

## 免费部署（二选一）

### 方案一：Cloudflare Pages（推荐，速度快、免费额度大）

1. 把这个仓库推到 GitHub
2. 登录 [Cloudflare](https://dash.cloudflare.com) → Workers 和 Pages → 创建 → Pages → 连接 Git 仓库
3. 构建命令填 `npm run build`，输出目录填 `dist`
4. 部署完成会得到一个 `*.pages.dev` 域名，之后每次 push 自动发布
5. 想绑自己的域名：在 Pages 项目设置里添加自定义域名即可（域名需另行购买，约几十元/年；不买也能用免费子域名）

### 方案二：GitHub Pages

1. 仓库推到 GitHub，Settings → Pages → Source 选 GitHub Actions
2. 使用 Astro 官方的 GitHub Pages 工作流模板
3. 得到 `用户名.github.io/仓库名` 域名

## 部署后记得改

`astro.config.mjs` 里的 `site` 改成你的真实域名（影响 RSS 和 sitemap 里的链接）。
