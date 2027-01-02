<?php

namespace Shekel\ShekelLib\ErrorAlerts;

use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

/**
 * Registered by ShekelServiceProvider. Outside production, testing and local, errors a service
 * logs or reports are also posted to Slack (S20-5275). Elsewhere nothing is registered.
 */
class ErrorAlertsServiceProvider extends ServiceProvider
{
    public function boot()
    {
        if (SlackErrorAlerts::active()) {
            Event::listen(MessageLogged::class, [SlackErrorAlerts::class, 'handle']);
        }
    }
}
