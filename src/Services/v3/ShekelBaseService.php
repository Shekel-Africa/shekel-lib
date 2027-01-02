<?php

namespace Shekel\ShekelLib\Services\v3;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Config;
use Psr\Http\Message\RequestInterface;
use Shekel\ShekelLib\ErrorAlerts\SlackErrorAlerts;
use Shekel\ShekelLib\Exceptions\ShekelInvalidArgumentException;
use Shekel\ShekelLib\Testing\TestingMode;
use Shekel\ShekelLib\Utils\EmailUnverifiedRefusal;
use Shekel\ShekelLib\Utils\ShekelAuth;
use Shekel\ShekelLib\Utils\SlackNotify;
use Shekel\ShekelLib\Utils\UpstreamThrottle;
use Shekel\ShekelLib\Utils\TenantClient;

class ShekelBaseService {

    protected PendingRequest|Http $client;

    private string|null $clientSecret;
    private string|null $serviceName;
    protected string|null $token;
    protected string|null $baseUrl;

    public function __construct($serviceName, $version='v3')
    {
        $this->serviceName = $serviceName;
        $this->baseUrl = Config::get("shekel.$serviceName").'/'.$version;
        $this->clientSecret = Config::get("shekel.$serviceName-secret");
        $this->token = ShekelAuth::getAuthToken();
        $this->setRequestOption();
    }

    public function getItem(string $id, $extra=null){
        $url = "/$id";
        return $this->handleRequest($this->client->get($url, $extra));
    }

    public function editItem(string $id, array $data) {
        $url ="/$id";
        return $this->handleRequest($this->client->post($url, $data));
    }

    public function setToken($token): void
    {
        $this->token = $token;
        $this->setRequestOption();
    }

    public function setRequestOption(): void
    {
        $headers = [
            'Accept' => 'application/json',
            's2s' => $this->clientSecret,
            's2sName' => $this->serviceName,
            'x-client-id' => TenantClient::getClientId(),
        ];
        if (ShekelAuth::getAuthXToken() !== null) {
            $headers['x-token'] = ShekelAuth::getAuthXToken();
        }
        $this->client = UpstreamThrottle::retrying(Http::WithToken($this->token)->withHeaders($headers)->withOptions([
            'allow_redirects' => ['strict' => true],
        ]))->baseUrl($this->baseUrl)->withMiddleware(self::testingModeHeader((string) $this->baseUrl));
    }

    /**
     * Guzzle middleware decided at send time, so the cached singleton client never carries a stale
     * value: adds X-Shekel-Testing while TestingMode is active and strips it otherwise (S20-4677).
     *
     * It sits inside Guzzle's redirect middleware, so it runs again for every redirect hop: the header
     * is only sent to the service's own origin (scheme, host, port of the base URL) and is stripped
     * from a hop to any other origin.
     */
    private static function testingModeHeader(string $baseUrl): callable
    {
        // Never throws: an unparseable base URL means the header is never forwarded.
        try {
            $origin = self::origin(new \GuzzleHttp\Psr7\Uri($baseUrl));
        } catch (\Throwable $e) {
            $origin = null;
        }

        return static function (callable $handler) use ($origin) {
            return static function (RequestInterface $request, array $options) use ($handler, $origin) {
                $token = $origin === null ? null : TestingMode::token();
                $request = $token === null || self::origin($request->getUri()) !== $origin
                    ? $request->withoutHeader(TestingMode::HEADER)
                    : $request->withHeader(TestingMode::HEADER, $token);

                return $handler($request, $options);
            };
        };
    }

    private static function origin(\Psr\Http\Message\UriInterface $uri): ?string
    {
        $scheme = strtolower($uri->getScheme());
        $host = strtolower($uri->getHost());
        if ($scheme === '' || $host === '') {
            return null;
        }

        return $scheme.'://'.$host.':'.($uri->getPort() ?? ($scheme === 'https' ? 443 : 80));
    }

    protected function handleRequest(?Response $request) {
        if (!$request->successful() && !$request->unauthorized()) {
            if (EmailUnverifiedRefusal::matches($request)) {
                EmailUnverifiedRefusal::log(get_class($this));
                throw new ShekelInvalidArgumentException((string) $request->json('message'), 403, null, EmailUnverifiedRefusal::codeOf($request));
            }
            if (UpstreamThrottle::matches($request)) {
                UpstreamThrottle::log(get_class($this), $request);
                throw new ShekelInvalidArgumentException($request->json('message'), $request->status());
            }
            $message = [
                'environment' => getenv('APP_ENV'),
                'service' => get_class($this),
                'url' => $request->effectiveUri(),
                'message' => $request->json('message')
            ];
            try {
                SlackNotify::sendMessage($message);
            } catch (\Throwable $th) {
            }
            throw SlackErrorAlerts::alreadyPosted(
                new ShekelInvalidArgumentException($request->json('message'), $request->status())
            );
        }
        return $request;
    }

}
