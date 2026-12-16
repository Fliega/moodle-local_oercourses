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

namespace local_oercourses\parser;

/**
 * Fixes common accessibility problems in generated HTML: skipped heading levels and images without text alternatives.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class accessibility_fixer {
    /** @var int First heading level inside a chapter; Book shows the chapter title above it. */
    public const FIRST_LEVEL = 3;

    /**
     * Renumbers headings so they start at {@see FIRST_LEVEL} and never skip a level.
     *
     * @param string $html HTML
     * @param int $first First level to use
     * @return string
     */
    public static function normalise_headings(string $html, int $first = self::FIRST_LEVEL): string {
        if (!preg_match_all('/<h([1-6])\b/i', $html, $m)) {
            return $html;
        }
        $used = array_values(array_unique(array_map('intval', $m[1])));
        sort($used);
        $map = [];
        foreach ($used as $i => $level) {
            $map[$level] = min(6, $first + $i);
        }
        return preg_replace_callback('/<(\/?)h([1-6])\b/i', fn(array $x): string => '<' . $x[1] . 'h' . $map[(int)$x[2]], $html);
    }

    /**
     * Gives every image a text alternative: its title, the caption of its figure, or a description from its file name.
     *
     * Images that already have an alt attribute keep it, even when it is empty (decorative).
     *
     * @param string $html HTML
     * @return string
     */
    public static function fill_alt(string $html): string {
        return preg_replace_callback('/<figure\b[^>]*>.*?<\/figure>|<img\b[^>]*>/is', function (array $m): string {
            $block = $m[0];
            $caption = null;
            if (preg_match('/<figcaption\b[^>]*>(.*?)<\/figcaption>/is', $block, $c)) {
                $caption = trim(html_entity_decode(strip_tags($c[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            }
            return preg_replace_callback('/<img\b[^>]*>/i', function (array $i) use ($caption): string {
                $tag = $i[0];
                if (preg_match('/\salt\s*=/i', $tag)) {
                    return $tag;
                }
                $alt = null;
                if (preg_match('/\stitle\s*=\s*("([^"]*)"|\'([^\']*)\')/i', $tag, $t)) {
                    $alt = $t[2] !== '' ? $t[2] : ($t[3] ?? '');
                }
                if (!$alt) {
                    $alt = $caption;
                }
                if (!$alt && preg_match('/\ssrc\s*=\s*("([^"]*)"|\'([^\']*)\')/i', $tag, $s)) {
                    $alt = self::describe_file($s[2] !== '' ? $s[2] : ($s[3] ?? ''));
                }
                $alt = htmlspecialchars((string)$alt, ENT_QUOTES | ENT_HTML5, 'UTF-8', false);
                return preg_replace('/^<img\b/i', '<img alt="' . $alt . '"', $tag);
            }, $block);
        }, $html);
    }

    /**
     * Describes an image by its file name: "attention-heads.png" gives "Attention heads".
     *
     * @param string $src Image source
     * @return string
     */
    public static function describe_file(string $src): string {
        if (str_starts_with($src, 'data:')) {
            return get_string('imageoutput', 'local_oercourses');
        }
        $name = pathinfo(rawurldecode((string)parse_url($src, PHP_URL_PATH)), PATHINFO_FILENAME);
        $name = trim(preg_replace('/[\s_\-.]+/', ' ', $name));
        if ($name === '' || preg_match('/^(image|img|output|fig|figure)?\s*\d*$/i', $name)) {
            return get_string('imagefigure', 'local_oercourses');
        }
        return \core_text::strtoupper(\core_text::substr($name, 0, 1)) . \core_text::substr($name, 1);
    }
}
