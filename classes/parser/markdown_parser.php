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
 * Parses Markdown files into Book chapters.
 *
 * Fenced code blocks in the language of the course are rendered like notebook code cells so they can be run in the
 * browser; other fenced blocks stay plain code.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class markdown_parser {
    /** @var string[] Fence languages treated as runnable Python. */
    private const PYTHON = ['python', 'py', 'python3', 'ipython', 'ipython3'];

    /**
     * Parses a Markdown file.
     *
     * @param string $markdown File content
     * @param string $filename File name, used as title when there is no heading
     * @param string $framework Preferred framework for books with one tab per framework
     * @return document
     */
    public static function parse(string $markdown, string $filename, string $framework = 'pytorch'): document {
        $document = new document('md', notebook_parser::title_from_filename($filename));
        $markdown = self::strip_front_matter(self::strip_cell_settings(str_replace("\r\n", "\n", $markdown)));
        $document->markdown = $markdown;

        // Cut runnable Python fences out as HTML segments, so they look and behave like notebook cells.
        // Multi-framework books mark code with "#@tab <framework>" or "%%tab <framework>". Untagged code in such books
        // belongs to their first framework (MXNet in Dive into Deep Learning).
        $tabbed = (bool)preg_match('/^(#@tab|%%tab)\s/m', $markdown);
        $keep = function (string &$code) use ($framework, $tabbed): bool {
            if (preg_match('/\A(?:#@tab|%%tab)\s+([\w, ]+)(?:\r\n|\n|\r)/', $code, $tab)) {
                $tabs = array_map('trim', explode(',', strtolower($tab[1])));
                $code = substr($code, strlen($tab[0]));
                return in_array('all', $tabs, true) || in_array($framework, $tabs, true);
            }
            return !$tabbed || $framework === 'mxnet';
        };

        // Cut runnable Python fences out as HTML segments, so they look and behave like notebook cells.
        $segments = [];
        // Fence info can be "python" or "{.python .input}" (Sphinx and d2l style).
        $parts = preg_split(
            '/^(\x60\x60\x60|~~~)[ \t]*\{?\.?([\w+#-]*)[^\n]*\n(.*?)^\1[ \t]*$/ms',
            $markdown,
            -1,
            PREG_SPLIT_DELIM_CAPTURE
        );
        for ($i = 0; $i < count($parts); $i += 4) {
            $segments[] = ['type' => 'md', 'text' => $parts[$i]];
            if (!isset($parts[$i + 1])) {
                break;
            }
            [$fence, $lang, $code] = [$parts[$i + 1], strtolower($parts[$i + 2]), $parts[$i + 3]];
            if (in_array($lang, self::PYTHON, true)) {
                if (!$keep($code)) {
                    continue;
                }
                $document->code[] = $code;
                $segments[] = ['type' => 'html', 'html' => notebook_parser::render_code($code, [], 'python')];
            } else {
                $segments[] = ['type' => 'md', 'text' => $fence . $lang . "\n" . $code . $fence . "\n"];
            }
        }
        splitter::split($document, $segments);
        return $document;
    }

    /**
     * Turns the cells of a notebook saved as MyST Markdown into plain code blocks, without the settings of the cells.
     *
     * @param string $markdown Markdown
     * @return string
     */
    private static function strip_cell_settings(string $markdown): string {
        if (!preg_match('/^(?:\x60{3}|~~~)[ \t]*\{code-cell\}/m', $markdown)) {
            return $markdown;
        }
        $default = preg_match('/^\s*name: python/m', $markdown) ? 'python' : '';
        $markdown = preg_replace_callback(
            '/^(\x60{3}|~~~)[ \t]*\{code-cell\}[ \t]*([\w+#-]*)[^\n]*\n' .
                '(?:---\n(?:(?!---\n)[^\n]*\n)*+---\n|(?::[\w-]+:[^\n]*\n)*)/m',
            static fn(array $m): string => $m[1] . ($m[2] ?: $default) . "\n",
            $markdown
        );
        // Marks between two cells of text.
        return preg_replace('/^\+\+\+(?:[ \t]*\{[^\n]*\})?[ \t]*$/m', '', $markdown);
    }

    /**
     * Removes YAML front matter used by static site generators.
     *
     * @param string $markdown Markdown
     * @return string
     */
    private static function strip_front_matter(string $markdown): string {
        return preg_replace('/\A---\n.*?\n---\n/s', '', $markdown);
    }
}
