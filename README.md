# FibOutboxBridge

Reliable delivery of Shopware events to other systems.

When an order is paid, a customer registers or stock changes, other systems need to hear about it: an ERP, a CRM, an ad platform, a message queue. Calling them directly from Shopware loses the message whenever the other side is slow or down. This plugin stores every message in the shop database first and delivers it afterwards, with retries, until the other side has it or an operator is told that it failed.

- Works with Shopware 6.6.10 and 6.7.
- Configured in the Flow Builder; no code needed for Shopware's own events.
- Extensible with your own destination types.

## What It Is Good For

| You want to | Without the plugin | With the plugin |
|---|---|---|
| Report paid orders to an ad platform (offline conversions) | A timeout during payment loses the conversion for good | Stored when the payment arrives, sent once per order, retried for days |
| Push orders to an ERP or fulfilment service | The ERP is down for maintenance and orders go missing | Orders wait in the outbox and arrive when the ERP is back |
| Sync customers to a CRM or newsletter tool | A failed call is only visible in a log file | Every delivery is listed with its status and the receiver's answer |
| Feed a message queue or event bus | Publishing and saving can disagree after a crash | The message is stored in the same transaction as the data |
| Notify several systems about the same event | One slow receiver blocks or fails the others | One delivery per destination, each with its own retries |
| Call an API with a rate limit | Bursts are rejected and lost | Rejected calls are retried later with growing delays |

It is the wrong tool when the customer waits for the answer (payment authorisation, live stock check, shipping rates). Those calls have to happen during the request.

## How It Works

```mermaid
%%{init: {'theme':'dark', 'flowchart': {'nodeSpacing': 55, 'rankSpacing': 70, 'padding': 18}, 'themeVariables': {'edgeLabelBackground': '#1e293b'}}}%%
flowchart TB
  %% AA: white text on fills >=4.5:1; bright borders >=3:1 on dark.
  %% ratios: src green white ~5:1 · box blue white ~5.8:1 · wrk amber dark ~8:1 · ext slate white ~7.5:1 · adm violet white ~5.7:1
  classDef src fill:#047857,stroke:#34d399,color:#ffffff;
  classDef box fill:#2563eb,stroke:#60a5fa,color:#ffffff;
  classDef wrk fill:#f59e0b,stroke:#fbbf24,color:#1f1300;
  classDef ext fill:#475569,stroke:#94a3b8,color:#ffffff;
  classDef adm fill:#7c3aed,stroke:#c4b5fd,color:#ffffff;

  subgraph IN["1 · Shop"]
    FLOW["Flow Builder action<br/>send to outbox destination"]:::src
    CODE["Your plugin<br/>Outbox::enqueue()"]:::src
  end

  subgraph OPS["Operators"]
    ADMIN["Administration<br/>status · answers · send again"]:::adm
  end

  subgraph STORE["2 · Outbox"]
    OUTBOX[("Shop database<br/>event + one delivery<br/>per destination")]:::box
  end

  subgraph WORK["3 · Background delivery"]
    DISPATCH["Dispatcher<br/>every minute · one worker per delivery"]:::wrk
  end

  subgraph TYPES["4 · Destination types"]
    WEBHOOK["Webhook"]:::box
    QUEUE["Messenger<br/>Centrifugo"]:::box
    FILE["SFTP"]:::box
    OWN["Your own type"]:::box
  end

  subgraph OUT["5 · Other systems"]
    ERP["ERP · CRM"]:::ext
    BUS["Message queue"]:::ext
    FILES["File exchange"]:::ext
    ADS["Ad platform"]:::ext
  end

  OUTBOX ==>|"due deliveries"| DISPATCH
  FLOW --> OUTBOX
  CODE --> OUTBOX
  DISPATCH -.->|"failed: retry later"| OUTBOX
  ADMIN -.-> OUTBOX
  DISPATCH --> WEBHOOK
  DISPATCH --> QUEUE
  DISPATCH --> FILE
  DISPATCH --> OWN
  WEBHOOK --> ERP
  QUEUE --> BUS
  FILE --> FILES
  OWN --> ADS

  linkStyle 0 stroke:#f472b6,stroke-width:3px
  style IN fill:#052e23,stroke:#10b981,color:#a7f3d0
  style OPS fill:#2e1065,stroke:#8b5cf6,color:#ddd6fe
  style STORE fill:#172554,stroke:#3b82f6,color:#bfdbfe
  style WORK fill:#3b1d03,stroke:#f59e0b,color:#fde68a
  style TYPES fill:#172554,stroke:#3b82f6,color:#bfdbfe
  style OUT fill:#0f172a,stroke:#94a3b8,color:#e2e8f0
```

1. A flow or your own code hands an event to the outbox, naming the destinations.
2. The event and one delivery per destination are stored in one database transaction. If your code enqueues inside its own transaction, the event exists exactly when your data change does.
3. A scheduled task picks up due deliveries every minute. A delivery that fails is tried again later; after the last attempt, or when the receiver rejects it for good, it is marked as failed and waits for an operator.
4. A destination type knows how to talk to one kind of system.
5. Every delivery keeps what the receiver answered, so it can be traced on the other side.

## Getting Started

### Install

The plugin is not on Packagist. Point Composer at the repository, then require it:

```bash
composer config repositories.fib-outbox-bridge vcs https://github.com/fibenacci/FibOutboxBridge.git
composer require fib/outbox-bridge:^1.0
bin/console plugin:refresh
bin/console plugin:install --activate FibOutboxBridge
```

The plugin delivers through a Shopware scheduled task, so the shop's scheduled-task runner and message consumer have to be running.

### Send Your First Event

1. **Create a destination.** Administration: Outbox, then Destinations. Give it a name, a technical name and a type, for example `webhook` with the receiver's URL.
2. **Create a flow.** Settings, then Flow Builder. Pick a trigger such as "State enter / Order transaction / State / Paid", add the action "Outbox: send to destination" and choose the destination.
3. **Trigger it and watch.** The Outbox page lists the event. Open it to see each delivery, its status and the receiver's answer.

To try a destination without a flow:

```bash
bin/console fib:outbox:enqueue-test <technical-name-of-the-destination>
bin/console fib:outbox:dispatch
```

## Deciding What Goes Where

### Flow Builder

For everything Shopware offers as a trigger. The action has two settings:

- **Destination**: any active destination.
- **Send only once per order or customer**: a second run of the flow for the same order, customer or product stores nothing. Switch it on for anything that must not be reported twice, such as a paid order. It holds while the first event exists (see [Retention](#retention)).

The event carries the ids the flow knows (order, customer, sales channel) and nothing else: no entities, no mail data, no context token. A receiver that needs more loads it by id, or gets its own destination type that does.

### Code

For events of your own. Name the destinations by their technical name:

```php
$this->connection->transactional(function () use ($productId): void {
    // ... change your data ...

    $this->outbox->enqueue(
        DomainEvent::create('acme.stock.changed', 'product', $productId, ['productId' => $productId]),
        'erp',
        'warehouse',
    );
});
```

- `Outbox::enqueue()` throws `UnknownDestinationException` when a name is not an active destination, and stores nothing then.
- `DomainEvent::create(..., dedupeKey: 'paid-order:' . $orderId)` makes the event unique: a second event with the same key stores nothing and `enqueue()` returns `false`.

## Destination Types

| Type | Sends to | Configuration |
|---|---|---|
| `webhook` | An HTTP endpoint, as a JSON `POST` | `url` |
| `messenger` | A Symfony Messenger transport | `routingKey` (the event name when empty) |
| `flow` | Back into the Flow Builder as a trigger | `flowEventName` |
| `centrifugo` | A Centrifugo channel over its HTTP API | `apiUrl`, `apiKey`, `channel` |
| `sftp` | A file on an SFTP server | `host`, `port`, `username`, `password` or `privateKey`, `remoteDir`, `fileNamePattern` |
| `null` | Nowhere; marks the delivery as delivered | none |

`sftp` only exists when `league/flysystem-sftp-v3` is installed (`composer require league/flysystem-sftp-v3`).

### What a Webhook Receives

```json
{
  "eventId": "01a2bfde6c0170b4b0d8ebad1667c591",
  "eventName": "state_enter.order_transaction.state.paid",
  "aggregateType": "order",
  "aggregateId": "01a2bfde69fb731f984b30b91cda69f7",
  "occurredAt": "2026-12-29 03:41:02.118",
  "payload": {
    "sourceEventName": "state_enter.order_transaction.state.paid",
    "orderId": "01a2bfde69fb731f984b30b91cda69f7",
    "customerId": "01a2bfde69397369ae5d7e9deb875732",
    "salesChannelId": "01984160bf5b73da8b579509f4fd7711"
  },
  "meta": { "source": "action.fib.outbox.send.to.destination" }
}
```

Headers: `Idempotency-Key` and `X-Outbox-Delivery-Id` (the delivery id, identical on every attempt), `X-Outbox-Destination-Id`, `X-Outbox-Destination-Key`.

A `2xx` answer is a success. `4xx` is final and not retried, except `408`, `425` and `429`. Everything else, including a timeout (5 seconds to connect, 10 in total), is retried.

### Write Your Own

When a receiver needs its own authentication, request format or answer handling, add a type:

1. Implement `OutboxDestinationStrategyInterface`: `getType()`, `getLabel()`, `getConfigFields()`, `validateConfig()` and `publish()`.
2. Tag the service with `fib_outbox.destination_strategy`.

The type and its configuration fields then appear in the administration.

`publish()` reports the outcome:

| Outcome | How |
|---|---|
| Delivered | Return a `DeliveryResult` with the HTTP status, the receiver's id for the request and free details |
| Try again later | Throw `DeliveryFailedException` (or any other exception) |
| Rejected for good | Throw `PermanentDeliveryException`; the delivery fails at once, without further attempts |

The result is stored with the delivery. Keep payload and personal data out of the details.

## Delivery Guarantee

Delivery is **at-least-once**. An event is never lost, and in rare cases a receiver gets a delivery twice: a worker dies mid-send, or the receiver accepts the request but its answer never arrives. No outbox can rule that out, so the receiver has to drop repeats.

What the plugin does to keep repeats rare and harmless:

- A delivery is locked for one worker, and the lock is renewed right before sending. A delivery whose lock went to another worker is not sent.
- A result is stored only by the worker that still holds the lock.
- The lock lasts at least 30 seconds, longer than one HTTP delivery can take.
- `webhook` sends the same `Idempotency-Key` on every attempt of a delivery. Receivers should store the key and ignore a request whose key they have seen.

### Retries

A failed delivery waits 1 minute, then 2, 4, 8 and so on, at most a day between attempts. After `maxAttempts` (default 10) it is marked as failed. A worker that died while holding a delivery counts as a failed attempt once its lock expires.

A flow can react to a delivery that failed for good through the trigger `fib.outbox.delivery.failed`, for example with a mail to the operators.

## Administration

- **Outbox**: every event with its status, how long the oldest one has been waiting, filters, and the actions "Deliver now", "Release stuck deliveries" and "Send failed deliveries again".
- **Event detail**: one row per destination with status, attempts, next attempt and the receiver's answer; the full error text; "Send again" for a single failed delivery.
- **Destinations**: create and edit destinations; the fields follow the type.

| Status | Meaning |
|---|---|
| Waiting | Stored, not sent yet |
| In progress | A worker holds it right now |
| Will be retried | Failed at least once, will be tried again |
| Delivered | The receiver accepted it |
| Failed | Given up; needs an operator |

Permissions (Settings, Users & permissions, Roles, group "Outbox bridge"):

- `fib_outbox.viewer`: read events and destinations.
- `fib_outbox.editor`: manage destinations; deliver, release and send again.

No role gets either by default; administrators have full access. Event payloads and destination settings are visible to viewers, so grant the privilege deliberately.

## Configuration

Plugin configuration (Extensions, My extensions, Outbox Bridge):

| Setting | Default | Meaning |
|---|---|---|
| `dispatchBatchSize` | 100 | Deliveries one run picks up |
| `maxAttempts` | 10 | Attempts before a delivery is marked as failed |
| `lockSeconds` | 30 | How long a worker holds a delivery; never below 30 |
| `retentionDays` | 90 | Age at which delivered events are deleted; 0 keeps everything |

HTTP timeouts are the container parameters `fib_outbox.http_client.connect_timeout` (5) and `fib_outbox.http_client.timeout` (10).

### Credentials

Do not store production secrets in a destination. Put a reference in the matching `*Ref` field instead (`apiKeyRef`, `passwordRef`, `privateKeyRef`):

- `env:OUTBOX_API_KEY` reads an environment variable.
- `file:/run/secrets/outbox_api_key` reads a file.

The reference is resolved when a delivery is sent. Secrets entered directly are masked as `********` when read through the administration or the API, and saving the mask keeps the stored value.

### Retention

The scheduled task deletes delivered events, with their deliveries, once they are older than `retentionDays`. Events that are waiting, being retried or failed are kept, so nothing an operator still has to act on disappears. A dedupe key is free again once its event is deleted.

## Operations

| Command | Does |
|---|---|
| `fib:outbox:dispatch` | Delivers due deliveries now |
| `fib:outbox:stats` | Prints counts per status and the age of the oldest waiting event |
| `fib:outbox:reset-stuck` | Releases deliveries a dead worker left locked |
| `fib:outbox:enqueue-test <destination>` | Stores a test event for a destination |

Uninstalling drops the plugin's `fib_outbox_*` tables, unless the uninstall keeps user data (`bin/console plugin:uninstall FibOutboxBridge --keep-user-data`, or the switch in the administration).

## Development

Everything runs in Docker; nothing is needed on the host besides Docker and `make`.

```bash
make test               # unit tests
make test-integration   # integration tests against MariaDB
make test-admin         # administration tests
make cs-check phpcs phpstan
```

A complete Shopware 6.6 to look at the administration module:

```bash
make shop-up        # http://localhost:8890/admin, user admin, password shopware (Dockware defaults)
make shop-install   # install and activate the plugin, build the administration
make shop-admin     # rebuild the administration after a change
make shop-down      # stop it and drop its data
```

The instance is a throwaway with its own database inside the container.

## License

[MIT](LICENSE)
