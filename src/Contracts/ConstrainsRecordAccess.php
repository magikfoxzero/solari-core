<?php

namespace NewSolari\Core\Contracts;

/**
 * A model some of whose rows have a narrower access rule than the generic one
 * (MiniAppBase::checkDataAccess / RecordAccess: system user, partition admin, owner, public, live
 * share).
 *
 * The rule lives on the model, not only in its plugin's checkDataAccess override, because much
 * of the code that decides access holds the record but not its plugin: the far end of a
 * relationship (RelationshipControllerTrait), a foreign key in a request (ReadableRecord), a
 * meta-app's linked entity without a registered plugin (MetaAppBase::canUserAccessLinkedEntity).
 * RecordAccess asks the model, so the rule holds there as well; the plugin's checkDataAccess asks
 * the same method, so there is one rule.
 *
 * It can only take access away: an action is allowed when the generic rules allow it AND this
 * returns true.
 *
 * Implemented by: BlockNote (an old version, is_current = false, is readable by its owner,
 * partition admins and system users only).
 */
interface ConstrainsRecordAccess
{
    /**
     * @param  string  $action  'read' or 'update' (the actions RecordAccess decides); other
     *                          actions a plugin passes through checkDataAccess may appear too
     */
    public function allowsRecordAccess(IdentityUserContract $user, string $action): bool;
}
