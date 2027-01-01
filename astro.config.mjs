import { defineConfig } from 'astro/config';
import sitemap from '@astrojs/sitemap';

// TODO: 部署后把 site 改成你的真实域名，例如 https://blog.example.com
export default defineConfig({
  site: 'https://example.com',
  integrations: [sitemap()],
  markdown: {
    shikiConfig: { theme: 'github-dark-dimmed', wrap: true },
  },
});
