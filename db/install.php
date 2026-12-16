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
 * Post-install steps for local_oercourses.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Seeds the source registry with the curated catalogue shipped in manifests/catalog.json.
 *
 * @return bool
 */
function xmldb_local_oercourses_install(): bool {
    \local_oercourses\source\catalog_seeder::seed();
    // Index the curated sources right away. Settings are not stored yet during install, so the usual
    // licence check and index triggers do not fire here.
    // Test sites are left alone: PHPUnit runs every queued ad hoc task during its install, which would reach
    // GitHub for each catalogue entry.
    $testsite = (defined('PHPUNIT_UTIL') && PHPUNIT_UTIL) || (defined('BEHAT_UTIL') && BEHAT_UTIL);
    if (!$testsite) {
        \local_oercourses\source\indexer::queue_usable();
    }
    return true;
}
