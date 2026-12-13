const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const assetsDir = path.join(__dirname, '..', '..', 'assets');

function javascriptFiles(dir) {
  return fs.readdirSync(dir, { withFileTypes: true }).flatMap((entry) => {
    const full = path.join(dir, entry.name);
    if (entry.isDirectory()) return javascriptFiles(full);
    return entry.name.endsWith('.js') ? [full] : [];
  });
}

// Static imports are resolved by AssetMapper at render time; a specifier whose
// target is missing is left untouched in the served bundle, and the browser then
// aborts the whole module graph — every page script dies at once.
function relativeSpecifiers(source) {
  const pattern = /(?:^|[;\s])(?:import|export)\s+(?:[^'"]*?\sfrom\s+)?['"](\.[^'"]+)['"]/g;
  return [...source.matchAll(pattern)].map((match) => match[1]);
}

test('every relative import in assets/ resolves to an existing file', () => {
  const files = javascriptFiles(assetsDir);
  assert.ok(files.length > 0, 'no asset script found');

  const missing = [];
  for (const file of files) {
    const source = fs.readFileSync(file, 'utf8');
    for (const specifier of relativeSpecifiers(source)) {
      const target = path.resolve(path.dirname(file), specifier);
      if (!fs.existsSync(target)) {
        missing.push(`${path.relative(assetsDir, file)} -> ${specifier}`);
      }
    }
  }

  assert.deepEqual(missing, [], `unresolved asset imports: ${missing.join(', ')}`);
});
