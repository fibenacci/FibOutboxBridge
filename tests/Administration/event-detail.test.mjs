import assert from 'node:assert/strict';
import { test } from 'node:test';
import { installShopware, instantiate } from './shopware.mjs';

const components = installShopware();
const page = '../../src/Resources/app/administration/src/module/fib-outbox-bridge/page';
await import(`${page}/fib-outbox-event-detail/index.js`);
const definition = components['fib-outbox-event-detail'];

const delivery = (overrides = {}) => ({
    id: 'd-1',
    destinationKey: 'erp',
    destinationName: 'ERP system',
    status: 'published',
    attempts: 0,
    availableAt: '2026-12-28T10:00:00+00:00',
    httpStatus: null,
    remoteId: null,
    lastError: null,
    ...overrides,
});

function eventDetail(overrides = {}) {
    return instantiate(definition, { eventId: 'e-1', ...overrides });
}

test('loading shows the event and its deliveries from the response body', async () => {
    const detail = eventDetail({
        repositoryFactory: { create: () => ({ get: (id) => Promise.resolve({ id, eventName: 'checkout.order.placed' }) }) },
        fibOutboxActionService: { getEventDeliveries: () => Promise.resolve({ data: [delivery()] }) },
    });

    await detail.load();

    assert.equal(detail.event.id, 'e-1');
    assert.equal(detail.deliveries.length, 1);
    assert.equal(detail.isLoading, false);
});

test('a failed load shows an error and ends the loading state', async () => {
    const detail = eventDetail({
        repositoryFactory: { create: () => ({ get: () => Promise.reject(new Error('gone')) }) },
        fibOutboxActionService: { getEventDeliveries: () => Promise.resolve({ data: [] }) },
    });

    await detail.load();

    assert.deepEqual(detail.notifications.map((notification) => notification.type), ['error']);
    assert.equal(detail.isLoading, false);
});

test('only a delivery that failed for good offers sending again', () => {
    const detail = eventDetail();

    assert.equal(detail.canRequeue(delivery({ status: 'dead' })), true);
    assert.equal(detail.canRequeue(delivery({ status: 'failed' })), false);
    assert.equal(detail.canRequeue(delivery({ status: 'published' })), false);
});

test('sending again names the destination and reloads the deliveries', async () => {
    const calls = [];
    const detail = eventDetail({
        load: () => calls.push('load'),
        fibOutboxActionService: {
            requeueDelivery: (id) => {
                calls.push(`requeue ${id}`);

                return Promise.resolve();
            },
        },
    });

    await detail.requeue(delivery({ status: 'dead' }));

    assert.deepEqual(calls, ['requeue d-1', 'load']);
    assert.match(detail.notifications[0].message, /requeueSuccess \{"destination":"ERP system"\}/);
    assert.equal(detail.requeueingId, null);
});

test('a delivery that is no longer dead is explained instead of reported as a plain error', async () => {
    const answer = (status) => eventDetail({
        load: () => {},
        fibOutboxActionService: { requeueDelivery: () => Promise.reject({ response: { status } }) },
    });

    const conflict = answer(409);
    await conflict.requeue(delivery({ status: 'dead' }));
    assert.match(conflict.notifications[0].message, /requeueConflict$/);

    const broken = answer(500);
    await broken.requeue(delivery({ status: 'dead' }));
    assert.match(broken.notifications[0].message, /requeueError$/);
});

test('the answer of a destination shows what is known of it', () => {
    const detail = eventDetail();

    assert.equal(detail.answer(delivery({ httpStatus: 202, remoteId: 'req-1' })), 'HTTP 202 · req-1');
    assert.equal(detail.answer(delivery({ httpStatus: 503 })), 'HTTP 503');
    assert.equal(detail.answer(delivery()), '—');
});

test('a destination is shown by its name, or by its key once it was deleted', () => {
    const detail = eventDetail();

    assert.equal(detail.destinationLabel(delivery()), 'ERP system');
    assert.equal(detail.destinationLabel(delivery({ destinationName: null })), 'erp');
});

test('a next attempt is shown only while the delivery is still due', () => {
    const detail = eventDetail();

    assert.equal(detail.nextAttempt(delivery({ status: 'failed' })), 'date:2026-12-28T10:00:00+00:00');
    assert.equal(detail.nextAttempt(delivery({ status: 'dead' })), '—');
});

test('errors list the deliveries that still carry one, not the delivered ones', () => {
    const detail = eventDetail();
    detail.deliveries = [
        delivery({ id: 'a', status: 'dead', lastError: 'HTTP 422' }),
        delivery({ id: 'b', status: 'published', lastError: 'old' }),
        delivery({ id: 'c', status: 'failed', lastError: 'timeout' }),
        delivery({ id: 'd', status: 'pending' }),
    ];

    assert.deepEqual(detail.failures.map((failed) => failed.id), ['a', 'c']);
});
