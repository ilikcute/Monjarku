import test from 'node:test';
import assert from 'node:assert/strict';
import {
    compareTableValues,
    parseDisplayDate,
    parseDuration,
    parseIpv4,
    parseSizeOrRate,
    sortTableRows,
} from '../../resources/js/utils/tableSort.js';

test('sorts IPv4 addresses numerically by octet instead of lexicographically', () => {
    const rows = [
        { ip: '192.168.25.100' },
        { ip: '192.168.25.2' },
        { ip: '192.168.25.10' },
        { ip: '10.0.0.1' },
    ];

    const asc = sortTableRows(rows, { key: 'ip', direction: 'asc' }).map((r) => r.ip);
    assert.deepEqual(asc, ['10.0.0.1', '192.168.25.2', '192.168.25.10', '192.168.25.100']);
    assert.equal(parseIpv4('999.1.1.1'), null);
});

test('sorts formatted bandwidth rates and byte sizes accurately', () => {
    const rows = [
        { rate: '500 Kbps', size: '800 KB' },
        { rate: '1.5 Mbps', size: '1.2 GB' },
        { rate: '250 bps', size: '45 MB' },
        { rate: '2 Gbps', size: '950 B' },
    ];

    const byRateDesc = sortTableRows(rows, { key: 'rate', direction: 'desc' }).map((r) => r.rate);
    assert.deepEqual(byRateDesc, ['2 Gbps', '1.5 Mbps', '500 Kbps', '250 bps']);

    const bySizeAsc = sortTableRows(rows, { key: 'size', direction: 'asc' }).map((r) => r.size);
    assert.deepEqual(bySizeAsc, ['950 B', '800 KB', '45 MB', '1.2 GB']);
    assert.equal(parseSizeOrRate('2 KB'), 2048);
});

test('sorts NetWatch display timestamps chronologically', () => {
    const rows = [
        { at: '09:15, 10 Dec 2026' },
        { at: '08:05, 11 Dec 2026' },
        { at: '23:59, 09 Dec 2026' },
        { at: '-' },
    ];

    const desc = sortTableRows(rows, { key: 'at', direction: 'desc' }).map((r) => r.at);
    assert.deepEqual(desc, ['08:05, 11 Dec 2026', '09:15, 10 Dec 2026', '23:59, 09 Dec 2026', '-']);

    const asc = sortTableRows(rows, { key: 'at', direction: 'asc' }).map((r) => r.at);
    assert.deepEqual(asc, ['23:59, 09 Dec 2026', '09:15, 10 Dec 2026', '08:05, 11 Dec 2026', '-']);
    assert.ok(parseDisplayDate('08:41:20, 11 Dec 2026') > parseDisplayDate('08:41:10, 11 Dec 2026'));
});

test('sorts Indonesian durations and pushes empty sentinels to the bottom', () => {
    const rows = [
        { name: 'B', dur: '2 jam 5 mnt', hit: '10x' },
        { name: 'A', dur: '45 dtk', hit: '2x' },
        { name: 'C', dur: '12 mnt', hit: '-' },
        { name: 'D', dur: 'Belum pernah', hit: '100x' },
    ];

    const byDur = sortTableRows(rows, { key: 'dur', direction: 'asc' }).map((r) => r.name);
    assert.deepEqual(byDur, ['A', 'C', 'B', 'D']);

    const byHitDesc = sortTableRows(rows, { key: 'hit', direction: 'desc' }).map((r) => r.name);
    assert.deepEqual(byHitDesc, ['D', 'B', 'A', 'C']);
    assert.equal(parseDuration('1 jam 30 mnt'), 5400);
});

test('supports nested keys, custom getters, booleans, and does not mutate input', () => {
    const rows = [
        { id: 1, meta: { label: 'MikroTik 10' }, online: false },
        { id: 2, meta: { label: 'MikroTik 2' }, online: true },
        { id: 3, meta: { label: 'MikroTik 1' }, online: true },
    ];
    const snapshot = rows.map((r) => r.id);

    const byLabel = sortTableRows(rows, { key: 'meta.label', direction: 'asc' }).map((r) => r.id);
    assert.deepEqual(byLabel, [3, 2, 1]);
    assert.deepEqual(rows.map((r) => r.id), snapshot);

    const byCustom = sortTableRows(rows, {
        direction: 'desc',
        getter: (r) => (r.online ? 1 : 0),
        type: 'number',
    }).map((r) => r.id);
    assert.deepEqual(byCustom, [2, 3, 1]);
    assert.ok(compareTableValues(true, false, 'boolean') > 0);
});
