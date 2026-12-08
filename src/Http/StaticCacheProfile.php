<?php

declare(strict_types=1);

namespace Rias\CraftStaticCache\Http;

use Illuminate\Http\Request;
use Rias\CraftStaticCache\Configuration;
use Symfony\Component\HttpFoundation\Response;

/**
 * Caches anonymous HTML pages.
 *
 * Unlike Craft's `ResponseCacheability::isCacheable()`, it stores public responses without a lifetime, which stay
 * cached until they're invalidated or an element they show expires. Responses that have already expired, such as ones
 * that link to transforms that haven't been generated yet, get a TTL of 0 and aren't stored.
 */
class StaticCacheProfile
{
    public function __construct(
        private readonly Configuration $config,
        private readonly RoutePatternMatcher $patterns,
    ) {}

    public function isRequestCacheable(Request $request): bool
    {
        if (! $request->isMethodCacheable()) {
            return false;
        }

        if ($request->isSiteRequest() !== true || $request->isActionRequest() === true) {
            return false;
        }

        if ($request->isPreview() === true || $request->getHadToken() === true) {
            return false;
        }

        if ($request->user()) {
            return false;
        }

        return ! $this->patterns->matchesAny($request->decodedPath(), $this->config->excludedUriParts());
    }

    public function isResponseCacheable(Request $request, Response $response): bool
    {
        if ($response->getStatusCode() !== 200) {
            return false;
        }

        if ($response->headers->has('Set-Cookie')) {
            return false;
        }

        foreach (['private', 'no-store', 'no-cache'] as $directive) {
            if ($response->headers->hasCacheControlDirective($directive)) {
                return false;
            }
        }

        $contentType = (string) $response->headers->get('Content-Type', '');

        if ($contentType === '') {
            return true;
        }

        return str_contains(strtolower($contentType), 'text/html');
    }
}
