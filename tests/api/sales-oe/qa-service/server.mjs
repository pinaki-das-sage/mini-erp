import http from 'node:http';
import fs from 'node:fs';
import path from 'node:path';
import crypto from 'node:crypto';
import { spawn } from 'node:child_process';
import { fileURLToPath } from 'node:url';

export const root = path.dirname(fileURLToPath(import.meta.url));
export const catalog = JSON.parse(fs.readFileSync(path.join(root, 'catalog.json'), 'utf8'));
const trimUrl = value => value.replace(/\/+$/, '');

export class RequestError extends Error {
  constructor(status, code, message) { super(message); this.status = status; this.code = code; }
}

export function validateConfig(config, token) {
  if (config.enabled !== true) throw new Error('Set enabled=true in a private QA configuration.');
  if (config.host !== '127.0.0.1' && config.host !== '::1') throw new Error('This service binds only to loopback. Use an authenticated tunnel for remote access.');
  if (!Number.isInteger(config.port) || config.port < 1024 || config.port > 65535) throw new Error('Invalid port.');
  if (!/^[A-Z][A-Z0-9_]*_TEST$/.test(config.expectedSchema || '')) throw new Error('expectedSchema must name a dedicated schema ending in _TEST.');
  if (!Number.isSafeInteger(config.companyId) || config.companyId < 1) throw new Error('Invalid companyId.');
  if (!config.actorId || config.actorId.startsWith('SET_')) throw new Error('Configure a dedicated test administrator actorId.');
  if (!/^\d{1,10}$/.test(String(config.productId))) throw new Error('Invalid productId.');
  if (typeof token !== 'string' || Buffer.byteLength(token) < 32 || token.startsWith('SET_')) throw new Error('Set QA_FIXTURE_TOKEN to a secret of at least 32 bytes.');
  const target = new URL(config.targetBaseUrl);
  if (!['http:', 'https:'].includes(target.protocol) || target.username || target.password || target.search || target.hash) throw new Error('Invalid fixed targetBaseUrl.');
  config.erpRoot = path.resolve(config.erpRoot);
  config.stateDirectory = path.resolve(root, config.stateDirectory || 'state');
  config.timeoutMs = config.timeoutMs ?? 90000;
  if (!Number.isInteger(config.timeoutMs) || config.timeoutMs < 1000 || config.timeoutMs > 300000) throw new Error('timeoutMs must be 1000..300000.');
  return config;
}

export function validateRequest(body, config) {
  if (!body || typeof body !== 'object' || Array.isArray(body)) throw new RequestError(400, 'INVALID_REQUEST', 'Expected a JSON object.');
  const allowed = new Set(['protocol', 'case_id', 'variant', 'run_marker', 'target_base_url', 'business_date']);
  if (Object.keys(body).some(k => !allowed.has(k))) throw new RequestError(400, 'INVALID_REQUEST', 'Unknown request field.');
  if (body.protocol !== 'sales-oe-qa-v1') throw new RequestError(400, 'INVALID_PROTOCOL', 'Expected sales-oe-qa-v1.');
  const entry = catalog.find(c => c.case_id === body.case_id);
  if (!entry || !entry.variants.includes(body.variant)) throw new RequestError(400, 'UNKNOWN_SCENARIO', 'Unknown case or variant.');
  if (!/^[A-Za-z0-9_-]{1,100}$/.test(body.run_marker || '')) throw new RequestError(400, 'INVALID_MARKER', 'Invalid run_marker.');
  if (typeof body.target_base_url !== 'string' || trimUrl(body.target_base_url) !== trimUrl(config.targetBaseUrl)) throw new RequestError(403, 'TARGET_MISMATCH', 'The supplied target does not match this service’s fixed test target.');
  const date = new Date(body.business_date + 'T00:00:00Z');
  if (!/^\d{4}-\d{2}-\d{2}$/.test(body.business_date || '') || !Number.isFinite(date.getTime()) || date.toISOString().slice(0, 10) !== body.business_date) throw new RequestError(400, 'INVALID_DATE', 'Invalid business_date.');
  return entry;
}

export function authorize(header, token) {
  if (typeof header !== 'string' || !header.startsWith('Bearer ')) return false;
  const received = Buffer.from(header.slice(7)); const expected = Buffer.from(token);
  return received.length === expected.length && crypto.timingSafeEqual(received, expected);
}

export function phpWorker(config, request, configFile, mode = 'run') {
  return new Promise((resolve, reject) => {
    const workerEnv = { ...process.env, QA_FIXTURE_CONFIG: configFile }; delete workerEnv.QA_FIXTURE_TOKEN;
    const child = spawn(config.phpBinary, ['-d', 'display_errors=0', '-d', 'display_startup_errors=0', '-d', 'log_errors=1', '-d', 'error_log=' + path.join(config.stateDirectory, 'worker-errors.log'), path.join(root, 'php', 'worker.php'), mode], {
      cwd: root, shell: false, windowsHide: true,
      env: workerEnv, stdio: ['pipe', 'pipe', 'pipe']
    });
    let out = '', err = '', settled = false;
    const timer = setTimeout(() => {
      child.kill(); finish(new RequestError(504, 'FIXTURE_TIMEOUT', 'Fixture worker exceeded its deadline. Inspect the test schema before retrying; committed records may remain.'));
    }, config.timeoutMs);
    function finish(error, value) { if (settled) return; settled = true; clearTimeout(timer); error ? reject(error) : resolve(value); }
    child.on('error', () => finish(new RequestError(503, 'PHP_UNAVAILABLE', 'Cannot start the configured PHP executable.')));
    child.stdout.on('data', data => { out += data; if (out.length > 4 * 1024 * 1024) { child.kill(); finish(new RequestError(502, 'EVIDENCE_TOO_LARGE', 'Worker evidence exceeded 4 MiB.')); } });
    child.stderr.on('data', data => { if (err.length < 8192) err += data; });
    child.on('close', () => {
      if (settled) return;
      try { const result = JSON.parse(out); if (!result || !Number.isInteger(result.http_status)) throw new Error(); finish(null, result); }
      catch { finish(new RequestError(502, 'INVALID_WORKER_RESULT', 'Worker did not return valid evidence. Check the PHP error log; no successful result is assumed.')); }
    });
    child.stdin.on('error', () => {});
    child.stdin.end(JSON.stringify(request));
  });
}

export function createFixtureServer(config, token, configFile, runWorker = phpWorker) {
  let busy = false;
  return http.createServer(async (req, res) => {
    res.setHeader('Content-Type', 'application/json; charset=utf-8');
    res.setHeader('Cache-Control', 'no-store');
    res.setHeader('X-Content-Type-Options', 'nosniff');
    const send = (status, body) => { res.statusCode = status; res.end(JSON.stringify(body)); };
    try {
      if (req.headers.origin) throw new RequestError(403, 'BROWSER_ORIGIN_REJECTED', 'Browser-origin requests are not accepted.');
      if (req.method === 'GET' && req.url === '/health') return send(200, { service: 'sales-oe-qa-fixtures', status: 'running', oracle_readiness: 'use authenticated /capabilities' });
      if (!authorize(req.headers.authorization, token)) { res.setHeader('WWW-Authenticate', 'Bearer'); throw new RequestError(401, 'UNAUTHORIZED', 'A fixture-service bearer token is required.'); }
      if (req.method === 'GET' && req.url === '/capabilities') {
        const readiness = await runWorker(config, {}, configFile, 'doctor');
        return send(readiness.http_status, { ...readiness.body, scenarios: catalog });
      }
      if (req.method !== 'POST' || req.url !== '/fixtures') throw new RequestError(404, 'NOT_FOUND', 'Use POST /fixtures.');
      if (!/^application\/json(?:\s*;.*)?$/i.test(req.headers['content-type'] || '')) throw new RequestError(415, 'JSON_REQUIRED', 'Content-Type application/json is required.');
      if (busy) throw new RequestError(409, 'FIXTURE_BUSY', 'Another fixture run is using this test schema.');
      let raw = ''; for await (const chunk of req) { raw += chunk; if (Buffer.byteLength(raw) > 16384) throw new RequestError(413, 'REQUEST_TOO_LARGE', 'Maximum request size is 16 KiB.'); }
      let input; try { input = JSON.parse(raw); } catch { throw new RequestError(400, 'INVALID_JSON', 'Malformed JSON.'); }
      validateRequest(input, config);
      if (busy) throw new RequestError(409, 'FIXTURE_BUSY', 'Another fixture run is using this test schema.');
      busy = true;
      try { const result = await runWorker(config, input, configFile); return send(result.http_status, result.body); }
      finally { busy = false; }
    } catch (error) {
      const known = error instanceof RequestError;
      send(known ? error.status : 500, { success: false, error: { code: known ? error.code : 'FIXTURE_INTERNAL_ERROR', message: known ? error.message : 'Unexpected service failure; no successful evidence was produced.' } });
    }
  });
}

if (process.argv[1] && path.resolve(process.argv[1]) === fileURLToPath(import.meta.url)) {
  try {
    const file = path.resolve(process.env.QA_FIXTURE_CONFIG || path.join(root, 'config.local.json'));
    const token = process.env.QA_FIXTURE_TOKEN;
    const config = validateConfig(JSON.parse(fs.readFileSync(file, 'utf8')), token);
    fs.mkdirSync(config.stateDirectory, { recursive: true, mode: 0o700 });
    const server = createFixtureServer(config, token, file);
    server.requestTimeout = 15000; server.headersTimeout = 10000;
    server.listen(config.port, config.host, () => console.log(`QA fixture service: http://${config.host}:${config.port}/fixtures (test schema ${config.expectedSchema})`));
  } catch (error) { console.error(error.message); process.exitCode = 1; }
}
