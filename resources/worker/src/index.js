import { presets, disks, routePrefix, cacheTtl } from './presets.generated.js';

// Glide-style `fit` values -> Workers Images binding `fit` values.
const FIT_MAP = {
	crop: 'cover',
	crop_focal: 'cover',
	fill: 'cover',
	contain: 'contain',
	stretch: 'squeeze',
};

// Glide-style `fm` values -> Workers Images binding output format subtypes.
// Glide/browsers use `jpg`, but the Images binding only accepts the
// `image/jpeg` MIME type — passing `image/jpg` fails with
// IMAGES_TRANSFORM_ERROR 9432 (invalid output format).
const FORMAT_MAP = {
	jpg: 'jpeg',
};

// The client only ever sees a bare 404 — distinct reasons (bad signature,
// unknown disk, malformed modifiers, missing source file) are logged
// server-side instead, so a prober can't use the response to tell which
// part of a forged/malformed URL is wrong.
function notFound(reason) {
	console.error(`cfimage 404: ${reason}`);

	// Without no-store the edge cache may apply heuristic freshness to this, so
	// a missing image would keep 404ing after its source file is uploaded.
	return new Response('Not found', { status: 404, headers: { 'Cache-Control': 'no-store' } });
}

// Workers Cache (the [cache] block in wrangler.toml) stores responses according
// to this header. s-maxage is the edge lifetime: it's separate from max-age so
// a source file replaced at the same key is picked up by the edge well before
// a browser's own copy expires.
function cacheControl() {
	const directives = ['public', `max-age=${cacheTtl.browserTtl}`];

	if (cacheTtl.edgeTtl !== null) {
		directives.push(`s-maxage=${cacheTtl.edgeTtl}`);
	}

	return [...directives, 'immutable'].join(', ');
}

// Must exactly match CfimageUrlBuilder::sign() in the PHP package — signs
// the full path with the `sig` segment spliced back out. Path segment
// order is fixed by construction, so there's no canonical-ordering step
// (unlike a query-string scheme) that the two sides have to agree on
// independently.
async function isSignatureValid(segments, sig, env) {
	if (!sig || !env.CFIMAGE_SIGNING_KEY) return false;

	const pathWithoutSig = [...segments.slice(0, 3), ...segments.slice(4)].join('/');

	const key = await crypto.subtle.importKey(
		'raw',
		new TextEncoder().encode(env.CFIMAGE_SIGNING_KEY),
		{ name: 'HMAC', hash: 'SHA-256' },
		false,
		['sign']
	);

	const mac = await crypto.subtle.sign('HMAC', key, new TextEncoder().encode(pathWithoutSig));
	const expected = [...new Uint8Array(mac)].map((b) => b.toString(16).padStart(2, '0')).join('');

	// Fixed-length hex digests — safe to compare directly.
	return expected === sig;
}

// `modifiers` is either `p_<preset>` or a comma-joined `key_value` list
// (e.g. `w_300,h_200,fit_crop_focal`) — split each pair on the *first*
// underscore only, since a value itself (crop_focal) can contain one.
function resolveOptions(modifiers) {
	if (modifiers.startsWith('p_')) {
		return presets[modifiers.slice(2)] ?? null;
	}

	const options = {};

	for (const pair of modifiers.split(',')) {
		const separator = pair.indexOf('_');
		if (separator === -1) continue;

		const key = pair.slice(0, separator);
		const value = pair.slice(separator + 1);

		if (key === 'w' || key === 'h' || key === 'q' || key === 'dpr') {
			options[key] = Number(value);
		} else if (key === 'fm' || key === 'fit') {
			options[key] = value;
		}
	}

	return options.w || options.h ? options : null;
}

export default {
	async fetch(request, env) {
		const url = new URL(request.url);
		const segments = url.pathname.split('/');

		// Path shape: /<routePrefix>/<disk>/<sig>/<modifiers>/<key...>
		const [, prefix, disk, sig, modifiers, ...keyParts] = segments;

		if (prefix !== routePrefix) {
			return notFound(`path prefix mismatch (${prefix})`);
		}

		if (!(await isSignatureValid(segments, sig, env))) {
			return notFound('invalid signature');
		}

		const options = modifiers ? resolveOptions(modifiers) : null;

		if (!options) {
			return notFound(`unresolvable modifiers (${modifiers})`);
		}

		const bindingName = disks[disk];
		const bucket = bindingName && env[bindingName];

		if (!bucket) {
			return notFound(`unknown disk (${disk})`);
		}

		const key = decodeURIComponent(keyParts.join('/'));
		const object = await bucket.get(key);

		if (!object) {
			return notFound(`source not found (${disk}/${key})`);
		}

		const dpr = options.dpr ?? 1;

		const transformed = env.IMAGES.input(object.body).transform({
			width: options.w ? Math.round(options.w * dpr) : undefined,
			height: options.h ? Math.round(options.h * dpr) : undefined,
			fit: FIT_MAP[options.fit] ?? 'scale-down',
		});

		// .output() resolves to a result object with the response() method —
		// the whole chain up to and including .output() must be awaited
		// first, or .response() is called on the still-pending Promise.
		const output = await transformed.output({
			format: options.fm ? `image/${FORMAT_MAP[options.fm] ?? options.fm}` : 'image/webp',
			quality: options.q,
		});

		const response = output.response();

		response.headers.set('Cache-Control', cacheControl());

		return response;
	},
};
