import assert from 'node:assert/strict';
import { test } from 'node:test';
import { installShopware, instantiate } from './shopware.mjs';

installShopware();
const component = '../../src/Resources/app/administration/src/flow/component';
const { default: definition } = await import(`${component}/sw-flow-fib-outbox-send_to_destination-modal/index.js`);

const destination = { id: 'dest-1', name: 'Google Ads', technicalName: 'google_ads', type: 'webhook' };

function modal(sequence = {}, overrides = {}) {
    const emitted = [];
    const instance = instantiate(definition, {
        sequence,
        destinations: [destination],
        $emit: (name, payload) => emitted.push({ name, payload }),
        ...overrides,
    });
    instance.emitted = emitted;

    return instance;
}

test('saving stores the chosen destination with its type and the once-per-subject choice', () => {
    const instance = modal({ id: 'seq-1' });
    instance.config = { destinationId: 'dest-1', oncePerSubject: true };

    instance.onSave();

    assert.deepEqual(instance.emitted, [{
        name: 'process-finish',
        payload: {
            id: 'seq-1',
            config: {
                destinationType: 'webhook',
                destinationId: 'dest-1',
                destinationLabel: 'Google Ads',
                destinationTechnicalName: 'google_ads',
                oncePerSubject: true,
            },
        },
    }]);
});

test('the list offers every active destination, whatever its type', async () => {
    let criteria = null;
    const instance = modal({}, {
        repositoryFactory: { create: () => ({ search: (given) => { criteria = given; return Promise.resolve([destination]); } }) },
    });

    await instance.loadDestinations();

    assert.deepEqual(criteria.filters, [{ type: 'equals', field: 'isActive', value: true }]);
    assert.deepEqual(instance.destinationOptions, [{ value: 'dest-1', label: 'Google Ads (google_ads)' }]);
    assert.equal(instance.isLoading, false);
});

test('reopening an action shows the destination and the switch as they were saved', () => {
    const instance = modal({ config: { destinationType: 'webhook', destinationId: 'dest-1', oncePerSubject: true } });

    instance.hydrateConfig();

    assert.deepEqual(instance.config, { destinationId: 'dest-1', oncePerSubject: true });
});

test('an action saved before the switch existed sends every run', () => {
    const instance = modal({ config: { destinationType: 'webhook', destinationId: 'dest-1' } });

    instance.hydrateConfig();

    assert.equal(instance.config.oncePerSubject, false);
});

test('saving without a destination, or with one that is gone, marks the field and stores nothing', () => {
    const empty = modal();
    empty.onSave();

    const gone = modal();
    gone.config = { destinationId: 'deleted', oncePerSubject: false };
    gone.onSave();

    assert.notEqual(empty.error.destinationId, null);
    assert.notEqual(gone.error.destinationId, null);
    assert.deepEqual([...empty.emitted, ...gone.emitted], []);
});
