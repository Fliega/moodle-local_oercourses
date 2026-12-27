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
 * The Markdown library, with an exception where it would lose text.
 *
 * When a pattern of the library fails, PHP returns null or false and the library goes on with an empty text.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class markdown_library extends \Michelf\MarkdownExtra {
    /** @var int Tags times length of a text, up to which it is converted without the pattern compiler; a few seconds. */
    private const MAX_WORK = 50000000;

    /** @var int Comments without an end times the length after them, up to which a text is converted; a few seconds. */
    private const MAX_OPEN = 500000000;

    /**
     * Constructor.
     *
     * @param bool $careful Whether to work without the pattern compiler
     */
    public function __construct(
        /** @var bool Whether to work without the pattern compiler. */
        private readonly bool $careful = false
    ) {
        if ($careful) {
            // PHP keeps compiled patterns. An alternative that never matches makes these ones new, so that they are not compiled.
            $this->block_tags_re .= '|(?!)';
        }
        parent::__construct();
    }

    /**
     * Finds the HTML blocks of a text.
     *
     * @param string $text Text
     * @return string
     */
    #[\Override]
    protected function hashHTMLBlocks($text) {
        $this->limit_work((string)$text);
        return $this->check($text, parent::hashHTMLBlocks($text));
    }

    /**
     * Converts blocks.
     *
     * @param string $text Text
     * @return string
     */
    #[\Override]
    protected function runBasicBlockGamut($text) {
        return $this->check($text, parent::runBasicBlockGamut($text));
    }

    /**
     * Converts the contents of a block.
     *
     * @param string $text Text
     * @return string
     */
    #[\Override]
    protected function runSpanGamut($text) {
        return $this->check($text, parent::runSpanGamut($text));
    }

    /**
     * Refuses a text that would keep the library busy for minutes.
     *
     * From every tag or comment that is not closed, the search goes through the whole rest of the text.
     *
     * @param string $text Text
     * @throws \RuntimeException
     */
    private function limit_work(string $text): void {
        $open = 0;
        foreach (['<!--' => '-->', '<?' => '?>', '<%' => '%>', '<![CDATA[' => ']]>'] as $start => $end) {
            $rest = substr($text, (int)strrpos($text, $end));
            $open += substr_count($rest, $start) * strlen($rest);
        }
        if (
            $open > self::MAX_OPEN
                || ($this->careful && preg_match_all('~<[/a-z!?%]~i', $text) * strlen($text) > self::MAX_WORK)
        ) {
            throw new \RuntimeException('The text has too many tags or comments that are not closed.');
        }
    }

    /**
     * Stops when a step lost its text.
     *
     * @param string|null $before Text before the step
     * @param string|null $after Text after the step
     * @return string
     * @throws \RuntimeException
     */
    private function check(?string $before, ?string $after): string {
        if ($before === null || $after === null || (trim($after) === '' && trim($before) !== '')) {
            throw new \RuntimeException('The Markdown library lost a text of ' . strlen((string)$before) . ' bytes.');
        }
        return $after;
    }
}
