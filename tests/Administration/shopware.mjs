/**
 * Minimal stand-in for the administration's global: it records what a module registers,
 * so a component's logic can be called without mounting it.
 */
export function installShopware() {
    const components = {};

    class Criteria {
        constructor(page, limit) {
            this.page = page;
            this.limit = limit;
            this.filters = [];
            this.sortings = [];
        }

        addFilter(filter) {
            this.filters.push(filter);
        }

        addSorting(sorting) {
            this.sortings.push(sorting);
        }

        static equals(field, value) {
            return { type: 'equals', field, value };
        }

        static sort(field, order) {
            return { field, order };
        }
    }

    globalThis.Shopware = {
        Component: { register: (name, definition) => { components[name] = definition; } },
        Context: { api: {} },
        Data: { Criteria },
        Mixin: { getByName: (name) => name },
        Service: () => ({ mergeWithStoredFilters: (key, criteria) => Promise.resolve(criteria) }),
        Utils: { format: { date: (value) => `date:${value}` } },
    };

    return components;
}

/** A component instance without Vue: data, methods and computed bound to one object. */
export function instantiate(definition, overrides = {}) {
    const notifications = [];
    const instance = {
        ...definition.data(),
        $te: () => false,
        $tc: (key, count, parameters) => (parameters ? `${key} ${JSON.stringify(parameters)}` : key),
        createNotificationSuccess: (notification) => notifications.push({ type: 'success', ...notification }),
        createNotificationError: (notification) => notifications.push({ type: 'error', ...notification }),
        acl: { can: () => true },
        $createTitle: () => '',
        notifications,
        ...overrides,
    };

    Object.entries(definition.methods).forEach(([name, method]) => {
        instance[name] = instance[name] ?? method.bind(instance);
    });
    Object.entries(definition.computed).forEach(([name, getter]) => {
        Object.defineProperty(instance, name, { get: getter.bind(instance), configurable: true });
    });

    return instance;
}
