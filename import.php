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
 * Lets a teacher add a public repository that is not in the registry.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use core\output\notification;
use local_oercourses\form\import_form;
use local_oercourses\generation\custom_import;

require(__DIR__ . '/../../config.php');

$categoryid = required_param('categoryid', PARAM_INT);
require_login(null, false);
$context = context_coursecat::instance($categoryid);
require_capability('local/oercourses:usecustomrepos', $context);

$url = new moodle_url('/local/oercourses/import.php', ['categoryid' => $categoryid]);
$builderurl = new moodle_url('/local/oercourses/builder.php', ['categoryid' => $categoryid]);
$PAGE->set_url($url);
$PAGE->set_category_by_id($categoryid);
$PAGE->set_pagelayout('admin');
$title = get_string('customimport', 'local_oercourses');
$PAGE->set_title($title);
$PAGE->set_heading(get_string('coursebuilder', 'local_oercourses'));
$PAGE->navbar->add(get_string('coursebuilder', 'local_oercourses'), $builderurl);
$PAGE->navbar->add($title);

if (!custom_import::allowed($context)) {
    echo $OUTPUT->header();
    echo $OUTPUT->heading($title);
    echo $OUTPUT->notification(get_string('customimportoff', 'local_oercourses'), notification::NOTIFY_INFO);
    echo $OUTPUT->continue_button($builderurl);
    echo $OUTPUT->footer();
    die();
}

// As text: the form leaves the parameters of a moodle_url out, and the way back after a new login would lose them.
$form = new import_form($url->out(false), ['disclaimer' => custom_import::needs_disclaimer()]);
$form->set_data(['categoryid' => $categoryid]);
$error = null;
if ($form->is_cancelled()) {
    redirect($builderurl);
} else if ($data = $form->get_data()) {
    try {
        $source = custom_import::import($data->repourl, !empty($data->disclaimer), $context);
        redirect(
            $builderurl,
            get_string('customimported', 'local_oercourses', format_string($source->name)),
            null,
            notification::NOTIFY_SUCCESS
        );
    } catch (moodle_exception $e) {
        $error = $e->getMessage();
    }
}

echo $OUTPUT->header();
echo $OUTPUT->heading($title);
echo html_writer::tag('p', get_string('customimportintro', 'local_oercourses'));
if ($error !== null) {
    echo $OUTPUT->notification($error, notification::NOTIFY_ERROR);
}
$form->display();
echo $OUTPUT->footer();
