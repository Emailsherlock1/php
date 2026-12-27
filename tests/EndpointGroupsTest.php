<?php

declare(strict_types=1);

namespace Emailsherlock\Tests;

use Emailsherlock\Client;
use Emailsherlock\Exception\AuthenticationException;
use Emailsherlock\Exception\EmailsherlockException;
use Emailsherlock\Exception\ForbiddenException;
use Emailsherlock\Exception\InsufficientCreditsException;
use Emailsherlock\Exception\RateLimitException;
use Emailsherlock\Exception\ServiceUnavailableException;
use Emailsherlock\Exception\ValidationException;
use Emailsherlock\Generated\Model\LookalikeCandidateResource;
use Emailsherlock\Generated\Model\ParkedDomainResource;
use Emailsherlock\Generated\Model\ParkedDomainResourceSignalsInner;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;

/** The deliverability, dmarc, tlsRpt, domains (parking included), lookalike and impersonation resources. */
final class EndpointGroupsTest extends TestCase
{
    /** @var array<int, array<string, mixed>> */
    private array $history = [];

    /** @param array<string, string> $headers */
    private function http(int $status, array $body, array $headers = []): GuzzleClient
    {
        $this->history = [];
        $stack = HandlerStack::create(new MockHandler([
            new Response($status, ['Content-Type' => 'application/json'] + $headers, json_encode($body)),
        ]));
        $stack->push(Middleware::history($this->history));

        return new GuzzleClient(['handler' => $stack]);
    }

    /** @param array<string, mixed> $body */
    private function client(array $body, int $status = 200, array $headers = []): Client
    {
        return new Client('test-key', httpClient: $this->http($status, $body, $headers));
    }

    private function request(): RequestInterface
    {
        self::assertCount(1, $this->history);

        return $this->history[0]['request'];
    }

    private function assertRequest(string $method, string $path, string $query = ''): void
    {
        $request = $this->request();
        self::assertSame($method, $request->getMethod());
        self::assertSame($path, $request->getUri()->getPath());
        self::assertSame($query, $request->getUri()->getQuery());
    }

    /** @return array<string, mixed> */
    private function jsonBody(): array
    {
        $decoded = json_decode((string) $this->request()->getBody(), true);
        self::assertIsArray($decoded);

        return $decoded;
    }

    private const LIST_PAGE = ['domain' => 'acme.com', 'limit' => 10, 'offset' => 20, 'count' => 0, 'next_offset' => null];

    // ---- deliverability ------------------------------------------------

    public function testDeliverabilityListAddresses(): void
    {
        $client = $this->client(['addresses' => [
            ['id' => 45, 'label' => 'Newsletter', 'address' => 'check-45@inbox.example', 'active' => true, 'has_webhook' => false],
        ]]);
        $result = $client->deliverability->listAddresses();

        $this->assertRequest('GET', '/v1/deliverability/addresses');
        self::assertSame(45, $result->getAddresses()[0]->getId());
    }

    public function testDeliverabilityLatest(): void
    {
        $client = $this->client([
            'address_id' => 45, 'has_result' => true,
            'verdict' => ['check_id' => 9, 'score' => 82, 'verdict_band' => 'inbox_ready'],
        ]);
        $result = $client->deliverability->latest(45);

        $this->assertRequest('GET', '/v1/deliverability/addresses/45/latest');
        self::assertTrue($result->getHasResult());
        self::assertSame(82, $result->getVerdict()->getScore());
    }

    public function testDeliverabilityListChecksSendsPaging(): void
    {
        $client = $this->client(['address_id' => 45, 'limit' => 10, 'offset' => 20, 'count' => 1, 'checks' => [['id' => 9]]]);
        $result = $client->deliverability->listChecks(45, ['limit' => 10, 'offset' => 20]);

        $this->assertRequest('GET', '/v1/deliverability/addresses/45/checks', 'limit=10&offset=20');
        self::assertSame(9, $result->getChecks()[0]->getId());
    }

    public function testDeliverabilityListChecksSendsOnlyWhatIsSet(): void
    {
        $client = $this->client(['address_id' => 45, 'limit' => 50, 'offset' => 0, 'count' => 0, 'checks' => []]);
        $client->deliverability->listChecks(45);

        $this->assertRequest('GET', '/v1/deliverability/addresses/45/checks');
    }

    public function testDeliverabilityGetCheck(): void
    {
        $client = $this->client(['id' => 9, 'address_id' => 45, 'score' => 82, 'result' => ['spf' => 'pass']]);
        $result = $client->deliverability->getCheck(9);

        $this->assertRequest('GET', '/v1/deliverability/checks/9');
        self::assertSame(82, $result->getScore());
    }

    public function testDeliverabilitySetWebhookReturnsSecret(): void
    {
        $client = $this->client(['address_id' => 45, 'webhook' => ['url' => 'https://hooks.example.com/es', 'secret' => 'whsec_1']]);
        $result = $client->deliverability->setWebhook(45, 'https://hooks.example.com/es');

        $this->assertRequest('PUT', '/v1/deliverability/addresses/45/webhook');
        self::assertSame(['url' => 'https://hooks.example.com/es'], $this->jsonBody());
        self::assertSame('whsec_1', $result->getWebhook()->getSecret());
    }

    public function testDeliverabilityDeleteWebhook(): void
    {
        $client = $this->client(['address_id' => 45, 'webhook' => null]);
        $result = $client->deliverability->deleteWebhook(45);

        $this->assertRequest('DELETE', '/v1/deliverability/addresses/45/webhook');
        self::assertSame(45, $result->getAddressId());
    }

    // ---- guard -----------------------------------------------------------

    /** The API answers 202 with the accepted and rejected counts; an empty body has to pass as well. */
    #[DataProvider('guardAnswers')]
    public function testGuardRecordEventsCallsTheDefaultHost(string $body): void
    {
        $this->history = [];
        $stack = HandlerStack::create(new MockHandler([
            new Response(202, ['Content-Type' => 'application/json'], $body),
        ]));
        $stack->push(Middleware::history($this->history));
        $client = new Client('test-key', httpClient: new GuzzleClient(['handler' => $stack]));

        $client->guard->recordEvents([['verdict' => 'disposable']]);

        $this->assertRequest('POST', '/v1/guard/events');
        self::assertSame('api.hostsherlock.com', $this->request()->getUri()->getHost());
    }

    /** @return array<string, array{string}> */
    public static function guardAnswers(): array
    {
        return ['empty body' => [''], 'counts' => ['{"accepted":1,"rejected":0}']];
    }

    // ---- dmarc -----------------------------------------------------------

    public function testDmarcStartEncodesDomain(): void
    {
        $client = $this->client(['domain' => 'bücher.de', 'status' => 'not_found', 'confirmed' => false]);
        $result = $client->dmarc->start('bücher.de');

        $this->assertRequest('POST', '/v1/domains/b%C3%BCcher.de/dmarc');
        self::assertSame('not_found', $result->getStatus());
    }

    public function testDmarcCheck(): void
    {
        $client = $this->client(['domain' => 'acme.com', 'status' => 'found', 'confirmed' => true]);
        $result = $client->dmarc->check('acme.com');

        $this->assertRequest('POST', '/v1/domains/acme.com/dmarc/check');
        self::assertTrue($result->getConfirmed());
    }

    public function testDmarcSummarySendsRange(): void
    {
        $client = $this->client(['domain' => 'acme.com', 'range_days' => 7, 'message_count' => 1200]);
        $result = $client->dmarc->summary('acme.com', ['range' => 7]);

        $this->assertRequest('GET', '/v1/dmarc/acme.com/summary', 'range=7');
        self::assertSame(1200, $result->getMessageCount());
    }

    public function testDmarcSummarySendsOnlyWhatIsSet(): void
    {
        $client = $this->client(['domain' => 'acme.com', 'range_days' => 30]);
        $client->dmarc->summary('acme.com');

        $this->assertRequest('GET', '/v1/dmarc/acme.com/summary');
    }

    public function testDmarcReportsSendsFilters(): void
    {
        $client = $this->client(self::LIST_PAGE + ['history_from' => '2026-10-28', 'reports' => [['reporter' => 'google.com']]]);
        $result = $client->dmarc->reports('acme.com', [
            'from' => new \DateTimeImmutable('2026-11-01'),
            'to' => '2026-11-27',
            'reporter' => 'google.com',
            'limit' => 10,
            'offset' => 20,
        ]);

        $this->assertRequest(
            'GET',
            '/v1/dmarc/acme.com/reports',
            'from=2026-11-01&to=2026-11-27&reporter=google.com&limit=10&offset=20',
        );
        self::assertSame('google.com', $result->getReports()[0]->getReporter());
    }

    public function testDmarcSourcesSendsFilters(): void
    {
        $client = $this->client(self::LIST_PAGE + ['range_days' => 7, 'sources' => [['label' => 'Google', 'message_count' => 800]]]);
        $result = $client->dmarc->sources('acme.com', [
            'range' => 7, 'result' => 'fail', 'check' => 'spf', 'limit' => 10, 'offset' => 20,
        ]);

        $this->assertRequest('GET', '/v1/dmarc/acme.com/sources', 'range=7&result=fail&check=spf&limit=10&offset=20');
        self::assertSame(800, $result->getSources()[0]->getMessageCount());
    }

    public function testDmarcSourcesSendsOnlyWhatIsSet(): void
    {
        $client = $this->client(self::LIST_PAGE + ['range_days' => 30, 'sources' => []]);
        $client->dmarc->sources('acme.com', ['result' => 'pass']);

        $this->assertRequest('GET', '/v1/dmarc/acme.com/sources', 'result=pass');
    }

    // ---- tlsRpt / domains ------------------------------------------------

    public function testTlsRptReports(): void
    {
        $client = $this->client(self::LIST_PAGE + ['range_days' => 7, 'reports' => []]);
        $result = $client->tlsRpt->reports('bücher.de', ['range' => 7, 'limit' => 10, 'offset' => 20]);

        $this->assertRequest('GET', '/v1/tls-rpt/b%C3%BCcher.de/reports', 'range=7&limit=10&offset=20');
        self::assertSame(7, $result->getRangeDays());
    }

    public function testDomainsChanges(): void
    {
        $client = $this->client(self::LIST_PAGE + ['history_from' => '2026-10-28', 'changes' => []]);
        $result = $client->domains->changes('acme.com', ['limit' => 10, 'offset' => 20]);

        $this->assertRequest('GET', '/v1/domains/acme.com/changes', 'limit=10&offset=20');
        self::assertSame('2026-10-28', $result->getHistoryFrom());
    }

    public function testDomainsNextSteps(): void
    {
        $client = $this->client([
            'domain' => 'acme.com',
            'ladder' => ['done' => 2, 'total' => 4, 'next_policy' => 'quarantine', 'ready_for_next_policy' => true],
        ]);
        $result = $client->domains->nextSteps('acme.com');

        $this->assertRequest('GET', '/v1/domains/acme.com/next-steps');
        self::assertTrue($result->getLadder()->getReadyForNextPolicy());
    }

    public function testDomainsParking(): void
    {
        $client = $this->client(
            [
                'domain' => 'example-parked.com',
                'status' => 'known',
                'parked' => true,
                'resolves' => true,
                'network' => 'Bodis',
                'signals' => [['type' => 'asn', 'value' => 'AS395082']],
                'forgeable' => ['spf_only_fail_all' => false, 'null_mx' => null, 'dmarc_enforced' => false],
                'checked_at' => '2026-12-07T21:39:49+00:00',
            ],
            headers: ['X-Probe-Credits-Remaining' => '12', 'X-Validations-Remaining' => '88'],
        );
        $result = $client->domains->parking('example-parked.com');

        $this->assertRequest('GET', '/v1/domains/example-parked.com/parking');
        self::assertSame(ParkedDomainResource::STATUS_KNOWN, $result->getStatus());
        self::assertTrue($result->getParked());
        self::assertTrue($result->getResolves());
        self::assertSame('Bodis', $result->getNetwork());
        self::assertCount(1, $result->getSignals());
        self::assertSame(ParkedDomainResourceSignalsInner::TYPE_ASN, $result->getSignals()[0]->getType());
        self::assertSame('AS395082', $result->getSignals()[0]->getValue());
        self::assertFalse($result->getForgeable()->getSpfOnlyFailAll());
        self::assertNull($result->getForgeable()->getNullMx());
        self::assertSame(12.0, $client->probeCreditsRemaining);
        self::assertSame(88, $client->validationsRemaining);
    }

    public function testDomainsParkingPending(): void
    {
        $result = $this->client([
            'domain' => 'new-domain.com',
            'status' => 'pending',
            'parked' => null,
            'resolves' => null,
            'network' => null,
            'signals' => [],
            'forgeable' => null,
            'checked_at' => null,
        ])->domains->parking('new-domain.com');

        self::assertSame(ParkedDomainResource::STATUS_PENDING, $result->getStatus());
        self::assertNull($result->getParked());
        self::assertNull($result->getForgeable());
        self::assertSame([], $result->getSignals());
    }

    public function testDomainsParkingRateLimitCarriesRetryAfter(): void
    {
        $client = $this->client(
            ['error' => ['code' => 'rate_limit_exceeded', 'message' => 'Try new ones again tomorrow.']],
            429,
            ['Retry-After' => '3600'],
        );
        try {
            $client->domains->parking('example-parked.com');
            self::fail('expected RateLimitException');
        } catch (RateLimitException $e) {
            self::assertSame(3600, $e->retryAfter);
        }
    }

    // ---- lookalike -------------------------------------------------------

    public function testLookalikeCandidates(): void
    {
        $client = $this->client($this->lookalikeBody());
        $result = $client->lookalike->candidates('hostsherlock.com');

        $this->assertRequest('GET', '/v1/lookalike/hostsherlock.com/candidates');
        self::assertSame('active', $result->getStatus());
        self::assertSame(412, $result->getWatchedCount());
        self::assertCount(1, $result->getCandidates());
        $candidate = $result->getCandidates()[0];
        self::assertSame('hostsherlok.com', $candidate->getDomain());
        self::assertSame('mail_capable', $candidate->getState());
        self::assertSame(72, $candidate->getRiskScore());
        self::assertSame('high', $candidate->getRiskBand());
        self::assertSame(['MX active', 'new registration'], $candidate->getSignals());
        self::assertFalse($candidate->getForwardsToBrand());
    }

    public function testLookalikeCandidateWithUnknownStateStaysReadable(): void
    {
        $body = $this->lookalikeBody();
        $body['candidates'][0]['state'] = 'quarantined';
        $result = $this->client($body)->lookalike->candidates('hostsherlock.com');

        self::assertSame(
            LookalikeCandidateResource::STATE_UNKNOWN_DEFAULT_OPEN_API,
            $result->getCandidates()[0]->getState(),
        );
        self::assertSame('hostsherlok.com', $result->getCandidates()[0]->getDomain());
    }

    /** @return array<string, mixed> */
    private function lookalikeBody(): array
    {
        return [
            'domain' => 'hostsherlock.com',
            'brand' => 'HostSherlock',
            'status' => 'active',
            'watched_count' => 412,
            'evidence_unlocked' => false,
            'evidence_note' => 'The finding page with the evidence for each lookalike needs Monitor Premium on this domain. The list itself is free.',
            'dashboard_url' => 'https://hostsherlock.com/admin/my/lookalike?brandId=42',
            'count' => 1,
            'candidates' => [[
                'domain' => 'hostsherlok.com',
                'display_domain' => null,
                'risk_score' => 72,
                'risk_band' => 'high',
                'state' => 'mail_capable',
                'threat' => true,
                'summary' => 'Has a live mail server (MX active).',
                'signals' => ['MX active', 'new registration'],
                'forwards_to_brand' => false,
            ]],
        ];
    }

    // ---- impersonation ---------------------------------------------------

    public function testImpersonationAnalyzeSendsBodyAndCapturesCredits(): void
    {
        $client = $this->client(
            ['risk' => 'high', 'score' => 91, 'identity' => 'Thomas Berger', 'reasons' => [['reason' => 'display_name', 'weight' => 40]]],
            headers: ['X-Credits-Remaining' => '12', 'X-RateLimit-Limit' => '60', 'X-RateLimit-Remaining' => '58', 'X-RateLimit-Reset' => '1700000000'],
        );
        $request = [
            'from' => 'thomas.berger.ceo@gmail.com',
            'display_name' => 'Thomas Berger',
            'protected' => [['name' => 'Thomas Berger', 'domains' => ['acme.de']]],
        ];
        $result = $client->impersonation->analyze($request);

        $this->assertRequest('POST', '/v1/impersonation/analyze');
        self::assertSame($request, $this->jsonBody());
        self::assertSame('high', $result->getRisk());
        self::assertSame(91, $result->getScore());
        self::assertSame(12.0, $client->creditsRemaining);
        self::assertSame(['limit' => 60, 'remaining' => 58, 'reset' => 1700000000], $client->rateLimit);
    }

    // ---- shared behaviour ------------------------------------------------

    /** @return array<string, array{int, callable(Client): mixed, class-string}> */
    public static function declaredErrors(): array
    {
        return [
            '400 dmarc summary' => [400, fn (Client $c) => $c->dmarc->summary('acme.com'), ValidationException::class],
            '402 impersonation' => [402, fn (Client $c) => $c->impersonation->analyze(['from' => 'a@b.com', 'protected' => []]), InsufficientCreditsException::class],
            '403 dmarc reports' => [403, fn (Client $c) => $c->dmarc->reports('acme.com'), ForbiddenException::class],
            '404 latest verdict' => [404, fn (Client $c) => $c->deliverability->latest(1), ValidationException::class],
            '409 dmarc start' => [409, fn (Client $c) => $c->dmarc->start('acme.com'), EmailsherlockException::class],
            '422 set webhook' => [422, fn (Client $c) => $c->deliverability->setWebhook(1, 'http://x'), ValidationException::class],
            '401 lookalike candidates' => [401, fn (Client $c) => $c->lookalike->candidates('acme.com'), AuthenticationException::class],
            '403 lookalike candidates' => [403, fn (Client $c) => $c->lookalike->candidates('acme.com'), ForbiddenException::class],
            '404 lookalike candidates' => [404, fn (Client $c) => $c->lookalike->candidates('acme.com'), ValidationException::class],
            '500 lookalike candidates' => [500, fn (Client $c) => $c->lookalike->candidates('acme.com'), EmailsherlockException::class],
            '402 domains parking' => [402, fn (Client $c) => $c->domains->parking('acme.com'), InsufficientCreditsException::class],
            '403 domains parking' => [403, fn (Client $c) => $c->domains->parking('acme.com'), ForbiddenException::class],
            '422 domains parking' => [422, fn (Client $c) => $c->domains->parking('acme.com'), ValidationException::class],
            '429 domains parking' => [429, fn (Client $c) => $c->domains->parking('acme.com'), RateLimitException::class],
            '429 dmarc check' => [429, fn (Client $c) => $c->dmarc->check('acme.com'), RateLimitException::class],
            '503 tls-rpt' => [503, fn (Client $c) => $c->tlsRpt->reports('acme.com'), ServiceUnavailableException::class],
        ];
    }

    /** @param callable(Client): mixed $call */
    #[DataProvider('declaredErrors')]
    public function testDeclaredErrorStatusesMapToNamedExceptions(int $status, callable $call, string $class): void
    {
        $client = $this->client(['error' => ['code' => 'some_code', 'message' => 'Nope.']], $status);
        try {
            $call($client);
            self::fail('expected ' . $class);
        } catch (EmailsherlockException $e) {
            self::assertSame($class, $e::class);
            self::assertSame($status, $e->statusCode);
            self::assertSame('some_code', $e->errorCode);
            self::assertSame('Nope.', $e->getMessage());
        }
    }

    public function testInsufficientCreditsOnAnalyzeCarriesHeaders(): void
    {
        $client = $this->client(
            ['error' => ['code' => 'insufficient_credits', 'message' => 'Not enough.']],
            402,
            ['X-Credits-Required' => '1', 'X-Credits-Remaining' => '0'],
        );
        try {
            $client->impersonation->analyze(['from' => 'a@b.com', 'protected' => [['name' => 'A']]]);
            self::fail('expected InsufficientCreditsException');
        } catch (InsufficientCreditsException $e) {
            self::assertSame(1.0, $e->creditsRequired);
            self::assertSame(0.0, $e->creditsRemaining);
            self::assertSame(0.0, $client->creditsRemaining);
        }
    }

    public function testForbiddenOnDmarcReadCarriesRequiredScope(): void
    {
        $client = $this->client(
            ['error' => ['code' => 'forbidden', 'message' => 'Not your reports.']],
            403,
            ['X-Required-Scope' => 'reports:read'],
        );
        try {
            $client->dmarc->sources('acme.com');
            self::fail('expected ForbiddenException');
        } catch (ForbiddenException $e) {
            self::assertSame('reports:read', $e->requiredScope);
        }
    }

    public function testWithClientIdReachesNewEndpoint(): void
    {
        $tenant = (new Client('test-key', httpClient: $this->http(200, ['domain' => 'acme.com'])))->withClientId(77);
        $tenant->dmarc->summary('acme.com');

        self::assertSame(['77'], $this->request()->getHeader('X-Client-Id'));
        self::assertSame(['test-key'], $this->request()->getHeader('X-API-Key'));
    }

    public function testEnvKeyReachesNewEndpoint(): void
    {
        putenv('ES_KEY=env-key');
        try {
            $client = new Client(null, httpClient: $this->http(200, ['addresses' => []]));
            $client->deliverability->listAddresses();
        } finally {
            putenv('ES_KEY');
        }

        self::assertSame(['env-key'], $this->request()->getHeader('X-API-Key'));
        self::assertFalse($this->request()->hasHeader('X-Client-Id'));
    }
}
