const {test} = require('node:test');
const assert = require('node:assert/strict');
const {readFileSync} = require('node:fs');
const path = require('node:path');
const ts = require('typescript');

const source = readFileSync(path.resolve(__dirname, '../../resources/js/Utils/mosTextHighlights.ts'), 'utf8');
const compiled = ts.transpileModule(source, {compilerOptions: {module: ts.ModuleKind.CommonJS, target: ts.ScriptTarget.ES2022}}).outputText;
const mod = {exports: {}};
new Function('module', 'exports', compiled)(mod, mod.exports);
const {mosTextRanges} = mod.exports;
const object = (...values) => ({editableObjects: values.map(value => ({value}))});
const matches = (text, objects) => mosTextRanges(text, objects).map(({start, end}) => text.slice(start, end));

test('highlights combined name and role with punctuation and Romanian diacritics', () => {
    assert.deepEqual(matches('ANA SECRIERU, învățătoare a spus. Ana Secrieru a revenit.', [object('ANA SECRIERU', 'invatatoare')]),
        ['ANA SECRIERU, învățătoare', 'Ana Secrieru']);
});

test('matches whole words, merges overlaps and preserves original text offsets', () => {
    assert.deepEqual(matches('Ana Maria, Ana Maria. Anastasia', [object('Ana Maria'), object('Maria')]), ['Ana Maria', 'Ana Maria']);
    assert.deepEqual(matches('123 45', [object('123'), object('45')]), []);
});
