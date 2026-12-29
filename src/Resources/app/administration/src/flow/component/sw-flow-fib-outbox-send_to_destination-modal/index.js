import template from './sw-flow-fib-outbox-send_to_destination-modal.html.twig';

const {Criteria} = Shopware.Data;

export default {
    template,

    inject: ['repositoryFactory'],

    props: {
        sequence: {
            type: Object,
            required: true,
            default: () => ({}),
        },
    },

    data() {
        return {
            config: {
                destinationId: null,
                oncePerSubject: false,
            },
            destinations: [],
            isLoading: false,
            error: {
                destinationId: null,
            },
        };
    },

    computed: {
        destinationOptions() {
            return this.destinations.map((destination) => ({
                value: destination.id,
                label: `${destination.name} (${destination.technicalName})`,
            }));
        },

        destinationRepository() {
            return this.repositoryFactory.create('fib_outbox_destination');
        },
    },

    created() {
        this.hydrateConfig();
        this.loadDestinations();
    },

    methods: {
        hydrateConfig() {
            const existingConfig = this.sequence?.config ?? {};

            this.config = {
                destinationId: existingConfig?.destinationId ?? null,
                oncePerSubject: existingConfig?.oncePerSubject === true,
            };
        },

        loadDestinations() {
            this.isLoading = true;

            const criteria = new Criteria(1, 250);
            criteria.addFilter(Criteria.equals('isActive', true));
            criteria.addSorting(Criteria.sort('name', 'ASC'));

            return this.destinationRepository.search(criteria, Shopware.Context.api).then((result) => {
                this.destinations = result;
            }).finally(() => {
                this.isLoading = false;
            });
        },

        onClose() {
            this.$emit('modal-close');
        },

        onSave() {
            const destination = this.destinations.find((candidate) => candidate.id === this.config.destinationId);

            this.error.destinationId = destination ? null : {};

            if (!destination) {
                return;
            }

            this.$emit('process-finish', {
                ...this.sequence,
                config: {
                    destinationType: destination.type,
                    destinationId: destination.id,
                    destinationLabel: destination.name,
                    destinationTechnicalName: destination.technicalName,
                    oncePerSubject: this.config.oncePerSubject === true,
                },
            });
        },
    },
};
