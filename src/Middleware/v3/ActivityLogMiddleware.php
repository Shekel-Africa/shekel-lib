<?php

namespace Shekel\ShekelLib\Middleware\v3;

use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Jenssegers\Agent\Agent;
use Shekel\ShekelLib\Models\v3\ActivityLog;
use Shekel\ShekelLib\Utils\ActivityLogSafety;
use Shekel\ShekelLib\Utils\PassportToken;

class ActivityLogMiddleware
{
    private Agent $agent;
    public function __construct(private ActivityLog $activityLog) {
        $this->agent = new Agent();
    }


    /**
     * Handle an incoming request.
     *
     * @param Request $request
     * @param Closure(Request): (Response|RedirectResponse) $next
     * @return Response|RedirectResponse
     */
    public function handle(Request $request, Closure $next)
    {
        return $next($request);
    }

    public function terminate($request, $response): void
    {
        if (empty($request->bearerToken())) {
            return;
        }
        $user_agent = $request->header('User-Agent');
        $respStatus = 0;
        try {
            $respStatus = $response->status();
        } catch (\Throwable $th) {
        }
        $data = [
            'url' => $request->fullUrl(),
            'headers' => json_encode($response->headers->all()),
            'ip' => $request->header('X-Forwarded-For') ?? $request->ip(),
            'properties' => json_encode($request->all()),
            'response_data' => json_encode($response),
            'status' => $respStatus,
            'initiator_id' => ActivityLogSafety::userId(PassportToken::findUserFromToken($request->bearerToken())),
            'user_agent' => $user_agent,
            'device' => json_encode([
                'browser' => $this->agent->browser($user_agent),
                'device' => $this->agent->device($user_agent),
                'platform' => $this->agent->platform($user_agent)
            ])
        ];

        if ($request->hasHeader('x-token')) {
            $data['actor_id'] = ActivityLogSafety::userId(PassportToken::findUserFromToken($request->header('x-token')));
        }

        try {
            $client = PassportToken::getClientDetailFromRequest($request);
            // The x-auth client id is request input; the column is a uuid (S20-5072).
            $clientId = ActivityLogSafety::uuid($client['client_id'] ?? null);
            if ($clientId !== null) {
                $data['app_client_id'] = $clientId;
            }
        } catch (\Throwable $th) {

        }
        try {
            ActivityLogSafety::withValidTenant(fn () => $this->activityLog->create($data));
        }catch (\Throwable $th) {
            // The exception message embeds the full insert (request body, IPs): log a fixed message
            // and safe context only. Keeps PII out of logs and groups in Sentry.
            Log::error('Activity log write failed', ActivityLogSafety::failureContext($th, $request->path()));
        }
    }
}
