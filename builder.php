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
 * Course builder: search approved OER modules and assemble a course from them.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use core\output\notification;
use local_oercourses\generation\cart;
use local_oercourses\generation\catalogue;
use local_oercourses\generation\job_manager;
use local_oercourses\helper;
use local_oercourses\output\course_builder;

require(__DIR__ . '/../../config.php');

require_login(null, false);

$categories = core_course_category::make_categories_list('local/oercourses:generatecourses');
$categoryid = optional_param('categoryid', 0, PARAM_INT);
if (!$categories) {
    // Nothing to offer: report the missing capability where the user is most likely to have it.
    require_capability('local/oercourses:generatecourses', $categoryid
        ? context_coursecat::instance($categoryid) : context_system::instance());
}
if (!isset($categories[$categoryid])) {
    $categoryid = (int)array_key_first($categories);
}
$context = context_coursecat::instance($categoryid);
require_capability('local/oercourses:generatecourses', $context);

$url = new moodle_url('/local/oercourses/builder.php', ['categoryid' => $categoryid]);
$PAGE->set_url($url);
$PAGE->set_category_by_id($categoryid);
$PAGE->set_pagelayout('admin');
$PAGE->set_title(get_string('coursebuilder', 'local_oercourses'));
$PAGE->set_heading(get_string('coursebuilder', 'local_oercourses'));

if (!helper::is_enabled()) {
    echo $OUTPUT->header();
    echo $OUTPUT->notification(get_string('plugindisablednotice', 'local_oercourses'), notification::NOTIFY_WARNING);
    echo $OUTPUT->footer();
    die();
}

$filters = [
    // Raw, because PARAM_TEXT cuts "p<0.05" off. It is only compared and shown escaped.
    'q' => core_text::substr(optional_param('q', '', PARAM_RAW_TRIMMED), 0, 255),
    'source' => optional_param('source', 0, PARAM_INT),
    'framework' => optional_param('framework', '', PARAM_TEXT),
    'difficulty' => optional_param('difficulty', 0, PARAM_INT),
    'browser' => optional_param('browser', 0, PARAM_BOOL),
];
$page = optional_param('page', 0, PARAM_INT);
$op = optional_param('op', '', PARAM_ALPHANUMEXT);
$course = [
    'fullname' => helper::name(optional_param('fullname', '', PARAM_RAW)),
    'shortname' => helper::name(optional_param('shortname', '', PARAM_RAW)),
    'categoryid' => optional_param('targetcategory', $categoryid, PARAM_INT),
];
$check = [];

// Keep the cart free of modules whose source was disabled or blocked since they were added.
cart::prune(array_keys(catalogue::get_usable(cart::item_ids())));

if ($op !== '') {
    require_sesskey();
    $titles = optional_param_array('sectiontitle', [], PARAM_RAW);
    if ($titles) {
        cart::rename_sections($titles);
    }
    $message = null;
    if (preg_match('/^(add|remove|up|down|removesection)-(\d+)$/', $op, $m)) {
        $id = (int)$m[2];
        switch ($m[1]) {
            case 'add':
                // A second click finds the module in the cart already, and that is fine.
                $added = in_array($id, cart::item_ids(), true) || (catalogue::get_usable([$id]) && cart::add($id));
                $message = get_string($added ? 'addedtocart' : 'cartfull', 'local_oercourses');
                break;
            case 'remove':
                cart::remove($id);
                break;
            case 'up':
                cart::move($id, -1);
                break;
            case 'down':
                cart::move($id, 1);
                break;
            case 'removesection':
                cart::remove_section($id);
                break;
        }
    } else if ($op === 'indexnow') {
        require_capability('local/oercourses:managesources', context_system::instance());
        $queued = \local_oercourses\source\indexer::queue_missing();
        $message = get_string('indexqueued', 'local_oercourses', $queued);
    } else if ($op === 'addsection') {
        cart::add_section();
    } else if ($op === 'build') {
        $disclaimer = optional_param('disclaimer', 0, PARAM_BOOL);
        $check = job_manager::check(cart::get(), $course, (bool)$disclaimer);
        if (!$check['errors']) {
            $job = job_manager::create(cart::get(), $course, (bool)$disclaimer);
            cart::clear();
            unset($SESSION->local_oercourses_coursedetails);
            redirect(
                new moodle_url('/local/oercourses/job.php', ['id' => $job->id]),
                get_string('jobqueued', 'local_oercourses'),
                null,
                notification::NOTIFY_SUCCESS
            );
        }
    }
    if (!$check) {
        // Post/redirect/get, keeping the search and the course details typed so far.
        $back = new moodle_url($url, array_filter($filters + ['page' => $page]));
        if (optional_param('detailsposted', 0, PARAM_BOOL)) {
            $SESSION->local_oercourses_coursedetails = $course + ['openedin' => $categoryid];
        }
        redirect($back, $message, null, notification::NOTIFY_INFO);
    }
}

if (!$check && isset($SESSION->local_oercourses_coursedetails)) {
    $course = $SESSION->local_oercourses_coursedetails;
    if (($course['openedin'] ?? 0) !== $categoryid) {
        // Opened from another category since: the course goes there.
        $course['categoryid'] = $categoryid;
    }
}

echo $OUTPUT->header();
echo html_writer::tag('p', get_string('coursebuilderintro', 'local_oercourses'), ['class' => 'lead']);
if (\local_oercourses\generation\custom_import::allowed($context)) {
    echo html_writer::tag('p', html_writer::link(
        new moodle_url('/local/oercourses/import.php', ['categoryid' => $categoryid]),
        get_string('customimport', 'local_oercourses'),
        ['class' => 'btn btn-outline-secondary btn-sm']
    ) . ' ' . html_writer::span(get_string('customimporthint', 'local_oercourses'), 'small text-body-secondary'));
}
echo $OUTPUT->render(new course_builder($categoryid, $categories, $filters, $page, $course, $check));
echo $OUTPUT->footer();
