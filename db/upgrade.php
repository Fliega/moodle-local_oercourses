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

/**
 * Upgrade steps for local_oercourses.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Runs the upgrade steps.
 *
 * @param int $oldversion Version installed before this upgrade
 * @return bool
 */
function xmldb_local_oercourses_upgrade($oldversion): bool {
    global $DB;

    $dbman = $DB->get_manager();
    require_once(core_component::get_plugin_directory('local', 'oercourses') . '/db/upgradelib.php');

    if ($oldversion < 2026121400) {
        // First release of this build. An earlier build of the component may have left tables with another
        // schema; keep them under a legacy name and create the current structure, then seed the catalogue.
        $renamed = local_oercourses_reconcile_schema();
        foreach ($renamed as $tablename) {
            mtrace('local_oercourses: kept earlier table ' . $tablename . ' as ' .
                local_oercourses_legacy_table_name($tablename));
        }
        \local_oercourses\source\catalog_seeder::seed();

        upgrade_plugin_savepoint(true, 2026121400, 'local', 'oercourses');
    }

    if ($oldversion < 2026121500) {
        // Phase 2: index and sync tracking.
        $fields = [
            'local_oercourses_sources' => [
                new xmldb_field('commitsha', XMLDB_TYPE_CHAR, '40', null, null, null, null, 'licensecheckedat'),
                new xmldb_field('lastindexed', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'commitsha'),
                new xmldb_field('origin', XMLDB_TYPE_CHAR, '20', null, XMLDB_NOTNULL, null, 'admin', 'isverified'),
            ],
            'local_oercourses_index' => [
                new xmldb_field('blobsha', XMLDB_TYPE_CHAR, '40', null, null, null, null, 'commitsha'),
                new xmldb_field('filetype', XMLDB_TYPE_CHAR, '10', null, XMLDB_NOTNULL, null, 'md', 'blobsha'),
                new xmldb_field('chapters', XMLDB_TYPE_INTEGER, '4', null, XMLDB_NOTNULL, null, '0', 'filetype'),
                new xmldb_field('codecells', XMLDB_TYPE_INTEGER, '5', null, XMLDB_NOTNULL, null, '0', 'chapters'),
                new xmldb_field('browserready', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '0', 'codecells'),
            ],
            'local_oercourses_sync' => [
                new xmldb_field('blobsha', XMLDB_TYPE_CHAR, '40', null, null, null, null, 'commitsha'),
                new xmldb_field('itemtype', XMLDB_TYPE_CHAR, '20', null, XMLDB_NOTNULL, null, 'book', 'blobsha'),
                new xmldb_field('contenthash', XMLDB_TYPE_CHAR, '40', null, null, null, null, 'itemtype'),
                new xmldb_field('status', XMLDB_TYPE_CHAR, '20', null, XMLDB_NOTNULL, null, 'current', 'contenthash'),
                new xmldb_field('latestsha', XMLDB_TYPE_CHAR, '40', null, null, null, null, 'status'),
                new xmldb_field('latestblobsha', XMLDB_TYPE_CHAR, '40', null, null, null, null, 'latestsha'),
            ],
        ];
        foreach ($fields as $tablename => $tablefields) {
            $table = new xmldb_table($tablename);
            foreach ($tablefields as $field) {
                if (!$dbman->field_exists($table, $field)) {
                    $dbman->add_field($table, $field);
                }
            }
        }
        $DB->set_field('local_oercourses_sources', 'origin', 'catalogue', ['isverified' => 1]);

        $table = new xmldb_table('local_oercourses_sync');
        $index = new xmldb_index('status', XMLDB_INDEX_NOTUNIQUE, ['status']);
        if (!$dbman->index_exists($table, $index)) {
            $dbman->add_index($table, $index);
        }
        upgrade_plugin_savepoint(true, 2026121500, 'local', 'oercourses');
    }

    if ($oldversion < 2026121700) {
        // Search keywords for each indexed module. Modules indexed before get them on the next forced index run.
        $table = new xmldb_table('local_oercourses_index');
        $field = new xmldb_field('keywords', XMLDB_TYPE_CHAR, '1333', null, null, null, null, 'browserready');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        // Sources seeded on install were only indexed by the daily task, so the builder stayed empty on new sites.
        // Queue every usable source now: never indexed ones normally, indexed ones again to fill the keywords.
        \local_oercourses\source\indexer::queue_usable(true);
        upgrade_plugin_savepoint(true, 2026121700, 'local', 'oercourses');
    }

    if ($oldversion < 2026122300) {
        // Books and questions built before were stored without cleaning. A site can have many, so cron cleans them.
        \core\task\manager::queue_adhoc_task(new \local_oercourses\task\clean_stored_content(), true);
        upgrade_plugin_savepoint(true, 2026122300, 'local', 'oercourses');
    }

    if ($oldversion < 2026122301) {
        // The attribution linked to upstream notebooks that hold the solutions of an assignment.
        \core\task\manager::queue_adhoc_task(new \local_oercourses\task\unlink_solutions(), true);
        upgrade_plugin_savepoint(true, 2026122301, 'local', 'oercourses');
    }

    if ($oldversion < 2026122600) {
        // Files that could not be fetched while GitHub did not answer were never tried again. Without the commit, the next
        // daily run compares the files once and reads only the missing ones.
        $DB->set_field_select('local_oercourses_sources', 'commitsha', null, 'commitsha IS NOT NULL');

        // Requests whose task is gone, because it was stopped or the plugin was switched off, showed "Building" for ever.
        local_oercourses_close_lost_requests();

        // Descriptions of images with formulas broke the page, and labels of formulas were shown.
        \core\task\manager::queue_adhoc_task(new \local_oercourses\task\repair_formulas(), true);
        upgrade_plugin_savepoint(true, 2026122600, 'local', 'oercourses');
    }

    if ($oldversion < 2027010101) {
        // Sources without a recognised licence could be approved. They go back to review, and no more content is taken from them.
        local_oercourses_withdraw_approvals();
        upgrade_plugin_savepoint(true, 2027010101, 'local', 'oercourses');
    }

    return true;
}
