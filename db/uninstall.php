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
 * Uninstall steps for local_oercourses.
 *
 * Tables from install.xml, config, capabilities, tasks, caches and events are removed by core. This removes what
 * core does not know about: tables kept from an earlier build of the component.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Drops the legacy tables.
 *
 * @return bool
 */
function xmldb_local_oercourses_uninstall(): bool {
    global $DB;

    require_once(core_component::get_plugin_directory('local', 'oercourses') . '/db/upgradelib.php');

    $dbman = $DB->get_manager();
    foreach (local_oercourses_legacy_tables() as $tablename) {
        $dbman->drop_table(new xmldb_table($tablename));
    }
    return true;
}
