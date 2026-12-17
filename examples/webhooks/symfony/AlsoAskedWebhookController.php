<?php

declare(strict_types=1);

namespace Examples\Webhooks\Symfony;

// snippet:start webhook_symfony helper.verifyWebhook
use AlsoAsked\Api\Enum\Environment;
use AlsoAsked\Api\Exception as AlsoAsked;
use AlsoAsked\Api\Webhooks;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final readonly class AlsoAskedWebhookController
{
    /**
     * @param \Closure(string): void $dispatch queues the search ID, never the raw request
     */
    public function __construct(
        private string $signingKey,
        private Environment $environment,
        private \Closure $dispatch,
        private LoggerInterface $logger,
    ) {}

    /**
     * Verify the delivery and queue the search ID.
     *
     * @throws AlsoAsked\ConfigurationException when the signing key is blank
     */
    public function __invoke(Request $request): Response
    {
        try {
            $event = Webhooks::verify($request->getContent(), $request->headers->all(), $this->signingKey);
        } catch (AlsoAsked\WebhookVerificationException) {
            return new Response(status: Response::HTTP_UNAUTHORIZED);
        } catch (AlsoAsked\WebhookMalformedBodyException $e) {
            // Authentic but unusable: a retry would send the same body, so answer 2xx.
            $this->logger->warning('AlsoAsked webhook body could not be read', ['error' => $e->getMessage()]);

            return new Response(status: Response::HTTP_NO_CONTENT);
        }

        // One signing key signs live and sandbox events: ignore the other environment's.
        if ($event->environment === null || $event->environment->is($this->environment)) {
            ($this->dispatch)($event->search->id);
        }

        return new Response(status: Response::HTTP_NO_CONTENT);
    }
}
// snippet:end
