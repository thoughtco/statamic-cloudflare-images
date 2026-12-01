<?php

use Illuminate\Support\Facades\File;

beforeEach(function () {
    config()->set('cfimage.url', 'https://images.example.com');
    config()->set('cfimage.path', 'cfimage');
    config()->set('cfimage.disks', ['assets' => 'ASSETS']);
    config()->set('filesystems.disks.assets.bucket', 'my-bucket');

    $this->basePath = sys_get_temp_dir().'/cfimage-'.uniqid();
    $this->originalBasePath = $this->app->basePath();
    $this->app->setBasePath($this->basePath);
    File::makeDirectory($this->basePath.'/workers/cfimage/src', 0755, true);
});

afterEach(function () {
    $this->app->setBasePath($this->originalBasePath);
    File::deleteDirectory($this->basePath);
});

function publishedWorkerFile(string $file): string
{
    return File::get(base_path('workers/cfimage/'.$file));
}

it('enables edge caching with a lifetime by default', function () {
    $this->artisan('cfimage:publish')->assertSuccessful();

    expect(publishedWorkerFile('wrangler.toml'))->toContain("[cache]\nenabled = true")
        ->and(publishedWorkerFile('src/presets.generated.js'))
        ->toContain('"browserTtl": 31536000')
        ->toContain('"edgeTtl": 604800');
});

it('uses the configured lifetimes', function () {
    config()->set('cfimage.cache', ['enabled' => true, 'edge_ttl' => '60', 'browser_ttl' => '120']);

    $this->artisan('cfimage:publish')->assertSuccessful();

    expect(publishedWorkerFile('src/presets.generated.js'))
        ->toContain('"browserTtl": 120')
        ->toContain('"edgeTtl": 60');
});

it('keeps the default lifetimes when only some cache keys are configured', function () {
    config()->set('cfimage.cache', ['edge_ttl' => 60]);

    $this->artisan('cfimage:publish')->assertSuccessful();

    expect(publishedWorkerFile('wrangler.toml'))->toContain("[cache]\nenabled = true")
        ->and(publishedWorkerFile('src/presets.generated.js'))
        ->toContain('"browserTtl": 31536000')
        ->toContain('"edgeTtl": 60');
});

it('turns edge caching off when disabled', function () {
    config()->set('cfimage.cache.enabled', false);

    $this->artisan('cfimage:publish')->assertSuccessful();

    expect(publishedWorkerFile('wrangler.toml'))->toContain("[cache]\nenabled = false")
        ->and(publishedWorkerFile('src/presets.generated.js'))->toContain('"edgeTtl": null');
});
