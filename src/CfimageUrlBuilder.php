<?php

namespace Thoughtco\StatamicCloudflareImages;

use RuntimeException;
use Statamic\Contracts\Assets\Asset as AssetContract;

/**
 * Builds signed URLs for the {{ cfimage }} tag, pointing at the Cloudflare
 * Worker in resources/worker/ (published to workers/cfimage/ in the host
 * app). The signature, preset/modifiers, and source key all live in the URL
 * *path* rather than the query string — a CDN cache rule or proxy that
 * strips/ignores query strings can't silently break signing or collapse
 * distinct variants onto one cache entry. Path segment order is fixed by
 * construction, so unlike a query string there's no canonical-ordering step
 * that the Worker has to independently agree on.
 *
 * Path shape: /<prefix>/<disk>/<sig>/<modifiers>/<key...>
 * The Worker's isSignatureValid() reconstructs this exactly by splicing the
 * sig segment back out, so any change here must be mirrored there.
 */
class CfimageUrlBuilder
{
    public static function build(mixed $item, array $params = []): ?string
    {
        $target = static::resolveTarget($item);

        if (! $target) {
            return null;
        }

        [$disk, $key] = $target;

        $modifiers = static::resolveModifiers($params);

        if (! $modifiers) {
            return null;
        }

        $prefix = trim(config('cfimage.path'), '/');
        $encodedKey = static::encodeKey($key);

        $pathWithoutSig = "/{$prefix}/{$disk}/{$modifiers}/{$encodedKey}";

        $sig = static::sign($pathWithoutSig);

        return rtrim(config('cfimage.url'), '/')."/{$prefix}/{$disk}/{$sig}/{$modifiers}/{$encodedKey}";
    }

    /**
     * A preset becomes a single `p_<name>` segment. Raw params become a
     * compact `key_value` list, comma-joined (e.g. `w_300,h_200,fit_crop`) —
     * the underscore separator (rather than concatenating key+value) means
     * the Worker can split each pair on the *first* underscore only, so a
     * value like `fit=crop_focal` still parses correctly.
     */
    protected static function resolveModifiers(array $params): ?string
    {
        if ($preset = $params['preset'] ?? null) {
            return 'p_'.$preset;
        }

        $raw = array_filter([
            'w' => $params['width'] ?? $params['w'] ?? null,
            'h' => $params['height'] ?? $params['h'] ?? null,
            'q' => $params['quality'] ?? $params['q'] ?? null,
            'fm' => $params['format'] ?? $params['fm'] ?? null,
            'dpr' => $params['dpr'] ?? null,
            'fit' => $params['fit'] ?? null,
        ], fn ($value) => ! is_null($value));

        if (! $raw) {
            return null;
        }

        $pairs = [];

        foreach ($raw as $key => $value) {
            $pairs[] = "{$key}_{$value}";
        }

        return implode(',', $pairs);
    }

    /**
     * Resolve an item down to [disk, key]. Statamic Assets know their own
     * disk via their container; Spatie Media models (e.g. Lunar product
     * images) are duck-typed rather than hard-coded to the Spatie class, so
     * this doesn't gain a hard dependency on any particular e-commerce
     * package. A bare string falls back to the configured default disk.
     *
     * Returns null (refuses to build a URL) for anything on a disk that
     * isn't explicitly allow-listed in config('cfimage.disks') — the disk
     * name ends up inside the signed path, so an unlisted disk must never
     * make it into a URL in the first place.
     */
    protected static function resolveTarget(mixed $item): ?array
    {
        $disks = config('cfimage.disks', []);

        if ($item instanceof AssetContract) {
            $disk = $item->container()->diskHandle();

            return isset($disks[$disk]) ? [$disk, ltrim($item->path(), '/')] : null;
        }

        if (is_object($item) && isset($item->disk) && method_exists($item, 'getPathRelativeToRoot')) {
            $disk = $item->disk;

            return isset($disks[$disk]) ? [$disk, ltrim($item->getPathRelativeToRoot(), '/')] : null;
        }

        if (is_string($item) && $item !== '') {
            $disk = config('cfimage.default_disk');

            return isset($disks[$disk]) ? [$disk, ltrim($item, '/')] : null;
        }

        return null;
    }

    protected static function encodeKey(string $key): string
    {
        return implode('/', array_map('rawurlencode', explode('/', $key)));
    }

    protected static function sign(string $path): string
    {
        $secret = config('cfimage.signing_key');

        if (! $secret) {
            throw new RuntimeException('CFIMAGE_SIGNING_KEY is not set — cannot sign a {{ cfimage }} URL.');
        }

        return hash_hmac('sha256', $path, $secret);
    }
}
