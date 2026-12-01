<?php

namespace Thoughtco\StatamicCloudflareImages\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Process;

class PublishCfimagePresets extends Command
{
    protected $signature = 'cfimage:publish {--deploy : Also run `wrangler deploy` after regenerating}';

    protected $description = "Regenerate the cfimage Worker's wrangler.toml and preset table from config/cfimage.php";

    protected string $workerDir = 'workers/cfimage';

    public function handle(): int
    {
        $workerPath = base_path($this->workerDir);

        if (! is_dir($workerPath)) {
            $this->components->error("Worker source not found at {$this->workerDir}. Run `php artisan vendor:publish --tag=cfimage-worker` first.");

            return self::FAILURE;
        }

        $disks = config('cfimage.disks', []);
        $buckets = $this->resolveBucketNames($disks);

        if ($buckets === null) {
            return self::FAILURE;
        }

        $presets = config('cfimage.presets', []);
        $path = trim(config('cfimage.path'), '/');

        file_put_contents("{$workerPath}/src/presets.generated.js", $this->renderPresetsFile($presets, $disks, $path, $this->resolveCache()));
        file_put_contents("{$workerPath}/wrangler.toml", $this->renderWranglerToml($disks, $buckets, $path));

        $this->components->info(sprintf(
            'Regenerated wrangler.toml and presets.generated.js from config/cfimage.php (%d presets, %d disks).',
            count($presets),
            count($disks)
        ));

        if (! $this->option('deploy')) {
            return self::SUCCESS;
        }

        $deployed = true;

        $this->components->task('Deploying Worker (wrangler deploy)', function () use ($workerPath, &$deployed) {
            $result = Process::path($workerPath)->timeout(120)->run('npx wrangler deploy');

            if (! $result->successful()) {
                $this->newLine();
                $this->components->error(trim($result->errorOutput()) ?: 'wrangler deploy failed.');
                $deployed = false;
            }

            return $result->successful();
        });

        return $deployed ? self::SUCCESS : self::FAILURE;
    }

    /**
     * Pull each disk's bucket name from filesystems.php (the disk's actual
     * config) rather than duplicating it in config/cfimage.php — one source
     * of truth for the bucket name, one for which disks cfimage.php exposes.
     *
     * @return array<string, string>|null
     */
    protected function resolveBucketNames(array $disks): ?array
    {
        $buckets = [];

        foreach (array_keys($disks) as $disk) {
            $bucket = config("filesystems.disks.{$disk}.bucket");

            if (! $bucket) {
                $this->components->error("Disk [{$disk}] (in config('cfimage.disks')) has no 'bucket' configured in config/filesystems.php — refusing to generate a wrangler.toml with a blank bucket name.");

                return null;
            }

            $buckets[$disk] = $bucket;
        }

        return $buckets;
    }

    /**
     * Defaults are applied per key because mergeConfigFrom() is shallow — a
     * host app that published its config with only some of these keys would
     * otherwise lose the rest.
     *
     * @return array{browserTtl: int, edgeTtl: int|null}
     */
    protected function resolveCache(): array
    {
        return [
            'browserTtl' => (int) config('cfimage.cache.browser_ttl', 31536000),
            'edgeTtl' => config('cfimage.cache.enabled', true)
                ? (int) config('cfimage.cache.edge_ttl', 604800)
                : null,
        ];
    }

    protected function renderPresetsFile(array $presets, array $disks, string $path, array $cache): string
    {
        $presetsJson = json_encode($presets, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        $disksJson = json_encode($disks, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        $pathJson = json_encode($path);
        $cacheJson = json_encode($cache, JSON_PRETTY_PRINT);

        return <<<JS
        // GENERATED FILE — do not edit by hand.
        // Regenerate with `php artisan cfimage:publish` (config/cfimage.php is the source of truth).
        export const presets = {$presetsJson};

        // Maps a disk handle (from the signed URL) to its R2 binding name on `env`.
        // Binding names here must exist in wrangler.toml's [[r2_buckets]] entries.
        export const disks = {$disksJson};

        // URL path prefix — must match wrangler.toml's route pattern below.
        export const routePrefix = {$pathJson};

        // Cache lifetimes in seconds. `edgeTtl` is null when edge caching is off.
        export const cacheTtl = {$cacheJson};

        JS;
    }

    protected function renderWranglerToml(array $disks, array $buckets, string $path): string
    {
        $worker = config('cfimage.worker');

        $r2Buckets = collect($disks)->map(function (string $binding, string $disk) use ($buckets) {
            return <<<TOML
            [[r2_buckets]]
            binding = "{$binding}"
            bucket_name = "{$buckets[$disk]}" # {$disk}
            TOML;
        })->implode("\n\n");

        $routeHost = parse_url(config('cfimage.url'), PHP_URL_HOST);

        $accountId = $worker['account_id']
            ? "account_id = \"{$worker['account_id']}\"\n"
            : '';

        $cacheEnabled = $this->resolveCache()['edgeTtl'] === null ? 'false' : 'true';

        return <<<TOML
        # GENERATED FILE — do not edit by hand.
        # Regenerate with `php artisan cfimage:publish` (config/cfimage.php is the source of truth).

        name = "{$worker['name']}"
        main = "src/index.js"
        compatibility_date = "{$worker['compatibility_date']}"
        {$accountId}
        routes = [
          { pattern = "{$routeHost}/{$path}/*", zone_name = "{$worker['zone_name']}" },
        ]

        {$r2Buckets}

        # Cloudflare doesn't cache Worker-generated responses unless this is on.
        # The Worker version is part of the cache key, so each deploy starts with
        # an empty cache (which is how preset changes take effect).
        [cache]
        enabled = {$cacheEnabled}

        [images]
        binding = "IMAGES"

        # Secrets are never generated into this file — set once with:
        #   wrangler secret put CFIMAGE_SIGNING_KEY
        # and it must match CFIMAGE_SIGNING_KEY in the Laravel app's .env exactly.

        TOML;
    }
}
