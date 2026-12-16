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
 * Navigation callbacks.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Adds the course builder to the "More" menu of course categories where the user may generate courses.
 *
 * @param navigation_node $navigation Category settings node
 * @param context_coursecat $context Category context
 */
function local_oercourses_extend_navigation_category_settings(navigation_node $navigation, context_coursecat $context): void {
    if (!\local_oercourses\helper::is_enabled() || !has_capability('local/oercourses:generatecourses', $context)) {
        return;
    }
    $navigation->add(
        get_string('coursebuilder', 'local_oercourses'),
        new moodle_url('/local/oercourses/builder.php', ['categoryid' => $context->instanceid]),
        navigation_node::TYPE_SETTING,
        null,
        'local_oercourses_builder',
        new pix_icon('i/course', '')
    );
}

/**
 * Adds "OER updates" to the course "More" menu of courses built from OER sources.
 *
 * @param navigation_node $navigation Course settings node
 * @param stdClass $course Course
 * @param context_course $context Course context
 */
function local_oercourses_extend_navigation_course(navigation_node $navigation, stdClass $course, context_course $context): void {
    global $DB;
    if (
        !\local_oercourses\helper::is_enabled() || !has_capability('moodle/course:manageactivities', $context)
            || !$DB->record_exists('local_oercourses_sync', ['courseid' => $course->id])
    ) {
        return;
    }
    $navigation->add(
        get_string('courseupdates', 'local_oercourses'),
        new moodle_url('/local/oercourses/updates.php', ['id' => $course->id]),
        navigation_node::TYPE_SETTING,
        null,
        'local_oercourses_updates',
        new pix_icon('i/reload', '')
    );
}
