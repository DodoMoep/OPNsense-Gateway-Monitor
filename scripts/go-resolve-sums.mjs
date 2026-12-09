#!/usr/bin/env node
// Resolves the module graph of a set of root requirements via proxy.golang.org
// using minimal version selection and writes go.sum lines from sum.golang.org.
//
// This exists because the maintainer workstation has no Go toolchain; CI runs
// `go mod verify` and `go mod tidy -diff` to validate the result.
// Usage: node scripts/go-resolve-sums.mjs <go-version> module@version [...]
const [, , goVersion, ...roots] = process.argv;
const PROXY = 'https://proxy.golang.org';
const SUMDB = 'https://sum.golang.org';

const esc = (p) => p.replace(/[A-Z]/g, (c) => '!' + c.toLowerCase());
const cmp = (a, b) => {
  const pa = a.replace(/^v/, '').split(/[.+-]/), pb = b.replace(/^v/, '').split(/[.+-]/);
  for (let i = 0; i < 3; i++) { const d = Number(pa[i]) - Number(pb[i]); if (d) return d; }
  return a < b ? -1 : a > b ? 1 : 0;
};

async function goMod(mod, ver) {
  const r = await fetch(`${PROXY}/${esc(mod)}/@v/${ver}.mod`);
  if (!r.ok) throw new Error(`${mod}@${ver}: ${r.status}`);
  return r.text();
}
function parseRequires(text) {
  const out = [];
  const strip = (l) => l.replace(/\/\/.*$/, '').trim();
  let inBlock = false;
  for (const raw of text.split('\n')) {
    const l = strip(raw);
    if (l.startsWith('require (')) { inBlock = true; continue; }
    if (inBlock && l === ')') { inBlock = false; continue; }
    const m = inBlock ? l.match(/^(\S+)\s+(\S+)$/) : l.match(/^require\s+(\S+)\s+(\S+)$/);
    if (m) out.push([m[1], m[2], /\/\/\s*indirect/.test(raw)]);
  }
  return out;
}

const selected = new Map();
const visited = new Set();
const queue = roots.map((r) => r.split('@'));
while (queue.length) {
  const [mod, ver] = queue.shift();
  const key = `${mod}@${ver}`;
  if (visited.has(key)) continue;
  visited.add(key);
  if (!selected.has(mod) || cmp(ver, selected.get(mod)) > 0) selected.set(mod, ver);
  const reqs = parseRequires(await goMod(mod, ver));
  for (const [m, v] of reqs) queue.push([m, v]);
}

const lines = new Set();
async function sums(mod, ver, zip) {
  const r = await fetch(`${SUMDB}/lookup/${esc(mod)}@${ver}`);
  if (!r.ok) { console.error(`sumdb miss ${mod}@${ver}`); return; }
  const body = (await r.text()).split('\n');
  for (const l of body) {
    if (!l.startsWith(mod + ' ')) continue;
    if (l.includes('/go.mod ') || zip) lines.add(l);
  }
}
for (const key of visited) { const [m, v] = key.split('@'); await sums(m, v, false); }
for (const [m, v] of selected) await sums(m, v, true);

const rootMods = new Set(roots.map((r) => r.split('@')[0]));
const req = [...selected].sort(([a], [b]) => a.localeCompare(b));
let gomod = `module github.com/dodomoep/opnsense-gateway-monitor/collector\n\ngo ${goVersion}\n\nrequire (\n`;
for (const [m, v] of req.filter(([m]) => rootMods.has(m))) gomod += `\t${m} ${v}\n`;
gomod += ')\n\nrequire (\n';
for (const [m, v] of req.filter(([m]) => !rootMods.has(m))) gomod += `\t${m} ${v} // indirect\n`;
gomod += ')\n';
process.stdout.write(JSON.stringify({ gomod, gosum: [...lines].sort().join('\n') + '\n' }));
