#!/usr/bin/env node
// Anonymizes raw OPNsense API test exports before they are committed.
// Usage: node scripts/anonymize-fixtures.mjs <extracted-export-dir> <target-dir>
//
// Replacements are deterministic so that cross-file references (gateway IP in
// status, routing table and logs) stay consistent after anonymization.
import fs from 'node:fs';
import path from 'node:path';

const [, , src, dst] = process.argv;
if (!src || !dst) {
  console.error('usage: anonymize-fixtures.mjs <src> <dst>');
  process.exit(2);
}

// Public addresses are mapped into documentation ranges (RFC 5737).
const replacements = [
  [/\b170\.133\.16\.(\d{1,3})\b/g, '203.0.113.$1'],
  [/gw-01\.rgt\.internal/g, 'fw01.example.internal'],
  [/WG_RZ_RGT_W3/g, 'WG_TUNNEL_1'],
  [/\brgt\b/gi, 'example'],
];

const anonymize = (text) => replacements.reduce((t, [re, to]) => t.replace(re, to), text.replace(/^\uFEFF/, ''));

fs.mkdirSync(dst, { recursive: true });
for (const name of fs.readdirSync(src).sort()) {
  const full = path.join(src, name);
  if (!fs.statSync(full).isFile()) continue;
  // *.raw.txt files are byte-identical duplicates of *.json written by the test script.
  if (name.endsWith('.raw.txt') && fs.existsSync(full.replace(/\.raw\.txt$/, '.json'))) continue;
  let text = anonymize(fs.readFileSync(full, 'utf8'));
  if (name.endsWith('.csv')) {
    // Strip local Windows paths of the machine that ran the API test.
    text = text.replace(/"C:\\[^"]*\\([^\\"]+)"/g, '"$1"');
  }
  const outName = name.endsWith('.raw.txt') ? name.replace(/\.raw\.txt$/, '.body.txt') : name;
  fs.writeFileSync(path.join(dst, outName), text);
}
console.log(`anonymized ${src} -> ${dst}`);
