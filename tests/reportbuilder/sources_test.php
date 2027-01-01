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

namespace local_oercourses\reportbuilder;

use core_reportbuilder\system_report_factory;
use local_oercourses\reportbuilder\local\entities\source;
use local_oercourses\reportbuilder\local\systemreports\sources;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(sources::class)]
#[CoversClass(source::class)]
/**
 * Tests for the registry system report.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \\local_oercourses\\reportbuilder\\local\\systemreports\\sources
 * @covers     \\local_oercourses\\reportbuilder\\local\\entities\\source
 */
final class sources_test extends \advanced_testcase {
    /**
     * The report renders sources with status badges and actions for registry managers.
     */
    public function test_output(): void {
        global $PAGE;
        $this->resetAfterTest();
        $this->setAdminUser();
        $PAGE->set_url('/local/oercourses/sources.php');

        $this->getDataGenerator()->get_plugin_generator('local_oercourses')->create_source([
            'name' => 'Advanced Networking <script>', 'licensespdx' => 'CC-BY-NC-4.0']);

        $report = system_report_factory::create(sources::class, \context_system::instance());
        $html = $report->output();
        $this->assertStringContainsString('Advanced Networking', $html);
        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringContainsString('text-bg-warning', $html);
        $this->assertStringContainsString('action=approve', $html);
        $this->assertStringContainsString('d2l-ai/d2l-en', $html);
    }

    /**
     * A source without a licence has no action to approve it.
     */
    public function test_no_approval_without_license(): void {
        global $DB, $PAGE;
        $this->resetAfterTest();
        $this->setAdminUser();
        $PAGE->set_url('/local/oercourses/sources.php');
        $source = $this->getDataGenerator()->get_plugin_generator('local_oercourses')->create_source(['name' => 'Ohne Lizenz']);
        $DB->update_record('local_oercourses_sources', (object)['id' => $source->id, 'licensestatus' => 'review',
            'licensereason' => 'unlicensed']);
        $html = system_report_factory::create(sources::class, \context_system::instance())->output();
        $this->assertStringContainsString('Ohne Lizenz', $html);
        $this->assertStringNotContainsString('action=approve', $html);
    }

    /**
     * Users without the capability cannot view the report.
     */
    public function test_access(): void {
        $this->resetAfterTest();
        $this->setUser($this->getDataGenerator()->create_user());
        $this->expectException(\moodle_exception::class);
        system_report_factory::create(sources::class, \context_system::instance())->require_can_view();
    }

    /**
     * Badge helper.
     */
    public function test_status_badge(): void {
        $this->assertStringContainsString('text-bg-danger', source::status_badge('blocked'));
        $this->assertStringContainsString('text-bg-secondary', source::status_badge(null));
        $this->assertCount(4, source::status_options());
    }
}
