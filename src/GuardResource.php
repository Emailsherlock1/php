<?php

declare(strict_types=1);

namespace Emailsherlock;

use Emailsherlock\Generated\Api\GuardApi;
use Emailsherlock\Generated\ApiException;
use Emailsherlock\Generated\Model\GuardEventsRequest;

/** Email-Guard event methods, reached as $client->guard. */
final class GuardResource
{
    public function __construct(
        private readonly Client $client,
        private readonly GuardApi $api,
    ) {
    }

    /**
     * Record a batch of Email-Guard decision events (free, no credits). The full
     * email address is never sent, only the domain.
     *
     * @param array<int, array<string, mixed>> $events
     */
    public function recordEvents(array $events): void
    {
        $request = new GuardEventsRequest(['events' => array_values($events)]);
        $this->client->call(function () use ($request): array {
            try {
                return $this->api->recordGuardEventsWithHttpInfo($request);
            } catch (ApiException $e) {
                // A 202 whose body the raw client cannot decode (an empty one)
                // is still an accepted batch; the counts in it are not read.
                if ($e->getCode() === 202) {
                    return [null, 202, $e->getResponseHeaders() ?? []];
                }
                throw $e;
            }
        });
    }
}
