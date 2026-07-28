<?php

namespace Thoughtco\StatamicCloudflareImages\Tests;

use Illuminate\Encryption\Encrypter;
use Statamic\Testing\AddonTestCase;
use Thoughtco\StatamicCloudflareImages\ServiceProvider;

class TestCase extends AddonTestCase
{
    protected string $addonServiceProvider = ServiceProvider::class;

    protected $shouldFakeVersion = true;

    protected function resolveApplicationConfiguration($app)
    {
        parent::resolveApplicationConfiguration($app);

        $app['config']->set('app.key', 'base64:'.base64_encode(Encrypter::generateKey($app['config']['app.cipher'])));
    }
}
