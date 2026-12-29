<?php

declare(strict_types=1);

namespace Fib\OutboxBridge\Controller\Api;

use Fib\OutboxBridge\Core\Outbox\Destination\OutboxDestinationStrategyRegistry;
use Fib\OutboxBridge\Core\Outbox\Repository\OutboxRepository;
use Fib\OutboxBridge\Core\Outbox\Service\OutboxDispatcher;
use Shopware\Core\Framework\Validation\DataBag\RequestDataBag;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route(defaults: ['_routeScope' => ['api']])]
class OutboxActionController extends AbstractController
{
    public function __construct(
        private readonly OutboxDispatcher $dispatcher,
        private readonly OutboxRepository $repository,
        private readonly OutboxDestinationStrategyRegistry $destinationStrategyRegistry,
    ) {
    }

    #[Route(
        path: '/api/_action/fib-outbox/dispatch',
        name: 'api.action.fib_outbox.dispatch',
        defaults: ['_acl' => ['fib_outbox.editor']],
        methods: ['POST']
    )]
    public function dispatch(RequestDataBag $dataBag): JsonResponse
    {
        $limit    = $dataBag->getInt('limit', 100);
        $workerId = $dataBag->getString('workerId', 'admin');

        $result = $this->dispatcher->dispatchBatch($limit, $workerId);

        return new JsonResponse([
            'data' => $result,
        ]);
    }

    #[Route(
        path: '/api/_action/fib-outbox/reset-stuck',
        name: 'api.action.fib_outbox.reset_stuck',
        defaults: ['_acl' => ['fib_outbox.editor']],
        methods: ['POST']
    )]
    public function resetStuck(): JsonResponse
    {
        return new JsonResponse([
            'data' => [
                'reset' => $this->repository->resetExpiredProcessingLocks(),
            ],
        ]);
    }

    #[Route(
        path: '/api/_action/fib-outbox/requeue-dead',
        name: 'api.action.fib_outbox.requeue_dead',
        defaults: ['_acl' => ['fib_outbox.editor']],
        methods: ['POST']
    )]
    public function requeueDead(RequestDataBag $dataBag): JsonResponse
    {
        $limit     = $dataBag->getInt('limit', 100);
        $eventName = $dataBag->getString('eventName');

        return new JsonResponse([
            'data' => [
                'requeued' => $this->repository->requeueDead($limit, $eventName ?: null),
            ],
        ]);
    }

    #[Route(
        path: '/api/_action/fib-outbox/event/{eventId}/deliveries',
        name: 'api.action.fib_outbox.event_deliveries',
        requirements: ['eventId' => '[0-9a-f]{32}'],
        defaults: ['_acl' => ['fib_outbox.viewer']],
        methods: ['GET']
    )]
    public function eventDeliveries(string $eventId): JsonResponse
    {
        return new JsonResponse([
            'data' => $this->repository->fetchDeliveriesForEvent($eventId),
        ]);
    }

    #[Route(
        path: '/api/_action/fib-outbox/delivery/{deliveryId}/requeue',
        name: 'api.action.fib_outbox.requeue_delivery',
        requirements: ['deliveryId' => '[0-9a-f]{32}'],
        defaults: ['_acl' => ['fib_outbox.editor']],
        methods: ['POST']
    )]
    public function requeueDelivery(string $deliveryId): Response
    {
        if (!$this->repository->requeueDelivery($deliveryId)) {
            // Only a delivery that failed for good may be sent again; anything else is still on its way or done.
            return new JsonResponse([
                'errors' => [['status' => '409', 'code' => 'FIB_OUTBOX__DELIVERY_NOT_DEAD', 'title' => 'Conflict']],
            ], Response::HTTP_CONFLICT);
        }

        return new Response(null, Response::HTTP_NO_CONTENT);
    }

    #[Route(
        path: '/api/_action/fib-outbox/destination-types',
        name: 'api.action.fib_outbox.destination_types',
        defaults: ['_acl' => ['fib_outbox.viewer']],
        methods: ['GET']
    )]
    public function destinationTypes(): JsonResponse
    {
        return new JsonResponse([
            'data' => $this->destinationStrategyRegistry->getTypeDefinitions(),
        ]);
    }
}
