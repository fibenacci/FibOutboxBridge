Shopware.Service('privileges').addPrivilegeMappingEntry({
    category: 'permissions',
    parent: 'settings',
    key: 'fib_outbox',
    roles: {
        viewer: {
            privileges: [
                'fib_outbox_event:read',
                'fib_outbox_destination:read',
                'fib_outbox_target:read',
            ],
            dependencies: [],
        },
        editor: {
            privileges: [
                'fib_outbox_destination:create',
                'fib_outbox_destination:update',
                'fib_outbox_destination:delete',
                'fib_outbox_target:create',
                'fib_outbox_target:update',
                'fib_outbox_target:delete',
            ],
            dependencies: ['fib_outbox.viewer'],
        },
    },
});
