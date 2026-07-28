<?php

namespace Thoughtco\StatamicCloudflareImages;

use Statamic\Providers\AddonServiceProvider;

class ServiceProvider extends AddonServiceProvider
{
    protected $commands = [
        Commands\PublishCfimagePresets::class,
    ];

    public function boot()
    {
        parent::boot();

        $this->mergeConfigFrom($config = __DIR__.'/../config/cfimage.php', 'cfimage');

        $this->publishes([
            $config => config_path('cfimage.php'),
        ], 'cfimage-config');

        $this->publishes([
            __DIR__.'/../resources/worker' => base_path('workers/cfimage'),
        ], 'cfimage-worker');
    }
}
