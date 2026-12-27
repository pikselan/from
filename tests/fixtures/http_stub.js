#!/usr/bin/env node
/**
 * From — Test HTTP stub
 * A tiny deterministic HTTP server used by tests/run_tests.php for the
 * Uptime / SEO / Security probe paths (healthy, slow, error, big payload).
 *
 * Usage: node tests/fixtures/http_stub.js [port]
 */
const http = require('http');

const port = parseInt(process.argv[2] || '18099', 10);
const mode = (process.argv[3] || 'rich').toLowerCase();

const server = http.createServer((req, res) => {
  const pathname = (req.url || '/').split('?')[0];

  if (pathname === '/slow') {
    setTimeout(() => {
      res.writeHead(200, { 'Content-Type': 'text/plain; charset=utf-8' });
      res.end('slow-but-alive');
    }, 2200);
    return;
  }

  if (pathname === '/error') {
    res.writeHead(503, { 'Content-Type': 'text/plain; charset=utf-8' });
    res.end('service unavailable');
    return;
  }

  if (pathname === '/seo' || (pathname === '/' && mode === 'rich')) {
    const html = `<!DOCTYPE html>
<html lang="id">
<head>
  <meta charset="utf-8">
  <title>Warung Kopi Lampung — Kopi Robusta Asli</title>
  <meta name="description" content="Warung Kopi Lampung menyajikan kopi robusta asli pesisir Lampung, diseduh manual setiap pagi.">
  <link rel="canonical" href="http://127.0.0.1:${port}/seo">
  <meta property="og:title" content="Warung Kopi Lampung">
  <meta property="og:description" content="Kopi robusta asli Lampung">
  <script type="application/ld+json">{"@context":"https://schema.org","@type":"CafeOrCoffeeShop","name":"Warung Kopi Lampung","address":"Bandar Lampung"}</script>
</head>
<body>
  <h1>Warung Kopi Lampung</h1>
  <p>Kopi robusta pilihan dari dataran tinggi Tanggamus.</p>
  <img src="/kopi.jpg" alt="Secangkir kopi robusta">
</body>
</html>`;
    res.writeHead(200, {
      'Content-Type': 'text/html; charset=utf-8',
      'Strict-Transport-Security': 'max-age=31536000; includeSubDomains',
      'Content-Security-Policy': "default-src 'self'; img-src 'self' data:",
      'X-Content-Type-Options': 'nosniff',
      'X-Frame-Options': 'SAMEORIGIN',
      'Referrer-Policy': 'strict-origin-when-cross-origin',
      'Permissions-Policy': 'geolocation=()',
    });
    res.end(html);
    return;
  }

  if (pathname === '/bare' || (pathname === '/' && mode === 'bare')) {
    // Deliberately missing every hardening header & SEO signal.
    res.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' });
    res.end('<html><head><title>x</title></head><body><div>no h1 here</div></body></html>');
    return;
  }

  if (pathname === '/robots.txt') {
    res.writeHead(200, { 'Content-Type': 'text/plain; charset=utf-8' });
    res.end('User-agent: *\nAllow: /\nSitemap: http://127.0.0.1:' + port + '/sitemap.xml\n');
    return;
  }

  if (pathname === '/sitemap.xml') {
    res.writeHead(200, { 'Content-Type': 'application/xml; charset=utf-8' });
    res.end('<?xml version="1.0" encoding="UTF-8"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"><url><loc>http://127.0.0.1:' + port + '/seo</loc></url></urlset>');
    return;
  }

  res.writeHead(200, { 'Content-Type': 'text/plain; charset=utf-8' });
  res.end('ok');
});

server.listen(port, '127.0.0.1', () => {
  process.stdout.write(`stub listening on http://127.0.0.1:${port}\n`);
});
