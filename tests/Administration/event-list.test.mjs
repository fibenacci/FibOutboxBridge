import assert from 'node:assert/strict';
import { test } from 'node:test';
import { installShopware, instantiate } from './shopware.mjs';

const components = installShopware();
const page = '../../src/Resources/app/administration/src/module/fib-outbox-bridge/page';
await import(`${page}/fib-outbox-event-list/index.js`);
const definition = components['fib-outbox-event-list'];

function eventList(overrides = {}) {
    return instantiate(definition, {
        refreshAll: () => Promise.resolve(),
        loadItems: () => Promise.resolve(),
        ...overrides,
    });
}

test('a delivery run reports the counts from the response body', async () => {
    const list = eventList({
        fibOutboxActionService: { dispatch: () => Promise.resolve({ data: { published: 4, retried: 2, dead: 1 } }) },
    });

    await list.runDispatchBatch();

    assert.equal(list.notifications.length, 1);
    assert.equal(list.notifications[0].type, 'success');
    assert.match(list.notifications[0].message, /"published":4,"retried":2,"dead":1/);
    assert.equal(list.actionLoading.dispatch, false);
});

test('a failed delivery run shows an error and frees the buttons', async () => {
    const list = eventList({
        fibOutboxActionService: { dispatch: () => Promise.reject(new Error('down')) },
    });

    await list.runDispatchBatch();

    assert.deepEqual(list.notifications.map((notification) => notification.type), ['error']);
    assert.equal(list.isAnyActionLoading, false);
});

test('buttons are blocked while an action runs', () => {
    const list = eventList({
        fibOutboxActionService: { dispatch: () => new Promise(() => {}) },
    });

    list.runDispatchBatch();

    assert.equal(list.isAnyActionLoading, true);
});

test('confirming runs the chosen action once and closes the dialog', async () => {
    const calls = [];
    const list = eventList({
        fibOutboxActionService: {
            resetStuck: () => {
                calls.push('resetStuck');

                return Promise.resolve({ data: { reset: 3 } });
            },
            requeueDead: () => {
                calls.push('requeueDead');

                return Promise.resolve({ data: { requeued: 7 } });
            },
        },
    });

    list.confirmAction = 'requeueDead';
    await list.onConfirmAction();

    assert.deepEqual(calls, ['requeueDead']);
    assert.equal(list.confirmAction, null);
    assert.match(list.notifications[0].message, /"count":7/);
});

test('sorting the same column again flips the direction, a new column starts ascending', () => {
    const list = eventList();

    list.onSortColumn({ dataIndex: 'occurredAt' });
    assert.deepEqual([list.sortBy, list.sortDirection], ['occurredAt', 'ASC']);

    list.onSortColumn({ dataIndex: 'occurredAt' });
    assert.equal(list.sortDirection, 'DESC');

    list.onSortColumn({ dataIndex: 'attempts' });
    assert.deepEqual([list.sortBy, list.sortDirection], ['attempts', 'ASC']);
});

test('changing the filters starts again on the first page', () => {
    const list = eventList();
    list.page = 4;

    list.updateCriteria([{ type: 'equals', field: 'status', value: 'dead' }]);

    assert.equal(list.page, 1);
    assert.equal(list.buildCriteria().filters.length, 1);
});

test('the overview shows one tile per status, problems before successes', () => {
    const list = eventList();
    list.counts = { pending: 1, processing: 2, failed: 3, dead: 4, published: 5 };

    assert.deepEqual(
        list.summaryTiles.map((tile) => [tile.status, tile.value]),
        [['pending', 1], ['processing', 2], ['failed', 3], ['dead', 4], ['published', 5]],
    );
});

test('the age of the oldest waiting event is given in the largest fitting unit', () => {
    const list = eventList();
    const label = (seconds) => {
        list.lagSeconds = seconds;

        return list.lagLabel;
    };

    assert.equal(label(null), 'fib-outbox-bridge.list.summary.lagNone');
    assert.match(label(45), /lagSeconds \{"count":45\}/);
    assert.match(label(125), /lagMinutes \{"count":2\}/);
    assert.match(label(7300), /lagHours \{"count":2\}/);
});

test('every status has a translated label and a colour, unknown ones stay neutral', () => {
    const list = eventList();

    assert.equal(list.statusLabel('dead'), 'fib-outbox-bridge.list.status.dead');
    assert.equal(list.statusVariant('dead'), 'danger');
    assert.equal(list.statusVariant('failed'), 'warning');
    assert.equal(list.statusVariant('something-new'), 'neutral');
});

test('a next attempt is only shown for events that are still due', () => {
    const list = eventList();

    assert.equal(list.isWaiting({ status: 'failed' }), true);
    assert.equal(list.isWaiting({ status: 'pending' }), true);
    assert.equal(list.isWaiting({ status: 'published' }), false);
    assert.equal(list.isWaiting({ status: 'dead' }), false);
});

test('the grid offers no column the template cannot render', () => {
    const properties = eventList().columns.map((column) => column.property);

    assert.deepEqual(
        properties,
        ['status', 'eventName', 'aggregateId', 'attempts', 'occurredAt', 'availableAt', 'lastError'],
    );
});
