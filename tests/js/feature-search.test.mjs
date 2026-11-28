import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { runInNewContext } from 'node:vm';
import ts from 'typescript';

const source = readFileSync(
    new URL('../../resources/js/lib/feature-search.ts', import.meta.url),
    'utf8',
);
const { outputText } = ts.transpileModule(source, {
    compilerOptions: {
        module: ts.ModuleKind.CommonJS,
        target: ts.ScriptTarget.ES2020,
    },
});
const exported = {};
runInNewContext(outputText, { exports: exported, Set, Map });

// Values built inside the vm context use its own Array prototype, which
// deepStrictEqual treats as different from this realm's; compare plain data.
const plain = (value) => JSON.parse(JSON.stringify(value));
const lib = Object.fromEntries(
    Object.entries(exported).map(([name, fn]) => [
        name,
        (...args) => plain(fn(...args)),
    ]),
);

const nav = [
    {
        title: null,
        items: [
            {
                id: 'dashboard',
                label: 'Dashboard',
                href: '/avana',
                icon: 'layout-grid',
            },
        ],
    },
    {
        title: 'Manajemen',
        items: [
            {
                id: 'kehadiran',
                label: 'Kehadiran',
                icon: 'fingerprint',
                children: [
                    { id: 'absensi', label: 'Absensi', href: '/avana/absensi' },
                    {
                        id: 'kebijakan',
                        label: 'Kebijakan Absensi',
                        href: '/avana/absensi/kebijakan',
                    },
                ],
            },
            {
                id: 'cuti',
                label: 'Cuti & Lembur',
                href: '/avana/cuti',
                icon: 'plane',
            },
        ],
    },
    {
        title: 'Payroll',
        items: [
            {
                id: 'payroll',
                label: 'Payroll',
                icon: 'wallet',
                children: [
                    {
                        id: 'saldo',
                        label: 'Saldo Cuti',
                        href: '/avana/saldo-cuti',
                    },
                    // Same page linked twice in the menu: listed once.
                    { id: 'cuti-dupe', label: 'Cuti', href: '/avana/cuti' },
                ],
            },
        ],
    },
];

test('flattens only openable leaves, once each, with their parent menu', () => {
    const features = lib.flattenFeatures(nav);

    assert.deepEqual(
        features.map((f) => f.href),
        [
            '/avana',
            '/avana/absensi',
            '/avana/absensi/kebijakan',
            '/avana/cuti',
            '/avana/saldo-cuti',
        ],
    );
    assert.equal(features[0].group, 'Menu');
    assert.equal(features[1].parent, 'Kehadiran');
    // A child without its own icon borrows the parent's.
    assert.equal(features[1].icon, 'fingerprint');
});

test('matches every word across label, parent and group, label hits first', () => {
    const features = lib.flattenFeatures(nav);

    assert.deepEqual(
        lib.searchFeatures(features, 'cuti').map((f) => f.label),
        ['Cuti & Lembur', 'Saldo Cuti'],
    );
    assert.deepEqual(
        lib.searchFeatures(features, 'kehadiran kebijakan').map((f) => f.label),
        ['Kebijakan Absensi'],
    );
    assert.deepEqual(lib.searchFeatures(features, 'gaji'), []);
});

test('shows menu groups when idle and one ranked list while searching', () => {
    const features = lib.flattenFeatures(nav);

    assert.deepEqual(
        lib.sectionFeatures(features, '').map((s) => s.group),
        ['Menu', 'Manajemen', 'Payroll'],
    );
    assert.deepEqual(
        lib
            .sectionFeatures(lib.searchFeatures(features, 'absen'), 'absen')
            .map((s) => s.group),
        ['Hasil'],
    );
    assert.deepEqual(lib.sectionFeatures([], 'zzz'), []);
});
