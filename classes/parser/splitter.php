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
 * Splits a sequence of Markdown and HTML segments into Book chapters at heading boundaries.
 *
 * A single top-level heading is the document title: the next level then starts chapters and the level below starts
 * subchapters. Without such a title, the highest level used starts chapters.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class splitter {
    /** @var int Above this number of chapters, subchapters are merged into their chapter. */
    public const MAX_CHAPTERS = 60;

    /** @var string ATX heading pattern. */
    private const HEADING = '/^(#{1,6})[ \t]+(.+?)[ \t]*#*[ \t]*$/';

    /**
     * Splits the segments and fills the document's chapters.
     *
     * @param document $document Document to fill; its title is replaced by the title heading when there is one
     * @param array $segments "md" segments with text,
     *     "html" segments with ready HTML (rendered code cells)
     */
    public static function split(document $document, array $segments): void {
        $headings = [];
        foreach ($segments as $segment) {
            if ($segment['type'] === 'md') {
                foreach (self::headings($segment['text']) as $heading) {
                    $headings[] = $heading;
                }
            }
        }

        $levels = array_column($headings, 'level');
        $titleheading = null;
        if ($headings && $headings[0]['level'] === 1 && count(array_keys($levels, 1, true)) === 1) {
            $titleheading = 0;
            $document->title = $headings[0]['text'];
            $rest = array_slice($levels, 1);
            $chapterlevel = $rest ? min($rest) : 2;
        } else {
            $chapterlevel = $levels ? min($levels) : 1;
        }
        $sublevel = $chapterlevel + 1;
        $chaptercount = count(array_filter($levels, fn(int $l): bool => $l === $chapterlevel || $l === $sublevel));
        $usesub = $chaptercount <= self::MAX_CHAPTERS;

        $chapters = [];
        $current = ['title' => $document->title, 'subchapter' => false, 'parts' => []];
        $index = 0;
        foreach ($segments as $segment) {
            if ($segment['type'] !== 'md') {
                $current['parts'][] = ['html', $segment['html']];
                continue;
            }
            $buffer = [];
            $fence = null;
            foreach (preg_split('/(?:\r\n|\n|\r)/', $segment['text']) as $line) {
                if (preg_match('/^\s*(\x60\x60\x60|~~~)/', $line, $m)) {
                    $fence = $fence === null ? $m[1] : ($fence === $m[1] ? null : $fence);
                }
                if ($fence === null && preg_match(self::HEADING, $line, $m)) {
                    $level = strlen($m[1]);
                    $text = self::plain($m[2]);
                    $istitle = $titleheading === $index;
                    $index++;
                    if ($istitle) {
                        continue;
                    }
                    if ($level === $chapterlevel || ($usesub && $level === $sublevel)) {
                        $current['parts'][] = ['md', implode("\n", $buffer)];
                        $buffer = [];
                        $chapters[] = $current;
                        $current = ['title' => $text, 'subchapter' => $level === $sublevel, 'parts' => []];
                        continue;
                    }
                }
                $buffer[] = $line;
            }
            $current['parts'][] = ['md', implode("\n", $buffer)];
        }
        $chapters[] = $current;

        $document->chapters = [];
        foreach ($chapters as $chapter) {
            $html = '';
            $markdown = '';
            foreach ($chapter['parts'] as [$type, $content]) {
                if ($type === 'md') {
                    $markdown .= $content . "\n";
                    continue;
                }
                $html .= markdown_renderer::to_html($markdown) . $content;
                $markdown = '';
            }
            $html .= markdown_renderer::to_html($markdown);
            $html = accessibility_fixer::normalise_headings(trim($html));
            // An empty leading part (title only) is not worth a chapter.
            if ($html === '' && !$document->chapters && count($chapters) > 1) {
                continue;
            }
            // Book requires the first chapter to be a main chapter.
            $subchapter = $chapter['subchapter'] && $document->chapters;
            $document->chapters[] = ['title' => \core_text::substr($chapter['title'], 0, 255), 'subchapter' => $subchapter,
                'html' => $html];
        }
    }

    /**
     * Lists the ATX headings outside fenced code.
     *
     * @param string $markdown Markdown
     * @return array<int, array{level: int, text: string}>
     */
    public static function headings(string $markdown): array {
        $headings = [];
        $fence = null;
        foreach (preg_split('/(?:\r\n|\n|\r)/', $markdown) as $line) {
            if (preg_match('/^\s*(\x60\x60\x60|~~~)/', $line, $m)) {
                $fence = $fence === null ? $m[1] : ($fence === $m[1] ? null : $fence);
                continue;
            }
            if ($fence === null && preg_match(self::HEADING, $line, $m)) {
                $headings[] = ['level' => strlen($m[1]), 'text' => self::plain($m[2])];
            }
        }
        return $headings;
    }

    /**
     * Turns heading Markdown into plain text: no links, emphasis, HTML or anchors.
     *
     * @param string $text Heading text
     * @return string
     */
    public static function plain(string $text): string {
        $text = preg_replace('/\{#[^}]*\}\s*$/', '', $text);
        $text = preg_replace('/!?\[([^\]]*)\]\([^)]*\)/', '$1', $text);
        $text = markdown_renderer::strip_html($text);
        $text = preg_replace('/(\*\*|__|\*|_|\x60)(.+?)\1/', '$2', $text);
        // Titles are shown without formulas, so a plain one such as "$p$" loses its dollars.
        $text = preg_replace('/(?<![\\\\$\w])\$(?=\S)([^$\\\\]+)(?<=\S)\$(?![\w$])/', '$1', $text);
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        // Moodle cuts a name off at a "<" that has no space behind it.
        $text = preg_replace('/<(?=\S)/', '< ', $text);
        return trim(preg_replace('/\s+/', ' ', $text));
    }
}
