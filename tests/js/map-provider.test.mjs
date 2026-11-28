import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { runInNewContext } from 'node:vm';
import ts from 'typescript';

function loadModule(requested, apiKey) {
    const source = readFileSync(
        new URL('../../resources/js/lib/map-provider.ts', import.meta.url),
        'utf8',
    )
        .replace('import.meta.env.VITE_MAP_PROVIDER', JSON.stringify(requested))
        .replace(
            'import.meta.env.VITE_GOOGLE_MAPS_API_KEY',
            JSON.stringify(apiKey),
        );
    const { outputText } = ts.transpileModule(source, {
        compilerOptions: { module: ts.ModuleKind.CommonJS },
    });
    const exports = {};

    runInNewContext(outputText, { exports });

    return exports;
}

test('defaults to Leaflet when no provider is configured', () => {
    assert.equal(loadModule(undefined, 'key').mapProvider, 'leaflet');
});

test('uses Google Maps only when requested and a key exists', () => {
    assert.equal(loadModule('google', 'key').mapProvider, 'google');
    assert.equal(loadModule(' Google ', 'key').mapProvider, 'google');
});

test('falls back to Leaflet when Google is requested without a key', () => {
    assert.equal(loadModule('google', undefined).mapProvider, 'leaflet');
    assert.equal(loadModule('google', '  ').mapProvider, 'leaflet');
});

test('treats explicit and unknown providers as Leaflet', () => {
    assert.equal(loadModule('leaflet', 'key').mapProvider, 'leaflet');
    assert.equal(loadModule('mapbox', 'key').mapProvider, 'leaflet');
});
