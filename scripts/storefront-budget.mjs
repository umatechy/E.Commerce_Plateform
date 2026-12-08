// ADR-006 §3.9 (Phase X7, decision D11) — the storefront's speed budget.
//
// After `npm run build`, adds up what a shopper's browser downloads for each
// storefront page: the entry chunk, the page's chunk and every chunk they
// import statically (gzip, as a server sends them). It fails when a page,
// the entry or the CSS is over scripts/storefront-budget.json. Run it in CI
// after the build: `node scripts/storefront-budget.mjs`.
import { readFileSync } from 'node:fs';
import { gzipSync } from 'node:zlib';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = join(dirname(fileURLToPath(import.meta.url)), '..');
const budget = JSON.parse(readFileSync(join(root, 'scripts/storefront-budget.json'), 'utf8'));
const build = join(root, 'public/build');
let manifest;
try {
  manifest = JSON.parse(readFileSync(join(build, 'manifest.json'), 'utf8'));
} catch {
  console.error('No public/build/manifest.json: run `npm run build` first.');
  process.exit(2);
}

const gzipKb = (file) => gzipSync(readFileSync(join(build, file)), { level: 9 }).length / 1024;
const sizes = new Map();
const sizeOf = (file) => {
  if (!sizes.has(file)) sizes.set(file, gzipKb(file));

  return sizes.get(file);
};

/** The chunk and everything it imports statically. */
function closure(key, seen = new Set()) {
  const chunk = manifest[key];
  if (!chunk) throw new Error(`Not in the build: ${key}`);
  if (seen.has(key)) return seen;
  seen.add(key);
  (chunk.imports ?? []).forEach((child) => closure(child, seen));

  return seen;
}

const failures = [];
const rows = [];
const entryKb = sizeOf(manifest[budget.entry].file);
rows.push(['entry', entryKb, budget.entryMaxKb]);
if (entryKb > budget.entryMaxKb) failures.push(`the entry is ${entryKb.toFixed(1)} KB (budget ${budget.entryMaxKb} KB)`);

for (const [page, maxKb] of Object.entries(budget.pages)) {
  const chunks = closure(page, closure(budget.entry));
  const js = [...chunks].reduce((sum, key) => sum + sizeOf(manifest[key].file), 0);
  const css = [...new Set([...chunks].flatMap((key) => manifest[key].css ?? []))].reduce((sum, file) => sum + sizeOf(file), 0);
  const name = page.replace(/^.*\/Pages\//, '').replace(/\.tsx$/, '');
  rows.push([`${name} (JS)`, js, maxKb]);
  rows.push([`${name} (CSS)`, css, budget.cssMaxKb]);
  if (js > maxKb) failures.push(`${name} downloads ${js.toFixed(1)} KB of JavaScript (budget ${maxKb} KB)`);
  if (css > budget.cssMaxKb) failures.push(`${name} downloads ${css.toFixed(1)} KB of CSS (budget ${budget.cssMaxKb} KB)`);
}

console.log('Storefront budget (gzip):');
for (const [label, kb, max] of rows) {
  console.log(`  ${label.padEnd(28)} ${kb.toFixed(1).padStart(7)} KB  of ${String(max).padStart(4)} KB  ${kb > max ? 'OVER' : 'ok'}`);
}
if (failures.length > 0) {
  console.error(`\nOver the storefront budget (ADR-006 §3.9):\n- ${failures.join('\n- ')}\nMake the page lighter (load the code only where it is used), or raise the budget in scripts/storefront-budget.json on purpose.`);
  process.exit(1);
}
console.log('\nThe storefront is within its budget.');
