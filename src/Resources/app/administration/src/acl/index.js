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
                'fib_outbox_route:read',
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
                'fib_outbox_route:create',
                'fib_outbox_route:update',
                'fib_outbox_route:delete',
            ],
            dependencies: ['fib_outbox.viewer'],
        },
    },
});
