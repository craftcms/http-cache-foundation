<?php

declare(strict_types=1);

namespace Rias\CraftStaticCache\Listeners;

use CraftCms\Cms\Cache\Events\CacheTagsInvalidated;
use CraftCms\Cms\Entry\Elements\Entry;
use Rias\CraftStaticCache\Invalidator;

readonly class InvalidateStaticCacheForElement
{
    public function __construct(
        private Invalidator $invalidator,
    ) {}

    public function handle(CacheTagsInvalidated $event): void
    {
        $this->invalidator->clearRules('all');

        if ($event->element instanceof Entry) {
            $this->invalidator->clearRulesForEntry($event->element);
        }
    }
}
