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
 * Audit log of one registry source, read from the standard log.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use local_oercourses\source\audit_log;
use local_oercourses\source\registry;

require(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');

$id = required_param('id', PARAM_INT);
$page = optional_param('page', 0, PARAM_INT);

$url = new moodle_url('/local/oercourses/history.php', ['id' => $id]);
admin_externalpage_setup('local_oercourses_sources', '', null, $url);
require_capability('local/oercourses:managesources', context_system::instance());

$source = registry::get($id);
$title = get_string('auditlogfor', 'local_oercourses', format_string($source->name));
$PAGE->set_title($title);
$PAGE->set_heading(get_string('registry', 'local_oercourses'));
$PAGE->navbar->add($title);

$perpage = 50;
$log = new audit_log();

echo $OUTPUT->header();
echo $OUTPUT->heading($title);

if (!$log->is_available()) {
    echo $OUTPUT->notification(get_string('auditlognoreader', 'local_oercourses'), 'warning');
} else {
    $total = $log->count($id);
    if ($total === 0) {
        echo $OUTPUT->notification(get_string('auditlogempty', 'local_oercourses'), 'info');
    } else {
        $table = new html_table();
        $table->attributes['class'] = 'generaltable local-oercourses-auditlog';
        $table->head = [
            get_string('eventtime', 'local_oercourses'),
            get_string('eventactor', 'local_oercourses'),
            get_string('eventname', 'local_oercourses'),
            get_string('eventdescription', 'local_oercourses'),
        ];
        foreach ($log->entries($id, $page * $perpage, $perpage) as $entry) {
            $table->data[] = [
                userdate($entry['time'], get_string('strftimedatetimeshort', 'core_langconfig')),
                s($entry['actor']),
                s($entry['name']),
                s($entry['description']),
            ];
        }
        echo html_writer::table($table);
        echo $OUTPUT->paging_bar($total, $page, $perpage, $url);
    }
}

echo html_writer::div(
    html_writer::link(new moodle_url('/local/oercourses/sources.php'), get_string('backtoregistry', 'local_oercourses')),
    'mt-3'
);
echo $OUTPUT->footer();
