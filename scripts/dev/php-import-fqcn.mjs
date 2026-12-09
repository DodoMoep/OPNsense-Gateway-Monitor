#!/usr/bin/env node
// Mirrors Pint's (laravel preset) fully_qualified_strict_types/global_namespace_import fixes:
// fully qualified class names in namespaced files become imports, imports are sorted alphabetically.
// Usage: node scripts/dev/php-import-fqcn.mjs server
import fs from 'node:fs';
import path from 'node:path';

const root = path.resolve(process.argv[2] ?? 'server');
const files = [];
const walk = (d) => {
  for (const e of fs.readdirSync(d, { withFileTypes: true })) {
    const f = path.join(d, e.name);
    if (e.isDirectory()) {
      if (!['vendor', 'node_modules', 'storage', 'cache'].includes(e.name)) walk(f);
    } else if (e.name.endsWith('.php') && !e.name.endsWith('.blade.php')) {
      files.push(f);
    }
  }
};
for (const d of ['app', 'tests', 'database', 'routes']) walk(path.join(root, d));

const BS = String.fromCharCode(92); // backslash
const sortKey = (name) => name.split(BS).join(' ').toLowerCase();
let changedFiles = 0;

for (const file of files) {
  let src = fs.readFileSync(file, 'utf8');
  const nsMatch = src.match(/^namespace\s+([^;]+);/m);
  if (!nsMatch) continue;
  const ns = nsMatch[1].trim();

  // Existing class imports.
  const useRe = /^use\s+([A-Za-z0-9_\\]+)(?:\s+as\s+(\w+))?;\s*$/gm;
  const imports = new Map(); // short -> fqcn
  let m;
  while ((m = useRe.exec(src))) {
    const fq = m[1];
    imports.set(m[2] ?? fq.split(BS).pop(), fq);
  }
  // Short names declared in this file (class name) must not clash.
  const declared = new Set([...src.matchAll(/^(?:final\s+|abstract\s+|readonly\s+)*(?:class|interface|trait|enum)\s+(\w+)/gm)].map((x) => x[1]));

  const fqcnRe = new RegExp('(?<![\\w\\\\$])\\\\((?:[A-Za-z_][A-Za-z0-9_]*\\\\)*[A-Z][A-Za-z0-9_]*)(?![\\w\\\\])', 'g');
  const additions = new Map();
  // Split off the import block so only code/docblocks after it are rewritten.
  const lastUse = [...src.matchAll(/^use\s+[^;]+;\s*$/gm)].pop();
  const headerEnd = lastUse ? lastUse.index + lastUse[0].length : nsMatch.index + nsMatch[0].length;
  const header = src.slice(0, headerEnd);
  let body = src.slice(headerEnd);

  // Do not touch string literals: mask them.
  const strings = [];
  body = body.replace(/'(?:\\.|[^'\\])*'|"(?:\\.|[^"\\])*"/g, (s) => {
    strings.push(s);
    return `\u0000${strings.length - 1}\u0000`;
  });

  body = body.replace(fqcnRe, (full, fq) => {
    const short = fq.split(BS).pop();
    const fqNs = fq.includes(BS) ? fq.slice(0, fq.lastIndexOf(BS)) : '';
    if (['PHP_VERSION', 'PHP_INT_MAX'].includes(short)) return full;
    if (fqNs === ns) return short; // same namespace
    const existing = imports.get(short) ?? additions.get(short);
    if (existing) return existing === fq ? short : full; // conflict -> keep FQCN
    if (declared.has(short)) return full;
    // A class with the same short name in the current namespace would shadow the import.
    const sameNsFile = path.join(path.dirname(file), short + '.php');
    if (fs.existsSync(sameNsFile)) return full;
    additions.set(short, fq);
    return short;
  });
  body = body.replace(/\u0000(\d+)\u0000/g, (_, i) => strings[+i]);

  if (additions.size === 0 && body === src.slice(headerEnd)) continue;

  // Rebuild import block: all class imports sorted alphabetically.
  const all = new Map(imports);
  for (const [short, fq] of additions) all.set(short, fq);
  const useLines = [...all.entries()].map(([short, fq]) => (fq.split(BS).pop() === short ? `use ${fq};` : `use ${fq} as ${short};`));
  useLines.sort((a, b) => {
    const ka = sortKey(a.slice(4, -1)), kb = sortKey(b.slice(4, -1));
    return ka < kb ? -1 : ka > kb ? 1 : 0;
  });
  let newHeader;
  if (lastUse) {
    const firstUse = header.search(/^use\s+[^;]+;\s*$/m);
    newHeader = header.slice(0, firstUse) + useLines.join('\n');
  } else {
    newHeader = header + '\n\n' + useLines.join('\n');
  }
  const out = newHeader + body;
  if (out !== src) {
    fs.writeFileSync(file, out);
    changedFiles++;
    console.log('fixed', path.relative(root, file), [...additions.values()].join(', '));
  }
}
console.log(`${changedFiles} file(s) changed`);
