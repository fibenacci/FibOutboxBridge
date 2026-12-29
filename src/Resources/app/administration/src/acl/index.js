Shopware.Service('privileges').addPrivilegeMappingEntry({
    category: 'permissions',
    parent: 'settings',
    key: 'fib_outbox',
    roles: {
        viewer: {
            privileges: [
                'fib_outbox_event:read',
                'fib_outbox_destination:read',
            ],
            dependencies: [],
        },
        editor: {
            privileges: [
                'fib_outbox_destination:create',
                'fib_outbox_destination:update',
                'fib_outbox_destination:delete',
            ],
            dependencies: ['fib_outbox.viewer'],
        },
    },
});
