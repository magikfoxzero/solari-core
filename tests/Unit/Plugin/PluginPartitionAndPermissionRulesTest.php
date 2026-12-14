<?php

namespace NewSolari\Core\Tests\Unit\Plugin;

require_once __DIR__.'/../../Support/ContractUser.php';

use Illuminate\Http\Request;
use NewSolari\Core\Contracts\IdentityPartitionContract;
use NewSolari\Core\Http\PartitionContext;
use NewSolari\Core\Plugin\PluginBase;
use NewSolari\Core\Tests\Support\ContractUser;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Tests\TestCase;

/**
 * PluginBase's partition and permission rules (MUT8-CORE, 2026-12-08: no test named the base
 * rule's refusal, nor storedPartition()'s order). The partition a new record goes in: the request's
 * validated partition, whatever the caller names; without one, the partition a server-side caller
 * names when it is the user's home (or none: the home), another one only for a system user - anyone
 * else is refused (403). A plugin permission: a system user and an admin of their home partition
 * hold every one; anyone else the ones they have. Every partition may use a plugin by default.
 */
class PluginPartitionAndPermissionRulesTest extends TestCase
{
    public function test_without_a_request_partition_the_named_partition_is_the_users_home_or_a_system_users_choice(): void
    {
        $this->requestIn(null);
        $member = new ContractUser('u-1', 'p-a');
        $system = new ContractUser('sys', 'p-home', system: true);

        foreach ([null, '', 'p-a'] as $named) {
            $this->assertSame('p-a', $this->plugin()->stored($member, $named), 'named '.json_encode($named).': the home');
        }
        $this->assertSame('p-home', $this->plugin()->stored($system, null));
        $this->assertSame('p-home', $this->plugin()->stored($system, ''));
        $this->assertSame('p-other', $this->plugin()->stored($system, 'p-other'), 'a system user may name another');

        try {
            $this->plugin()->stored($member, 'p-b');
            $this->fail('a member stored a record in another partition');
        } catch (AccessDeniedHttpException $e) {
            $this->assertSame('Permission denied: cannot create records in another partition', $e->getMessage());
            $this->assertSame(403, $e->getStatusCode());
        }
    }

    public function test_the_requests_validated_partition_wins_over_the_named_one(): void
    {
        $this->requestIn('p-selected');

        // even a partition the user could not name themselves: the middleware validated it
        $this->assertSame('p-selected', $this->plugin()->stored(new ContractUser('u-1', 'p-a'), 'p-b'));
        $this->assertSame('p-selected', $this->plugin()->stored(new ContractUser('sys', 'p-home', system: true), 'p-other'));
        $this->assertSame('p-selected', $this->plugin()->stored(new ContractUser('u-2', null), null));
    }

    /** A plugin's own rule (blocknotes, tasks, folders, ... override it) is the one its stores follow. */
    public function test_a_plugins_own_partition_rule_is_the_one_its_stores_follow(): void
    {
        $this->requestIn(null);
        $plugin = new class extends PluginBase
        {
            protected $pluginId = 'own-rule-plugin';

            protected function targetPartition(\NewSolari\Core\Contracts\IdentityUserContract $user, ?string $requested): ?string
            {
                return 'p-own-rule';
            }

            public function stored(ContractUser $user, ?string $named): ?string
            {
                return $this->storedPartition($user, $named);
            }
        };

        $this->assertSame('p-own-rule', $plugin->stored(new ContractUser('u-1', 'p-a'), 'p-b'));
        $this->assertSame('p-own-rule', $plugin->stored(new ContractUser('u-1', 'p-a'), null));
    }

    public function test_who_holds_a_plugin_permission(): void
    {
        $plugin = $this->plugin();

        $this->assertTrue($plugin->checkUserPermission(new ContractUser('sys', 'p-a', system: true), 'probe.delete'));

        $homeAdmin = new ContractUser('u-admin', 'p-a', adminOf: ['p-a']);
        $this->assertTrue($plugin->checkUserPermission($homeAdmin, 'probe.delete'));
        $this->assertSame([null], $homeAdmin->adminAsked, 'asked about the home partition (no argument)');

        $this->assertFalse($plugin->checkUserPermission(new ContractUser('u-other-admin', 'p-a', adminOf: ['p-b']), 'probe.delete'), 'an admin elsewhere only');
        $this->assertTrue($plugin->checkUserPermission(new ContractUser('u-1', 'p-a', permissions: ['probe.delete']), 'probe.delete'));
        $this->assertFalse($plugin->checkUserPermission(new ContractUser('u-1', 'p-a', permissions: ['probe.read']), 'probe.delete'));
    }

    public function test_every_partition_may_use_a_plugin_by_default(): void
    {
        $partition = $this->createMock(IdentityPartitionContract::class);
        $partition->expects($this->never())->method($this->anything());

        $this->assertTrue($this->plugin()->checkPartitionAccess($partition));
    }

    private function requestIn(?string $partition): void
    {
        $request = Request::create('/api/probes', 'POST');
        if ($partition !== null) {
            $request->attributes->set(PartitionContext::ATTRIBUTE, $partition);
        }
        $this->app->instance('request', $request);
    }

    private function plugin(): object
    {
        return new class extends PluginBase
        {
            protected $pluginId = 'probe-plugin';

            protected $pluginName = 'Probe Plugin';

            protected $pluginType = 'mini-app';

            public function stored(ContractUser $user, ?string $named): ?string
            {
                return $this->storedPartition($user, $named);
            }
        };
    }
}
