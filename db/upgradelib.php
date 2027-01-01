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
 * Upgrade helpers for local_oercourses.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/** Prefix of tables kept from an earlier build of this component with a different schema. */
const LOCAL_OERCOURSES_LEGACY_PREFIX = 'oerc_old_';

/**
 * Brings the database in line with install.xml when an earlier build of this component left other tables behind.
 *
 * A site may already have a different build of local_oercourses with a lower version. In that case install.xml
 * never runs. Each table whose columns differ from install.xml is renamed (data kept) and created again, and
 * missing tables are created. Running it on a site that already matches install.xml changes nothing.
 *
 * @return string[] Names of the tables that were renamed, for the upgrade log
 */
function local_oercourses_reconcile_schema(): array {
    global $DB;

    $dbman = $DB->get_manager();
    $file = core_component::get_plugin_directory('local', 'oercourses') . '/db/install.xml';
    $xmldbfile = new xmldb_file($file);
    if (!$xmldbfile->fileExists() || !$xmldbfile->loadXMLStructure()) {
        throw new moodle_exception('ddlxmlfileerror', 'error', '', null, $file);
    }

    $renamed = [];
    foreach ($xmldbfile->getStructure()->getTables() as $xmldbtable) {
        $tablename = $xmldbtable->getName();
        if (!$dbman->table_exists($tablename)) {
            $dbman->install_one_table_from_xmldb_file($file, $tablename);
            continue;
        }

        $expected = array_map(fn(xmldb_field $field): string => $field->getName(), $xmldbtable->getFields());
        $actual = array_keys($DB->get_columns($tablename, false));
        sort($expected);
        sort($actual);
        if ($expected === $actual) {
            continue;
        }

        $legacyname = local_oercourses_legacy_table_name($tablename);
        $legacytable = new xmldb_table($legacyname);
        if ($dbman->table_exists($legacytable)) {
            // A copy from an earlier run is already kept; the current table holds nothing newer worth keeping twice.
            $dbman->drop_table($legacytable);
        }
        $dbman->rename_table(new xmldb_table($tablename), $legacyname);
        $dbman->install_one_table_from_xmldb_file($file, $tablename);
        $renamed[] = $tablename;
    }

    return $renamed;
}

/**
 * Returns the name used to keep a table from an earlier build of the component.
 *
 * @param string $tablename Table name without prefix, for example local_oercourses_sources
 * @return string Legacy name, at most 28 characters
 */
function local_oercourses_legacy_table_name(string $tablename): string {
    $short = preg_replace('/^local_oercourses_/', '', $tablename);
    return substr(LOCAL_OERCOURSES_LEGACY_PREFIX . $short, 0, 28);
}

/**
 * Lists the legacy tables that exist on this site.
 *
 * @return string[] Table names without prefix
 */
function local_oercourses_legacy_tables(): array {
    global $DB;

    $tables = [];
    foreach (['sources', 'index', 'jobs', 'sync'] as $short) {
        $name = local_oercourses_legacy_table_name('local_oercourses_' . $short);
        if ($DB->get_manager()->table_exists($name)) {
            $tables[] = $name;
        }
    }
    return $tables;
}

/**
 * Marks course requests as failed that no task will finish any more: it was stopped half-way or ran while the plugin was off.
 */
function local_oercourses_close_lost_requests(): void {
    global $DB;
    $waiting = [0];
    foreach (\core\task\manager::get_adhoc_tasks(\local_oercourses\task\generate_course::class) as $task) {
        $waiting[] = (int)($task->get_custom_data()->jobid ?? 0);
    }
    [$notin, $params] = $DB->get_in_or_equal($waiting, SQL_PARAMS_NAMED, 'job', false);
    $select = "status IN (:queued, :running) AND id $notin";
    $params += ['queued' => 'queued', 'running' => 'running'];
    $message = get_string('errorinterrupted', 'local_oercourses');
    $DB->set_field_select('local_oercourses_jobs', 'message', $message, $select, $params);
    $DB->set_field_select('local_oercourses_jobs', 'status', 'failed', $select, $params);
}

/**
 * Withdraws the approval of sources without a recognised licence. Courses built from them are not touched.
 *
 * @return int Number of sources
 */
function local_oercourses_withdraw_approvals(): int {
    global $DB;

    $count = 0;
    $sources = $DB->get_records('local_oercourses_sources', ['licensestatus' => 'approved'], 'id', 'id, licensespdx');
    foreach ($sources as $source) {
        $decision = \local_oercourses\source\license_gatekeeper::classify($source->licensespdx);
        if ($decision['family'] !== \local_oercourses\source\license_gatekeeper::FAMILY_UNKNOWN) {
            continue;
        }
        $DB->update_record('local_oercourses_sources', (object)[
            'id' => $source->id,
            'licensestatus' => $decision['status'],
            'licensereason' => $decision['reason'],
            'licensesource' => null,
            'timemodified' => time(),
        ]);
        $count++;
    }
    return $count;
}
