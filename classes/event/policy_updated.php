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
 * Event fired when the governance policy is changed on the registry page.
 *
 * Other data: changed (names of the settings that changed) and automatic.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class policy_updated extends \core\event\base {
    /**
     * Initialises the event properties.
     */
    protected function init() {
        $this->data['crud'] = 'u';
        $this->data['edulevel'] = self::LEVEL_OTHER;
    }

    /**
     * Returns the localised event name.
     *
     * @return string
     */
    public static function get_name() {
        return get_string('eventpolicyupdated', 'local_oercourses');
    }

    /**
     * Returns the event description.
     *
     * @return string
     */
    public function get_description() {
        $actor = !empty($this->other['automatic']) ? 'An automatic process' : "The user with id '$this->userid'";
        return $actor . ' changed the OER governance policy: ' . implode(', ', $this->other['changed']) . '.';
    }

    /**
     * Returns the related page.
     *
     * @return \moodle_url
     */
    public function get_url() {
        return new \moodle_url('/local/oercourses/sources.php');
    }

    /**
     * Validates the required data.
     *
     * @throws \coding_exception
     */
    protected function validate_data() {
        parent::validate_data();
        if (!array_key_exists('changed', $this->other ?? [])) {
            throw new \coding_exception("The 'changed' value must be set in other.");
        }
        if (!array_key_exists('automatic', $this->other ?? [])) {
            throw new \coding_exception("The 'automatic' value must be set in other.");
        }
    }
}
