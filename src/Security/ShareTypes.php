<?php

namespace NewSolari\Core\Security;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;

/**
 * Which record_shares.shareable_type values can grant anything.
 *
 * A share grants access only under its record's morph class ($model->getMorphClass(): 'note'),
 * never under another morph-map alias of the same model ('notes') or its class name:
 * Shareable::userHasShareAccess, the plugins' list scopes (MiniAppBase, MetaAppBase) and
 * RecordAccess compare the morph class alone, and Shareable::shareWith stores only it (revoking
 * the rows under the other aliases when someone shares again). Rows under another alias exist
 * from older code; every reader ignores them (RecordSharesController::sharedWithMe listed them,
 * and the record then answered 403/404).
 */
final class ShareTypes
{
    /**
     * The model a shareable_type names — a morph-map alias or a class name — or null when no
     * instantiable model in this app answers to it.
     *
     * @return class-string<Model>|null
     */
    public static function modelFor(string $type): ?string
    {
        $class = Relation::getMorphedModel($type) ?? $type;
        if ($class === '' || ! class_exists($class) || ! is_subclass_of($class, Model::class)) {
            return null;
        }

        return (new \ReflectionClass($class))->isInstantiable() ? $class : null;
    }

    /** The morph class of the model $type names (what a share of it must be stored under), or null. */
    public static function morphClassFor(string $type): ?string
    {
        $class = self::modelFor($type);

        return $class === null ? null : (string) (new $class)->getMorphClass();
    }

    /** Whether a share stored under $type can grant anything: $type is its model's morph class. */
    public static function grants(string $type): bool
    {
        return self::morphClassFor($type) === $type;
    }

    /**
     * The types of $types that can grant anything, in order (non-strings are skipped: callers
     * pass column values).
     *
     * @param  iterable<mixed>  $types
     * @return list<string>
     */
    public static function granting(iterable $types): array
    {
        $granting = [];
        foreach ($types as $type) {
            if (is_string($type) && self::grants($type)) {
                $granting[] = $type;
            }
        }

        return array_values(array_unique($granting));
    }
}
