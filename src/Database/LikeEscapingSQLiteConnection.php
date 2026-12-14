<?php

namespace NewSolari\Core\Database;

use Illuminate\Database\Query\Grammars\SQLiteGrammar;
use Illuminate\Database\SQLiteConnection;

/**
 * Every SQLite connection of an app with core (CoreServiceProvider registers it for the driver):
 * Laravel's, with LikeEscapingSQLiteGrammar as its query grammar.
 */
final class LikeEscapingSQLiteConnection extends SQLiteConnection
{
    protected function getDefaultQueryGrammar(): SQLiteGrammar
    {
        return new LikeEscapingSQLiteGrammar($this);
    }
}
