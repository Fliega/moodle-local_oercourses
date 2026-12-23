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
 * A parsed notebook or Markdown file, split into Book chapters.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class document {
    /** @var string Document title, from the first heading or the file name. */
    public string $title;

    /** @var array<int, array{title: string, subchapter: bool, html: string}> Chapters in order. */
    public array $chapters = [];

    /** @var string[] Source of every code cell or fenced code block, in order. */
    public array $code = [];

    /** @var string Markdown text of the whole document, used by the question and glossary extractors. */
    public string $markdown = '';

    /** @var string "ipynb" or "md". */
    public string $kind;

    /** @var string Programming language of the code cells. */
    public string $language = 'python';

    /** @var bool Whether the file is an assignment whose upstream version holds the solutions. */
    public bool $assignment = false;

    /**
     * Constructor.
     *
     * @param string $kind "ipynb" or "md"
     * @param string $title Title
     */
    public function __construct(string $kind, string $title) {
        $this->kind = $kind;
        $this->title = $title;
    }
}
