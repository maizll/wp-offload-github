// Cloudflare Worker: 自定义域名反代 GitHub 仓库图床
// 部署：Cloudflare 控制台 → Workers & Pages → Create Worker → 粘贴 → Deploy
// 触发器 → 添加自定义域（如 img.example.com，域名 DNS 托管在 Cloudflare，免费无需信用卡）
// 把 USER / REPO / BRANCH 换成你的实际 GitHub 用户名 / 仓库名 / 分支（仓库必须公开）
//
// 逻辑：请求路径原样映射到仓库路径
//   访客请求 https://img.example.com/images/2026/12/abc.png
//   → 反代 https://raw.githubusercontent.com/USER/REPO/BRANCH/images/2026/12/abc.png
//   → raw 失败自动回退 https://cdn.jsdelivr.net/gh/USER/REPO@BRANCH/images/2026/12/abc.png
//   → 成功结果写入 Cloudflare 边缘缓存 7 天

export default {
  async fetch(request, env, ctx) {
    if (request.method !== 'GET' && request.method !== 'HEAD') {
      return new Response('Method Not Allowed', { status: 405 });
    }

    const url = new URL(request.url);
    const cache = caches.default;
    const cacheKey = new Request(url.toString(), { method: 'GET' });
    let res = await cache.match(cacheKey);
    if (res) {
      const h = new Headers(res.headers);
      h.set('X-Cache', 'HIT');
      return new Response(res.body, { status: res.status, headers: h });
    }

    const path = decodeURIComponent(url.pathname);
    const raw = `https://raw.githubusercontent.com/USER/REPO/BRANCH${path}`;
    const jsd = `https://cdn.jsdelivr.net/gh/USER/REPO@BRANCH${path}`;
    const fetchOpts = { headers: { 'User-Agent': 'cf-worker-ghimg-proxy' }, cf: { cacheTtl: 0 } };

    res = await fetch(raw, fetchOpts);
    if (!res.ok) res = await fetch(jsd, fetchOpts);

    if (res.ok) {
      const headers = new Headers();
      headers.set('Content-Type', res.headers.get('Content-Type') || 'application/octet-stream');
      headers.set('Cache-Control', 'public, max-age=604800, s-maxage=604800, immutable');
      headers.set('Access-Control-Allow-Origin', '*');
      headers.set('X-Content-Type-Options', 'nosniff');
      headers.set('X-Ghimg-Source', res.url && res.url.includes('jsdelivr') ? 'jsdelivr' : 'raw');
      res = new Response(res.body, { status: 200, headers });
      ctx.waitUntil(cache.put(cacheKey, res.clone()));
      return res;
    }

    return new Response('Image Not Found', { status: 404, headers: { 'Content-Type': 'text/plain' } });
  }
};
