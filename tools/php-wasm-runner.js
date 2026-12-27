#!/usr/bin/env node
/**
 * Sandbox PHP 8.3 CLI & HTTP Server Harness using @php-wasm/node.
 * Used exclusively in this sandbox (where native php CLI is absent and apt is restricted)
 * to run real PHP 8.3 code, cron jobs, test suites, and live Arena preview.
 *
 * Usage:
 *   node tools/php-wasm-runner.js cli <script.php> [args...]
 *   node tools/php-wasm-runner.js serve [port]
 */
'use strict';

const fs = require('fs');
const path = require('path');
const http = require('http');
const { spawnSync } = require('child_process');

const ROOT = path.resolve(__dirname, '..');
const WASMPKG_DIR = '/tmp/phpwasm';

function ensureWasmInstalled() {
  const modPath = path.join(WASMPKG_DIR, 'node_modules/@php-wasm/node');
  if (!fs.existsSync(modPath)) {
    fs.mkdirSync(WASMPKG_DIR, { recursive: true });
    spawnSync('npm', ['init', '-y'], { cwd: WASMPKG_DIR, stdio: 'ignore' });
    const res = spawnSync('npm', ['install', '@php-wasm/node@3.1.72'], { cwd: WASMPKG_DIR, stdio: 'inherit' });
    if (res.status !== 0) {
      throw new Error('Failed to install @php-wasm/node');
    }
  }
}

async function createPhpInstance(processId) {
  ensureWasmInstalled();
  const { loadNodeRuntime, useHostFilesystem } = require(path.join(WASMPKG_DIR, 'node_modules/@php-wasm/node'));
  const { PHP, setPhpIniEntries } = require(path.join(WASMPKG_DIR, 'node_modules/@php-wasm/universal'));
  const base = path.join(WASMPKG_DIR, 'node_modules/@php-wasm/node-8-3/asyncify');
  const rt = await loadNodeRuntime('8.3', {
    emscriptenOptions: {
      processId: processId || (Math.floor(Math.random() * 100000) + 10),
      locateFile: (f) => path.isAbsolute(f) ? f : path.join(base, f),
    },
  });
  const php = new PHP(rt);
  useHostFilesystem(php);
  // Ensure /tmp exists in WASM virtual FS
  try { php.mkdir('/tmp'); } catch (_) {}
  await setPhpIniEntries(php, {
    memory_limit: '256M',
    max_execution_time: '30',
    date_timezone: 'Asia/Jakarta',
    display_errors: '1',
    error_reporting: 'E_ALL',
    'session.save_path': '/tmp',
    'session.use_cookies': '1',
    'session.use_only_cookies': '0',
    'session.use_strict_mode': '0',
    'session.cookie_httponly': '1',
    'session.cookie_samesite': 'Lax',
  });
  return php;
}

async function runCli(args) {
  const scriptArg = args[0];
  if (!scriptArg) {
    console.error('Usage: php-wasm-runner.js cli <script.php> [args...]');
    process.exit(1);
  }
  const scriptPath = path.resolve(process.cwd(), scriptArg);
  const phpArgs = [scriptPath, ...args.slice(1)];
  const php = await createPhpInstance(101);
  try {
    const driver = process.env.DB_DRIVER || 'sqlite';
    const res = await php.run({
      code: `<?php if (!defined('FROM_CLI_MODE')) define('FROM_CLI_MODE', true); putenv('FROM_CLI_MODE=1'); putenv('DB_DRIVER=' . ${JSON.stringify(driver)}); $GLOBALS['argv'] = $_SERVER['argv'] = ${JSON.stringify(phpArgs)}; $GLOBALS['argc'] = $_SERVER['argc'] = count($argv); require ${JSON.stringify(scriptPath)};`,
    });
    if (res.text) {
      process.stdout.write(res.text);
    }
    if (res.errors) {
      process.stderr.write(res.errors);
    }
    const exitCode = typeof res.exitCode === 'number' ? res.exitCode : 0;
    php.exit();
    process.exit(exitCode);
  } catch (err) {
    if (err && err.response) {
      if (err.response.text) process.stdout.write(err.response.text);
      if (err.response.errors) process.stderr.write(err.response.errors);
      const code = typeof err.response.exitCode === 'number' ? err.response.exitCode : 1;
      php.exit();
      process.exit(code);
    }
    console.error(err);
    php.exit();
    process.exit(1);
  }
}

async function runLint(args) {
  const php = await createPhpInstance(102);
  let failed = 0;
  for (const file of args) {
    const full = path.resolve(process.cwd(), file);
    const res = await php.run({
      code: `<?php
$code = file_get_contents(${JSON.stringify(full)});
try {
  token_get_all($code, TOKEN_PARSE);
  echo "OK";
} catch (ParseError $e) {
  echo "ERR: " . $e->getMessage() . " on line " . $e->getLine();
  exit(1);
}
`,
    });
    if (res.exitCode !== 0 || !res.text.startsWith('OK')) {
      console.error('SYNTAX ERROR in', file, '->', res.text, res.errors);
      failed++;
    } else {
      console.log('OK:', file);
    }
  }
  php.exit();
  process.exit(failed > 0 ? 1 : 0);
}

function parseRawCookies(cookieHeader) {
  const cookies = {};
  if (!cookieHeader) return cookies;
  for (const part of String(cookieHeader).split(';')) {
    const idx = part.indexOf('=');
    if (idx > 0) {
      const k = part.slice(0, idx).trim();
      const v = part.slice(idx + 1).trim();
      cookies[k] = decodeURIComponent(v);
    }
  }
  return cookies;
}

function parseSetCookieHeader(setCookieArr) {
  const out = [];
  if (!setCookieArr) return out;
  for (const raw of setCookieArr) {
    const parts = raw.split(';').map((s) => s.trim());
    const [nameVal, ...attrs] = parts;
    const eq = nameVal.indexOf('=');
    if (eq <= 0) continue;
    const name = nameVal.slice(0, eq).trim();
    const value = nameVal.slice(eq + 1).trim();
    const opt = { name, value, path: '/', httpOnly: false, sameSite: 'Lax', maxAge: undefined, expires: undefined };
    for (const a of attrs) {
      const low = a.toLowerCase();
      if (low === 'httponly') opt.httpOnly = true;
      else if (low.startsWith('path=')) opt.path = a.slice(5);
      else if (low.startsWith('samesite=')) opt.sameSite = a.slice(9);
      else if (low.startsWith('max-age=')) opt.maxAge = parseInt(a.slice(8), 10);
      else if (low.startsWith('expires=')) opt.expires = a.slice(8);
    }
    out.push(opt);
  }
  return out;
}

async function runServe(portArg) {
  const port = parseInt(portArg || '8080', 10);
  const publicDir = path.join(ROOT, 'public');
  const php = await createPhpInstance(201);
  const { PHPRequestHandler } = require(path.join(WASMPKG_DIR, 'node_modules/@php-wasm/universal'));

  // Session-aware cookie store backed by the browser's real Cookie header so Arena preview works seamlessly!
  const cookieStore = {
    _jar: {},
    getCookieRequestHeader() {
      return Object.entries(this._jar).map(([k, v]) => `${k}=${v}`).join('; ');
    },
    rememberCookiesFromResponseHeaders(headers) {
      const setCookies = headers['set-cookie'];
      if (!Array.isArray(setCookies)) return;
      for (const c of parseSetCookieHeader(setCookies)) {
        if (c.maxAge === 0 || (c.expires && c.value === 'deleted')) {
          delete this._jar[c.name];
        } else {
          this._jar[c.name] = c.value;
        }
      }
    },
  };

  const handler = new PHPRequestHandler({
    documentRoot: publicDir,
    php,
    absoluteUrl: `http://127.0.0.1:${port}`,
    cookieStore,
    rewriteRules: [
      { match: /^\/share\/([A-Za-z0-9_-]+)\/?$/, replacement: '/index.php?route=share&token=$1' },
      { match: /^\/login\/?$/, replacement: '/index.php?route=login' },
      { match: /^\/register\/?$/, replacement: '/index.php?route=register' },
      { match: /^\/logout\/?$/, replacement: '/index.php?route=logout' },
      { match: /^\/forgot-password\/?$/, replacement: '/index.php?route=forgot-password' },
      { match: /^\/reset-password\/?$/, replacement: '/index.php?route=reset-password' },
      { match: /^\/app(?:\/([a-z0-9\-]+))?\/?$/, replacement: '/index.php?route=app&section=$1' },
      { match: /^\/demo\/?$/, replacement: '/index.php?route=demo' },
    ],
    getFileNotFoundAction: () => ({ type: 'internal-redirect', uri: '/index.php' }),
  });

  // Serialize requests cleanly on single WASM PHP instance with strict per-request session isolation!
  let queue = Promise.resolve();
  let reqCounter = 0;
  let lastSessionId = null;

  const server = http.createServer((req, res) => {
    const chunks = [];
    req.on('data', (c) => chunks.push(c));
    req.on('end', () => {
      const bodyBuf = Buffer.concat(chunks);
      const reqId = ++reqCounter;
      queue = queue.then(async () => {
        try {
          const urlObj = new URL(req.url, `http://${req.headers.host || '127.0.0.1:' + port}`);
          const reqCookies = parseRawCookies(req.headers.cookie || '');
          // Populate per-request cookie store so each browser request uses ITS OWN real Cookie header!
          cookieStore._jar = { ...reqCookies };

          // If PHP already had an in-memory session from a different client, flush & clear it!
          const incomingSid = reqCookies['FROMSESSID'] || reqCookies['PHPSESSID'] || null;
          if (lastSessionId !== null && incomingSid !== lastSessionId) {
            await php.run({
              code: '<?php if (session_status() === PHP_SESSION_ACTIVE) { session_abort(); $_SESSION = []; } session_id("");'
            });
          }

          const headers = { ...req.headers };
          headers.host = req.headers.host || `127.0.0.1:${port}`;
          if (!headers['x-forwarded-proto'] && (headers.host.includes('.e2b.app') || req.socket.encrypted)) {
            headers['x-forwarded-proto'] = 'https';
          }
          if (!headers['x-forwarded-for']) {
            headers['x-forwarded-for'] = (req.socket.remoteAddress || '127.0.0.1').replace(/^::ffff:/, '');
          }

          // Handle static assets directly & super fast from publicDir
          const decodedPath = decodeURIComponent(urlObj.pathname);
          const staticCandidate = path.join(publicDir, decodedPath);
          if (decodedPath !== '/' && !decodedPath.includes('..') && !decodedPath.endsWith('.php') &&
              staticCandidate.startsWith(publicDir) && fs.existsSync(staticCandidate) && fs.statSync(staticCandidate).isFile()) {
            const ext = path.extname(staticCandidate).toLowerCase();
            const mimeMap = {
              '.css': 'text/css; charset=utf-8',
              '.js': 'application/javascript; charset=utf-8',
              '.svg': 'image/svg+xml',
              '.png': 'image/png',
              '.jpg': 'image/jpeg',
              '.ico': 'image/x-icon',
              '.json': 'application/json; charset=utf-8',
              '.txt': 'text/plain; charset=utf-8',
            };
            const content = fs.readFileSync(staticCandidate);
            res.writeHead(200, {
              'Content-Type': mimeMap[ext] || 'application/octet-stream',
              'Content-Length': content.length,
              'Cache-Control': 'public, max-age=300',
            });
            res.end(req.method === 'HEAD' ? undefined : content);
            return;
          }

          // Determine if we should run a fresh PHP instance for session/file freshness when needed
          // Note: PHPRequestHandler with SinglePHPInstanceManager resets superglobals per request,
          // AND we clear stale PHP session state between distinct sessions when cookie changes!
          const result = await handler.request({
            url: urlObj.pathname + urlObj.search,
            method: req.method,
            headers,
            body: bodyBuf.length > 0 ? new Uint8Array(bodyBuf) : undefined,
          });

          const statusCode = result.httpStatusCode || 200;
          const respHeaders = {};
          const rawSetCookies = [];
          for (const [k, vals] of Object.entries(result.headers || {})) {
            const low = k.toLowerCase();
            if (low === 'set-cookie') {
              for (const sc of vals) {
                // Ensure SameSite=None or Lax & Path=/ works properly in proxied HTTPS preview
                rawSetCookies.push(sc);
              }
            } else if (low === 'access-control-allow-origin' || low === 'vary') {
              respHeaders[k] = vals.join(', ');
            } else {
              respHeaders[k] = vals.join(', ');
            }
          }
          if (rawSetCookies.length > 0) {
            respHeaders['Set-Cookie'] = rawSetCookies;
            for (const sc of parseSetCookieHeader(rawSetCookies)) {
              if (sc.name === 'FROMSESSID' || sc.name === 'PHPSESSID') {
                lastSessionId = sc.value;
              }
            }
          } else if (incomingSid) {
            lastSessionId = incomingSid;
          }
          const bytes = Buffer.from(result.bytes || []);
          if (!respHeaders['Content-Length'] && !respHeaders['content-length']) {
            respHeaders['Content-Length'] = bytes.length;
          }
          if (result.errors) {
            process.stderr.write(`[req #${reqId} ${req.method} ${req.url}] ${result.errors}\n`);
          }
          res.writeHead(statusCode, respHeaders);
          res.end(req.method === 'HEAD' ? undefined : bytes);
        } catch (err) {
          process.stderr.write(`[server error] ${err.stack || err}\n`);
          if (!res.headersSent) {
            res.writeHead(500, { 'Content-Type': 'application/json; charset=utf-8' });
            res.end(JSON.stringify({ ok: false, error: { code: 'SERVER_ERROR', message: String(err && err.message || err) } }));
          }
        }
      });
    });
  });

  server.listen(port, '0.0.0.0', () => {
    console.log(`From (PHP 8.3.37 WASM Live Server) listening on http://0.0.0.0:${port} (publicDir=${publicDir})`);
  });
}

(async () => {
  const mode = process.argv[2] || 'serve';
  if (mode === 'cli') {
    await runCli(process.argv.slice(3));
  } else if (mode === 'lint') {
    await runLint(process.argv.slice(3));
  } else if (mode === 'serve') {
    await runServe(process.argv[3] || process.env.PORT || '8080');
  } else {
    console.error('Unknown mode:', mode);
    process.exit(1);
  }
})();
