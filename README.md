Warning!!! AI one-shot prototype. Work in progress. Demonstration of a vibe-coding experiment.
This case is absolutley overengineered! It's only available t understand the principle.  


# FibOutboxBridge

Transactional outbox for Shopware 6 with a Flow Builder action as the enqueue layer and a generic, extensible destination pipeline.

## Problem and Benefits

Without an outbox, a commit gap occurs:

1. State is stored in the DB (`COMMIT` successful)
2. External publishing happens afterward (webhook/MQ/etc.)
3. Publish fails (timeout, network issues, third-party down, deploy, crash)

Result: The Shopware state is changed, but downstream systems are inconsistent.

The outbox solves this by decoupling:

- Persistence first (event is safely stored in DB)
- Asynchronous delivery by worker
- Retry/backoff/dead-letter instead of event loss

Delivery semantics are **at-least-once**.  
For “exactly-once behavior,” the consumer needs idempotency (`eventId` dedupe).

## Enqueueing Once

An event may carry a dedupe key (`DomainEvent::create(..., dedupeKey: 'paid-order:' . $orderId)`).
A second event with the same key stores nothing; `enqueue()` returns `false`.
Events without a key are never deduplicated.
An event and its deliveries are stored in one transaction.

## Which Event Goes Where

There are two ways, and no routing table in between:

- **Flow Builder**, for everything Shopware offers as a trigger (order placed, payment paid, customer registered). Add the action "send to outbox destination" to a flow and pick the destination. No code. The event carries the ids the flow knows (order, customer, sales channel), never the entities, mail data or the context token; a destination loads what it needs when it sends. Switch on "send only once per order or customer" for anything that must not be reported twice, such as a paid order.
- **Code**, for an event of your own. Name the destinations by their technical name:

```php
$this->connection->transactional(function (): void {
    // ... change your data ...
    $this->outbox->enqueue(
        DomainEvent::create('acme.stock.changed', 'product', $productId, ['productId' => $productId]),
        'erp',
    );
});
```

`Outbox::enqueue()` throws `UnknownDestinationException` when a name is not an active destination, and stores nothing then.

## Target Architecture

`Flow Action -> Outbox -> Worker -> Destination Strategy -> Status/Retry/Observability`

Concretely:

1. Flow uses action `action.fib.outbox.send.to.destination`
2. Action writes to `fib_outbox_event` + `fib_outbox_delivery`
3. Dispatcher claims deliveries with locking
4. Strategy publishes to destination
5. Status is updated (`pending|processing|failed|published|dead`)

Important:

- `event_name` in the outbox is the triggering business event (e.g. `checkout.order.placed`)
- the enqueue action is stored as metadata (`meta.source`)

## Core Components

- `fib_outbox_event`: event persistence
- `fib_outbox_delivery`: delivery attempts per destination
- `fib_outbox_destination`: destination definitions
- `OutboxDispatcher`: claim/retry/backoff/dead-letter
- `OutboxTargetPublisher`: delegates to strategy registry
- `OutboxDestinationStrategyRegistry`: dynamic destination types

## Flow Builder Integration

- Action: `action.fib.outbox.send.to.destination`
- Configuration in action:
  - `destinationType`
  - `destinationId`
- No global single webhook anymore

## Destination Strategies (Extensible)

Strategies are registered via interface + service tag.

- Interface: `OutboxDestinationStrategyInterface`
- Registry: `OutboxDestinationStrategyRegistry`
- Tag: `fib_outbox.destination_strategy`

Built-in types:

- `webhook`
- `messenger`
- `flow`
- `sftp`
- `centrifugo`
- `null`

`webhook` treats HTTP 4xx as permanent (no retry), except 408, 425 and 429.

### Add a New Destination

`publish()` returns a `DeliveryResult` with what the destination answered: the HTTP status, the receiver's own id for the request and free delivery details. It is stored with the delivery (`http_status`, `remote_id`, `details`), so a delivery can be traced on the receiving side. Keep payload and personal data out of the details. A failure that had an HTTP answer is thrown as `DeliveryFailedException` (retried) or `PermanentDeliveryException` (not retried), both of which take the status.

1. Implement class: `OutboxDestinationStrategyInterface`
2. Implement `getType()`, `getLabel()`, `getConfigFields()`, `validateConfig()`, `publish()`
   - throw `PermanentDeliveryException` from `publish()` when repeating cannot succeed (rejected payload, missing permission); any other exception is retried
3. Register service in `services.xml` and tag it with `fib_outbox.destination_strategy`

This makes the type and config fields appear automatically in Admin destination management and available in the dispatcher.

## Notes on `sftp` and `centrifugo`

- `sftp` runs via Flysystem and is optional: the type only exists when `league/flysystem-sftp-v3` is installed (`composer require league/flysystem-sftp-v3`). Without it the type is missing in the administration, and deliveries to an existing sftp destination are retried and end `dead`.
- `centrifugo` uses the HTTP API (`apiUrl`, `apiKey`, `channel`) via Guzzle.
- `webhook` and `centrifugo` give up on a destination after 5 seconds without a connection or 10 seconds in total. Override the container parameters `fib_outbox.http_client.connect_timeout` and `fib_outbox.http_client.timeout` to change that. A timeout is retried like any other failure.

## Credential Security (New)

Secrets should not be stored as plain text in destination config.

The plugin therefore resolves credential references at runtime:

- `env:MY_SECRET_ENV`
- `file:/run/secrets/my_secret`

Mechanism:

1. Destination config can contain `*Ref` fields (e.g. `apiKeyRef`, `passwordRef`, `privateKeyRef`)
2. `OutboxCredentialResolver` replaces these values with real secrets during dispatch
3. Strategy only receives the resolved value (`apiKey`, `password`, `privateKey`)
4. Admin/API reads mask secret fields as `********`
5. On save, mask placeholders are mapped back server-side to existing secret values (no overwrite with `********`)

Production recommendation:

- Provide secrets via Docker/K8s secret + `env:`/`file:` reference
- Use direct secret fields only for local development

## Integrity Layer in Flow Builder

For terminal failures, `fib.outbox.delivery.failed` is triggered.  
This allows flows to react to integrity issues (alert, ticket, fallback process).

Additionally for flow targets:

- `fib.outbox.forwarded`

## Dispatch and Status

Dispatcher flow:

1. Release locks that expired without a result (the worker died): counted as a failed attempt, due again at once, or `dead` on the last attempt
2. Claim due deliveries (the event shows `processing` while one of its deliveries is claimed)
3. Publish via matching strategy
4. Success -> `published`
5. Failure -> `failed` + `available_at` (backoff)
6. Max attempts reached -> `dead`
7. `PermanentDeliveryException` from the strategy -> `dead` at once, no retry

Event status is aggregated from delivery statuses.

## Delivery Guarantee

Delivery is at-least-once: an event is never lost, and in rare cases a destination receives a delivery twice (a worker dies, or the destination accepts the request but its answer never arrives). No outbox can rule that out, so the receiver has to drop repeats.

What the plugin does to keep repeats rare and harmless:

- A delivery is locked for one worker, and the lock is renewed right before it is sent. A delivery whose lock went to another worker is not sent.
- A result is stored only by the worker that still holds the lock.
- The lock lasts at least 30 seconds, longer than one HTTP delivery can take (10 seconds).
- `webhook` sends `Idempotency-Key` (and `X-Outbox-Delivery-Id`) with the delivery id, identical for every attempt of that delivery. Receivers should store the key and ignore a request whose key they have seen.

## Administration

Areas:

- Event monitoring (filters, status, lag, actions)
- Event detail: one row per destination with status, attempts, next attempt and the destination's answer; the full error text; "Send again" for a single delivery that failed for good
- Destination management (dynamic types and type-dependent config fields)

Permissions (Settings -> Users & permissions -> Roles, group "Outbox bridge"):

- `fib_outbox.viewer`: read events and destinations
- `fib_outbox.editor`: manage destinations; dispatch, reset and replay deliveries

No role gets either by default; administrators have full access. Destination configs can hold credential references, so grant `viewer` deliberately.

## Retention

The scheduled task deletes delivered events, with their deliveries, once they are older than `retentionDays` (plugin configuration, default 90; 0 keeps everything). Events that are still due or failed are kept, so nothing an operator still has to act on disappears.

## Uninstall

Uninstalling drops the five `fib_outbox_*` tables, unless the uninstall keeps user data (`bin/console plugin:uninstall FibOutboxBridge --keep-user-data`, or the switch in the administration).

## Local Shopware

To look at the administration module in a complete Shopware 6.6:

```bash
make shop-up        # http://localhost:8890/admin, user admin, password shopware (Dockware defaults)
make shop-install   # install and activate the plugin, build the administration
make shop-admin     # rebuild the administration after a change
make shop-down      # stop it and drop its data
```

The instance is a throwaway: it has its own database inside the container.

## CLI / Operations

- `fib:outbox:enqueue-test <destination>`: store a test event for the destination with that technical name
- `fib:outbox:dispatch`
- `fib:outbox:stats`
- `fib:outbox:reset-stuck`

Scheduled task dispatches regularly.
