#!/usr/bin/env node
// Lightweight pre-CI checks for PHP files without a PHP toolchain:
//  - unused `use` imports (Pint would remove them -> CI failure)
//  - referenced short class names that are neither imported, nor in the same namespace dir, nor global
import fs from 'node:fs';
import path from 'node:path';

const root = path.resolve(process.argv[2] ?? 'server');
const files = [];
const walk = (d) => {
  for (const e of fs.readdirSync(d, { withFileTypes: true })) {
    const f = path.join(d, e.name);
    if (e.isDirectory() && !['vendor', 'node_modules', 'storage'].includes(e.name)) walk(f);
    else if (e.name.endsWith('.php') && !e.name.endsWith('.blade.php')) files.push(f);
  }
};
for (const d of ['app', 'tests', 'database', 'routes', 'config', 'bootstrap']) {
  if (fs.existsSync(path.join(root, d))) walk(path.join(root, d));
}

// Index of App\ classes by FQCN.
const known = new Set();
for (const f of files) {
  const src = fs.readFileSync(f, 'utf8');
  const ns = src.match(/^namespace\s+([^;]+);/m)?.[1];
  for (const m of src.matchAll(/^(?:final\s+|abstract\s+|readonly\s+)*(?:class|interface|trait|enum)\s+(\w+)/gm)) {
    if (ns) known.add(`${ns}\\${m[1]}`);
  }
}

let problems = 0;
for (const f of files) {
  const src = fs.readFileSync(f, 'utf8');
  const body = src.replace(/^use\s+[^;]+;$/gm, '').replace(/\/\*[\s\S]*?\*\//g, (c) => c.replace(/[^\n]/g, ' '));
  const ns = src.match(/^namespace\s+([^;]+);/m)?.[1];
  const imports = [...src.matchAll(/^use\s+([^;{]+?)(?:\s+as\s+(\w+))?;$/gm)];
  for (const [, fqcn, alias] of imports) {
    if (fqcn.startsWith('function ') || fqcn.startsWith('const ')) continue;
    const short = alias ?? fqcn.split('\\').pop();
    // Trait usage inside class body also counts ("use HasFactory;"), checked via body w/o top-level imports.
    const re = new RegExp(`(?<![\\w\\\\$])${short}(?![\\w])`);
    const inDocblocks = new RegExp(`(?<![\\w\\\\$])${short}(?![\\w])`).test(src.replace(/^use\s+[^;]+;$/gm, ''));
    if (!re.test(body) && !inDocblocks) {
      console.log(`${path.relative(root, f)}: unused import ${fqcn}`);
      problems++;
    }
    if (fqcn.startsWith('App\\') && !known.has(fqcn)) {
      console.log(`${path.relative(root, f)}: import of unknown class ${fqcn}`);
      problems++;
    }
  }
  // Same-namespace references like "new Foo" / "Foo::" for App classes must exist.
  if (ns && ns.startsWith('App')) {
    const importedShort = new Set(imports.map(([, fq, al]) => al ?? fq.split('\\').pop()));
    for (const m of body.matchAll(/(?:new\s+|[\s(!,\[])([A-Z]\w+)::/g)) {
      const name = m[1];
      if (importedShort.has(name) || ['self', 'static', 'parent'].includes(name)) continue;
      if (known.has(`${ns}\\${name}`)) continue;
      if (['PHP_VERSION', 'DNS_A'].includes(name)) continue;
      if (/^(PDO|DateTimeZone|DateInterval|Throwable|RuntimeException|InvalidArgumentException|JsonException|Closure|Exception|DateTimeInterface)$/.test(name)) continue;
      console.log(`${path.relative(root, f)}: unresolved class reference ${name} (namespace ${ns})`);
      problems++;
    }
  }
}
console.log(problems ? `${problems} problem(s)` : 'no problems');
process.exit(problems ? 1 : 0);
