import assert from 'node:assert/strict';
import { test } from 'node:test';
import { installShopware, instantiate } from './shopware.mjs';

const components = installShopware();
await import('../../src/Resources/app/administration/src/module/fib-outbox-bridge/page/fib-outbox-destination-list/index.js');
const definition = components['fib-outbox-destination-list'];

const types = [
    { type: 'webhook', label: 'Webhook', configFields: [{ name: 'url', type: 'url', label: 'URL' }] },
    { type: 'sftp', label: 'SFTP', configFields: [
        { name: 'host', type: 'text', label: 'Host' },
        { name: 'port', type: 'text', label: 'Port', default: 22 },
        { name: 'password', type: 'text', label: 'Password' },
        { name: 'passive', type: 'bool', label: 'Passive' },
    ] },
];
const erp = { id: 'd-1', name: 'ERP', technicalName: 'erp', type: 'webhook', isActive: true, config: { url: 'https://erp.test' } };

function page(overrides = {}) {
    const saved = [];
    const instance = instantiate(definition, {
        destinationTypes: types,
        destinations: [erp],
        repositoryFactory: { create: () => ({
            search: () => Promise.resolve([erp]),
            create: () => ({}),
            save: (entity) => { saved.push({ ...entity }); return Promise.resolve(); },
        }) },
        fibOutboxActionService: { getDestinationTypes: () => Promise.resolve({ data: types }) },
        ...overrides,
    });
    instance.saved = saved;

    return instance;
}

test('loading shows the destinations and the types from the response body', async () => {
    const instance = page({ destinationTypes: [], destinations: [] });

    await instance.load();

    assert.deepEqual(instance.destinations, [erp]);
    assert.equal(instance.destinationTypes.length, 2);
    assert.equal(instance.isLoading, false);
});

test('a failed load shows an error and ends the loading state', async () => {
    const instance = page({ fibOutboxActionService: { getDestinationTypes: () => Promise.reject(new Error('down')) } });

    await instance.load();

    assert.equal(instance.notifications[0].type, 'error');
    assert.equal(instance.isLoading, false);
});

test('the type column shows the label, and the raw type when the type is gone', () => {
    const instance = page();

    assert.equal(instance.typeLabel('webhook'), 'Webhook');
    assert.equal(instance.typeLabel('retired'), 'retired');
});

test('a new destination starts with the first type and its fields', () => {
    const instance = page();

    instance.openCreateModal();

    assert.equal(instance.showModal, true);
    assert.deepEqual(instance.draft, { name: '', technicalName: '', type: 'webhook', isActive: true, config: { url: '' } });
});

test('switching the type keeps only the fields of the new type, with their defaults', () => {
    const instance = page();

    assert.deepEqual(
        instance.configForType('sftp', { url: 'https://erp.test', host: 'files.test' }),
        { host: 'files.test', port: 22, password: '', passive: false },
    );
});

test('saving stores the draft and closes the dialog', async () => {
    const instance = page();
    instance.openCreateModal();
    Object.assign(instance.draft, { name: 'CRM', technicalName: 'crm', config: { url: 'https://crm.test', stray: 'x' } });

    await instance.save();

    assert.deepEqual(instance.saved, [{ name: 'CRM', technicalName: 'crm', type: 'webhook', isActive: true, config: { url: 'https://crm.test' } }]);
    assert.equal(instance.showModal, false);
    assert.equal(instance.notifications.at(-1).type, 'success');
});

test('saving without a name or technical name stores nothing', async () => {
    const instance = page();
    instance.openCreateModal();

    await instance.save();

    assert.deepEqual(instance.saved, []);
    assert.equal(instance.notifications[0].type, 'error');
    assert.equal(instance.showModal, true);
});

test('a secret field points to the reference fields', () => {
    const instance = page();

    assert.equal(instance.fieldHelpText({ name: 'password' }), 'fib-outbox-bridge.destinations.fields.secretHelp');
    assert.equal(instance.fieldHelpText({ name: 'api_key' }), 'fib-outbox-bridge.destinations.fields.secretHelp');
    assert.equal(instance.fieldHelpText({ name: 'host', helpText: 'Server name' }), 'Server name');
});

test('a snippet replaces the English texts a type ships', () => {
    const snippets = {
        'fib-outbox-bridge.destinationTypes.sftp.label': 'Dateiablage',
        'fib-outbox-bridge.destinationTypes.sftp.fields.host.label': 'Server',
    };
    const instance = page({ $te: (key) => key in snippets, $tc: (key) => snippets[key] ?? key });
    instance.draft = { type: 'sftp', config: {} };

    assert.equal(instance.typeLabel('sftp'), 'Dateiablage');
    assert.deepEqual(instance.typeOptions.map((option) => option.label), ['Webhook', 'Dateiablage']);
    assert.deepEqual(instance.configFields.map((field) => field.label), ['Server', 'Port', 'Password', 'Passive']);
});
