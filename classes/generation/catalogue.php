<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

declare(strict_types=1);

namespace local_oercourses\generation;

use local_oercourses\source\license_gatekeeper;
use local_oercourses\source\registry;

/**
 * Searches the module index of usable sources: enabled, with an approved licence.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class catalogue {
    /** @var string Tables searched. */
    private const FROM = '{local_oercourses_index} i JOIN {local_oercourses_sources} s ON s.id = i.sourceid';

    /**
     * Conditions every search shares: usable sources only, plus the filters chosen in the menus.
     *
     * @param array $filters source, framework, difficulty, browser
     * @return array{0: string[], 1: array}
     */
    private static function base_where(array $filters): array {
        global $DB, $USER;
        $where = ['s.enabled = 1', 's.licensestatus = :approved', '(s.origin <> :custom OR s.addedby = :me)'];
        $params = ['approved' => license_gatekeeper::STATUS_APPROVED, 'custom' => registry::ORIGIN_CUSTOM,
            'me' => (int)$USER->id];
        if (!empty($filters['source'])) {
            $where[] = 's.id = :source';
            $params['source'] = (int)$filters['source'];
        }
        if (!empty($filters['framework'])) {
            $where[] = $DB->sql_like('i.frameworks', ':framework', false, false);
            $params['framework'] = '%' . $DB->sql_like_escape((string)$filters['framework']) . '%';
        }
        if (!empty($filters['difficulty'])) {
            $where[] = 'i.difficulty = :difficulty';
            $params['difficulty'] = (int)$filters['difficulty'];
        }
        if (!empty($filters['browser'])) {
            $where[] = 'i.browserready = 1';
        }
        return [$where, $params];
    }

    /**
     * Builds the text conditions and the relevance score for parsed search terms.
     *
     * Every term is matched against one concatenation of the module and source fields, so a term costs one
     * LIKE per variant. Matches in the module title weigh most, then keywords and tags, then anything else.
     *
     * @param array $groups Term groups from {@see search_query::parse()}
     * @param bool $all True when a module must match every term, false for any term
     * @param int $level Difficulty asked for in the query, ranked first, 0 for none
     * @return array{0: ?string, 1: string, 2: array} Condition (null when there are no terms), score, params
     */
    private static function text_match(array $groups, bool $all, int $level): array {
        global $DB;
        $params = [];
        $conditions = [];
        $scores = [];
        $haystack = $DB->sql_concat_join("' '", [
            'i.moduletitle', 'i.filepath', "COALESCE(i.frameworks, '')", "COALESCE(i.keywords, '')", 's.name',
            "COALESCE(s.subjecttags, '')", 's.repoowner', 's.reponame',
        ]);
        $tagged = $DB->sql_concat_join("' '", ["COALESCE(i.keywords, '')", "COALESCE(s.subjecttags, '')",
            "COALESCE(i.frameworks, '')"]);
        foreach ($groups as $g => $variants) {
            $any = $title = $tags = [];
            foreach ($variants as $v => $variant) {
                $name = "sq{$g}_{$v}";
                $params[$name] = '%' . $DB->sql_like_escape($variant) . '%';
                $params[$name . 't'] = $params[$name];
                $params[$name . 'k'] = $params[$name];
                $any[] = $DB->sql_like($haystack, ':' . $name, false, false);
                $title[] = $DB->sql_like('i.moduletitle', ':' . $name . 't', false, false);
                $tags[] = $DB->sql_like($tagged, ':' . $name . 'k', false, false);
            }
            $conditions[] = '(' . implode(' OR ', $any) . ')';
            $scores[] = 'CASE WHEN ' . implode(' OR ', $title) . ' THEN 6 ELSE 0 END';
            $scores[] = 'CASE WHEN ' . implode(' OR ', $tags) . ' THEN 2 ELSE 0 END';
        }
        if ($level) {
            $scores[] = 'CASE WHEN i.difficulty = :sqlevel THEN 2 ELSE 0 END';
            $params['sqlevel'] = $level;
        }
        $condition = $conditions ? '(' . implode($all ? ' AND ' : ' OR ', $conditions) . ')' : null;
        $score = $scores ? '(' . implode(' + ', $scores) . ')' : '0';
        return [$condition, $score, $params];
    }

    /**
     * Searches the index.
     *
     * Every word must match, through any of its variants. When no module matches all words, the search falls back
     * to modules that match any word and says so in the result, so a teacher is never left with an empty page
     * for a query that is only partly covered.
     *
     * @param array $filters q, source, framework, difficulty, browser
     * @param int $page Page
     * @param int $perpage Results per page
     * @return array{total: int, results: \stdClass[], partial: bool, terms: array}
     */
    public static function search(array $filters, int $page = 0, int $perpage = 20): array {
        global $DB;
        [$where, $params] = self::base_where($filters);
        $groups = search_query::parse((string)($filters['q'] ?? ''));
        $level = search_query::level($groups);

        $partial = false;
        foreach ([true, false] as $all) {
            [$condition, $score, $textparams] = self::text_match($groups, $all, $level);
            $conditions = $condition ? array_merge($where, [$condition]) : $where;
            $sqlwhere = implode(' AND ', $conditions);
            $allparams = $params + $textparams;
            $total = $DB->count_records_sql('SELECT COUNT(1) FROM ' . self::FROM . " WHERE $sqlwhere", $allparams);
            if ($total || count($groups) < 2 || !$all) {
                $partial = !$all;
                break;
            }
        }
        $results = $total ? $DB->get_records_sql(
            "SELECT i.*, s.name AS sourcename, s.repoowner, s.reponame, s.licensespdx, s.subjecttags, s.origin,
                    $score AS relevance
               FROM " . self::FROM . "
              WHERE $sqlwhere
           ORDER BY relevance DESC, s.name, i.filepath",
            $allparams,
            $page * $perpage,
            $perpage
        ) : [];
        return ['total' => $total, 'results' => array_values($results), 'partial' => $partial, 'terms' => $groups];
    }

    /**
     * Usable sources that match a query but have no indexed modules yet, so the builder can explain the gap.
     *
     * @param string $q Query
     * @return \stdClass[] Sources with id, name, lastindexed
     */
    public static function unindexed_matches(string $q): array {
        global $DB, $USER;
        $where = ['s.enabled = 1', 's.licensestatus = :approved', '(s.origin <> :custom OR s.addedby = :me)',
            'NOT EXISTS (SELECT 1 FROM {local_oercourses_index} i WHERE i.sourceid = s.id)'];
        $params = ['approved' => license_gatekeeper::STATUS_APPROVED, 'custom' => registry::ORIGIN_CUSTOM,
            'me' => (int)$USER->id];
        $haystack = $DB->sql_concat_join("' '", ['s.name', "COALESCE(s.subjecttags, '')", 's.repoowner', 's.reponame']);
        $groups = search_query::parse($q);
        $any = [];
        foreach ($groups as $g => $variants) {
            foreach ($variants as $v => $variant) {
                $any[] = $DB->sql_like($haystack, ":u{$g}_{$v}", false, false);
                $params["u{$g}_{$v}"] = '%' . $DB->sql_like_escape($variant) . '%';
            }
        }
        if ($any) {
            $where[] = '(' . implode(' OR ', $any) . ')';
        }
        return array_values($DB->get_records_sql(
            'SELECT s.id, s.name, s.lastindexed FROM {local_oercourses_sources} s WHERE ' . implode(' AND ', $where) .
            ' ORDER BY s.name',
            $params,
            0,
            20
        ));
    }

    /**
     * How much of the usable catalogue is searchable.
     *
     * @return array{sources: int, indexed: int, modules: int}
     */
    public static function coverage(): array {
        global $DB, $USER;
        $params = ['approved' => license_gatekeeper::STATUS_APPROVED, 'custom' => registry::ORIGIN_CUSTOM,
            'me' => (int)$USER->id];
        $usable = 's.enabled = 1 AND s.licensestatus = :approved AND (s.origin <> :custom OR s.addedby = :me)';
        $sources = $DB->count_records_sql("SELECT COUNT(1) FROM {local_oercourses_sources} s WHERE $usable", $params);
        $indexed = $DB->count_records_sql("SELECT COUNT(1) FROM {local_oercourses_sources} s WHERE $usable
            AND EXISTS (SELECT 1 FROM {local_oercourses_index} i WHERE i.sourceid = s.id)", $params);
        $modules = $DB->count_records_sql('SELECT COUNT(1) FROM ' . self::FROM . " WHERE $usable", $params);
        return ['sources' => $sources, 'indexed' => $indexed, 'modules' => $modules];
    }

    /**
     * Loads index entries with their source, keeping only usable ones.
     *
     * @param int[] $ids Index ids
     * @return array<int, \stdClass> Keyed by index id
     */
    public static function get_usable(array $ids): array {
        global $DB, $USER;
        if (!$ids) {
            return [];
        }
        [$insql, $params] = $DB->get_in_or_equal($ids, SQL_PARAMS_NAMED);
        $params['approved'] = license_gatekeeper::STATUS_APPROVED;
        $params['custom'] = registry::ORIGIN_CUSTOM;
        $params['me'] = (int)$USER->id;
        return $DB->get_records_sql(
            "SELECT i.*, s.name AS sourcename, s.repoowner, s.reponame, s.licensespdx, s.isverified, s.origin
               FROM {local_oercourses_index} i
               JOIN {local_oercourses_sources} s ON s.id = i.sourceid
              WHERE i.id $insql AND s.enabled = 1 AND s.licensestatus = :approved
                AND (s.origin <> :custom OR s.addedby = :me)",
            $params
        );
    }

    /**
     * Frameworks found in the index of usable sources, for the filter menu.
     *
     * @return string[]
     */
    public static function frameworks(): array {
        global $DB, $USER;
        $values = $DB->get_fieldset_sql(
            "SELECT DISTINCT i.frameworks
               FROM {local_oercourses_index} i
               JOIN {local_oercourses_sources} s ON s.id = i.sourceid
              WHERE s.enabled = 1 AND s.licensestatus = :approved AND i.frameworks IS NOT NULL
                AND (s.origin <> :custom OR s.addedby = :me)",
            ['approved' => license_gatekeeper::STATUS_APPROVED, 'custom' => registry::ORIGIN_CUSTOM, 'me' => (int)$USER->id]
        );
        $all = [];
        foreach ($values as $value) {
            foreach (explode(',', (string)$value) as $framework) {
                $framework = trim($framework);
                if ($framework !== '') {
                    $all[$framework] = $framework;
                }
            }
        }
        natcasesort($all);
        return array_values($all);
    }

    /**
     * Usable sources that have indexed modules, for the filter menu.
     *
     * @return array<int, string> Id => name
     */
    public static function sources(): array {
        global $DB, $USER;
        return $DB->get_records_sql_menu(
            "SELECT s.id, s.name
               FROM {local_oercourses_sources} s
              WHERE s.enabled = 1 AND s.licensestatus = :approved
                AND (s.origin <> :custom OR s.addedby = :me)
                AND EXISTS (SELECT 1 FROM {local_oercourses_index} i WHERE i.sourceid = s.id)
           ORDER BY s.name",
            ['approved' => license_gatekeeper::STATUS_APPROVED, 'custom' => registry::ORIGIN_CUSTOM, 'me' => (int)$USER->id]
        );
    }
}
