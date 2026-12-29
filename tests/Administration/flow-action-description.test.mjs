import assert from 'node:assert/strict';
import { test } from 'node:test';
import { installShopware } from './shopware.mjs';

installShopware();
const callbacks = {};
const noop = () => {};
globalThis.Shopware.Service = () => ({
    addIcons: noop,
    addActionNames: noop,
    addActionGroupMapping: noop,
    addLabels: noop,
    addDescriptionCallbacks: (added) => Object.assign(callbacks, added),
});
await import('../../src/Resources/app/administration/src/flow/register-flow-actions.js');

const describe = (config) => callbacks['action.fib.outbox.send.to.destination']({
    sequence: { config },
    translator: { $tc: (key, count, parameters) => (parameters ? `${key} ${JSON.stringify(parameters)}` : key) },
});

test('the action is described by the name of its destination', () => {
    assert.equal(
        describe({ destinationLabel: 'ERP', destinationTechnicalName: 'erp', destinationType: 'webhook' }),
        'fib-outbox-bridge.flow.actions.description {"destination":"ERP"}',
    );
});

test('without a name the technical name stands in', () => {
    assert.equal(describe({ destinationTechnicalName: 'erp' }), 'fib-outbox-bridge.flow.actions.description {"destination":"erp"}');
});

test('an action without a destination says so', () => {
    assert.equal(describe({}), 'fib-outbox-bridge.flow.actions.descriptionMissing');
});
