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

namespace local_oercourses\event;

/**
 * Event fired when the watcher finds upstream changes for modules of a course.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class upstream_changed extends \core\event\base {
    /**
     * Initialises the event.
     */
    protected function init() {
        $this->data['crud'] = 'r';
        $this->data['edulevel'] = self::LEVEL_OTHER;
        $this->data['objecttable'] = 'local_oercourses_sources';
    }

    /**
     * Returns the localised event name.
     *
     * @return string
     */
    public static function get_name() {
        return get_string('eventupstreamchanged', 'local_oercourses');
    }

    /**
     * Returns the page of the change.
     *
     * @return \moodle_url
     */
    public function get_url() {
        return new \moodle_url('/local/oercourses/updates.php', ['id' => $this->courseid]);
    }

    /**
     * Maps the object id on restore.
     *
     * @return array|int
     */
    public static function get_objectid_mapping() {
        return \core\event\base::NOT_MAPPED;
    }

    /**
     * No ids in other are restored.
     *
     * @return bool
     */
    public static function get_other_mapping() {
        return false;
    }

    /**
     * Returns the event description.
     *
     * @return string
     */
    public function get_description() {
        return "An automatic check found {$this->other['modules']} generated modules in the course with id " .
            "'$this->courseid' whose upstream files changed in source '$this->objectid' (commit " .
            "'{$this->other['commitsha']}').";
    }

    /**
     * Validates the required data.
     *
     * @throws \coding_exception
     */
    protected function validate_data() {
        parent::validate_data();
        foreach (['modules', 'commitsha', 'automatic'] as $key) {
            if (!array_key_exists($key, $this->other ?? [])) {
                throw new \coding_exception("The '$key' value must be set in other.");
            }
        }
    }
}
