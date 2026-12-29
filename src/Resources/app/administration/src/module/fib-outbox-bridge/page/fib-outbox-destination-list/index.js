import template from './fib-outbox-destination-list.html.twig';
import './fib-outbox-destination-list.scss';

const { Component, Context, Data, Mixin } = Shopware;
const { Criteria } = Data;

const SECRET_FIELD_PARTS = ['password', 'passphrase', 'secret', 'token', 'apikey', 'privatekey', 'accesskey'];
const emptyDraft = () => ({ name: '', technicalName: '', type: '', isActive: true, config: {} });

Component.register('fib-outbox-destination-list', {
    template,

    inject: ['repositoryFactory', 'fibOutboxActionService', 'acl'],

    mixins: [
        Mixin.getByName('notification'),
    ],

    data() {
        return {
            isLoading: false,
            isSaving: false,
            destinations: [],
            destinationTypes: [],
            showModal: false,
            draft: emptyDraft(),
            editingId: null,
        };
    },

    metaInfo() {
        return {
            title: this.$createTitle(),
        };
    },

    computed: {
        destinationRepository() {
            return this.repositoryFactory.create('fib_outbox_destination');
        },

        canEdit() {
            return this.acl.can('fib_outbox.editor');
        },

        columns() {
            return [
                { property: 'name', label: this.$tc('fib-outbox-bridge.destinations.columns.name'), primary: true, allowResize: true },
                { property: 'technicalName', label: this.$tc('fib-outbox-bridge.destinations.columns.technicalName') },
                { property: 'type', label: this.$tc('fib-outbox-bridge.destinations.columns.type') },
                { property: 'isActive', label: this.$tc('fib-outbox-bridge.destinations.columns.isActive'), align: 'center' },
            ];
        },

        typeOptions() {
            return this.destinationTypes.map((definition) => ({ value: definition.type, label: this.typeLabel(definition.type) }));
        },

        isEditing() {
            return this.editingId !== null;
        },

        modalTitle() {
            return this.$tc(`fib-outbox-bridge.destinations.modal.${this.isEditing ? 'editTitle' : 'createTitle'}`);
        },

        configFields() {
            const type = this.draft.type;
            const fields = this.destinationTypes.find((definition) => definition.type === type)?.configFields ?? [];
            const key = (field, part) => `fib-outbox-bridge.destinationTypes.${type}.fields.${field.name}.${part}`;

            return fields.map((field) => ({
                ...field,
                label: this.translated(key(field, 'label'), field.label),
                placeholder: this.translated(key(field, 'placeholder'), field.placeholder),
            }));
        },
    },

    watch: {
        'draft.type'(newType, oldType) {
            if (newType !== oldType) {
                this.draft.config = this.configForType(newType, this.draft.config);
            }
        },
    },

    created() {
        this.load();
    },

    methods: {
        load() {
            this.isLoading = true;

            const criteria = new Criteria(1, 500);
            criteria.addSorting(Criteria.sort('name', 'ASC'));

            return Promise.all([
                this.fibOutboxActionService.getDestinationTypes(),
                this.destinationRepository.search(criteria, Context.api),
            ]).then(([types, destinations]) => {
                this.destinationTypes = types.data;
                this.destinations = destinations;
            }).catch(() => {
                this.createNotificationError({ message: this.$tc('fib-outbox-bridge.destinations.notifications.loadError') });
            }).finally(() => {
                this.isLoading = false;
            });
        },

        /** A type ships its texts in English; a snippet under destinationTypes replaces them per language. */
        translated(key, fallback) {
            return this.$te(key) ? this.$tc(key) : fallback;
        },

        typeLabel(type) {
            const label = this.destinationTypes.find((definition) => definition.type === type)?.label ?? type;

            return this.translated(`fib-outbox-bridge.destinationTypes.${type}.label`, label);
        },

        openCreateModal() {
            const type = this.destinationTypes[0]?.type ?? '';

            this.editingId = null;
            this.draft = { ...emptyDraft(), type, config: this.configForType(type, {}) };
            this.showModal = true;
        },

        openEditModal(item) {
            this.editingId = item.id;
            this.draft = {
                name: item.name,
                technicalName: item.technicalName,
                type: item.type,
                isActive: item.isActive,
                config: this.configForType(item.type, item.config ?? {}),
            };
            this.showModal = true;
        },

        closeModal() {
            this.showModal = false;
            this.draft = emptyDraft();
            this.editingId = null;
        },

        save() {
            if (!this.draft.name || !this.draft.technicalName || !this.draft.type) {
                this.createNotificationError({ message: this.$tc('fib-outbox-bridge.destinations.notifications.incomplete') });

                return Promise.resolve();
            }

            const entity = this.isEditing
                ? this.destinations.find((item) => item.id === this.editingId)
                : this.destinationRepository.create(Context.api);

            Object.assign(entity, {
                name: this.draft.name,
                technicalName: this.draft.technicalName,
                type: this.draft.type,
                isActive: this.draft.isActive,
                config: this.configForType(this.draft.type, this.draft.config),
            });

            this.isSaving = true;

            return this.destinationRepository.save(entity, Context.api).then(() => {
                this.createNotificationSuccess({ message: this.$tc('fib-outbox-bridge.destinations.notifications.saved') });
                this.closeModal();

                return this.load();
            }).catch(() => {
                this.createNotificationError({ message: this.$tc('fib-outbox-bridge.destinations.notifications.saveError') });
            }).finally(() => {
                this.isSaving = false;
            });
        },

        /** Keeps the values of the fields the type has and drops the rest. */
        configForType(type, config) {
            const fields = this.destinationTypes.find((definition) => definition.type === type)?.configFields ?? [];

            return Object.fromEntries(fields.map((field) => [
                field.name,
                config[field.name] ?? field.default ?? (field.type === 'bool' ? false : ''),
            ]));
        },

        fieldHelpText(field) {
            const name = field.name.toLowerCase().replaceAll('_', '');

            return SECRET_FIELD_PARTS.some((part) => name.includes(part))
                ? this.$tc('fib-outbox-bridge.destinations.fields.secretHelp')
                : field.helpText ?? '';
        },
    },
});
