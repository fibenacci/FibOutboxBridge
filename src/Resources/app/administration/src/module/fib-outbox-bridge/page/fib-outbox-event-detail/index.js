import template from './fib-outbox-event-detail.html.twig';
import './fib-outbox-event-detail.scss';
import { formatDateTime, isDue, statusVariant } from '../fib-outbox-status';

const { Component, Context, Mixin } = Shopware;

Component.register('fib-outbox-event-detail', {
    template,

    inject: [
        'repositoryFactory',
        'fibOutboxActionService',
        'acl',
    ],

    mixins: [
        Mixin.getByName('notification'),
    ],

    props: {
        eventId: {
            type: String,
            required: true,
        },
    },

    data() {
        return {
            event: null,
            deliveries: [],
            isLoading: false,
            requeueingId: null,
        };
    },

    metaInfo() {
        return {
            title: this.$createTitle(this.event?.eventName),
        };
    },

    computed: {
        canEdit() {
            return this.acl.can('fib_outbox.editor');
        },

        subject() {
            return [this.event?.aggregateType, this.event?.aggregateId].filter(Boolean).join(' ');
        },

        payload() {
            return JSON.stringify(this.event?.payload ?? {}, null, 2);
        },

        failures() {
            return this.deliveries.filter((delivery) => delivery.lastError && delivery.status !== 'published');
        },

        columns() {
            const column = (property, options = {}) => ({
                property,
                label: this.$tc(`fib-outbox-bridge.detail.columns.${property}`),
                sortable: false,
                ...options,
            });

            return [
                column('destination', { primary: true }),
                column('status', { width: '170px' }),
                column('attempts', { align: 'right', width: '110px' }),
                column('nextAttempt', { width: '170px' }),
                column('answer'),
                column('action', { align: 'right', width: '160px' }),
            ];
        },
    },

    watch: {
        eventId() {
            this.load();
        },
    },

    created() {
        this.load();
    },

    methods: {
        load() {
            this.isLoading = true;

            return Promise.all([
                this.repositoryFactory.create('fib_outbox_event').get(this.eventId, Context.api),
                this.fibOutboxActionService.getEventDeliveries(this.eventId),
            ]).then(([event, deliveries]) => {
                this.event = event;
                this.deliveries = deliveries.data;
            }).catch(() => {
                this.createNotificationError({
                    message: this.$tc('fib-outbox-bridge.detail.notifications.loadError'),
                });
            }).finally(() => {
                this.isLoading = false;
            });
        },

        requeue(delivery) {
            this.requeueingId = delivery.id;

            return this.fibOutboxActionService.requeueDelivery(delivery.id).then(() => {
                this.createNotificationSuccess({
                    message: this.$tc('fib-outbox-bridge.detail.notifications.requeueSuccess', 0, {
                        destination: this.destinationLabel(delivery),
                    }),
                });
            }).catch((error) => {
                const key = error?.response?.status === 409 ? 'requeueConflict' : 'requeueError';

                this.createNotificationError({
                    message: this.$tc(`fib-outbox-bridge.detail.notifications.${key}`),
                });
            }).finally(() => {
                this.requeueingId = null;

                return this.load();
            });
        },

        destinationLabel(delivery) {
            return delivery.destinationName || delivery.destinationKey;
        },

        /** What the destination said: its HTTP status and its own id for the request, as far as known. */
        answer(delivery) {
            const parts = [];

            if (delivery.httpStatus !== null) {
                parts.push(`HTTP ${delivery.httpStatus}`);
            }

            if (delivery.remoteId) {
                parts.push(delivery.remoteId);
            }

            return parts.length > 0 ? parts.join(' · ') : '—';
        },

        nextAttempt(delivery) {
            return isDue(delivery.status) ? formatDateTime(delivery.availableAt) : '—';
        },

        canRequeue(delivery) {
            return delivery.status === 'dead';
        },

        statusLabel(status) {
            return this.$tc(`fib-outbox-bridge.list.status.${status}`);
        },

        statusVariant,

        formatDate: formatDateTime,
    },
});
