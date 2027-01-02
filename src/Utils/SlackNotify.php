<?php

namespace Shekel\ShekelLib\Utils;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;

class SlackNotify
{
    const TYPE = ['success' => "#4BB543", 'error' => "#D00000"];
    const PRODUCTION_ENVIRONMENTS = ['prod', 'production'];
    const SILENT_ENVIRONMENTS = ['testing', 'local'];
    const NON_PRODUCTION_PREFIX = 'dev-';
    /**
     * @param int|null $timeout seconds to wait for Slack; null keeps the HTTP client's default.
     */
    public static function sendMessage(array $message, $type="error", $channel='#error-alerts', ?int $timeout=null)
    {
        $env = Config::get("app.env");
        if (in_array($env, self::SILENT_ENVIRONMENTS, true)) {
            return null;
        }
        // Production ('prod' or 'production') posts to the real channel. Every other
        // environment (dev, staging, unset, anything unexpected) is redirected to the
        // matching dev- channel, e.g. #error-alerts becomes #dev-error-alerts.
        if (!in_array($env, self::PRODUCTION_ENVIRONMENTS, true)) {
            $channel = self::devChannel($channel);
        }
        $message = Arr::dot($message);
        $hookUrl = Config::get("shekel.slack_webhook");
        $payload = [
            "channel" => $channel,
            "username" => 'bot',
            "icon_emoji" => ":ghost:",
            "attachments" => [
                [
                    "color"=> self::TYPE[strtolower($type)],
                    "fields" => [
                        [
                            "title" => "Notes",
                            "value" => self::arr_to_string($message),
                            "short" => false
                        ]
                    ]
                ]
            ]
        ];
        try {
            if ($timeout !== null) {
                return Http::timeout($timeout)->withOptions(['connect_timeout' => min($timeout, 1)])
                    ->post($hookUrl, $payload);
            }
            return Http::post($hookUrl, $payload);
        } catch(\Throwable $th) {
            logger("Slack Notify Error", $payload);
        }
    }

    /**
     * #error-alerts -> #dev-error-alerts. A channel that already carries the dev- prefix
     * (for example one resolved by a service's own helper) is left alone.
     */
    private static function devChannel(string $channel): string
    {
        $name = ltrim($channel, '#');
        if (str_starts_with($name, self::NON_PRODUCTION_PREFIX)) {
            return '#' . $name;
        }
        return '#' . self::NON_PRODUCTION_PREFIX . $name;
    }

    private static function arr_to_string(array $message): string
    {
        $message = Arr::dot($message);
        $text = "";
        foreach($message as $key => $val) {
            try {
                $text .= "$key: $val\n";
            } catch(\Throwable $th) {
            }
        }
        return $text;
    }
}
