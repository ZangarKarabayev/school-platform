<?php

namespace Tests;

use App\Modules\Identity\Application\Contracts\EdsSignatureVerifier;
use App\Modules\Identity\Infrastructure\Security\FakeEdsSignatureVerifier;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // OTP tests must never use a real WhatsApp token from the local .env.
        config(['services.whatsapp.access_token' => null]);

        $this->app->bind(EdsSignatureVerifier::class, FakeEdsSignatureVerifier::class);
    }
}
