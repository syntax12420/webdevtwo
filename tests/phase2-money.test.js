'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const examples = [
  [0, '₱0.00'],
  [70, '₱70.00'],
  [2400, '₱2,400.00'],
  [2470, '₱2,470.00'],
  [2470.5, '₱2,470.50'],
  [1234567.89, '₱1,234,567.89']
];

for (const filename of ['script.js', 'checkout-app.js']) {
  test(`${filename} formats pesos using its actual local formatter`, () => {
    const source = fs.readFileSync(path.join(__dirname, '..', filename), 'utf8');
    // Execute the real declarations without running the DOM/cart application.
    const declarations = source.match(/\bconst\s+pesoFormat\s*=[\s\S]*?;\s*const\s+money\s*=[\s\S]*?;/);
    if (!declarations) throw new Error(`Cannot extract the local money formatter from ${filename}`);
    const money = vm.runInNewContext(`${declarations[0]}\nmoney;`, {}, {timeout: 1000});
    for (const [value, expected] of examples) {
      assert.equal(money(value), expected, `${filename}: ${value}`);
    }
  });
}
