<?php

namespace NewSolari\Core\Database;

use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Grammars\SQLiteGrammar;

/**
 * SQLite's query grammar with the LIKE escape every search relies on (MUT8-CORE, 2026-12-12).
 *
 * escapeLikePattern() (MiniAppBase, MiniAppControllerTrait) puts a backslash before \ % and _ in a
 * search term, and every module hands the result to a LIKE where clause. MySQL's LIKE reads the
 * backslash as its escape by default; SQLite's LIKE has no escape character unless the clause
 * names one, so on SQLite a term with % _ or \ in it matched nothing ('50%' looked for "50\"
 * followed by anything). Here every LIKE and NOT LIKE where clause - where(), orWhere(),
 * whereLike(), whereNotLike() - names it: `... like ? escape '\'` (a backslash is an ordinary
 * character in an SQLite string literal). A case-sensitive whereLike() is a GLOB here (no escape);
 * raw SQL (whereRaw) is its caller's.
 */
final class LikeEscapingSQLiteGrammar extends SQLiteGrammar
{
    /**
     * @param  array<string, mixed>  $where
     */
    protected function whereBasic(Builder $query, $where): string
    {
        $sql = parent::whereBasic($query, $where);
        $operator = is_string($where['operator'] ?? null) ? strtolower(trim($where['operator'])) : '';

        return in_array($operator, ['like', 'not like'], true) ? $sql." escape '\\'" : $sql;
    }
}
