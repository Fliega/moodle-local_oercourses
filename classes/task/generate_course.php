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

use local_oercourses\builder\course_assembler;
use local_oercourses\helper;

/**
 * Ad hoc task that builds the course of a generation job.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class generate_course extends \core\task\adhoc_task {
    /**
     * Returns the task name shown to administrators.
     *
     * @return string
     */
    public function get_name() {
        return get_string('taskgeneratecourse', 'local_oercourses');
    }

    /**
     * Runs the task.
     */
    public function execute() {
        if (!helper::is_enabled()) {
            mtrace('local_oercourses is disabled, the job stays queued.');
            $task = new self();
            $task->set_custom_data($this->get_custom_data());
            $task->set_userid($this->get_userid());
            $task->set_next_run_time(time() + HOURSECS);
            \core\task\manager::queue_adhoc_task($task);
            return;
        }
        $jobid = (int)($this->get_custom_data()->jobid ?? 0);
        $start = microtime(true);
        $assembler = new course_assembler();
        \local_oercourses\builder\extensions::register($assembler);
        $job = $assembler->run($jobid);
        mtrace(sprintf('Job %d: %s, course %d, %.1f s.', $jobid, $job->status, $job->courseid, microtime(true) - $start));
    }
}
