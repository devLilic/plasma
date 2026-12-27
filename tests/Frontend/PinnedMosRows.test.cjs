const {test} = require('node:test');
const assert = require('node:assert/strict');
const {readFileSync} = require('node:fs');
const path = require('node:path');
const ts = require('typescript');

const source = readFileSync(path.resolve(__dirname, '../../resources/js/Components/Articles/usePinnedMosRows.ts'), 'utf8');
const compiled = ts.transpileModule(source, {compilerOptions: {module: ts.ModuleKind.CommonJS, target: ts.ScriptTarget.ES2022}}).outputText;
const mod = {exports: {}};
const playbackSource = readFileSync(path.resolve(__dirname, '../../resources/js/Utils/mosPlaybackSnapshot.ts'), 'utf8');
const playbackCode = ts.transpileModule(playbackSource, {compilerOptions: {module: ts.ModuleKind.CommonJS}}).outputText;
const playbackModule = {exports: {}};
new Function('module', 'exports', playbackCode)(playbackModule, playbackModule.exports);
new Function('require', 'module', 'exports', compiled)(id => id === '@/Utils/mosPlaybackSnapshot' ? playbackModule.exports : require(id), mod, mod.exports);

test('pins clipped active rows to the corresponding edge in playlist order', () => {
    const rows = [
        {key: 'above', top: -30, bottom: 20},
        {key: 'visible', top: 30, bottom: 60},
        {key: 'below', top: 90, bottom: 120},
        {key: 'further', top: 150, bottom: 180},
    ];
    assert.deepEqual(mod.exports.locatePinnedMosRows(rows, 0, 100), {top: ['above'], bottom: ['below', 'further']});
    assert.deepEqual(mod.exports.locatePinnedMosRows(rows, -40, 200), {top: [], bottom: []});
});
