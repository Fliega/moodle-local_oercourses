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
 * Behat data generator for local_oercourses.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class behat_local_oercourses_generator extends behat_generator_base {
    /**
     * Lists the entities that can be created.
     *
     * @return array
     */
    protected function get_creatable_entities(): array {
        return [
            'sources' => [
                'singular' => 'source',
                'datagenerator' => 'source',
                'required' => ['name', 'repourl'],
            ],
            'modules' => [
                'singular' => 'module',
                'datagenerator' => 'module_index',
                'required' => ['source', 'filepath', 'moduletitle'],
                'switchids' => ['source' => 'sourceid'],
            ],
            'syncs' => [
                'singular' => 'sync',
                'datagenerator' => 'sync',
                'required' => ['course', 'activity', 'source', 'filepath'],
                'switchids' => ['course' => 'courseid', 'activity' => 'cmid', 'source' => 'sourceid'],
            ],
        ];
    }

    /**
     * Looks up a source by name.
     *
     * @param string $name Source name
     * @return int
     */
    protected function get_source_id(string $name): int {
        global $DB;
        return (int)$DB->get_field('local_oercourses_sources', 'id', ['name' => $name], MUST_EXIST);
    }
}
