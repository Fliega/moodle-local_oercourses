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
use local_oercourses\source\license_verifier;
use local_oercourses\source\registry;

/**
 * Ad hoc task: checks the licence of one source right after it was added or its repository changed.
 *
 * Runs in the background so saving the form never waits for GitHub. Network errors are rethrown so the task
 * manager retries with its usual back-off.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class verify_source_license extends \core\task\adhoc_task {
    /**
     * Returns the task name shown to administrators.
     *
     * @return string
     */
    public function get_name() {
        return get_string('taskverifysourcelicense', 'local_oercourses');
    }

    /**
     * Runs the task.
     */
    public function execute() {
        if (!helper::is_enabled()) {
            mtrace('local_oercourses is disabled, nothing to do.');
            return;
        }
        $data = $this->get_custom_data();
        $sourceid = (int)($data->sourceid ?? 0);
        if (!$sourceid || !registry::get($sourceid, IGNORE_MISSING)) {
            mtrace("Source {$sourceid} no longer exists.");
            return;
        }
        $source = (new license_verifier())->verify($sourceid, false);
        mtrace("Source {$source->id}: {$source->licensestatus} (" . ($source->licensespdx ?? 'none') . ')');
    }
}
