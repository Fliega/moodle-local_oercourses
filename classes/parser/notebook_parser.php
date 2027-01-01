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
 * Parses Jupyter notebooks (nbformat 4) into Book chapters.
 *
 * Markdown cells are converted with their LaTeX kept, code cells become runnable blocks with their saved outputs,
 * and images in outputs or cell attachments become data URIs that the asset localiser stores as files.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class notebook_parser {
    /** @var int Most bytes of images put into the text of one notebook in place of their names. */
    public const MAX_INLINED = 32 * 1024 * 1024;

    /** @var int Bytes put into the text of the current notebook so far. */
    private static int $inlined = 0;

    /** @var int Longest text output kept per cell, in characters. */
    public const MAX_OUTPUT = 20000;

    /** @var string[] Image types kept from outputs, best first. */
    private const IMAGE_TYPES = ['image/png', 'image/jpeg', 'image/gif', 'image/svg+xml'];

    /**
     * Parses a notebook.
     *
     * @param string $json Notebook file content
     * @param string $filename File name, used as title when the notebook has no heading
     * @return document
     * @throws \moodle_exception When the file is not a notebook
     */
    public static function parse(string $json, string $filename): document {
        $notebook = json_decode($json, true);
        if (!is_array($notebook) || !isset($notebook['cells']) || !is_array($notebook['cells'])) {
            throw new \moodle_exception('errornotebook', 'local_oercourses', '', s($filename));
        }
        self::$inlined = 0;
        $document = new document('ipynb', self::title_from_filename($filename));
        $language = $notebook['metadata']['language_info']['name'] ?? $notebook['metadata']['kernelspec']['language'] ?? 'python';
        $document->language = preg_replace('/[^a-z0-9+#-]/', '', strtolower(self::text($language))) ?: 'python';

        $segments = [];
        $markdown = [];
        foreach ($notebook['cells'] as $cell) {
            $type = $cell['cell_type'] ?? '';
            $source = self::text($cell['source'] ?? '');
            if ($type === 'markdown') {
                $source = self::inline_attachments($source, self::entries($cell['attachments'] ?? []));
                $segments[] = ['type' => 'md', 'text' => $source];
                $markdown[] = $source;
            } else if ($type === 'code' && trim($source) !== '') {
                $document->code[] = $source;
                $outputs = self::entries($cell['outputs'] ?? []);
                $segments[] = ['type' => 'html', 'html' => self::render_code($source, $outputs, $document->language)];
                $markdown[] = "```{$document->language}\n{$source}\n```";
            }
        }
        $document->markdown = implode("\n\n", $markdown);
        splitter::split($document, $segments);
        return $document;
    }

    /**
     * Renders a code cell with its outputs.
     *
     * @param string $source Code
     * @param array $outputs Saved outputs
     * @param string $language Language
     * @return string HTML
     */
    public static function render_code(string $source, array $outputs, string $language): string {
        $html = '<div class="local-oercourses-cell local-oercourses-lang-' . s($language) . '">';
        $html .= '<pre class="local-oercourses-code language-' . s($language) . '"><code>' . s(rtrim($source)) . '</code></pre>';
        $rendered = '';
        foreach ($outputs as $output) {
            $rendered .= self::render_output(self::entries($output));
        }
        if ($rendered !== '') {
            $html .= '<div class="local-oercourses-output">' . $rendered . '</div>';
        }
        return $html . '</div>';
    }

    /**
     * Renders one saved output.
     *
     * @param array $output Output entry
     * @return string HTML
     */
    private static function render_output(array $output): string {
        $type = $output['output_type'] ?? '';
        if ($type === 'stream') {
            $class = ($output['name'] ?? '') === 'stderr' ? 'local-oercourses-stderr' : 'local-oercourses-stdout';
            return '<pre class="' . $class . '">' . s(self::limit(self::text($output['text'] ?? ''))) . '</pre>';
        }
        if ($type === 'error') {
            $trace = implode("\n", array_map([self::class, 'strip_ansi'], (array)($output['traceback'] ?? [])));
            return '<pre class="local-oercourses-stderr">' . s(self::limit($trace)) . '</pre>';
        }
        if ($type !== 'execute_result' && $type !== 'display_data') {
            return '';
        }
        $data = $output['data'] ?? [];
        foreach (self::IMAGE_TYPES as $mime) {
            if (isset($data[$mime])) {
                $content = self::text($data[$mime]);
                $base64 = $mime === 'image/svg+xml' ? base64_encode($content) : preg_replace('/\s+/', '', $content);
                return '<p><img src="data:' . $mime . ';base64,' . $base64 . '" alt="' .
                    s(get_string('imageoutput', 'local_oercourses')) . '"></p>';
            }
        }
        if (isset($data['text/html'])) {
            // Tables from pandas and similar; the Book builder cleans the chapter before it is stored.
            return '<div class="local-oercourses-htmloutput">' . self::limit(self::text($data['text/html'])) . '</div>';
        }
        if (isset($data['text/latex'])) {
            return '<div class="local-oercourses-math">' . s(self::text($data['text/latex'])) . '</div>';
        }
        if (isset($data['text/plain'])) {
            return '<pre class="local-oercourses-stdout">' . s(self::limit(self::text($data['text/plain']))) . '</pre>';
        }
        return '';
    }

    /**
     * Replaces "attachment:name" references with data URIs.
     *
     * @param string $markdown Markdown cell source
     * @param array $attachments Cell attachments
     * @return string
     */
    private static function inline_attachments(string $markdown, array $attachments): string {
        foreach ($attachments as $name => $bundle) {
            foreach (self::IMAGE_TYPES as $mime) {
                if (isset($bundle[$mime]) && is_string($bundle[$mime])) {
                    $uri = 'data:' . $mime . ';base64,' . preg_replace('/\s+/', '', $bundle[$mime]);
                    // One large image named thousands of times would use up the memory of the server.
                    self::$inlined += substr_count($markdown, 'attachment:' . $name) * strlen($uri);
                    if (self::$inlined > self::MAX_INLINED) {
                        throw new \moodle_exception('errorunreadable', 'local_oercourses', '', s((string)$name));
                    }
                    $markdown = str_replace('attachment:' . $name, $uri, $markdown);
                    break;
                }
            }
        }
        return $markdown;
    }

    /**
     * A list or object of a notebook. Files that other programs wrote can have a text or a number in its place.
     *
     * @param mixed $value Value
     * @return array Empty when it is something else
     */
    public static function entries($value): array {
        return is_array($value) ? $value : [];
    }

    /**
     * Joins notebook multi-line text, which is stored as a string or a list of lines.
     *
     * @param mixed $value Value
     * @return string
     */
    public static function text($value): string {
        if (is_array($value)) {
            return implode('', array_filter($value, 'is_scalar'));
        }
        return is_string($value) ? $value : '';
    }

    /**
     * Removes terminal colour codes from tracebacks.
     *
     * @param mixed $line Line
     * @return string
     */
    private static function strip_ansi($line): string {
        return preg_replace('/\x1b\[[0-9;]*[A-Za-z]/', '', self::text($line));
    }

    /**
     * Shortens long outputs.
     *
     * @param string $text Text
     * @return string
     */
    private static function limit(string $text): string {
        return \core_text::strlen($text) > self::MAX_OUTPUT ? \core_text::substr($text, 0, self::MAX_OUTPUT) . "\n…" : $text;
    }

    /**
     * Builds a readable title from a file name: "03_linear-regression.ipynb" gives "Linear regression".
     *
     * @param string $filename File name or path
     * @return string
     */
    public static function title_from_filename(string $filename): string {
        $name = pathinfo($filename, PATHINFO_FILENAME);
        $name = preg_replace('/^[\d\s._-]+/', '', $name);
        $name = trim(preg_replace('/[\s_-]+/', ' ', $name));
        if ($name === '' || strcasecmp($name, 'readme') === 0 || strcasecmp($name, 'index') === 0) {
            $dir = basename(dirname($filename));
            $name = $dir !== '.' && $dir !== '' ? trim(preg_replace('/^[\d\s._-]+|[\s_-]+/', ' ', $dir)) : $name;
        }
        return $name === '' ? $filename : \core_text::strtoupper(\core_text::substr($name, 0, 1)) . \core_text::substr($name, 1);
    }
}
