<?php

// The rollout flags ('features'), the legacy pivot table mappings ('legacy_mappings') and the
// data-migration settings ('migration') went with the pre-release migration tooling
// (dual-write observer and retry job, relationships:* commands, RelationshipMigrationService),
// removed 2026-11-29: entity_relationships is the only relationship store. The 'performance',
// 'validation' and 'events' blocks were read by nothing and went the same day; so did 'api'
// (route_prefix, rate_limit, default_per_page, max_per_page: RELATIONSHIP_API_PREFIX,
// RELATIONSHIP_RATE_LIMIT, RELATIONSHIP_PER_PAGE, RELATIONSHIP_MAX_PER_PAGE) on 2026-11-30 -
// the routes are the modules', and the relationship lists are not paginated.

return [

    /*
    |--------------------------------------------------------------------------
    | Relationship Categories
    |--------------------------------------------------------------------------
    |
    | Defines the categories used for classifying relationship types.
    |
    */

    'categories' => [
        'classification' => 'Classification (Tags, Categories)',
        'participation' => 'Participation (People, Groups)',
        'membership' => 'Membership (Groups, Organizations)',
        'reference' => 'Reference (Links, Citations)',
        'containment' => 'Containment (Folders, Storage)',
        'evidence' => 'Evidence (Chain of Custody)',
        'dependency' => 'Dependency (Prerequisites)',
        'assignment' => 'Assignment (Ownership)',
    ],

];
