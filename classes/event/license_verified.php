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

namespace local_oercourses\event;

/**
 * Event fired after the licence of a source was checked against the upstream repository.
 *
 * Other data: status (pending, approved, review or blocked), spdx (detected identifier or empty), previousstatus,
 * and automatic.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class license_verified extends source_event {
    /**
     * Returns the CRUD letter.
     *
     * @return string
     */
    protected static function crud(): string {
        return 'u';
    }

    /**
     * Returns the localised event name.
     *
     * @return string
     */
    public static function get_name() {
        return get_string('eventlicenseverified', 'local_oercourses');
    }

    /**
     * Returns the event description.
     *
     * @return string
     */
    public function get_description() {
        $spdx = $this->other['spdx'] !== '' ? $this->other['spdx'] : 'none';
        return $this->actor_text() . " checked the licence of the source with id '$this->objectid': " .
            "licence '$spdx', status changed from '{$this->other['previousstatus']}' to '{$this->other['status']}'.";
    }

    /**
     * Validates the required data.
     *
     * @throws \coding_exception
     */
    protected function validate_data() {
        parent::validate_data();
        foreach (['status', 'spdx', 'previousstatus'] as $key) {
            if (!array_key_exists($key, $this->other)) {
                throw new \coding_exception("The '$key' value must be set in other.");
            }
        }
    }
}
