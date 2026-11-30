<?php

declare(strict_types=1);

namespace Rias\CraftStaticCache\Warming;

use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Field\Matrix;
use CraftCms\Cms\Section\Data\Section;
use CraftCms\Cms\Site\Data\Site;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\Support\Facades\Sections;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\Url;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Config;
use Rias\CraftStaticCache\Configuration;
use Rias\CraftStaticCache\Http\RoutePatternMatcher;
use Rias\CraftStaticCache\Repositories\CacheEntryRepository;
use Rias\CraftStaticCache\Stores\StaticCacheStore;
use Rias\CraftStaticCache\Warming\Data\WarmableUrl;
use Uri\Rfc3986\Uri;

readonly class WarmableUrlCollector
{
    private const int PageSize = 100;

    public function __construct(
        private Configuration $config,
        private RoutePatternMatcher $patterns,
        private CacheEntryRepository $cacheEntries,
        private StaticCacheStore $store,
        private WarmableSiteMatcher $sites,
    ) {}

    /**
     * @param  list<string>  $include
     * @param  list<string>  $exclude
     * @return array{urls: list<WarmableUrl>, warnings: list<string>}
     */
    public function collect(array $include = [], array $exclude = [], bool $uncached = false): array
    {
        /** @var Collection<int, Site> $sites */
        $sites = Sites::getAllSites()
            ->filter(fn (Site $site) => $site->hasUrls && $site->getEnabled())
            ->values();

        $urls = [];
        $warnings = [];

        foreach ($this->entryUrls($sites) as $url) {
            $this->add($urls, $url, $sites);
        }

        foreach (Config::array('craft.static-cache.warming.urls', []) as $url) {
            if (Url::isAbsoluteUrl($url)) {
                if (! $this->add($urls, $url, $sites)) {
                    $warnings[] = "Ignored external warm URL [{$url}].";
                }

                continue;
            }

            foreach ($sites as $site) {
                $this->add($urls, Url::siteUrl($url, null, null, $site->id), $sites);
            }
        }

        return [
            'urls' => array_values(array_filter(
                $urls,
                fn (WarmableUrl $url) => $this->shouldWarm($url, $include, $exclude, $uncached),
            )),
            'warnings' => $warnings,
        ];
    }

    /**
     * Live entry URLs, loaded a page at a time.
     *
     * Each site is queried on its own, so paging by element ID sees one row per entry. Entries in sections or Matrix
     * fields without a template or route on that site are skipped, as their URLs return 404.
     *
     * @param  Collection<int, Site>  $sites
     * @return iterable<string>
     */
    private function entryUrls(Collection $sites): iterable
    {
        $sections = Sections::getAllSections();
        $matrixFields = Fields::getFieldsByType(Matrix::class);

        foreach ($sites as $site) {
            $sectionIds = $sections
                ->reject(static function (Section $section) use ($site): bool {
                    $settings = $section->getSiteSettings()[(int) $site->id] ?? null;

                    return $settings?->hasUrls === true && ($settings->template || $settings->route);
                })
                ->pluck('id')
                ->all();
            $fieldIds = $matrixFields
                ->reject(
                    static fn (Matrix $field): bool => (bool) (
                        $field->siteSettings[(string) $site->uid]['template'] ?? null
                        ?: $field->siteSettings[(string) $site->uid]['route'] ?? null
                    ),
                )
                ->pluck('id')
                ->all();

            $entries = Entry::find()
                ->siteId($site->id)
                ->status('live')
                ->uri(':notempty:')
                ->drafts(false)
                ->provisionalDrafts(false)
                ->where(
                    static fn (Builder $query) => $query
                        ->whereNull('entries.sectionId')
                        ->orWhereNotIn('entries.sectionId', $sectionIds),
                )
                ->where(
                    static fn (Builder $query) => $query
                        ->whereNull('entries.fieldId')
                        ->orWhereNotIn('entries.fieldId', $fieldIds),
                );

            foreach ($entries->lazyById(self::PageSize)->chunk(self::PageSize) as $page) {
                foreach ($page as $entry) {
                    $url = $entry->getUrl();

                    if ($url !== null && $url !== '') {
                        yield $url;
                    }
                }

                // Hydrated entries hold reference cycles, so free each page before loading the next.
                unset($page, $entry);
                gc_collect_cycles();
            }
        }
    }

    /**
     * @param  array<string, WarmableUrl>  $urls
     * @param  Collection<int, Site>  $sites
     */
    private function add(array &$urls, string $url, Collection $sites): bool
    {
        $uri = Uri::parse($url);

        if (! $uri instanceof Uri) {
            return false;
        }

        $warmable = $this->normalize($uri, $sites);

        if (! $warmable instanceof WarmableUrl) {
            return false;
        }

        $urls[$warmable->key()] = $warmable;

        return true;
    }

    /**
     * @param  list<string>  $include
     * @param  list<string>  $exclude
     */
    private function shouldWarm(WarmableUrl $url, array $include, array $exclude, bool $uncached): bool
    {
        if ($include !== [] && ! $this->patterns->matchesAny($url->path, $include)) {
            return false;
        }

        if ($exclude !== [] && $this->patterns->matchesAny($url->path, $exclude)) {
            return false;
        }

        if (! $uncached) {
            return true;
        }

        $entry = $this->cacheEntries->findFor($url->host, $url->path, $url->query, $url->siteId);

        return $entry === null || ! $this->store->has($entry->key);
    }

    /** @param Collection<int, Site> $sites */
    private function normalize(Uri $uri, Collection $sites): ?WarmableUrl
    {
        $host = $uri->getHost();

        if ($host === null) {
            return null;
        }

        $site = $this->sites->match($uri, $sites);

        if (! $site instanceof Site) {
            return null;
        }

        if ($uri->getScheme() === null) {
            $uri = $uri->withScheme('https');
        }

        if ($uri->getPath() === '') {
            $uri = $uri->withPath('/');
        }

        $path = str(rawurldecode($uri->getPath()))
            ->trim('/')
            ->start('/');
        $path = $path->value() === '/' ? '/' : $path->rtrim('/')->value();

        return new WarmableUrl(
            url: $uri->toString(),
            host: $host,
            path: $path,
            query: $this->normalizedQuery($uri->getQuery() ?? ''),
            siteId: $site->id,
        );
    }

    private function normalizedQuery(string $query): string
    {
        if ($query === '') {
            return '';
        }

        $parameters = [];
        parse_str($query, $parameters);

        if ($parameters === []) {
            return '';
        }

        if ($this->config->queryParametersIgnoredByDefault()) {
            $parameters = Arr::only($parameters, $this->config->allowedQueryParameters());
        }

        ksort($parameters);

        return Arr::query($parameters);
    }
}
