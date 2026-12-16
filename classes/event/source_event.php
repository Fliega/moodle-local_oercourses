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
 * Base class for events about a registry source.
 *
 * Every source event is logged in the system context with the source as object. {@see fire()} sets the actor:
 * changes made by cron or CLI are recorded with user id 0 and flagged as automatic, so the log never attributes
 * them to the admin account that runs cron.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
abstract class source_event extends \core\event\base {
    /**
     * Initialises the event properties shared by all source events.
     */
    protected function init() {
        $this->data['objecttable'] = 'local_oercourses_sources';
        $this->data['edulevel'] = self::LEVEL_OTHER;
        $this->data['crud'] = static::crud();
    }

    /**
     * Returns the CRUD letter of the concrete event.
     *
     * @return string c, r, u or d
     */
    abstract protected static function crud(): string;

    /**
     * Creates and triggers the event.
     *
     * Call it after the change is committed so a rollback never leaves a log entry behind.
     *
     * @param \stdClass $source Source record (a snapshot for deleted sources)
     * @param array $other Extra data: ids and short codes only, never secrets or free text
     * @return static
     */
    public static function fire(\stdClass $source, array $other = []): static {
        $actor = \local_oercourses\helper::actor();
        $other['automatic'] = $actor === 0;
        $other['name'] = shorten_text((string)$source->name, 100);
        $event = static::create([
            'objectid' => (int)$source->id,
            'context' => \context_system::instance(),
            'userid' => $actor,
            'other' => $other,
        ]);
        if (static::crud() === 'd') {
            $event->add_record_snapshot('local_oercourses_sources', $source);
        }
        $event->trigger();
        return $event;
    }

    /**
     * Describes who acted, for use in descriptions.
     *
     * @return string
     */
    protected function actor_text(): string {
        return !empty($this->other['automatic']) ? 'An automatic process' : "The user with id '$this->userid'";
    }

    /**
     * Returns the registry page.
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
        if (!isset($this->objectid)) {
            throw new \coding_exception('The objectid must be set.');
        }
        if (!array_key_exists('automatic', $this->other ?? [])) {
            throw new \coding_exception('The automatic value must be set in other.');
        }
    }

    /**
     * Sources are site-level and are not part of course backups.
     *
     * @return bool
     */
    public static function get_objectid_mapping() {
        return \core\event\base::NOT_MAPPED;
    }

    /**
     * No values in other point at course data.
     *
     * @return bool
     */
    public static function get_other_mapping() {
        return false;
    }
}
