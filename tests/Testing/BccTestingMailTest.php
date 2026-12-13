<?php

namespace Shekel\ShekelLib\Tests\Testing;

use Illuminate\Support\Facades\Mail;
use Shekel\ShekelLib\Testing\TestingMode;

class BccTestingMailTest extends TestingModeTestCase
{
    public function test_bcc_is_added_while_active(): void
    {
        TestingMode::activate(self::TOKEN);

        $this->send();

        $this->assertSame(self::BCC, $this->lastBcc());
    }

    public function test_no_bcc_while_inactive(): void
    {
        $this->send();

        $this->assertSame([], $this->lastBcc());
    }

    public function test_no_bcc_after_reset(): void
    {
        TestingMode::activate(self::TOKEN);
        $this->send();
        TestingMode::reset();
        $this->send();

        $this->assertSame([], $this->lastBcc());
    }

    public function test_invalid_configured_addresses_are_dropped(): void
    {
        config()->set('shekel.testing_mode.bcc', ['qa@shekel.africa', 'leak@example.test']);
        TestingMode::activate(self::TOKEN);

        $this->send();

        $this->assertSame(['qa@shekel.africa'], $this->lastBcc());
    }

    public function test_existing_bcc_is_kept(): void
    {
        TestingMode::activate(self::TOKEN);

        Mail::raw('hello', fn ($m) => $m->to('dealer@example.test')->bcc('ops@example.test')->subject('Test'));

        $this->assertSame(array_merge(['ops@example.test'], self::BCC), $this->lastBcc());
    }

    private function send(): void
    {
        Mail::raw('hello', fn ($m) => $m->to('dealer@example.test')->subject('Test'));
    }

    private function lastBcc(): array
    {
        $message = Mail::mailer('array')->getSymfonyTransport()->messages()->last()->getOriginalMessage();

        return array_map(fn ($address) => $address->getAddress(), $message->getBcc());
    }
}
