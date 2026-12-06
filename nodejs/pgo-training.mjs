// PGO training workload for Node.js, run by the instrumented out/Release/node.
// Usage: out/Release/node pgo-training.mjs <node-source-dir>
// Uses only what ships in the source tree, no network. Covers what real
// applications spend native (C++) time on: module loading and the V8 parser,
// HTTP server/client (llhttp, libuv, streams), fs, child processes,
// Buffer/string encoding, JSON, worker_threads and timers.
import http from 'node:http';
import fs from 'node:fs';
import fsp from 'node:fs/promises';
import path from 'node:path';
import vm from 'node:vm';
import cp from 'node:child_process';
import zlib from 'node:zlib';
import util from 'node:util';
import { Worker } from 'node:worker_threads';
import { pipeline } from 'node:stream/promises';
import { Readable, Transform, Writable } from 'node:stream';
import { builtinModules, createRequire } from 'node:module';
import { EventEmitter } from 'node:events';

const SRC = process.argv[2] ?? '.';
const require = createRequire(import.meta.url);
const step = async (name, fn) => {
  const t = Date.now();
  try { await fn(); if (process.env.PGO_VERBOSE) console.error(`pgo-training: ${name} ${Date.now() - t} ms`); } catch (e) { console.error(`pgo-training: ${name}: ${e.message}`); }
};

function jsFiles(dir, out = [], limit = 4000) {
  let entries; try { entries = fs.readdirSync(dir, { withFileTypes: true }); } catch { return out; }
  for (const e of entries) {
    if (out.length >= limit) break;
    const p = path.join(dir, e.name);
    if (e.isDirectory()) { if (!/^(test|tests|benchmark|\.)/.test(e.name)) jsFiles(p, out, limit); }
    else if (/\.(c|m)?js$/.test(e.name)) out.push(p);
  }
  return out;
}

// 1) Module loading and the V8 parser/compiler (lazy + eager compile, code cache).
await step('modules', async () => {
  for (const m of builtinModules) { try { await import(m.startsWith('node:') ? m : 'node:' + m); } catch {} }
  const files = jsFiles(path.join(SRC, 'deps'));
  for (let round = 0; round < 3; round++) {
    for (const f of files) {
      const code = fs.readFileSync(f, 'utf8');
      try {
        const s = new vm.Script(`(function(exports, require, module){${code}\n})`, { filename: f + round, produceCachedData: round === 2 });
        if (round === 2 && s.cachedData) new vm.Script(`(function(exports, require, module){${code}\n})`, { filename: f + 'c', cachedData: s.cachedData });
      } catch {}
    }
  }
  // actually execute real-world libraries shipped in deps/
  for (const lib of ['acorn/acorn/dist/acorn.js', 'minimatch/index.js', 'cjs-module-lexer/lexer.js']) {
    try { require(path.join(SRC, 'deps', lib)); } catch {}
  }
  try {
    const acorn = require(path.join(SRC, 'deps/acorn/acorn/dist/acorn.js'));
    for (const f of jsFiles(path.join(SRC, 'lib'), [], 400)) {
      try { acorn.parse(fs.readFileSync(f, 'utf8'), { ecmaVersion: 'latest', sourceType: 'script', allowHashBang: true }); } catch {}
    }
  } catch {}
});

// 2) HTTP server + client: keep-alive and new connections, JSON, streaming, 404s, fetch().
await step('http', async () => {
  const big = Buffer.alloc(256 * 1024, 'node');
  const json = JSON.stringify({ ok: true, items: Array.from({ length: 50 }, (_, i) => ({ id: i, name: 'n' + i })) });
  const server = http.createServer(async (req, res) => {
    if (req.method === 'POST') { let n = 0; for await (const c of req) n += c.length; res.end(String(n)); return; }
    if (req.url === '/json') { res.setHeader('content-type', 'application/json'); res.end(json); }
    else if (req.url === '/big') { res.end(big); }
    else if (req.url === '/stream') { Readable.from(['a', 'b', 'c'].map(s => s.repeat(4096))).pipe(res); }
    else { res.writeHead(404, { 'x-test': 'yes' }); res.end('not found'); }
  });
  await new Promise(r => server.listen(0, '127.0.0.1', r));
  const port = server.address().port;
  const agent = new http.Agent({ keepAlive: true, maxSockets: 16 });
  const get = (p, a = agent) => new Promise((resolve, reject) => {
    http.get({ host: '127.0.0.1', port, path: p, agent: a, headers: { 'accept-encoding': 'identity', 'user-agent': 'pgo' } }, res => {
      let n = 0; res.on('data', c => { n += c.length; }); res.on('end', () => resolve(n));
    }).on('error', reject);
  });
  const paths = ['/json', '/json', '/json', '/missing', '/stream', '/big'];
  for (let batch = 0; batch < 400; batch++) await Promise.all(paths.flatMap(p => [get(p), get(p)]));
  for (let i = 0; i < 300; i++) await get('/json', false); // new connection per request
  for (let i = 0; i < 300; i++) {
    await new Promise((resolve, reject) => {
      const req = http.request({ host: '127.0.0.1', port, method: 'POST', path: '/upload', agent }, res => { res.resume(); res.on('end', resolve); });
      req.on('error', reject); req.end(Buffer.alloc(8192 + i, 'x'));
    });
  }
  if (typeof fetch === 'function') {
    for (let i = 0; i < 1500; i++) { const r = await fetch(`http://127.0.0.1:${port}/json`); await r.json(); }
  }
  agent.destroy(); server.close();
});

// 3) fs: sync, callback and promise APIs, streams.
await step('fs', async () => {
  const files = jsFiles(path.join(SRC, 'lib'), [], 2000).concat(jsFiles(path.join(SRC, 'doc'), [], 2000));
  for (const f of files) { const st = fs.statSync(f); if (st.isFile()) fs.readFileSync(f, 'utf8'); fs.existsSync(f + '.x'); }
  for (let i = 0; i < 3; i++) await Promise.all(files.slice(0, 1500).map(f => fsp.readFile(f).catch(() => null)));
  await new Promise(r => { const some = files.slice(0, 500); let left = some.length; if (!left) r(); for (const f of some) fs.stat(f, () => { if (--left === 0) r(); }); });
  const tmp = fs.mkdtempSync(path.join(SRC, '.pgo-tmp-'));
  for (let i = 0; i < 300; i++) { const p = path.join(tmp, `f${i}.txt`); fs.writeFileSync(p, 'x'.repeat(i * 10)); fs.appendFileSync(p, 'y'); fs.renameSync(p, p + '.r'); }
  fs.readdirSync(tmp, { withFileTypes: true, recursive: true });
  await pipeline(fs.createReadStream(files[0]), zlib.createGzip(), zlib.createGunzip(), fs.createWriteStream(path.join(tmp, 'out')));
  fs.rmSync(tmp, { recursive: true, force: true });
});

// 4) child processes.
await step('child_process', async () => {
  for (let i = 0; i < 150; i++) cp.spawnSync('true');
  for (let i = 0; i < 50; i++) cp.execSync('echo hi', { encoding: 'utf8' });
  for (let i = 0; i < 30; i++) cp.execFileSync(process.execPath, ['-e', 'process.stdout.write(String(1+1))']);
  await Promise.all(Array.from({ length: 30 }, () => new Promise(r => cp.execFile('true', r))));
});

// 5) Buffers, strings, encodings, JSON, util, events, streams, timers, promises.
await step('runtime', async () => {
  const enc = new TextEncoder(), dec = new TextDecoder();
  const text = 'Grüße, мир, 世界, 🚀 ascii text and more ascii '.repeat(64);
  for (let i = 0; i < 4000; i++) {
    const b = Buffer.from(text, 'utf8');
    b.toString('hex'); b.toString('base64'); b.toString('latin1'); b.toString('base64url');
    Buffer.from(b.toString('base64'), 'base64'); dec.decode(enc.encode(text)); Buffer.byteLength(text);
    b.indexOf('world'); b.includes('🚀'); Buffer.compare(b, b); b.subarray(10, 100).toString();
  }
  const doc = { users: Array.from({ length: 2000 }, (_, i) => ({ id: i, name: `user${i}`, tags: ['a', 'b'], meta: { score: i / 3, active: !(i % 3) } })) };
  for (let i = 0; i < 40; i++) { const s = JSON.stringify(doc); JSON.parse(s); structuredClone(doc); }
  for (let i = 0; i < 3000; i++) { util.format('%s %d %j', 'x', i, { i }); util.inspect({ a: [i, { b: i }], m: new Map([[i, i]]) }, { depth: 4 }); }
  const ee = new EventEmitter(); let c = 0; ee.on('x', v => { c += v; }); for (let i = 0; i < 200000; i++) ee.emit('x', 1);
  const upper = new Transform({ transform(chunk, _e, cb) { cb(null, chunk.toString().toUpperCase()); } });
  await pipeline(Readable.from(Array.from({ length: 20000 }, (_, i) => `line ${i}\n`)), upper, new Writable({ write(_c, _e, cb) { cb(); } }));
  for (let i = 0; i < 2000; i++) await new Promise(r => setImmediate(r));
  await Promise.all(Array.from({ length: 2000 }, (_, i) => new Promise(r => setTimeout(r, i % 5))));
  for (let i = 0; i < 20000; i++) { new URL(`https://example.com/a/${i}?q=${i}#h`).searchParams.get('q'); }
  for (let i = 0; i < 2000; i++) /(\d+)-(\w+)@([a-z]+)\.com/.exec(`${i}-user@example.com`);
  const crypto = await import('node:crypto');
  for (let i = 0; i < 3000; i++) {
    crypto.createHash('sha256').update(text).digest('hex'); crypto.createHmac('sha1', 'k').update('v' + i).digest('base64');
    crypto.randomUUID(); crypto.randomBytes(32);
  }
});

// 6) worker_threads: startup and message passing.
await step('workers', async () => {
  for (let i = 0; i < 8; i++) {
    await new Promise((resolve, reject) => {
      const w = new Worker('const { parentPort } = require("node:worker_threads"); parentPort.on("message", m => parentPort.postMessage(m === "end" ? m : { echo: m }));', { eval: true });
      let n = 0; w.on('message', m => { if (m === 'end') { w.terminate().then(resolve); } else if (++n === 2000) w.postMessage('end'); });
      w.on('error', reject);
      for (let j = 0; j < 2000; j++) w.postMessage({ j, s: 'payload'.repeat(8) });
    });
  }
});

process.exit(0);
