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

namespace local_oercourses\task;

use local_oercourses\helper;
use local_oercourses\source\indexer;
use local_oercourses\source\license_gatekeeper;
use local_oercourses\source\registry;

/**
 * Scheduled task that queues an index run for every usable source not indexed in the last day.
 *
 * Each source runs in its own ad hoc task, so one slow or failing repository does not hold up the others.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class index_sources extends \core\task\scheduled_task {
    /**
     * Returns the task name shown to administrators.
     *
     * @return string
     */
    public function get_name() {
        return get_string('taskindexsources', 'local_oercourses');
    }

    /**
     * Runs the task.
     */
    public function execute() {
        global $DB;
        if (!helper::is_enabled()) {
            mtrace('local_oercourses is disabled, nothing to do.');
            return;
        }
        $ids = $DB->get_fieldset_select(
            registry::TABLE,
            'id',
            'enabled = 1 AND licensestatus = :status AND lastindexed < :before',
            ['status' => license_gatekeeper::STATUS_APPROVED, 'before' => time() - DAYSECS + HOURSECS]
        );
        foreach ($ids as $id) {
            indexer::queue((int)$id);
        }
        mtrace('Queued index runs for ' . count($ids) . ' sources.');
    }
}
