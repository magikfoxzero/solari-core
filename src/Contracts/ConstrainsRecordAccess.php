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
 * Implemented by (2026-12-05):
 *  - BlockNote (blocknotes): a removed note's blocks are no one's, for any action; an old version
 *    (is_current = false) is readable by system users, and in its partition by its owner and the
 *    partition's admins, only.
 *  - BroadcastMessage (broadcast-messages): a broadcast not yet released - not sent, and no
 *    scheduled time that has passed - is read only by its author, its partition's admins and
 *    system users (verification/smt/m19_visibility.py B5).
 */
interface ConstrainsRecordAccess
{
    /**
     * @param  string  $action  'read' or 'update' (the actions RecordAccess decides); other
     *                          actions a plugin passes through checkDataAccess may appear too
     */
    public function allowsRecordAccess(IdentityUserContract $user, string $action): bool;
}
