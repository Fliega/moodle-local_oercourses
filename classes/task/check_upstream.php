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
use local_oercourses\sync\upstream_watcher;

/**
 * Scheduled task that compares generated modules with their upstream files and notifies teachers of changes.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class check_upstream extends \core\task\scheduled_task {
    /**
     * Returns the task name shown to administrators.
     *
     * @return string
     */
    public function get_name() {
        return get_string('taskcheckupstream', 'local_oercourses');
    }

    /**
     * Runs the task.
     */
    public function execute() {
        if (!helper::is_enabled() || !get_config('local_oercourses', 'watchupstream')) {
            mtrace('Upstream checks are disabled, nothing to do.');
            return;
        }
        $start = microtime(true);
        $summary = (new upstream_watcher())->check();
        foreach ($summary['errors'] as $error) {
            mtrace('  ' . $error);
        }
        mtrace(sprintf(
            'Checked %d sources: %d changed and %d removed upstream files (%.1f s).',
            $summary['sources'],
            $summary['changed'],
            $summary['removed'],
            microtime(true) - $start
        ));
    }
}
