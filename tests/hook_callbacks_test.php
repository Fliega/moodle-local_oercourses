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

namespace local_oercourses;

use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Tests for the builder shortcut on the pages where courses are started.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_oercourses\hook_callbacks
 */
#[CoversClass(hook_callbacks::class)]
final class hook_callbacks_test extends \advanced_testcase {
    /**
     * Runs the hook on a fresh page and returns the header actions and notifications it added.
     *
     * @param string $pagetype Page type
     * @param \context $context Page context
     * @param string $path Page URL path
     * @return array{0: string[], 1: array}
     */
    private function run_hook(string $pagetype, \context $context, string $path): array {
        global $PAGE;
        $PAGE = new \moodle_page();
        $PAGE->set_context($context);
        $PAGE->set_url($path);
        $PAGE->set_pagetype($pagetype);
        \core\notification::fetch();
        hook_callbacks::before_http_headers(new \core\hook\output\before_http_headers($PAGE->get_renderer('core')));
        return [$PAGE->get_header_actions(), \core\notification::fetch()];
    }

    /**
     * Course creators see the button and, on the new course form, a notice; others and other pages see nothing.
     */
    public function test_before_http_headers(): void {
        $this->resetAfterTest();
        set_config('enabled', 1, 'local_oercourses');
        set_config('promotebuilder', 1, 'local_oercourses');
        $category = $this->getDataGenerator()->create_category();
        $catcontext = \context_coursecat::instance($category->id);

        $creator = $this->getDataGenerator()->create_user();
        $roleid = (int)$GLOBALS['DB']->get_field('role', 'id', ['shortname' => 'coursecreator']);
        role_assign($roleid, $creator->id, $catcontext->id);
        $this->setUser($creator);

        [$actions, $notices] = $this->run_hook('course-edit', $catcontext, '/course/edit.php');
        $this->assertCount(1, $actions);
        $this->assertStringContainsString('categoryid=' . $category->id, $actions[0]);
        $this->assertStringContainsString('btn-primary', $actions[0]);
        $this->assertCount(1, $notices);

        [$actions, $notices] = $this->run_hook('course-index-category', \context_system::instance(), '/course/index.php');
        $this->assertCount(1, $actions);
        $this->assertStringContainsString('btn-outline-primary', $actions[0]);
        $this->assertSame([], $notices);

        [$actions] = $this->run_hook('my-index', \context_user::instance($creator->id), '/my/courses.php');
        $this->assertCount(1, $actions);
        [$actions] = $this->run_hook('my-index', \context_user::instance($creator->id), '/my/index.php');
        $this->assertSame([], $actions, 'The Dashboard gets no button.');
        [$actions] = $this->run_hook('course-view-topics', $catcontext, '/course/view.php');
        $this->assertSame([], $actions);

        set_config('promotebuilder', 0, 'local_oercourses');
        [$actions] = $this->run_hook('course-index-category', $catcontext, '/course/index.php');
        $this->assertSame([], $actions);
        set_config('promotebuilder', 1, 'local_oercourses');

        $this->setUser($this->getDataGenerator()->create_user());
        [$actions] = $this->run_hook('course-index-category', $catcontext, '/course/index.php');
        $this->assertSame([], $actions, 'Users who may not build courses see nothing.');
    }

    /**
     * The Python runner starts on generated Books, and on an https site only with an https address.
     */
    public function test_runner_address(): void {
        global $PAGE;
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('enabled', 1, 'local_oercourses');
        set_config('enablerunner', 1, 'local_oercourses');
        $course = $this->getDataGenerator()->create_course();
        $book = $this->getDataGenerator()->create_module('book', ['course' => $course->id]);
        $generator = $this->getDataGenerator()->get_plugin_generator('local_oercourses');
        $generator->create_sync(['courseid' => $course->id, 'cmid' => $book->cmid, 'sourceid' => $generator->create_source()->id]);
        $cm = get_fast_modinfo($course)->get_cm($book->cmid);

        foreach (['https://example.com/pyodide' => true, 'http://example.com/pyodide' => false] as $url => $expected) {
            set_config('pyodideurl', $url, 'local_oercourses');
            $PAGE = new \moodle_page();
            $PAGE->set_cm($cm);
            $PAGE->set_url('/mod/book/view.php', ['id' => $book->cmid]);
            $PAGE->set_pagetype('mod-book-view');
            hook_callbacks::before_footer_html_generation(
                new \core\hook\output\before_footer_html_generation($PAGE->get_renderer('core'))
            );
            $this->assertSame($expected, str_contains($PAGE->requires->get_end_code(), 'local_oercourses/runner'));
        }
    }
}
