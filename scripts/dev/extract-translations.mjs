#!/usr/bin/env node
// Lists translation keys used in server/app and server/resources/views.
// Output: {"json": [...plain strings], "groups": {"state": [...], ...}}
import fs from 'node:fs';
import path from 'node:path';

const root = path.resolve(process.argv[2] ?? 'server');
const files = [];
const walk = (dir) => {
  for (const entry of fs.readdirSync(dir, { withFileTypes: true })) {
    const full = path.join(dir, entry.name);
    if (entry.isDirectory()) walk(full);
    else if (/\.php$/.test(entry.name)) files.push(full);
  }
};
walk(path.join(root, 'app'));
walk(path.join(root, 'resources', 'views'));

const json = new Set();
const groups = {};
const dynamic = new Set();
const re = /__\(\s*(['"])((?:\\.|(?!\1).)*)\1\s*(\.|[,)])/g;
for (const file of files) {
  const src = fs.readFileSync(file, 'utf8');
  let m;
  while ((m = re.exec(src))) {
    const key = m[2].replace(/\\'/g, "'");
    if (m[3] === '.') {
      dynamic.add(key);
      continue;
    }
    const g = key.match(/^([a-z_]+)\.([a-z0-9_]+)$/);
    if (g) (groups[g[1]] ??= new Set()).add(g[2]);
    else json.add(key);
  }
}
const out = {
  json: [...json].sort(),
  groups: Object.fromEntries(Object.entries(groups).map(([k, v]) => [k, [...v].sort()])),
  dynamicPrefixes: [...dynamic].sort(),
};
console.log(JSON.stringify(out, null, 1));
