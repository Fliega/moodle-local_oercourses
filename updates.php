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
 * Upstream changes of the generated modules of a course.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use local_oercourses\output\course_updates;
use local_oercourses\sync\module_updater;
use local_oercourses\sync\upstream_watcher;

require(__DIR__ . '/../../config.php');

$id = required_param('id', PARAM_INT);
$action = optional_param('action', '', PARAM_ALPHA);
$syncid = optional_param('sync', 0, PARAM_INT);

$course = get_course($id);
$PAGE->set_url('/local/oercourses/updates.php', ['id' => $course->id]);
require_login($course);
$context = context_course::instance($course->id);
require_capability('moodle/course:manageactivities', $context);

$url = new moodle_url('/local/oercourses/updates.php', ['id' => $course->id]);
$PAGE->set_context($context);
$PAGE->set_pagelayout('incourse');
$title = get_string('courseupdates', 'local_oercourses');
$PAGE->set_title($title . moodle_page::TITLE_SEPARATOR . format_string($course->fullname, true, ['context' => $context]));
$PAGE->set_heading(format_string($course->fullname, true, ['context' => $context]));
$PAGE->navbar->add($title, $url);

if (!\local_oercourses\helper::is_enabled()) {
    echo $OUTPUT->header();
    echo $OUTPUT->notification(get_string('plugindisablednotice', 'local_oercourses'), \core\output\notification::NOTIFY_WARNING);
    echo $OUTPUT->footer();
    die();
}

if ($action !== '') {
    require_sesskey();
    if ($syncid) {
        $row = module_updater::get($syncid);
        if ($row->courseid !== (int)$course->id) {
            throw new moodle_exception('invalidrecord', 'error', '', upstream_watcher::TABLE);
        }
    }
    try {
        if ($action === 'check') {
            $summary = (new upstream_watcher())->check((int)$course->id);
            $message = get_string('updatescheckdone', 'local_oercourses', (object)$summary);
            $type = $summary['errors'] ? \core\output\notification::NOTIFY_WARNING : \core\output\notification::NOTIFY_SUCCESS;
            if ($summary['errors']) {
                $message .= ' ' . s(implode(' ', $summary['errors']));
            }
        } else if ($action === 'update' && $syncid) {
            $mode = (new module_updater())->update($syncid);
            $message = get_string('updatedone' . $mode, 'local_oercourses');
            $type = \core\output\notification::NOTIFY_SUCCESS;
        } else if ($action === 'dismiss' && $syncid) {
            module_updater::dismiss($syncid);
            $message = get_string('updatedismissed', 'local_oercourses');
            $type = \core\output\notification::NOTIFY_INFO;
        } else {
            throw new moodle_exception('invalidaction', 'error');
        }
    } catch (moodle_exception $e) {
        $message = $e->getMessage();
        $type = \core\output\notification::NOTIFY_ERROR;
    }
    redirect($url, $message, null, $type);
}

echo $OUTPUT->header();
echo $OUTPUT->heading($title);
echo $OUTPUT->render(new course_updates($course));
echo $OUTPUT->footer();
