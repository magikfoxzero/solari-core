<?php

namespace NewSolari\Core\Module\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use NewSolari\Core\Module\ModuleRegistry;
use NewSolari\Core\Services\ChannelRegistry;

class ModuleClearCacheCommand extends Command
{
    protected $signature = 'module:clear-cache';
    protected $description = 'Clear the discovered modules cache, and every app\'s cached module statuses and websocket channel list';

    public function handle(): int
    {
        $registry = app(ModuleRegistry::class);

        // Module statuses and the channel list are in the shared cache store, so clearing them
        // here clears them for every app: run this in any one app after editing core_modules or
        // websocket_channels by hand. (The discovery cache is per app: it scans this app's files.)
        $ids = array_merge(array_keys($registry->getDiscoveredModules()), array_keys($registry->getAllModules()));
        if (Schema::hasTable('core_modules')) {
            // id is a string column: pluck()'s values are typed mixed
            $ids = array_merge($ids, DB::table('core_modules')->pluck('id')->filter(fn ($id): bool => is_string($id))->values()->all());
        }
        $ids = array_values(array_unique($ids));
        foreach ($ids as $id) {
            $registry->clearCache($id);
        }
        app(ChannelRegistry::class)->clearCache();

        $registry->clearDiscoveryCache();
        $this->info('Module discovery cache cleared; cached status of '.count($ids).' modules and the channel list cleared for every app.');

        return 0;
    }
}
