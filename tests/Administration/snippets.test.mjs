import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';

const snippet = (locale) => JSON.parse(
    readFileSync(new URL(`../../src/Resources/app/administration/src/snippet/${locale}.json`, import.meta.url), 'utf8'),
);

function keys(node, prefix = '') {
    return Object.entries(node).flatMap(([key, value]) => (
        typeof value === 'object' ? keys(value, `${prefix}${key}.`) : [`${prefix}${key}`]
    ));
}

test('German and English offer the same texts', () => {
    assert.deepEqual(keys(snippet('de-DE')).sort(), keys(snippet('en-GB')).sort());
});
