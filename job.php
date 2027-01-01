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

/**
 * Progress and result of course generation jobs.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use local_oercourses\generation\job_manager;
use local_oercourses\output\job_status;

require(__DIR__ . '/../../config.php');

$id = optional_param('id', 0, PARAM_INT);

require_login(null, false);
$url = new moodle_url('/local/oercourses/job.php', $id ? ['id' => $id] : []);
$PAGE->set_url($url);
$PAGE->set_pagelayout('admin');

if ($id) {
    $job = job_manager::get($id);
    if (!job_manager::can_view($job)) {
        throw new required_capability_exception(context_system::instance(), 'local/oercourses:managesources', 'nopermissions', '');
    }
    $context = context_coursecat::instance($job->categoryid, IGNORE_MISSING) ?: context_system::instance();
    $PAGE->set_context($context);
    $title = get_string('jobtitle', 'local_oercourses', $id);
    if (in_array($job->status, [job_manager::STATUS_QUEUED, job_manager::STATUS_RUNNING], true)) {
        // Refresh while the job is waiting or running; also works without JavaScript.
        $PAGE->set_periodic_refresh_delay(5);
    }
} else {
    if (!job_manager::can_view_list()) {
        $context = context_system::instance();
        throw new required_capability_exception($context, 'local/oercourses:generatecourses', 'nopermissions', '');
    }
    $PAGE->set_context(context_user::instance($USER->id));
    $title = get_string('myjobs', 'local_oercourses');
}
$PAGE->set_title($title);
$PAGE->set_heading(get_string('coursebuilder', 'local_oercourses'));
$PAGE->navbar->add(get_string('coursebuilder', 'local_oercourses'), new moodle_url('/local/oercourses/builder.php'));
$PAGE->navbar->add($title);

echo $OUTPUT->header();
echo $OUTPUT->heading($title);
if ($id) {
    echo $OUTPUT->render(new job_status($job));
} else {
    $jobs = $DB->get_records(job_manager::TABLE, ['userid' => $USER->id], 'timecreated DESC', '*', 0, 50);
    if (!$jobs) {
        echo $OUTPUT->notification(get_string('nojobs', 'local_oercourses'), 'info');
    } else {
        $table = new html_table();
        $table->attributes['class'] = 'generaltable';
        $table->head = [get_string('course'), get_string('status'), get_string('outputlicense', 'local_oercourses'),
            get_string('eventtime', 'local_oercourses')];
        foreach ($jobs as $job) {
            $manifest = json_decode($job->sourcemanifest, true);
            $table->data[] = [
                html_writer::link(
                    new moodle_url('/local/oercourses/job.php', ['id' => $job->id]),
                    format_string($manifest['fullname'] ?? '')
                ),
                get_string('jobstatus' . $job->status, 'local_oercourses'),
                s((string)$job->resolvedlicense),
                userdate((int)$job->timecreated, get_string('strftimedatetimeshort', 'core_langconfig')),
            ];
        }
        echo html_writer::table($table);
    }
}
echo $OUTPUT->footer();
