// GENERATED FILE — do not edit by hand.
// Regenerate with `php artisan cfimage:publish` (config/cfimage.php is the source of truth).
export const presets = {};

// Maps a disk handle (from the signed URL) to its R2 binding name on `env`.
// Binding names here must exist in wrangler.toml's [[r2_buckets]] entries.
export const disks = {};

// URL path prefix — must match wrangler.toml's route pattern below.
export const routePrefix = "cfimage";

// Cache lifetimes in seconds. `edgeTtl` is null when edge caching is off.
export const cacheTtl = {
    "browserTtl": 31536000,
    "edgeTtl": 604800
};
