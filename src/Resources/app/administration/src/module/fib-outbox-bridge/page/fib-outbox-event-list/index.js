import template from './fib-outbox-event-list.html.twig';
import './fib-outbox-event-list.scss';

const { Component, Context, Data, Mixin } = Shopware;
const { Criteria } = Data;

const STATUSES = ['pending', 'processing', 'failed', 'dead', 'published'];

const STATUS_VARIANTS = {
    pending: 'info',
    processing: 'warning',
    failed: 'warning',
    dead: 'danger',
    published: 'success',
};

Component.register('fib-outbox-event-list', {
    template,

    inject: [
        'repositoryFactory',
        'fibOutboxActionService',
        'filterFactory',
        'acl',
    ],

    mixins: [
        Mixin.getByName('notification'),
    ],

    data() {
        return {
            repository: null,
            items: [],
            total: 0,
            page: 1,
            limit: 25,
            sortBy: 'occurredAt',
            sortDirection: 'DESC',
            isLoading: false,
            filterCriteria: [],
            defaultFilters: [
                'status-filter',
                'event-name-filter',
                'aggregate-type-filter',
                'aggregate-id-filter',
                'occurred-at-filter',
            ],
            storeKey: 'grid.filter.fib.outbox.event',
            activeFilterNumber: 0,
            counts: {
                pending: 0,
                processing: 0,
                failed: 0,
                dead: 0,
                published: 0,
            },
            lagSeconds: null,
            confirmAction: null,
            actionLoading: {
                dispatch: false,
                resetStuck: false,
                requeueDead: false,
            },
        };
    },

    metaInfo() {
        return {
            title: this.$createTitle(),
        };
    },

    computed: {
        canEdit() {
            return this.acl.can('fib_outbox.editor');
        },

        isAnyActionLoading() {
            return Object.values(this.actionLoading).some(Boolean);
        },

        summaryTiles() {
            return STATUSES.map((status) => ({
                status,
                value: this.counts[status],
                label: this.$tc(`fib-outbox-bridge.list.summary.${status}`),
            }));
        },

        lagLabel() {
            if (this.lagSeconds === null) {
                return this.$tc('fib-outbox-bridge.list.summary.lagNone');
            }

            if (this.lagSeconds < 60) {
                return this.$tc('fib-outbox-bridge.list.summary.lagSeconds', 0, { count: this.lagSeconds });
            }

            if (this.lagSeconds < 3600) {
                return this.$tc('fib-outbox-bridge.list.summary.lagMinutes', 0, {
                    count: Math.floor(this.lagSeconds / 60),
                });
            }

            return this.$tc('fib-outbox-bridge.list.summary.lagHours', 0, {
                count: Math.floor(this.lagSeconds / 3600),
            });
        },

        columns() {
            const column = (property, options = {}) => ({
                property,
                dataIndex: property,
                label: this.$tc(`fib-outbox-bridge.list.columns.${property}`),
                sortable: true,
                ...options,
            });

            return [
                column('status', { width: '170px' }),
                column('eventName', { primary: true }),
                column('aggregateId', { sortable: false }),
                column('attempts', { align: 'right', width: '110px' }),
                column('occurredAt', { width: '170px' }),
                column('availableAt', { width: '170px' }),
                column('lastError', { sortable: false }),
            ];
        },

        listFilterOptions() {
            const stringFilter = (property) => ({
                property,
                type: 'string-filter',
                label: this.$tc(`fib-outbox-bridge.list.filters.${property}`),
                placeholder: this.$tc(`fib-outbox-bridge.list.filters.${property}`),
                criteriaFilterType: 'contains',
            });

            return {
                'status-filter': {
                    property: 'status',
                    type: 'multi-select-filter',
                    label: this.$tc('fib-outbox-bridge.list.columns.status'),
                    placeholder: this.$tc('fib-outbox-bridge.list.columns.status'),
                    options: STATUSES.map((status) => ({ label: this.statusLabel(status), value: status })),
                },
                'event-name-filter': stringFilter('eventName'),
                'aggregate-type-filter': stringFilter('aggregateType'),
                'aggregate-id-filter': stringFilter('aggregateId'),
                'occurred-at-filter': {
                    property: 'occurredAt',
                    label: this.$tc('fib-outbox-bridge.list.columns.occurredAt'),
                    dateType: 'datetime-local',
                    fromFieldLabel: null,
                    toFieldLabel: null,
                    showTimeframe: true,
                },
            };
        },

        listFilters() {
            return this.filterFactory.create('fib_outbox_event', this.listFilterOptions);
        },
    },

    created() {
        this.repository = this.repositoryFactory.create('fib_outbox_event');
        this.refreshAll();
    },

    methods: {
        buildCriteria() {
            const criteria = new Criteria(this.page, this.limit);
            criteria.addSorting(Criteria.sort(this.sortBy, this.sortDirection));
            this.filterCriteria.forEach((filter) => criteria.addFilter(filter));

            return criteria;
        },

        loadItems() {
            this.isLoading = true;

            return Shopware.Service('filterService')
                .mergeWithStoredFilters(this.storeKey, this.buildCriteria())
                .then((criteria) => {
                    this.activeFilterNumber = criteria.filters.length;

                    return this.repository.search(criteria, Context.api);
                })
                .then((result) => {
                    this.items = result;
                    this.total = result.total;
                })
                .catch(() => {
                    this.createNotificationError({
                        message: this.$tc('fib-outbox-bridge.list.notifications.loadError'),
                    });
                })
                .finally(() => {
                    this.isLoading = false;
                });
        },

        loadSummary() {
            const counts = STATUSES.map((status) => this.countByStatus(status));

            return Promise.all([...counts, this.loadLagSeconds()]).then((results) => {
                this.lagSeconds = results.pop();
                this.counts = Object.fromEntries(STATUSES.map((status, index) => [status, results[index]]));
            }).catch(() => {
                this.createNotificationError({
                    message: this.$tc('fib-outbox-bridge.list.notifications.summaryError'),
                });
            });
        },

        countByStatus(status) {
            const criteria = new Criteria(1, 1);
            criteria.addFilter(Criteria.equals('status', status));

            return this.repository.search(criteria, Context.api).then((result) => result.total ?? 0);
        },

        loadLagSeconds() {
            const criteria = new Criteria(1, 1);
            criteria.addFilter(Criteria.equals('status', 'pending'));
            criteria.addSorting(Criteria.sort('occurredAt', 'ASC'));

            return this.repository.search(criteria, Context.api).then((result) => {
                const occurredAt = new Date(result.first()?.occurredAt).getTime();

                return Number.isNaN(occurredAt) ? null : Math.max(0, Math.floor((Date.now() - occurredAt) / 1000));
            });
        },

        refreshAll() {
            return Promise.all([this.loadItems(), this.loadSummary()]);
        },

        onRefresh() {
            this.refreshAll();
        },

        onPageChange({ page, limit }) {
            this.page = page;
            this.limit = limit;
            this.loadItems();
        },

        onSortColumn(column) {
            const sortBy = column.dataIndex;

            this.sortDirection = this.sortBy === sortBy && this.sortDirection === 'ASC' ? 'DESC' : 'ASC';
            this.sortBy = sortBy;
            this.loadItems();
        },

        updateCriteria(criteria) {
            this.filterCriteria = Array.isArray(criteria) ? criteria : [];
            this.page = 1;
            this.loadItems();
        },

        onConfirmAction() {
            const action = this.confirmAction;
            this.confirmAction = null;

            return action === 'resetStuck' ? this.runResetStuck() : this.runRequeueDead();
        },

        runAction(name, request, successParameters) {
            this.actionLoading[name] = true;

            return request().then((response) => {
                this.createNotificationSuccess({
                    message: this.$tc(
                        `fib-outbox-bridge.list.notifications.${name}Success`,
                        0,
                        successParameters(response.data),
                    ),
                });

                return this.refreshAll();
            }).catch(() => {
                this.createNotificationError({
                    message: this.$tc(`fib-outbox-bridge.list.notifications.${name}Error`),
                });
            }).finally(() => {
                this.actionLoading[name] = false;
            });
        },

        runDispatchBatch() {
            return this.runAction('dispatch', () => this.fibOutboxActionService.dispatch(this.limit), (data) => ({
                published: data.published ?? 0,
                retried: data.retried ?? 0,
                dead: data.dead ?? 0,
            }));
        },

        runResetStuck() {
            return this.runAction('resetStuck', () => this.fibOutboxActionService.resetStuck(), (data) => ({
                count: data.reset ?? 0,
            }));
        },

        runRequeueDead() {
            return this.runAction('requeueDead', () => this.fibOutboxActionService.requeueDead(this.limit), (data) => ({
                count: data.requeued ?? 0,
            }));
        },

        openRouting() {
            this.$router.push({ name: 'fib.outbox.bridge.routing' });
        },

        formatDate(value) {
            return value ? Shopware.Utils.format.date(value, {
                day: '2-digit',
                month: '2-digit',
                year: 'numeric',
                hour: '2-digit',
                minute: '2-digit',
            }) : '—';
        },

        statusLabel(status) {
            return this.$tc(`fib-outbox-bridge.list.status.${status}`);
        },

        statusVariant(status) {
            return STATUS_VARIANTS[status] ?? 'neutral';
        },

        isWaiting(item) {
            return item.status === 'pending' || item.status === 'failed';
        },

        shortText(value, max) {
            const text = String(value);

            return text.length <= max ? text : `${text.slice(0, max)}…`;
        },
    },
});
