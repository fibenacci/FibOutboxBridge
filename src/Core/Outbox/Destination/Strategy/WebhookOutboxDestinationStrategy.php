<?php

declare(strict_types=1);

namespace Fib\OutboxBridge\Core\Outbox\Destination\Strategy;

use Fib\OutboxBridge\Core\Outbox\Destination\DeliveryResult;
use Fib\OutboxBridge\Core\Outbox\Destination\Exception\DeliveryFailedException;
use Fib\OutboxBridge\Core\Outbox\Destination\Exception\PermanentDeliveryException;
use Fib\OutboxBridge\Core\Outbox\Destination\OutboxDestinationStrategyInterface;
use Fib\OutboxBridge\Core\Outbox\Domain\DomainEvent;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use Psr\Http\Message\ResponseInterface;

class WebhookOutboxDestinationStrategy implements OutboxDestinationStrategyInterface
{
    /**
     * Request Timeout, Too Early and Too Many Requests ask the client to come back later.
     */
    private const RETRYABLE_CLIENT_ERRORS = [408, 425, 429];

    private const REQUEST_ID_HEADERS = ['X-Request-Id', 'Request-Id', 'X-Correlation-Id'];

    public function __construct(
        private readonly ClientInterface $httpClient,
    ) {
    }

    public function getType(): string
    {
        return 'webhook';
    }

    public function getLabel(): string
    {
        return 'Webhook';
    }

    public function getConfigFields(): array
    {
        return [
            [
                'name'        => 'url',
                'type'        => 'url',
                'label'       => 'Webhook URL',
                'required'    => true,
                'placeholder' => 'https://example.com/webhooks/orders',
            ],
        ];
    }

    public function validateConfig(array $config): void
    {
        if (empty($config['url'])) {
            throw new \RuntimeException('Webhook destination requires "url" config.');
        }
    }

    public function publish(DomainEvent $event, array $context, array $config): DeliveryResult
    {
        $this->validateConfig($config);

        $headers = [
            'Content-Type'             => 'application/json',
            'X-Event-Id'               => $event->getId(),
            'X-Event-Name'             => $event->getEventName(),
            'X-Outbox-Destination-Id'  => $context['id'],
            'X-Outbox-Destination-Key' => $context['key'],
        ];

        if (!empty($context['deliveryId'])) {
            $headers['X-Outbox-Delivery-Id'] = $context['deliveryId'];
            // The same for every attempt of this delivery, so the receiver can drop a repeat.
            $headers['Idempotency-Key'] = $context['deliveryId'];
        }

        if (($config['headers'] ?? null) === (array) ($config['headers'] ?? null)) {
            foreach ($config['headers'] as $headerName => $headerValue) {
                if ($headerValue === (array) $headerValue) {
                    continue;
                }

                $headers[(string) $headerName] = (string) $headerValue;
            }
        }

        try {
            $response = $this->httpClient->request('POST', $config['url'], [
                'headers'     => $headers,
                'json'        => $event->toArray(),
                'http_errors' => false,
            ]);
        } catch (GuzzleException $e) {
            throw new \RuntimeException(sprintf('Webhook publish failed: %s', $e->getMessage()), 0, $e);
        }

        $status = $response->getStatusCode();

        if ($status >= 200 && $status < 300) {
            return new DeliveryResult($status, $this->remoteId($response));
        }

        $message = sprintf('Webhook publish failed with HTTP %d.', $status);

        if ($status >= 400 && $status < 500 && !\in_array($status, self::RETRYABLE_CLIENT_ERRORS, true)) {
            throw new PermanentDeliveryException($message, $status);
        }

        throw new DeliveryFailedException($message, $status);
    }

    /** The id the receiver gave the request, under the header names in common use. */
    private function remoteId(ResponseInterface $response): ?string
    {
        foreach (self::REQUEST_ID_HEADERS as $header) {
            $value = $response->getHeaderLine($header);

            if ($value !== '') {
                return mb_substr($value, 0, 191);
            }
        }

        return null;
    }
}
