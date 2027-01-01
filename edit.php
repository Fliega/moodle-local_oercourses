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
 * Add or edit a registry source. A repository URL passed in "repourl" is scanned first and prefills the form.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use core\output\notification;
use local_oercourses\event\repository_scanned;
use local_oercourses\form\source_form;
use local_oercourses\helper;
use local_oercourses\output\license_scan;
use local_oercourses\source\license_verifier;
use local_oercourses\source\registry;

require(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');

$id = optional_param('id', 0, PARAM_INT);
$repourl = optional_param('repourl', '', PARAM_URL);

admin_externalpage_setup('local_oercourses_sources', '', null, new moodle_url('/local/oercourses/edit.php', ['id' => $id]));
$context = context_system::instance();
require_capability('local/oercourses:managesources', $context);

$returnurl = new moodle_url('/local/oercourses/sources.php');
$source = $id ? registry::get($id) : null;
$title = $source ? get_string('editsource', 'local_oercourses') : get_string('addsource', 'local_oercourses');

$PAGE->set_title($title);
$PAGE->set_heading($title);
$PAGE->navbar->add($title);

// As text: the form leaves the parameters of a moodle_url out, and the way back after a new login would lose them.
$form = new source_form($PAGE->url->out(false), ['isnew' => $source === null]);
if ($source) {
    $form->set_data($source);
}

if ($form->is_cancelled()) {
    redirect($returnurl);
} else if ($data = $form->get_data()) {
    unset($data->confirmopen);
    if ($source) {
        $data->id = $source->id;
        $saved = registry::update($data);
        $message = get_string('sourceupdated', 'local_oercourses', format_string($saved->name));
    } else {
        unset($data->id);
        $saved = registry::create($data);
        $message = get_string('sourcecreated', 'local_oercourses', format_string($saved->name));
    }
    redirect($returnurl, $message, null, notification::NOTIFY_SUCCESS);
}

// Scan a repository URL sent from the registry page, before anything is stored.
$scancard = '';
if (!$source && $repourl !== '' && !$form->is_submitted()) {
    try {
        $scan = (new license_verifier())->scan($repourl);
        $actor = helper::actor();
        repository_scanned::create([
            'context' => $context,
            'userid' => $actor,
            'other' => [
                'repository' => $scan['owner'] . '/' . $scan['repo'],
                'spdx' => (string)$scan['spdx'],
                'status' => $scan['status'],
                'automatic' => $actor === 0,
            ],
        ])->trigger();
        $scancard = $OUTPUT->render(new license_scan($scan));
        $form->set_data([
            'name' => $scan['name'],
            'repourl' => $scan['repourl'],
            'branch' => $scan['branch'],
            'description' => $scan['description'],
        ]);
    } catch (moodle_exception $e) {
        $scancard = $OUTPUT->notification(
            get_string('scanfailed', 'local_oercourses', $e->getMessage()),
            notification::NOTIFY_WARNING
        );
        $form->set_data(['repourl' => $repourl]);
    }
}

echo $OUTPUT->header();
echo $OUTPUT->heading($title);
echo $scancard;
$form->display();
echo $OUTPUT->footer();
