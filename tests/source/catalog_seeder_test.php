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
 * Tests for the catalogue seeder.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \\local_oercourses\\source\\catalog_seeder
 */
#[CoversClass(catalog_seeder::class)]
final class catalog_seeder_test extends \advanced_testcase {
    /**
     * The bundled catalogue is valid and every entry has a usable URL and a recognised licence.
     */
    public function test_bundled_catalogue(): void {
        $entries = catalog_seeder::load();
        $this->assertNotEmpty($entries);
        $ids = [];
        foreach ($entries as $entry) {
            $this->assertNotNull(registry::parse_repo_url($entry['repourl']), $entry['repourl']);
            $this->assertSame('approved', license_gatekeeper::classify($entry['license'])['status'], $entry['idnumber']);
            $ids[] = $entry['idnumber'];
        }
        $this->assertSame(count($ids), count(array_unique($ids)), 'Catalogue ids are unique.');
    }

    /**
     * Install seeded the registry; seeding again adds nothing; deleted entries come back only on request.
     */
    public function test_seed_is_idempotent(): void {
        global $DB;
        $this->resetAfterTest();

        $count = count(catalog_seeder::load());
        $this->assertSame($count, $DB->count_records(registry::TABLE, ['isverified' => 1]));
        $this->assertSame(0, catalog_seeder::seed());

        $first = $DB->get_record(registry::TABLE, ['idnumber' => 'd2l-en'], '*', MUST_EXIST);
        $this->assertSame('CC-BY-SA-4.0', $first->licensespdx);
        registry::delete((int)$first->id);

        $this->assertSame(0, catalog_seeder::seed(false));
        $this->assertSame(1, catalog_seeder::seed(true));
        $this->assertSame($count, $DB->count_records(registry::TABLE));
    }

    /**
     * A broken catalogue file is reported.
     */
    public function test_invalid_catalogue(): void {
        $file = make_request_directory() . '/catalog.json';
        file_put_contents($file, '{"schema": 2, "sources": []}');
        $this->expectException(\moodle_exception::class);
        catalog_seeder::load($file);
    }
}
