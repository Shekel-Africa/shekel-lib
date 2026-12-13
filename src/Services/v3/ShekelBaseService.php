<?php

namespace Shekel\ShekelLib\Services\v3;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Config;
use Psr\Http\Message\RequestInterface;
use Shekel\ShekelLib\Exceptions\ShekelInvalidArgumentException;
use Shekel\ShekelLib\Testing\TestingMode;
use Shekel\ShekelLib\Utils\ShekelAuth;
use Shekel\ShekelLib\Utils\SlackNotify;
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
        $this->client = Http::WithToken($this->token)->withHeaders($headers)->withOptions([
            'allow_redirects' => ['strict' => true],
        ])->baseUrl($this->baseUrl)->withMiddleware(self::testingModeHeader());
    }

    /**
     * Guzzle middleware decided at send time, so the cached singleton client never carries a stale
     * value: adds X-Shekel-Testing while TestingMode is active and strips it otherwise (S20-4677).
     */
    private static function testingModeHeader(): callable
    {
        return static function (callable $handler) {
            return static function (RequestInterface $request, array $options) use ($handler) {
                $token = TestingMode::token();
                $request = $token === null
                    ? $request->withoutHeader(TestingMode::HEADER)
                    : $request->withHeader(TestingMode::HEADER, $token);

                return $handler($request, $options);
            };
        };
    }

    protected function handleRequest(?Response $request) {
        if (!$request->successful() && !$request->unauthorized()) {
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
            throw new ShekelInvalidArgumentException($request->json('message'), $request->status());
        }
        return $request;
    }

}
