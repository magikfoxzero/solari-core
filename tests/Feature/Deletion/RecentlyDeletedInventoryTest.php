<?php

namespace NewSolari\Core\Tests\Feature\Deletion;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Schema;
use NewSolari\Core\Deletion\RecentlyDeleted;
use NewSolari\Core\Plugin\MiniAppBase;
use NewSolari\Core\Services\ArchiveService;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * "Recently deleted"'s inventory (RecentlyDeleted::TYPES, LEFT_OUT) against the app as core loads
 * it: every MiniAppBase module is in or out with a reason, each listed type is its plugin's records
 * with the columns the view reads, gated as the module's own DELETE route is, and its "kept until"
 * names a table the archive can move rows from. The rule itself (who sees and restores what) is
 * tests/Property/RecentlyDeletedPropertyTest's.
 */
class RecentlyDeletedInventoryTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Listed tables without a deleted_by column: their deleted records are seen by their owner, the
     * partition's admins and system users, not by whoever deleted them (no record of who did). Each
     * module's own schema (2026-12-07); a module that adds the column moves out of this list.
     *
     * @var list<string>
     */
    private const NO_DELETER = ['budgets', 'entities', 'invoices', 'news', 'people', 'places', 'support_tickets'];

    /**
     * Listed tables archive:records never moves (not in archive.tables): their deleted records stay
     * restorable, "kept until" null.
     *
     * @var list<string>
     */
    private const NEVER_ARCHIVED = ['news', 'receipts', 'support_tickets'];

    /**
     * Every concrete MiniAppBase plugin of the NewSolari packages (a *Plugin class).
     *
     * @return list<string>
     */
    private static function miniAppPlugins(): array
    {
        $loader = require base_path('vendor/autoload.php');
        $found = [];
        foreach ($loader->getPrefixesPsr4() as $prefix => $dirs) {
            if (! str_starts_with($prefix, 'NewSolari\\')) {
                continue;
            }
            foreach ($dirs as $dir) {
                $dir = realpath($dir);
                if ($dir === false || str_contains($dir, '/database') || str_contains($dir, '/tests')) {
                    continue;
                }
                $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
                foreach ($files as $file) {
                    if (! str_ends_with($file->getFilename(), 'Plugin.php')) {
                        continue;
                    }
                    $class = $prefix.str_replace('/', '\\', substr($file->getPathname(), strlen($dir) + 1, -4));
                    if (class_exists($class) && is_subclass_of($class, MiniAppBase::class) && ! (new \ReflectionClass($class))->isAbstract()) {
                        $found[$class] = true;
                    }
                }
            }
        }
        ksort($found);

        return array_keys($found);
    }

    #[Test]
    public function test_every_mini_app_module_is_listed_or_left_out_with_a_reason(): void
    {
        $plugins = self::miniAppPlugins();
        $this->assertGreaterThan(20, count($plugins), 'every module package is autoloaded');

        $accounted = [...array_column(RecentlyDeleted::TYPES, 0), ...array_keys(RecentlyDeleted::LEFT_OUT)];
        $this->assertSame(count($accounted), count(array_unique($accounted)), 'a plugin is listed or left out, once');
        sort($accounted);
        $this->assertSame($plugins, $accounted, 'every MiniAppBase plugin is in RecentlyDeleted::TYPES or LEFT_OUT, and nothing else is');
        foreach (RecentlyDeleted::LEFT_OUT as $class => $reason) {
            $this->assertGreaterThan(60, strlen($reason), "{$class} is left out with its reason");
        }

        // core loads every module package: each listed type is served
        $this->assertSame(array_keys(RecentlyDeleted::TYPES), array_keys(RecentlyDeleted::types()));
    }

    #[Test]
    public function test_each_listed_type_is_its_plugins_records_with_the_columns_the_view_reads(): void
    {
        $noDeleter = [];
        foreach (RecentlyDeleted::types() as $key => $type) {
            $this->assertSame($key, $type->plugin->getEntityType(), "{$key}: the restore route's {type} is the plugin's entity type");
            foreach (['record_id', 'partition_id', 'deleted', 'created_by', 'updated_at'] as $column) {
                $this->assertTrue(Schema::hasColumn($type->table, $column), "{$type->table}.{$column}");
            }
            foreach ($type->title as $spec) {
                foreach (explode('+', $spec) as $column) {
                    $this->assertTrue(Schema::hasColumn($type->table, $column), "{$key}'s title column {$type->table}.{$column}");
                }
            }
            if (! Schema::hasColumn($type->table, 'deleted_by')) {
                $noDeleter[] = $type->table;
            }
        }
        sort($noDeleter);
        $this->assertSame(self::NO_DELETER, $noDeleter, 'the listed tables that do not record who deleted a row');
    }

    /**
     * The view's gates are the module's own: some DELETE route of the module checks the type's
     * permission under its partition app (partition.app:<plugin id>), and every such route checks
     * the module the view reads (module.enabled:<module>).
     */
    #[Test]
    public function test_each_listed_type_is_gated_as_its_modules_delete_route_is(): void
    {
        $routes = $this->app->make(Router::class)->getRoutes()->getRoutes();
        foreach (RecentlyDeleted::types() as $key => $type) {
            $found = 0;
            foreach ($routes as $route) {
                $middleware = $route->gatherMiddleware();
                if (! in_array('DELETE', $route->methods(), true)
                    || ! in_array('permission:'.$type->permission, $middleware, true)
                    || ! in_array('partition.app:'.$type->plugin->getId(), $middleware, true)) {
                    continue;
                }
                $found++;
                $modules = array_values(array_filter($middleware, fn ($m) => is_string($m) && str_starts_with($m, 'module.enabled:')));
                $this->assertSame(['module.enabled:'.$type->module], $modules, "{$key}: DELETE /{$route->uri()}");
            }
            $this->assertGreaterThan(0, $found, "{$key}: a DELETE route checks permission:{$type->permission} under partition.app:{$type->plugin->getId()}");
        }
    }

    #[Test]
    public function test_a_kept_until_names_a_table_the_archive_moves_rows_from(): void
    {
        $archive = $this->app->make(ArchiveService::class);
        $never = [];
        foreach (RecentlyDeleted::types() as $key => $type) {
            $days = $archive->keptDays($type->table);
            if ($days === null) {
                $never[] = $type->table;

                continue;
            }
            $this->assertGreaterThan(0, $days, $key);
            $this->assertTrue(Schema::hasTable($type->table.'_archive'), "{$key}: archive:records moves its rows to {$type->table}_archive");
        }
        sort($never);
        $this->assertSame(self::NEVER_ARCHIVED, $never, 'the listed tables archive:records never moves rows from');

        config(['archive.enabled' => false]);
        $this->assertNull($archive->keptDays('notes'), 'the archive off: kept until restored');
    }
}
