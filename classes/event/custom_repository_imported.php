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
 * Event fired when a teacher adds a repository that is not in the registry.
 *
 * Together with the standard log's time and IP address, it records the teacher's acceptance of the legal
 * responsibility notice.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class custom_repository_imported extends \core\event\base {
    /**
     * Initialises the event.
     */
    protected function init() {
        $this->data['crud'] = 'c';
        $this->data['edulevel'] = self::LEVEL_OTHER;
        $this->data['objecttable'] = 'local_oercourses_sources';
    }

    /**
     * Returns the localised event name.
     *
     * @return string
     */
    public static function get_name() {
        return get_string('eventcustomrepositoryimported', 'local_oercourses');
    }

    /**
     * Returns the course builder of the category.
     *
     * @return \moodle_url
     */
    public function get_url() {
        return new \moodle_url('/local/oercourses/builder.php', ['categoryid' => $this->contextinstanceid]);
    }

    /**
     * Sources are site-level records and are not part of course backups.
     *
     * @return int
     */
    public static function get_objectid_mapping() {
        return \core\event\base::NOT_MAPPED;
    }

    /**
     * No ids in other point at course data.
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
        $notice = $this->other['disclaimer'] ? 'accepted' : 'was not asked to accept';
        $existing = $this->other['existing'] ? ', which was already in the registry' : '';
        return "The user with id '$this->userid' added the repository '{$this->other['repository']}' " .
            "(licence '{$this->other['spdx']}', source id '$this->objectid'$existing) and $notice the legal " .
            "responsibility notice.";
    }

    /**
     * Validates the required data.
     *
     * @throws \coding_exception
     */
    protected function validate_data() {
        parent::validate_data();
        foreach (['repository', 'spdx', 'disclaimer', 'existing'] as $key) {
            if (!array_key_exists($key, $this->other ?? [])) {
                throw new \coding_exception("The '$key' value must be set in other.");
            }
        }
    }
}
