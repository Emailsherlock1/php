<?php

declare(strict_types=1);

namespace Emailsherlock;

use Emailsherlock\Generated\Api\DomainReportsApi;
use Emailsherlock\Generated\Api\DomainsApi;
use Emailsherlock\Generated\Model\ListDomainChanges200Response;
use Emailsherlock\Generated\Model\NextStepsResource;
use Emailsherlock\Generated\Model\ParkedDomainResource;

/**
 * Domain methods, reached as $client->domains. changes() and nextSteps() read
 * a domain your account watches and are free; parking() reads any domain and is
 * charged like a standard verify.
 */
final class DomainsResource
{
    public function __construct(
        private readonly Client $client,
        private readonly DomainReportsApi $api,
        private readonly DomainsApi $domainsApi,
    ) {
    }

    /**
     * The timeline of a domain you watch: DNS, record and mail changes, newest
     * first.
     *
     * @param array{limit?: int, offset?: int} $params
     */
    public function changes(string $domain, array $params = []): ListDomainChanges200Response
    {
        return $this->client->call(fn () => $this->api->listDomainChangesWithHttpInfo(
            $domain,
            $params['limit'] ?? null,
            $params['offset'] ?? null,
        ));
    }

    /**
     * What to change next on a domain you own: the steps towards p=reject,
     * the sources that still fail DMARC, and the open findings. Needs your
     * account's report address in the domain's DMARC record.
     */
    public function nextSteps(string $domain): NextStepsResource
    {
        return $this->client->call(fn () => $this->api->getDomainNextStepsWithHttpInfo($domain));
    }

    /**
     * Whether any domain is parked, on which parking network, on what evidence,
     * and whether its DNS records stop others sending mail in its name. Charged
     * like a standard verify. A domain we have not crawled yet answers with
     * status "pending", every other field null or empty, and is not charged.
     */
    public function parking(string $domain): ParkedDomainResource
    {
        return $this->client->call(fn () => $this->domainsApi->getDomainParkingWithHttpInfo($domain));
    }
}
