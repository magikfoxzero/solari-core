<?php

namespace NewSolari\Core\Tests\Unit\Http;

require_once __DIR__.'/../../Support/CapturesLogs.php';
require_once __DIR__.'/../../Support/ContractUser.php';

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use NewSolari\Core\Entity\Models\EntityRelationship;
use NewSolari\Core\Http\BaseController;
use NewSolari\Core\Http\Traits\RelationshipControllerTrait;
use NewSolari\Core\Tests\Support\CapturesLogs;
use NewSolari\Core\Tests\Support\ContractUser;
use Tests\TestCase;

/**
 * Which partition a relationship route lets a caller reach (MUT8-CORE, 2026-12-08: no test named
 * these rules or their audit lines). canAccessEntityPartition(): a system user any; a record with
 * no partition anyone; a partition id that is not a string no one; else an admin of the record's
 * partition, or a user whose home it is. filterCrossPartitionRelationships() (API-MED-010): a
 * loaded end in another partition than the entity's, that the caller may not reach, is nulled and
 * logged (warning, with the relationship's id - else its original id, else 'unknown' - and both
 * partitions); an end in the entity's partition, without a partition, not loaded, or one the
 * caller may reach is left as it is, unlogged.
 */
class RelationshipCrossPartitionEndsTest extends TestCase
{
    use CapturesLogs;

    protected function setUp(): void
    {
        parent::setUp();
        $this->captureLogs();
    }

    public function test_who_may_reach_a_records_partition(): void
    {
        $inB = self::end('p-b');

        $this->assertFalse($this->routes()->mayReach($inB, null), 'no user');
        $this->assertFalse($this->routes()->mayReach(null, new ContractUser('u-1', 'p-b')), 'no record');
        $this->assertTrue($this->routes()->mayReach($inB, new ContractUser('sys', 'p-a', system: true)), 'a system user');
        $this->assertTrue($this->routes()->mayReach(self::end(null), new ContractUser('u-1', 'p-a')), 'a record without a partition');
        // not even for an admin of the partition its digits would name ('7')
        $this->assertFalse($this->routes()->mayReach(self::end(7), new ContractUser('u-1', '7', adminOf: ['p-a', '7'])), 'a partition id that is no string');
        $this->assertTrue($this->routes()->mayReach($inB, new ContractUser('u-1', 'p-b')), 'its home');
        $this->assertFalse($this->routes()->mayReach($inB, new ContractUser('u-1', 'p-a')), 'another home');

        $admin = new ContractUser('u-2', 'p-a', adminOf: ['p-b']);
        $this->assertTrue($this->routes()->mayReach($inB, $admin), 'an admin of its partition');
        $this->assertSame(['p-b'], $admin->adminAsked, 'asked about the record\'s partition');
    }

    public function test_an_end_in_another_partition_the_caller_may_not_reach_is_nulled_and_logged(): void
    {
        $rel = self::relationship('rel-1', source: self::end('p-a'), target: self::end('p-b'));
        $back = self::relationship('rel-2', source: self::end('p-b'), target: self::end('p-a'));

        $out = $this->routes()->filterEnds(collect([$rel, $back]), self::end('p-a'), new ContractUser('u-1', 'p-a'));

        $this->assertSame([$rel, $back], $out->all());
        $this->assertNotNull($rel->getRelation('source'), 'the entity\'s partition is kept');
        $this->assertNull($rel->getRelation('target'));
        $this->assertNull($back->getRelation('source'));
        $this->assertNotNull($back->getRelation('target'));
        $this->assertLoggedOnce('warning', 'API-MED-010: Cross-partition target filtered', [
            'relationship_id' => 'rel-1', 'target_partition' => 'p-b', 'entity_partition' => 'p-a',
        ]);
        $this->assertLoggedOnce('warning', 'API-MED-010: Cross-partition source filtered', [
            'relationship_id' => 'rel-2', 'source_partition' => 'p-b', 'entity_partition' => 'p-a',
        ]);
    }

    public function test_the_log_names_the_original_id_or_unknown_when_the_row_has_no_id(): void
    {
        $archived = self::relationship(null, source: self::end('p-b'), target: self::end('p-b'));
        $archived->setAttribute('original_record_id', 'rel-orig');
        $nameless = self::relationship(null, source: self::end('p-c'), target: null);
        // a row with its own id: that one, not an original id it also carries
        $both = self::relationship('rel-own', source: self::end('p-d'), target: self::end('p-d'));
        $both->setAttribute('original_record_id', 'rel-older');

        $this->routes()->filterEnds(collect([$archived, $nameless, $both]), self::end('p-a'), new ContractUser('u-1', 'p-a'));

        $this->assertSame(
            [['relationship_id' => 'rel-orig', 'source_partition' => 'p-b', 'entity_partition' => 'p-a'],
                ['relationship_id' => 'unknown', 'source_partition' => 'p-c', 'entity_partition' => 'p-a'],
                ['relationship_id' => 'rel-own', 'source_partition' => 'p-d', 'entity_partition' => 'p-a']],
            $this->loggedContexts('warning', 'API-MED-010: Cross-partition source filtered')
        );
        $this->assertSame(
            [['relationship_id' => 'rel-orig', 'target_partition' => 'p-b', 'entity_partition' => 'p-a'],
                ['relationship_id' => 'rel-own', 'target_partition' => 'p-d', 'entity_partition' => 'p-a']],
            $this->loggedContexts('warning', 'API-MED-010: Cross-partition target filtered')
        );
    }

    /** An end not loaded is not loaded here (no query per row), even one in another partition. */
    public function test_an_end_that_was_not_loaded_is_not_loaded_to_be_checked(): void
    {
        Schema::create('xpart_probe_ends', function (Blueprint $t) {
            $t->string('record_id', 36)->primary();
            $t->string('partition_id', 36)->nullable();
        });
        DB::table('xpart_probe_ends')->insert([['record_id' => 'end-b', 'partition_id' => 'p-b'], ['record_id' => 'end-c', 'partition_id' => 'p-c']]);
        $map = Relation::morphMap();
        Relation::morphMap(['xpart_probe_end' => XPartProbeEnd::class]);
        try {
            $rel = new EntityRelationship;
            $rel->setRawAttributes(['record_id' => 'rel-7', 'source_type' => 'xpart_probe_end', 'source_id' => 'end-b',
                'target_type' => 'xpart_probe_end', 'target_id' => 'end-c']);
            $this->assertSame('p-b', $rel->source()->first()?->getAttribute('partition_id'), 'the probe: its source is there to load');

            $this->routes()->filterEnds(collect([$rel]), self::end('p-a'), new ContractUser('u-1', 'p-a'));

            $this->assertFalse($rel->relationLoaded('source'));
            $this->assertFalse($rel->relationLoaded('target'));
            $this->assertSame([], $this->loggedMessages('warning'));
        } finally {
            Relation::morphMap($map, false);
            Schema::dropIfExists('xpart_probe_ends');
        }
    }

    public function test_ends_the_caller_may_reach_or_that_name_no_partition_are_left_alone(): void
    {
        $adminOfB = self::relationship('rel-3', source: self::end('p-b'), target: self::end('p-b'));
        $noPartition = self::relationship('rel-4', source: self::end(null), target: self::end(null));
        $notLoaded = new EntityRelationship;
        $notLoaded->setAttribute('record_id', 'rel-5');

        $out = $this->routes()->filterEnds(collect([$adminOfB, $noPartition, $notLoaded]), self::end('p-a'), new ContractUser('u-1', 'p-a', adminOf: ['p-b']));

        $this->assertCount(3, $out);
        foreach ([$adminOfB, $noPartition] as $rel) {
            $this->assertNotNull($rel->getRelation('source'));
            $this->assertNotNull($rel->getRelation('target'));
        }
        $this->assertFalse($notLoaded->relationLoaded('source'));
        $this->assertFalse($notLoaded->relationLoaded('target'));

        // a system user reaches every partition; an entity without a partition: every other one differs
        $sys = self::relationship('rel-6', source: self::end('p-b'), target: self::end('p-c'));
        $this->routes()->filterEnds(collect([$sys]), self::end(null), new ContractUser('sys', 'p-a', system: true));
        $this->assertNotNull($sys->getRelation('source'));
        $this->assertNotNull($sys->getRelation('target'));

        $this->assertSame([], $this->loggedMessages('warning'));
    }

    private function routes(): object
    {
        return new class extends BaseController
        {
            use RelationshipControllerTrait;

            protected function findEntity(string $id): ?Model
            {
                return null;
            }

            public function mayReach(?Model $entity, ?ContractUser $user): bool
            {
                return $this->canAccessEntityPartition($entity, $user);
            }

            /**
             * @param  \Illuminate\Support\Collection<int, EntityRelationship>  $relationships
             * @return \Illuminate\Support\Collection<int, EntityRelationship>
             */
            public function filterEnds($relationships, Model $entity, ContractUser $user): \Illuminate\Support\Collection
            {
                return $this->filterCrossPartitionRelationships($relationships, $entity, $user);
            }
        };
    }

    private static function end(mixed $partition): Model
    {
        $end = new class extends Model
        {
            protected $guarded = [];
        };
        $end->setRawAttributes(['record_id' => 'end-'.bin2hex(random_bytes(3)), 'partition_id' => $partition]);

        return $end;
    }

    private static function relationship(?string $id, ?Model $source, ?Model $target): EntityRelationship
    {
        $rel = new EntityRelationship;
        $rel->setAttribute('record_id', $id);
        $rel->setRelation('source', $source);
        $rel->setRelation('target', $target);

        return $rel;
    }
}

class XPartProbeEnd extends Model
{
    protected $table = 'xpart_probe_ends';

    protected $primaryKey = 'record_id';

    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = false;
}
