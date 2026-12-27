const {test} = require('node:test');
const assert = require('node:assert/strict');
const {readFileSync} = require('node:fs');
const path = require('node:path');
const ts = require('typescript');
const source = readFileSync(path.resolve(__dirname, '../../resources/js/Utils/mosPlaybackSnapshot.ts'), 'utf8');
const compiled = ts.transpileModule(source, {compilerOptions: {module: ts.ModuleKind.CommonJS, target: ts.ScriptTarget.ES2022}}).outputText;
const mod = {exports: {}};
new Function('module', 'exports', compiled)(mod, mod.exports);
const {reconcileMosPlayback, isPlaybackSnapshot, mosPlaybackKey, mosPlaybackSourceForRow} = mod.exports;
const snapshot = sections => ({sessionId: 'session', busy: false, requestInstanceId: null, sections});

test('suspension hides the title and restoration shows the same instance again', () => {
    const current = {
        title: {onAir: true, sectionId: 'titles', instanceId: 'one', sessionId: 'session'},
        name: {onAir: true, sectionId: 'names', instanceId: 'two', sessionId: 'session'},
    };
    const suspended = reconcileMosPlayback(current, snapshot([
        {sectionId: 'titles', state: 'SUSPENDED', instanceId: 'one'},
        {sectionId: 'names', state: 'ON_SINGLE', instanceId: 'two'},
    ]));
    assert.equal(suspended.title.onAir, false);
    assert.equal(suspended.title.instanceId, 'one');
    assert.equal(suspended.name.onAir, true);
    const restored = reconcileMosPlayback(suspended, snapshot([
        {sectionId: 'titles', state: 'ON_SINGLE', instanceId: 'one'},
        {sectionId: 'names', state: 'OFF', instanceId: null},
    ]));
    assert.equal(restored.title.onAir, true);
    assert.equal(restored.name.onAir, false);
    assert.equal(restored.name.instanceId, undefined);
});

test('replaced instances and restarted portals cannot reactivate old graphics', () => {
    const current = {title: {onAir: true, sectionId: 'titles', instanceId: 'one', sessionId: 'session'}};
    const result = reconcileMosPlayback(current, {...snapshot([{sectionId: 'titles', state: 'ON_A', instanceId: 'one'}]), sessionId: 'new-session'});
    assert.equal(result.title.onAir, false);
    assert.equal(result.title.instanceId, undefined);
    assert.equal(isPlaybackSnapshot({sections: []}), false);
});

test('discovers LB-Portal PLAY without a local request and follows suspension, restoration and stop', () => {
    const first = {playlistId: '9', groupId: '42', itemId: 'object-1'};
    const second = {...first, groupId: '43'};
    assert.deepEqual(mosPlaybackSourceForRow({id: 42, playlist_id: 9, mos_playback_ids: {'mos:key:1': 'object-1'}}, 'mos:key:1'), first);
    const section = (state, source = first, instanceId = 'instance') => ({sectionId: 'titles', state, instanceId, plasmaMosSource: source, sourceTemplate: 'Titlu'});
    const live = sections => ({...snapshot(sections), identityVersion: 1});
    let states = reconcileMosPlayback({}, live([section('ON_SINGLE')]));
    assert.equal(states[mosPlaybackKey(first)].onAir, true);
    assert.equal(states[mosPlaybackKey(second)], undefined);
    assert.equal(reconcileMosPlayback(states, live([section('ON_SINGLE')])), states);
    states = reconcileMosPlayback(states, live([section('SUSPENDED')]));
    assert.equal(states[mosPlaybackKey(first)], undefined);
    states = reconcileMosPlayback(states, live([section('ON_SINGLE', second, 'other')]));
    assert.equal(states[mosPlaybackKey(first)], undefined);
    assert.equal(states[mosPlaybackKey(second)].onAir, true);
    states = reconcileMosPlayback(states, live([section('ON_SINGLE')]));
    assert.equal(states[mosPlaybackKey(first)].onAir, true);
    states = reconcileMosPlayback(states, live([{sectionId: 'titles', state: 'OFF', instanceId: null}]));
    assert.equal(states[mosPlaybackKey(first)], undefined);
});

test('rejects malformed identity data in a playback snapshot', () => {
    assert.equal(isPlaybackSnapshot({...snapshot([{sectionId: 's', state: 'ON_A', instanceId: 'i', plasmaMosSource: {playlistId: 'p'}}]), identityVersion: 1}), false);
});
