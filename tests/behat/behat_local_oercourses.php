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

// NOTE: no MOODLE_INTERNAL test here, this file may be required by behat before including /config.php.

require_once(__DIR__ . '/../../../../lib/behat/behat_base.php');

/**
 * Behat steps and page resolvers for local_oercourses.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class behat_local_oercourses extends behat_base {
    /**
     * Resolves pages with an identifier: "Updates" takes a course short name.
     *
     * @param string $type Page type
     * @param string $identifier Identifier
     * @return moodle_url
     */
    protected function resolve_page_instance_url(string $type, string $identifier): moodle_url {
        switch (strtolower($type)) {
            case 'updates':
                return new moodle_url('/local/oercourses/updates.php', ['id' => $this->get_course_id($identifier)]);
            default:
                throw new Exception('Unrecognised local_oercourses page type "' . $type . '."');
        }
    }

    /**
     * Points the Python runner to a stand-in for Pyodide that reports what code in its frame can reach.
     *
     * @Given /^the OER Python runner uses the test interpreter$/
     */
    public function the_oer_python_runner_uses_the_test_interpreter(): void {
        global $CFG;
        set_config('enablerunner', 1, 'local_oercourses');
        set_config('pyodideurl', $CFG->wwwroot . '/local/oercourses/tests/fixtures/pyodide/', 'local_oercourses');
    }
}
