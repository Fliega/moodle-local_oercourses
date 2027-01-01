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

namespace local_oercourses\generation;

use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(cart::class)]
/**
 * Tests for the course cart.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_oercourses\generation\cart
 */
final class cart_test extends \advanced_testcase {
    /**
     * Adding, moving across sections, renaming and removing.
     */
    public function test_cart(): void {
        $this->resetAfterTest();
        cart::clear();
        $this->assertTrue(cart::add(1));
        $this->assertFalse(cart::add(1));
        $this->assertTrue(cart::add_section());
        $this->assertTrue(cart::add(2));
        $this->assertTrue(cart::add(3));
        $this->assertSame([[1], [2, 3]], array_column(cart::get()['sections'], 'items'));

        cart::move(2, -1);
        $this->assertSame([[1, 2], [3]], array_column(cart::get()['sections'], 'items'));
        cart::move(1, 1);
        $this->assertSame([[2, 1], [3]], array_column(cart::get()['sections'], 'items'));
        cart::move(1, 1);
        $this->assertSame([[2], [1, 3]], array_column(cart::get()['sections'], 'items'));

        cart::rename_sections([1 => 'Woche 2', 0 => '  ']);
        $this->assertSame('Woche 2', cart::get()['sections'][1]['title']);
        $this->assertNotSame('', cart::get()['sections'][0]['title']);

        cart::remove_section(1);
        $this->assertSame([[2, 1, 3]], array_column(cart::get()['sections'], 'items'));
        cart::remove(1);
        cart::prune([3]);
        $this->assertSame([3], cart::item_ids());
        cart::clear();
        $this->assertSame([], cart::item_ids());
    }

    /**
     * Names of sections keep what people type: comparisons, "&" and other scripts. Tags are taken out.
     */
    public function test_section_names(): void {
        $this->resetAfterTest();
        cart::clear();
        cart::add(1);
        $cases = [
            'Reject if p<0.05' => 'Reject if p< 0.05',
            'A & B' => 'A & B',
            'n < 30' => 'n < 30',
            'Übung 你好' => 'Übung 你好',
            '<b>Ann</b> & <img src=x onerror=alert(1)>' => 'Ann &',
            str_repeat('ü', 300) => str_repeat('ü', 255),
        ];
        foreach ($cases as $typed => $expected) {
            cart::rename_sections([0 => $typed]);
            $this->assertSame($expected, cart::get()['sections'][0]['title']);
        }
        // A list in place of a name, and a section that does not exist.
        cart::rename_sections([7 => 'Nowhere']);
        $this->assertCount(1, cart::get()['sections']);
    }
}
