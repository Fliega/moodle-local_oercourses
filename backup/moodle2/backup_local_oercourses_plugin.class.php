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
 * Backup of the upstream mapping of generated course modules.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Adds the upstream file and commit of a generated module to its module.xml.
 *
 * The source is written as repository URL and branch rather than id, because registry ids differ between sites.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class backup_local_oercourses_plugin extends backup_local_plugin {
    /**
     * Defines the structure added to each module.
     *
     * @return backup_plugin_element
     */
    protected function define_module_plugin_structure() {
        global $DB;

        $plugin = $this->get_plugin_element();
        $wrapper = new backup_nested_element($this->get_recommended_name());
        $sync = new backup_nested_element('sync', ['id'], [
            'repourl', 'branch', 'filepath', 'commitsha', 'blobsha', 'itemtype', 'contenthash', 'custommodified',
            'timecreated', 'timemodified', 'edited',
        ]);

        $plugin->add_child($wrapper);
        $wrapper->add_child($sync);

        $rows = $DB->get_records_sql(
            'SELECT s.*, src.repourl, src.branch
               FROM {local_oercourses_sync} s
               JOIN {local_oercourses_sources} src ON src.id = s.sourceid
              WHERE s.cmid = ?',
            [$this->task->get_moduleid()]
        );
        foreach ($rows as $row) {
            // The hash cannot tell this in the copy: links to other modules get new numbers there.
            $row->edited = (int)\local_oercourses\sync\upstream_watcher::is_modified($row);
        }
        $sync->set_source_array(array_values($rows));

        return $plugin;
    }
}
