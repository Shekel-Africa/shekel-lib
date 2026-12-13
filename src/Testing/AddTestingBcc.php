<?php

namespace Shekel\ShekelLib\Testing;

use Illuminate\Mail\Events\MessageSending;

/**
 * MessageSending listener: while testing mode is active, BCC every outgoing email to the configured
 * @shekel.africa addresses (config('shekel.testing_mode.bcc'), never the request).
 */
class AddTestingBcc
{
    public function handle(MessageSending $event): void
    {
        if (!TestingMode::active()) {
            return;
        }
        $addresses = TestingMode::bccAddresses();
        if ($addresses !== [] && method_exists($event->message, 'addBcc')) {
            $event->message->addBcc(...$addresses);
        }
    }
}
