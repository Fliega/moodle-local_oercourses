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

namespace local_oercourses\source;

use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Tests for the source audit log reader.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_oercourses\source\audit_log
 */
#[CoversClass(audit_log::class)]
final class audit_log_test extends \advanced_testcase {
    /**
     * Changes made by a person and by cron show up for the right source, newest first.
     */
    public function test_entries(): void {
        $this->resetAfterTest();
        $this->preventResetByRollback();
        set_config('enabled_stores', 'logstore_standard', 'tool_log');
        set_config('buffersize', 0, 'logstore_standard');
        get_log_manager(true);

        $generator = $this->getDataGenerator();
        $user = $generator->create_user(['firstname' => 'Lena', 'lastname' => 'Müller']);
        $this->setUser($user);
        $source = registry::create((object)[
            'name' => 'Grundlagen der Statistik',
            'repourl' => 'https://github.com/lena-mueller/statistik',
            'branch' => 'main',
        ]);
        $other = registry::create((object)[
            'name' => 'Advanced Networking',
            'repourl' => 'https://github.com/james-carter/networking',
            'branch' => 'main',
        ]);
        $this->waitForSecond();
        $this->setUser(null);
        registry::set_enabled($source->id, false);

        $log = new audit_log();
        $this->assertTrue($log->is_available());
        $this->assertSame(2, $log->count($source->id));
        $entries = $log->entries($source->id);
        $this->assertCount(2, $entries);
        $this->assertSame('\\local_oercourses\\event\\source_disabled', $entries[0]['eventname']);
        $this->assertSame(0, $entries[0]['userid']);
        $this->assertSame(get_string('actorautomatic', 'local_oercourses'), $entries[0]['actor']);
        $this->assertSame('\\local_oercourses\\event\\source_created', $entries[1]['eventname']);
        $this->assertSame('Lena Müller', $entries[1]['actor']);
        $this->assertSame(1, $log->count($other->id));
    }
}
