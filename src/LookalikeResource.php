<?php

declare(strict_types=1);

namespace Emailsherlock;

use Emailsherlock\Generated\Api\LookalikeMonitoringApi;
use Emailsherlock\Generated\Model\ListLookalikeCandidates200Response;

/** Methods for lookalike monitoring, reached as $client->lookalike. */
final class LookalikeResource
{
    public function __construct(
        private readonly Client $client,
        private readonly LookalikeMonitoringApi $api,
    ) {
    }

    /**
     * The lookalike domains we found for one of your brand's own domains, as
     * the lookalike dashboard lists them: highest risk first, candidates that
     * forward to one of your own domains last. Needs lookalike monitoring on
     * your account. An empty list while the status is `scanning` means the
     * first check has not finished yet.
     */
    public function candidates(string $domain): ListLookalikeCandidates200Response
    {
        return $this->client->call(fn () => $this->api->listLookalikeCandidatesWithHttpInfo($domain));
    }
}
