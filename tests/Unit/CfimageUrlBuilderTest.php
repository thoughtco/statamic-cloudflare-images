<?php

use Thoughtco\StatamicCloudflareImages\CfimageUrlBuilder;

beforeEach(function () {
    config()->set('cfimage.url', 'https://images.example.com');
    config()->set('cfimage.path', 'cfimage');
    config()->set('cfimage.signing_key', 'test-secret');
    config()->set('cfimage.disks', ['assets' => 'ASSETS', 'product_media' => 'MEDIA']);
    config()->set('cfimage.default_disk', 'assets');
});

function makeFakeMedia(string $disk, string $path): object
{
    return new class($disk, $path)
    {
        public function __construct(public string $disk, private string $path) {}

        public function getPathRelativeToRoot(): string
        {
            return $this->path;
        }
    };
}

/**
 * Splits a built {{ cfimage }} URL's path into [prefix, disk, sig, modifiers, key].
 */
function segments(string $url): array
{
    $parts = explode('/', ltrim(parse_url($url, PHP_URL_PATH), '/'));

    return [
        'prefix' => $parts[0],
        'disk' => $parts[1],
        'sig' => $parts[2],
        'modifiers' => $parts[3],
        'key' => implode('/', array_slice($parts, 4)),
    ];
}

it('returns null when there is no item', function () {
    expect(CfimageUrlBuilder::build(null, ['preset' => 'thumbnail']))->toBeNull();
    expect(CfimageUrlBuilder::build('', ['preset' => 'thumbnail']))->toBeNull();
});

it('returns null when there are no usable params', function () {
    expect(CfimageUrlBuilder::build('assets/book.jpg', []))->toBeNull();
});

it('throws when the signing key is not configured', function () {
    config()->set('cfimage.signing_key', null);

    CfimageUrlBuilder::build('assets/book.jpg', ['preset' => 'thumbnail']);
})->throws(RuntimeException::class);

it('builds a path-shaped url: /prefix/disk/sig/modifiers/key', function () {
    $url = CfimageUrlBuilder::build('book.jpg', ['preset' => 'thumbnail']);
    $parts = segments($url);

    expect($parts['prefix'])->toBe('cfimage')
        ->and($parts['disk'])->toBe('assets')
        ->and($parts['sig'])->toHaveLength(64)
        ->and($parts['modifiers'])->toBe('p_thumbnail')
        ->and($parts['key'])->toBe('book.jpg')
        ->and(parse_url($url, PHP_URL_QUERY))->toBeNull();
});

it('encodes raw params (no preset) as a comma-joined key_value modifiers segment', function () {
    $url = CfimageUrlBuilder::build('book.jpg', ['width' => 300, 'height' => 200, 'quality' => 80, 'format' => 'avif', 'dpr' => 2]);

    expect(segments($url)['modifiers'])->toBe('w_300,h_200,q_80,fm_avif,dpr_2');
});

it('keeps a fit value containing an underscore intact (split on first underscore only)', function () {
    $url = CfimageUrlBuilder::build('book.jpg', ['width' => 300, 'fit' => 'crop_focal']);

    expect(segments($url)['modifiers'])->toBe('w_300,fit_crop_focal');
});

it('prefers a preset over raw params when both are given', function () {
    $url = CfimageUrlBuilder::build('book.jpg', ['preset' => 'thumbnail', 'width' => 999]);

    expect(segments($url)['modifiers'])->toBe('p_thumbnail');
});

it('produces a deterministic signature for identical inputs', function () {
    $first = CfimageUrlBuilder::build('book.jpg', ['preset' => 'thumbnail']);
    $second = CfimageUrlBuilder::build('book.jpg', ['preset' => 'thumbnail']);

    expect($first)->toBe($second);
});

it('changes the signature when any part of the url changes, so it cannot be tampered with', function () {
    $sigForThumbnail = segments(CfimageUrlBuilder::build('book.jpg', ['preset' => 'thumbnail']))['sig'];
    $sigForLarge = segments(CfimageUrlBuilder::build('book.jpg', ['preset' => 'large']))['sig'];

    expect($sigForThumbnail)->not->toBe($sigForLarge);
});

it('percent-encodes each path segment of the key without touching the slashes', function () {
    $url = CfimageUrlBuilder::build('sub/my photo.jpg', ['preset' => 'thumbnail']);

    expect(segments($url)['key'])->toBe('sub/my%20photo.jpg');
});

it('routes a Media-like object (duck-typed disk + getPathRelativeToRoot) to its own disk', function () {
    $media = makeFakeMedia('product_media', '42/cover.jpg');

    $url = CfimageUrlBuilder::build($media, ['preset' => 'large']);
    $parts = segments($url);

    expect($parts['disk'])->toBe('product_media')
        ->and($parts['key'])->toBe('42/cover.jpg');
});

it('refuses to build a url for a disk that is not in the allow-list', function () {
    $media = makeFakeMedia('some_unlisted_disk', '42/cover.jpg');

    expect(CfimageUrlBuilder::build($media, ['preset' => 'thumbnail']))->toBeNull();
});

it('honours a configured path prefix other than the default', function () {
    config()->set('cfimage.path', 'img');

    $url = CfimageUrlBuilder::build('book.jpg', ['preset' => 'thumbnail']);

    expect(segments($url)['prefix'])->toBe('img');
});
