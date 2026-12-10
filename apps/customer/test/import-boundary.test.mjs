import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';

import ts from 'typescript';

const src = fileURLToPath(new URL('../src', import.meta.url));
const customerModules = /^lib\/(?:api|session|queries|account|queryClient|theme)(?:[./]|$)/;
const sellerCode = /^(?:app\/)?seller\//;
const coordinatorSellerModules = new Set(['seller/lib/queryClient', 'seller/lib/session']);

function relativeToSource(filePath) {
  return path.relative(src, filePath).split(path.sep).join('/');
}

function* sourceFiles(directory) {
  for (const entry of fs.readdirSync(directory, { withFileTypes: true })) {
    const filePath = path.join(directory, entry.name);
    if (entry.isDirectory()) {
      yield* sourceFiles(filePath);
    } else if (/\.[cm]?[jt]sx?$/.test(entry.name)) {
      yield filePath;
    }
  }
}

function localModule(importer, specifier) {
  if (specifier.startsWith('@/')) return path.resolve(src, specifier.slice(2));
  if (specifier.startsWith('.')) return path.resolve(path.dirname(importer), specifier);
  return null;
}

test('customer and seller code respect the mode import boundary', () => {
  const violations = [];
  for (const importer of sourceFiles(src)) {
    const source = fs.readFileSync(importer, 'utf8');
    const importerPath = relativeToSource(importer);
    const fromSeller = sellerCode.test(importerPath);
    for (const { fileName } of ts.preProcessFile(source, true, true).importedFiles) {
      const target = localModule(importer, fileName);
      if (!target) continue;
      const targetPath = relativeToSource(target);
      if (importerPath === 'mode/coordinator.ts' && coordinatorSellerModules.has(targetPath)) continue;
      if (fromSeller ? customerModules.test(targetPath) : /^seller(?:\/|$)/.test(targetPath)) {
        violations.push(`${importerPath} imports ${fileName}`);
      }
    }
  }
  assert.deepEqual(violations, []);
});
