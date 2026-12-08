<?php

declare(strict_types=1);

namespace Emailsherlock;

use Emailsherlock\Exception\EmailsherlockException;
use Emailsherlock\Generated\Api\AccountApi;
use Emailsherlock\Generated\Api\DeliverabilityApi;
use Emailsherlock\Generated\Api\DomainReportsApi;
use Emailsherlock\Generated\Api\DomainSetupApi;
use Emailsherlock\Generated\Api\DomainsApi;
use Emailsherlock\Generated\Api\GuardApi;
use Emailsherlock\Generated\Api\ImpersonationApi;
use Emailsherlock\Generated\Api\LookalikeMonitoringApi;
use Emailsherlock\Generated\Api\VerifyApi;
use Emailsherlock\Generated\ApiException;
use Emailsherlock\Generated\Configuration;
use Emailsherlock\Generated\Model\AccountStatusResponse;
use GuzzleHttp\Client as GuzzleClient;

/**
 * Client for the EmailSherlock API.
 *
 * Thin sugar over the generated raw client in Emailsherlock\Generated: named
 * exception classes, probeCreditsRemaining / validationsRemaining / rateLimit
 * accessors, an env-var key fallback, and one resource per endpoint group ($verify, $guard,
 * $deliverability, $dmarc, $tlsRpt, $domains, $impersonation).
 *
 * The API key is read from the constructor or, if null, from the ES_KEY /
 * EMAILSHERLOCK_API_KEY environment variables.
 */
final class Client
{
    public const VERSION = '0.7.0';
    private const DEFAULT_BASE_URL = 'https://api.emailsherlock.com';

    public readonly VerifyResource $verify;
    public readonly GuardResource $guard;
    public readonly DeliverabilityResource $deliverability;
    public readonly DmarcResource $dmarc;
    public readonly TlsRptResource $tlsRpt;
    public readonly DomainsResource $domains;
    public readonly ImpersonationResource $impersonation;
    public readonly LookalikeResource $lookalike;

    /**
     * Probe credits left, as the most recent response that carried the balance
     * reported it (X-Probe-Credits-Remaining, or its older name
     * X-Credits-Remaining). Probe credits pay for deep verify of catch-all and
     * unknown addresses. Null until a response carries the header.
     */
    public ?float $probeCreditsRemaining = null;

    /**
     * Free standard verifies left this month, as the most recent response that
     * carried the balance reported it (X-Validations-Remaining, or its older
     * name X-Verify-Free-Remaining). The API omits the header on a paid plan,
     * where standard verify is unlimited, so it stays null there.
     */
    public ?int $validationsRemaining = null;

    /**
     * Same value as $probeCreditsRemaining, under the name this SDK used before
     * the API split the two balances.
     *
     * @deprecated since 0.5.0, read $probeCreditsRemaining or $validationsRemaining.
     */
    public ?float $creditsRemaining = null;

    /** @var array{limit: ?int, remaining: ?int, reset: ?int} */
    public array $rateLimit = ['limit' => null, 'remaining' => null, 'reset' => null];

    /** The tenant this client works for (X-Client-Id), or null for the key's own account. */
    public readonly ?int $clientId;

    private readonly string $apiKey;
    private readonly string $baseUrl;
    private readonly ?GuzzleClient $httpClient;
    private readonly float $timeout;

    private readonly VerifyApi $verifyApi;
    private readonly AccountApi $accountApi;
    private readonly GuardApi $guardApi;

    public function __construct(
        ?string $apiKey = null,
        string $baseUrl = self::DEFAULT_BASE_URL,
        ?GuzzleClient $httpClient = null,
        float $timeout = 30.0,
        ?int $clientId = null,
    ) {
        $key = $apiKey ?? getenv('ES_KEY') ?: getenv('EMAILSHERLOCK_API_KEY');
        if (!is_string($key) || $key === '') {
            throw new EmailsherlockException(
                'No API key provided. Pass it to the constructor or set ES_KEY.',
                errorCode: 'config_error',
            );
        }

        if ($clientId !== null && $clientId <= 0) {
            throw new EmailsherlockException(
                'clientId must be a positive integer.',
                errorCode: 'config_error',
            );
        }

        $this->apiKey = $key;
        $this->baseUrl = $baseUrl;
        $this->httpClient = $httpClient;
        $this->timeout = $timeout;
        $this->clientId = $clientId;

        $config = new Configuration();
        $config->setHost(rtrim($baseUrl, '/'));
        $config->setApiKey('X-API-Key', $key);
        $config->setUserAgent('emailsherlock-php/' . self::VERSION);

        $http = $httpClient ?? new GuzzleClient(['timeout' => $timeout]);
        if ($clientId !== null) {
            $http = new HeaderInjectingClient($http, 'X-Client-Id', (string) $clientId);
        }
        $this->verifyApi = new VerifyApi($http, $config);
        $this->accountApi = new AccountApi($http, $config);
        $this->guardApi = new GuardApi($http, $config);

        $this->verify = new VerifyResource($this, $this->verifyApi);
        $this->guard = new GuardResource($this, $this->guardApi);

        $reportsApi = new DomainReportsApi($http, $config);
        $this->deliverability = new DeliverabilityResource($this, new DeliverabilityApi($http, $config));
        $this->dmarc = new DmarcResource($this, new DomainSetupApi($http, $config), $reportsApi);
        $this->tlsRpt = new TlsRptResource($this, $reportsApi);
        $this->domains = new DomainsResource($this, $reportsApi, new DomainsApi($http, $config));
        $this->impersonation = new ImpersonationResource($this, new ImpersonationApi($http, $config));
        $this->lookalike = new LookalikeResource($this, new LookalikeMonitoringApi($http, $config));
    }

    /**
     * A new client for one of your tenants: same key, base URL, http client and
     * timeout, sending X-Client-Id. This client stays untouched.
     */
    public function withClientId(int $clientId): self
    {
        return new self($this->apiKey, $this->baseUrl, $this->httpClient, $this->timeout, $clientId);
    }

    /** Read the credit balance and rate-limit status. Free: consumes no credits. */
    public function credits(): AccountStatusResponse
    {
        return $this->call(fn () => $this->accountApi->getCreditsWithHttpInfo());
    }

    /**
     * Run a raw-client *WithHttpInfo call, capture the meta headers, and map any
     * ApiException to one of our named exceptions. The closure returns the
     * generated [$model, $statusCode, $headers] tuple.
     *
     * @template T
     * @param callable():array{0: T, 1: int, 2: array<string, string[]>} $fn
     * @return T
     */
    public function call(callable $fn): mixed
    {
        try {
            [$model, , $headers] = $fn();
        } catch (ApiException $e) {
            $this->captureMeta($e->getResponseHeaders());
            throw ErrorFactory::fromApiException($e);
        }
        $this->captureMeta($headers);

        return $model;
    }

    /** @param array<string, string[]>|null $headers */
    private function captureMeta(?array $headers): void
    {
        if ($headers === null) {
            return;
        }
        $get = static function (string $name) use ($headers): ?string {
            foreach ($headers as $key => $values) {
                if (strcasecmp($key, $name) === 0) {
                    return is_array($values) ? ($values[0] ?? null) : (string) $values;
                }
            }
            return null;
        };

        $probe = $get('X-Probe-Credits-Remaining') ?? $get('X-Credits-Remaining');
        if ($probe !== null && is_numeric($probe)) {
            $this->probeCreditsRemaining = (float) $probe;
            $this->creditsRemaining = $this->probeCreditsRemaining;
        }
        $validations = $get('X-Validations-Remaining') ?? $get('X-Verify-Free-Remaining');
        if ($validations !== null && is_numeric($validations)) {
            $this->validationsRemaining = (int) $validations;
        }
        if ($get('X-RateLimit-Limit') !== null) {
            $this->rateLimit = [
                'limit' => $this->intOrNull($get('X-RateLimit-Limit')),
                'remaining' => $this->intOrNull($get('X-RateLimit-Remaining')),
                'reset' => $this->intOrNull($get('X-RateLimit-Reset')),
            ];
        }
    }

    private function intOrNull(?string $value): ?int
    {
        return $value !== null && is_numeric($value) ? (int) $value : null;
    }
}
