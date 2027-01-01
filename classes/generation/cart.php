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

declare(strict_types=1);

namespace local_oercourses\generation;

/**
 * The course cart of the current user: modules picked from the index, grouped into sections.
 *
 * The cart lives in the session: it is a draft until the course is requested, and the request itself is stored as a
 * job with the full manifest.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class cart {
    /** @var int Most modules in one course. */
    public const MAX_ITEMS = 60;

    /** @var int Most sections in one course. */
    public const MAX_SECTIONS = 30;

    /**
     * Returns the cart.
     *
     * @return array{sections: array<int, array{title: string, items: int[]}>}
     */
    public static function get(): array {
        global $SESSION;
        $cart = $SESSION->local_oercourses_cart ?? null;
        if (!is_array($cart) || !isset($cart['sections']) || !$cart['sections']) {
            $cart = ['sections' => [['title' => get_string('defaultsectiontitle', 'local_oercourses', 1), 'items' => []]]];
        }
        return $cart;
    }

    /**
     * Stores the cart.
     *
     * @param array $cart Cart
     */
    public static function save(array $cart): void {
        global $SESSION;
        $SESSION->local_oercourses_cart = $cart;
    }

    /**
     * Empties the cart.
     */
    public static function clear(): void {
        global $SESSION;
        unset($SESSION->local_oercourses_cart);
    }

    /**
     * All index ids in the cart, in order.
     *
     * @param array|null $cart Cart, the current one when null
     * @return int[]
     */
    public static function item_ids(?array $cart = null): array {
        $cart ??= self::get();
        $ids = [];
        foreach ($cart['sections'] as $section) {
            array_push($ids, ...$section['items']);
        }
        return $ids;
    }

    /**
     * Adds a module to a section.
     *
     * @param int $indexid Index id
     * @param int $section Section position, the last one when out of range
     * @return bool False when the cart is full or already has the module
     */
    public static function add(int $indexid, int $section = -1): bool {
        $cart = self::get();
        $ids = self::item_ids($cart);
        if (in_array($indexid, $ids, true) || count($ids) >= self::MAX_ITEMS) {
            return false;
        }
        $last = count($cart['sections']) - 1;
        $section = ($section < 0 || $section > $last) ? $last : $section;
        $cart['sections'][$section]['items'][] = $indexid;
        self::save($cart);
        return true;
    }

    /**
     * Removes a module.
     *
     * @param int $indexid Index id
     */
    public static function remove(int $indexid): void {
        $cart = self::get();
        foreach ($cart['sections'] as $i => $section) {
            $cart['sections'][$i]['items'] = array_values(array_diff($section['items'], [$indexid]));
        }
        self::save($cart);
    }

    /**
     * Moves a module one place up or down, across section boundaries.
     *
     * @param int $indexid Index id
     * @param int $direction -1 for up, 1 for down
     */
    public static function move(int $indexid, int $direction): void {
        $cart = self::get();
        $flat = [];
        foreach ($cart['sections'] as $s => $section) {
            foreach ($section['items'] as $item) {
                $flat[] = [$s, $item];
            }
        }
        foreach ($flat as $pos => [$s, $item]) {
            if ($item !== $indexid) {
                continue;
            }
            $items = &$cart['sections'][$s]['items'];
            $at = array_search($item, $items, true);
            $target = $at + $direction;
            if ($target >= 0 && $target < count($items)) {
                [$items[$at], $items[$target]] = [$items[$target], $items[$at]];
            } else if ($direction < 0 && $s > 0) {
                array_splice($items, $at, 1);
                $cart['sections'][$s - 1]['items'][] = $item;
            } else if ($direction > 0 && $s < count($cart['sections']) - 1) {
                array_splice($items, $at, 1);
                array_unshift($cart['sections'][$s + 1]['items'], $item);
            }
            unset($items);
            break;
        }
        self::save($cart);
    }

    /**
     * Adds an empty section at the end.
     *
     * @return bool False when the limit is reached
     */
    public static function add_section(): bool {
        $cart = self::get();
        if (count($cart['sections']) >= self::MAX_SECTIONS) {
            return false;
        }
        $cart['sections'][] = ['title' => get_string('defaultsectiontitle', 'local_oercourses', count($cart['sections']) + 1),
            'items' => []];
        self::save($cart);
        return true;
    }

    /**
     * Removes a section; its modules move to the previous section.
     *
     * @param int $section Section position
     */
    public static function remove_section(int $section): void {
        $cart = self::get();
        if (count($cart['sections']) < 2 || !isset($cart['sections'][$section])) {
            return;
        }
        $items = $cart['sections'][$section]['items'];
        array_splice($cart['sections'], $section, 1);
        $target = max(0, $section - 1);
        array_push($cart['sections'][$target]['items'], ...$items);
        self::save($cart);
    }

    /**
     * Renames sections.
     *
     * @param string[] $titles Position => title
     */
    public static function rename_sections(array $titles): void {
        $cart = self::get();
        foreach ($titles as $i => $title) {
            $title = trim(\core_text::substr(\local_oercourses\helper::name((string)$title), 0, 255));
            if (isset($cart['sections'][$i]) && $title !== '') {
                $cart['sections'][$i]['title'] = $title;
            }
        }
        self::save($cart);
    }

    /**
     * Drops modules that left the index or whose source is no longer usable.
     *
     * @param int[] $valid Index ids that are still usable
     */
    public static function prune(array $valid): void {
        $cart = self::get();
        foreach ($cart['sections'] as $i => $section) {
            $cart['sections'][$i]['items'] = array_values(array_intersect($section['items'], $valid));
        }
        self::save($cart);
    }
}
