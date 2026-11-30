<?php

namespace NewSolari\Core\Support;

use Illuminate\Database\Eloquent\Model;

/**
 * The identity package's model classes, as core's relations need them.
 *
 * Core cannot name NewSolari\Identity\Models\* (the identity package depends on core, not the
 * reverse); the identity service provider binds 'identity.user_model' and
 * 'identity.partition_model' to the class names. app() returns mixed, so a relation such as
 * belongsTo(app('identity.user_model'), ...) had no related type at all for static analysis.
 * These checks make the binding's contract explicit, at runtime too: an Eloquent model class.
 */
final class IdentityModels
{
    /** @return class-string<Model> */
    public static function user(): string
    {
        return self::resolve('identity.user_model');
    }

    /** @return class-string<Model> */
    public static function partition(): string
    {
        return self::resolve('identity.partition_model');
    }

    /** @return class-string<Model> */
    private static function resolve(string $binding): string
    {
        $class = app($binding);
        if (! is_string($class) || ! is_subclass_of($class, Model::class)) {
            throw new \LogicException("'{$binding}' must be bound to the class name of an Eloquent model");
        }

        return $class;
    }
}
