<?php

namespace Thoughtco\StatamicCloudflareImages\Tags;

use Statamic\Facades\Asset;
use Statamic\Tags\Tags;
use Thoughtco\StatamicCloudflareImages\CfimageUrlBuilder;

/**
 * {{ cfimage }} — a drop-in-shaped alternative to {{ glide }} that serves
 * images through a Cloudflare Worker (see resources/worker/) instead of
 * Glide/GD on this server. Mirrors Glide's tag shape (wildcard field access,
 * tag-pair yielding `url`, self-closing as an attribute, `src=` param for
 * dynamic values) so templates read the same either way.
 */
class Cfimage extends Tags
{
    /**
     * Maps to {{ cfimage:field }}, where `field` is a context variable
     * containing an asset (or asset path/id).
     */
    public function wildcard($tag)
    {
        $field = explode(':', $this->tag, 2)[1];

        return $this->respond($this->context->value($field));
    }

    /**
     * Maps to {{ cfimage }}, passing the asset via src/id/path — used for
     * dynamic values, e.g. {{ cfimage src="{ mobile_image ?? image }" }}.
     */
    public function index()
    {
        return $this->respond($this->params->get(['src', 'id', 'path']));
    }

    protected function respond($item)
    {
        $url = CfimageUrlBuilder::build($this->resolveItem($item), $this->params->all());

        if ($this->isPair) {
            return $this->parse(['url' => $url]);
        }

        return $url;
    }

    protected function resolveItem($item)
    {
        if (is_string($item) && ($asset = Asset::find($item))) {
            return $asset;
        }

        return $item;
    }
}
