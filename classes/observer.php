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

namespace local_oercourses;

/**
 * Event observers: keep the course mapping table free of rows for deleted courses and modules.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class observer {
    /**
     * Removes mappings of a deleted course.
     *
     * @param \core\event\course_deleted $event Event
     */
    public static function course_deleted(\core\event\course_deleted $event): void {
        global $DB;
        $DB->delete_records('local_oercourses_sync', ['courseid' => (int)$event->objectid]);
    }

    /**
     * Removes the mapping of a deleted course module.
     *
     * @param \core\event\course_module_deleted $event Event
     */
    public static function course_module_deleted(\core\event\course_module_deleted $event): void {
        global $DB;
        $DB->delete_records('local_oercourses_sync', ['cmid' => (int)$event->objectid]);
    }

    /**
     * Queues an index run when a source becomes usable: its licence is approved or it is enabled again.
     *
     * The indexer itself skips sources that are disabled or not approved, so this only has to be quick.
     *
     * @param \local_oercourses\event\source_event $event Event
     */
    public static function source_ready(\local_oercourses\event\source_event $event): void {
        if (!helper::is_enabled()) {
            return;
        }
        $source = \local_oercourses\source\registry::get((int)$event->objectid, IGNORE_MISSING);
        $approved = \local_oercourses\source\license_gatekeeper::STATUS_APPROVED;
        if ($source && $source->enabled && $source->licensestatus === $approved) {
            \local_oercourses\source\indexer::queue((int)$source->id);
        }
    }
}
