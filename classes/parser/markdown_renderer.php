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
 * Converts Markdown to HTML while keeping LaTeX intact for Moodle's MathJax filter.
 *
 * Markdown treats "_" and "*" inside formulas as emphasis, so formulas are swapped for tokens before conversion and
 * put back afterwards. Inline "$...$" becomes "\(...\)" because the MathJax filter does not use single dollars by
 * default; display math keeps "$$...$$".
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class markdown_renderer {
    /** @var string Token marker; letters only so Markdown leaves it alone. */
    private const TOKEN = 'OERCMATHTOKEN';

    /** @var string Start of a line in a quote. */
    private const QUOTE = '/^ {0,3}> ?/';

    /** @var int Quotes in quotes that are looked at. */
    private const MAX_QUOTES = 5;

    /**
     * Converts Markdown to HTML.
     *
     * @param string $markdown Markdown source
     * @return string HTML, not cleaned: use {@see to_safe_html()} or clean it before storing
     * @throws \RuntimeException When the library cannot convert the text
     */
    public static function to_html(string $markdown): string {
        if (trim($markdown) === '') {
            return '';
        }
        [$protected, $formulas] = self::protect_math(self::strip_roles($markdown));
        self::load_library();

        $html = self::convert(self::separate_lists($protected));

        return self::restore_math($html, $formulas);
    }

    /**
     * Runs the Markdown library.
     *
     * Its patterns can use up the small stack of PHP's pattern compiler (JIT), for example at a "<table" in the text whose
     * ">" comes much later or never. Such a text is converted a second time without the compiler, with limits for time and memory.
     *
     * @param string $markdown Markdown
     * @return string HTML
     * @throws \RuntimeException When the library cannot convert the text
     */
    private static function convert(string $markdown): string {
        try {
            // PHP warns before the library stops with a type error or loses the text, and both are handled here.
            return @self::parser(false)->transform($markdown);
        } catch (\RuntimeException | \TypeError $e) {
            $limits = ['pcre.jit' => '0', 'pcre.recursion_limit' => '500000', 'pcre.backtrack_limit' => '10000000'];
            foreach ($limits as $name => $value) {
                $limits[$name] = ini_set($name, $value);
            }
            try {
                return @self::parser(true)->transform($markdown);
            } catch (\TypeError $e) {
                throw new \RuntimeException('The Markdown library cannot convert the text: ' . $e->getMessage(), 0, $e);
            } finally {
                foreach (array_filter($limits, 'is_string') as $name => $value) {
                    ini_set($name, $value);
                }
            }
        }
    }

    /**
     * Creates the parser of the library.
     *
     * @param bool $careful Whether to work without the pattern compiler
     * @return \Michelf\MarkdownExtra
     */
    private static function parser(bool $careful): \Michelf\MarkdownExtra {
        $parser = new markdown_library($careful);
        // Same markup as core's markdown_to_html() in 5.x, which the code highlighter filter recognises.
        $parser->code_class_prefix = 'language-';
        $parser->code_attr_on_pre = true;
        $parser->hashtag_protection = true;
        return $parser;
    }

    /**
     * Converts Markdown to HTML that is safe to store where Moodle shows it without cleaning.
     *
     * @param string $markdown Markdown
     * @return string Cleaned HTML
     */
    public static function to_safe_html(string $markdown): string {
        return clean_text(self::to_html($markdown), FORMAT_HTML);
    }

    /**
     * Turns Sphinx and MyST roles used by book projects into plain text.
     *
     * ":label:`x`" and ":eqlabel:`x`" lines are dropped, ":cite:`a,b`" becomes "[a, b]" and other roles keep their text.
     *
     * @param string $markdown Markdown
     * @return string
     */
    public static function strip_roles(string $markdown): string {
        $labels = '/^[ \t]*:(label|eqlabel|width|begin_tab|end_tab)(:(?:\x60[^\x60]*\x60)?)?[ \t]*(?:\r\n|\n|\r)?/m';
        $markdown = preg_replace($labels, '', $markdown);
        $markdown = preg_replace_callback('/:(cite|citet|citep):\x60([^\x60]+)\x60/', fn(array $m): string =>
            '[' . str_replace(',', ', ', $m[2]) . ']', $markdown);
        return preg_replace('/:(numref|eqref|ref|doc|term|math):\x60([^\x60]+)\x60/', '$2', $markdown);
    }

    /**
     * Loads the Markdown library: autoloaded from Moodle 5.1, plain files in 4.5 and 5.0.
     */
    private static function load_library(): void {
        global $CFG;
        if (class_exists(\Michelf\MarkdownExtra::class)) {
            return;
        }
        require_once($CFG->libdir . '/markdown/MarkdownInterface.php');
        require_once($CFG->libdir . '/markdown/Markdown.php');
        require_once($CFG->libdir . '/markdown/MarkdownExtra.php');
    }

    /**
     * Replaces formulas outside code with tokens.
     *
     * @param string $markdown Markdown source
     * @return array{0: string, 1: string[]} Text with tokens and the formulas in display form
     */
    public static function protect_math(string $markdown): array {
        $formulas = [];
        // Code spans and fenced blocks are kept as they are: a "$" there is code, not maths.
        $code = '/(\x60\x60\x60.*?\x60\x60\x60|~~~.*?~~~|\x60[^\x60\n]+\x60)/s';
        $parts = preg_split($code, $markdown, -1, PREG_SPLIT_DELIM_CAPTURE);
        $out = '';
        foreach ($parts as $i => $part) {
            if ($i % 2 === 1) {
                $out .= $part;
                continue;
            }
            $part = preg_replace_callback(
                '/\$\$(.+?)\$\$|\\\\{1,2}\[(.+?)\\\\{1,2}\]|' .
                    '\\\\begin\{(equation|align|gather|multline)(\*?)\}(.+?)\\\\end\{\3\4\}/s',
                static function (array $m) use (&$formulas): string {
                    $formulas[] = isset($m[5]) && $m[5] !== ''
                        ? '$$\begin{' . $m[3] . $m[4] . '}' . $m[5] . '\end{' . $m[3] . $m[4] . '}$$'
                        : '$$' . ($m[1] !== '' ? $m[1] : $m[2]) . '$$';
                    // Blank lines around display maths keep it out of the surrounding paragraph.
                    return "\n\n" . self::TOKEN . (count($formulas) - 1) . "X\n\n";
                },
                $part
            );
            // A line break in a formula: the next line is not empty and starts no other block.
            $break = '\n(?![ \t]*(?:\n|[-*+][ \t]|\d+\.[ \t]|[#>|]))';
            // Prices such as "$5 and $10" do not match: a formula has no space before its second dollar and no digit after it.
            $part = preg_replace_callback(
                '/\\\\{1,2}\((.+?)\\\\{1,2}\)|(?<![\\\\$\w])\$(?=\S)((?:[^$\n]++|' . $break . ')++)(?<=\S)\$(?![\w$])/',
                static function (array $m) use (&$formulas): string {
                    $tex = trim(($m[1] ?? '') !== '' ? $m[1] : $m[2]);
                    $formulas[] = '\(' . $tex . '\)';
                    return self::TOKEN . (count($formulas) - 1) . 'X';
                },
                $part
            );
            if ($part === null) {
                throw new \RuntimeException('Formulas could not be read: ' . preg_last_error_msg());
            }
            $out .= $part;
        }
        return [$out, $formulas];
    }

    /**
     * Puts an empty line between a paragraph and the list directly after it.
     *
     * The Markdown library needs that line, GitHub does not. As in CommonMark, a bullet or the number 1 starts a list
     * there and any other number is text. The same is done in a quote, after it, and after indented code. Fenced code,
     * HTML blocks, tables and the contents of lists stay as they are.
     *
     * @param string $markdown Markdown, without the formulas that protect_math() takes out
     * @return string
     */
    public static function separate_lists(string $markdown): string {
        $lines = preg_split('/\r\n|\n|\r/', $markdown);
        $new = self::list_starts($lines);
        $out = [];
        foreach ($lines as $i => $line) {
            if (isset($new[$i])) {
                $out[] = $new[$i];
            }
            $out[] = $line;
        }
        return implode("\n", $out);
    }

    /**
     * Finds the lists that need an empty line before them.
     *
     * @param string[] $lines Lines
     * @param int $level Number of quotes around the lines
     * @return string[] Number of the first line of the list => the line to put before it, empty but for the marks of quotes
     */
    private static function list_starts(array $lines, int $level = 0): array {
        $new = [];
        // The lines of the current paragraph, or null inside of any other block.
        $paragraph = [];
        // Pattern of the line that ends a code block or a comment, and the open HTML element.
        $end = null;
        $tag = null;
        $depth = 0;
        // Whether the last block was a list, to which indented lines belong, and whether it was indented code.
        $list = false;
        $code = false;
        // Line of the last end tag for each element.
        $closed = [];
        foreach ($lines as $i => $line) {
            if (str_contains($line, '</') && preg_match_all('~</([a-z][\w-]*)~i', $line, $m)) {
                $closed = array_fill_keys(array_map('strtolower', $m[1]), $i) + $closed;
            }
        }
        for ($i = 0; $i < count($lines); $i++) {
            $line = $lines[$i];
            if ($code && preg_match('/^ {0,3}\S/', $line)) {
                if (preg_match('/^ {0,3}(?:[*+-]|\d+\.)[ \t]+\S/', $line)) {
                    $new[$i] = '';
                }
                $code = false;
                $paragraph = [];
            }
            if ($paragraph === [] && preg_match('/^(?![*+-]\s|\d+[.)]\s)\S/', $line)) {
                $list = false;
            }
            if ($end !== null) {
                $end = preg_match($end, $line) ? null : $end;
                $paragraph = $end === null ? [] : null;
            } else if ($tag === null && preg_match('/^\s*(\x60{3,}|~{3,})[^\x60]*$/', $line, $m)) {
                $end = '/^\s*' . $m[1] . $m[1][0] . '*\s*$/';
                $paragraph = null;
            } else if ($tag === null && preg_match('/^\s*<!--(?!.*-->)/', $line)) {
                $end = '/-->/';
                $paragraph = null;
            } else if ($tag !== null || preg_match('~^\s*</?[a-z]~i', $line)) {
                if ($tag === null && preg_match('~^\s*<([a-z][\w-]*)~i', $line, $m)) {
                    // An element that is never closed ends with the next empty line.
                    $tag = ($closed[strtolower($m[1])] ?? -1) >= $i ? $m[1] : null;
                }
                if ($tag !== null) {
                    $depth += preg_match_all("~<$tag\\b~i", $line) - preg_match_all("~</$tag\\b~i", $line);
                    [$tag, $depth] = $depth > 0 ? [$tag, $depth] : [null, 0];
                }
                $paragraph = null;
            } else if (trim($line) === '' || preg_match('/^#{1,6}\s/', $line)) {
                $paragraph = [];
            } else if ($paragraph === [] && !$list && $level < self::MAX_QUOTES && preg_match(self::QUOTE, $line)) {
                $quote = [];
                for ($next = $i; $next < count($lines) && preg_match(self::QUOTE, $lines[$next]); $next++) {
                    $quote[] = preg_replace(self::QUOTE, '', $lines[$next]);
                }
                foreach (self::list_starts($quote, $level + 1) as $start => $line) {
                    $new[$i + $start] = '>' . $line;
                }
                if (preg_match('/^ {0,3}(?:[*+-]|1\.)[ \t]+\S/', $lines[$next] ?? '')) {
                    $new[$next] = '';
                }
                $i = $next - 1;
            } else if ($paragraph === []) {
                // The first line shows what the block is. Indented lines after a list are a part of it.
                $first = $list ? $line : preg_replace('/^ {1,3}(?=\S)/', '', $line);
                if (preg_match('/^(?:[*+-]|\d+[.)])\s/', $first)) {
                    $list = true;
                    $paragraph = null;
                } else {
                    $code = !$list && ctype_space($first[0]);
                    $paragraph = preg_match('/^(?:[\s>|:]|\*?\[[^\]]+\]:)/', $first) ? null : [$first];
                }
            } else if ($paragraph !== null) {
                if (preg_match('/^ {0,3}(?:=+|-+|([*_-])(?:[ \t]*\1){2,})[ \t]*$/', $line)) {
                    // A rule, or the line under a heading.
                    $paragraph = [];
                } else if (preg_match('/^:\s|^(?=.*\|)(?=.*-)[\s|:-]+$/', $line)) {
                    // A definition, or the second line of a table.
                    $paragraph = null;
                } else if (preg_match('/^ {0,3}(?:[*+-]|1\.)[ \t]+\S/', $line)) {
                    if (!self::formula_open(implode("\n", $paragraph), $lines, $i)) {
                        $new[$i] = '';
                        $list = true;
                    }
                    $paragraph = null;
                } else {
                    $paragraph[] = $line;
                }
            }
        }
        return $new;
    }

    /**
     * Whether a paragraph stops in the middle of a formula, so that the "-" of the next line can be a minus.
     *
     * @param string $before Paragraph so far
     * @param string[] $lines All lines
     * @param int $next Number of the line after the paragraph so far
     * @return bool
     */
    private static function formula_open(string $before, array $lines, int $next): bool {
        foreach (['\\(' => '\\)', '\\[' => '\\]', '\\begin{' => '\\end{'] as $open => $close) {
            if (substr_count($before, $open) > substr_count($before, $close)) {
                return true;
            }
        }
        $before = preg_replace('/\x60[^\x60]*\x60|\\\\\$/', '', $before);
        if (substr_count($before, '$') % 2 === 0) {
            return false;
        }
        // A single dollar can be a price. It opens a formula only if the same paragraph closes it.
        for ($i = $next; $i < count($lines) && trim($lines[$i]) !== ''; $i++) {
            if (preg_match('/(?<=[^\s\\\\])\$(?![\w$])/', $lines[$i])) {
                return true;
            }
        }
        return false;
    }

    /**
     * Removes HTML tags from a text, but keeps comparisons such as "p<0.05", at which strip_tags() cuts the text off.
     *
     * @param string $text Text
     * @return string Text without tags, not escaped
     */
    public static function strip_html(string $text): string {
        return preg_replace('~<!--.*?-->|</?[a-z][^<>]*>~is', '', $text);
    }

    /**
     * Leaves the plain formula in text alternatives and titles.
     *
     * The MathJax filter puts tags around every marked formula, also inside of an attribute, which breaks the image off
     * and shows the rest of its description as text.
     *
     * @param string $html HTML
     * @return string
     */
    public static function plain_attributes(string $html): string {
        return preg_replace_callback('/<[a-z][^<>]*>/i', static function (array $tag): string {
            return preg_replace_callback(
                '/(\s(?:alt|title)=)("[^"]*"|\'[^\']*\')/i',
                static fn(array $m): string => $m[1] . preg_replace('/\\\\\((.*?)\\\\\)/s', '$1', $m[2]),
                $tag[0]
            );
        }, $html);
    }

    /**
     * Repairs a chapter stored by a version before 0.4.6: labels of formulas and formulas in descriptions of images.
     *
     * @param string $html Stored HTML
     * @return string
     */
    public static function repair_stored(string $html): string {
        $html = preg_replace('~<p>\s*:eqlabel:<code>[^<]*</code>\s*</p>\s*|:eqlabel:<code>[^<]*</code>\s?~', '', $html);
        return self::plain_attributes($html);
    }

    /**
     * Puts the formulas back, HTML-escaped.
     *
     * @param string $html Converted HTML with tokens
     * @param string[] $formulas Formulas
     * @return string
     */
    public static function restore_math(string $html, array $formulas): string {
        $html = preg_replace_callback('/<p>' . self::TOKEN . '(\d+)X<\/p>/', static function (array $m) use ($formulas): string {
            return '<div class="local-oercourses-math">' . htmlspecialchars($formulas[(int)$m[1]] ?? '', ENT_NOQUOTES) . '</div>';
        }, $html);
        return preg_replace_callback('/' . self::TOKEN . '(\d+)X/', static function (array $m) use ($formulas): string {
            return htmlspecialchars($formulas[(int)$m[1]] ?? '', ENT_NOQUOTES);
        }, $html);
    }
}
