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

namespace local_oercourses\builder;

use local_oercourses\source\license_gatekeeper;

/**
 * Builds the attribution notes added to generated content: source, file, commit and licence.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class attribution {
    /**
     * Link to the file on GitHub at the pinned commit.
     *
     * @param \stdClass $source Source record
     * @param string $sha Commit
     * @param string $path File path
     * @return string URL
     */
    public static function blob_url(\stdClass $source, string $sha, string $path): string {
        return 'https://github.com/' . rawurlencode($source->repoowner) . '/' . rawurlencode($source->reponame) . '/blob/' .
            $sha . '/' . implode('/', array_map('rawurlencode', explode('/', $path)));
    }

    /**
     * Link to open a notebook in Google Colab at the pinned commit.
     *
     * @param \stdClass $source Source record
     * @param string $sha Commit
     * @param string $path Notebook path
     * @return string URL
     */
    public static function colab_url(\stdClass $source, string $sha, string $path): string {
        return 'https://colab.research.google.com/github/' . rawurlencode($source->repoowner) . '/' .
            rawurlencode($source->reponame) . '/blob/' . $sha . '/' . implode('/', array_map('rawurlencode', explode('/', $path)));
    }

    /**
     * Link to download the raw file at the pinned commit.
     *
     * @param \stdClass $source Source record
     * @param string $sha Commit
     * @param string $path File path
     * @return string URL
     */
    public static function raw_url(\stdClass $source, string $sha, string $path): string {
        return \local_oercourses\source\github_client::RAW . '/' . rawurlencode($source->repoowner) . '/' .
            rawurlencode($source->reponame) . '/' . $sha . '/' . implode('/', array_map('rawurlencode', explode('/', $path)));
    }

    /**
     * Link to the licence text.
     *
     * @param string|null $spdx SPDX id
     * @return string|null URL
     */
    public static function license_url(?string $spdx): ?string {
        $id = license_gatekeeper::normalise($spdx);
        if ($id === '') {
            return null;
        }
        if (preg_match('/^CC-(BY(?:-NC)?(?:-SA|-ND)?)-(\d\.\d)$/', $id, $m)) {
            return 'https://creativecommons.org/licenses/' . strtolower($m[1]) . '/' . $m[2] . '/';
        }
        if ($id === 'CC0-1.0') {
            return 'https://creativecommons.org/publicdomain/zero/1.0/';
        }
        // SPDX pages are case sensitive: keep the identifier as GitHub reported it.
        return 'https://spdx.org/licenses/' . rawurlencode(trim((string)$spdx)) . '.html';
    }

    /**
     * The note added at the end of each generated chapter or page.
     *
     * @param \stdClass $source Source record
     * @param string $sha Commit
     * @param string $path File path
     * @param bool $linkfile Whether the file name is a link. Not for assignments: the upstream file holds the solutions.
     * @return string HTML
     */
    public static function footer(\stdClass $source, string $sha, string $path, bool $linkfile = true): string {
        $spdx = $source->licensespdx ?: get_string('licensenone', 'local_oercourses');
        $licenseurl = self::license_url($source->licensespdx);
        $a = (object)[
            'repository' => \html_writer::link($source->repourl, s($source->repoowner . '/' . $source->reponame)),
            'file' => $linkfile ? \html_writer::link(self::blob_url($source, $sha, $path), s($path)) : s($path),
            'commit' => \html_writer::tag('code', substr($sha, 0, 7)),
            'license' => $licenseurl ? \html_writer::link($licenseurl, s($spdx)) : s($spdx),
        ];
        return \html_writer::div(
            \html_writer::tag('p', get_string('attributionfooter', 'local_oercourses', $a), ['class' => 'small mb-0']),
            'local-oercourses-attribution border-top mt-4 pt-2'
        );
    }

    /**
     * Turns links to one file into plain text and removes its notebook buttons, at any commit.
     *
     * @param string $html HTML with attribution
     * @param \stdClass $source Source record
     * @param string $path File path
     * @return string HTML
     */
    public static function unlink_file(string $html, \stdClass $source, string $path): string {
        $commit = '[0-9a-f]{7,40}';
        $pattern = fn(string $url): string => str_replace('COMMIT', $commit, preg_quote($url, '~'));
        $anchor = fn(string $url): string =>
            '~<a\b[^>]*\bhref\s*=\s*(["\'])' . $pattern($url) . '(?:[?#][^"\']*)?\1[^>]*>(.*?)</a>~is';
        $html = preg_replace($anchor(self::blob_url($source, 'COMMIT', $path)), '$2', $html) ?? $html;
        foreach ([self::colab_url($source, 'COMMIT', $path), self::raw_url($source, 'COMMIT', $path)] as $url) {
            $html = preg_replace($anchor($url), '', $html) ?? $html;
        }
        return preg_replace('~<div class="local-oercourses-notebooklinks[^"]*">\s*</div>~', '', $html) ?? $html;
    }

    /**
     * Links shown above a notebook: open in Colab and download the notebook.
     *
     * @param \stdClass $source Source record
     * @param string $sha Commit
     * @param string $path Notebook path
     * @return string HTML
     */
    public static function notebook_links(\stdClass $source, string $sha, string $path): string {
        $links = \html_writer::link(
            self::colab_url($source, $sha, $path),
            get_string('openincolab', 'local_oercourses'),
            ['class' => 'btn btn-sm btn-outline-secondary me-2']
        );
        $links .= \html_writer::link(
            self::raw_url($source, $sha, $path),
            get_string('downloadnotebook', 'local_oercourses'),
            ['class' => 'btn btn-sm btn-outline-secondary', 'download' => basename($path)]
        );
        return \html_writer::div($links, 'local-oercourses-notebooklinks mb-3');
    }
}
