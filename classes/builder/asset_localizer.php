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

use local_oercourses\source\github_client;

/**
 * Copies the images of generated content into Moodle's file storage and rewrites links between files.
 *
 * Images of the repository, named by a relative or a full address, are downloaded at the pinned commit and stored
 * with the source's licence and author; images saved inside notebooks (data URIs) are stored as files too. Links to
 * other files of the repository point to the generated module when that file is part of the course, otherwise to the
 * file on GitHub at the same commit.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class asset_localizer {
    /** @var array<string, string> Image MIME type => extension. */
    private const TYPES = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/gif' => 'gif', 'image/svg+xml' => 'svg',
        'image/webp' => 'webp'];

    /** @var int Most images stored per module. */
    public const MAX_ASSETS = 200;

    /** @var int Most bytes of images copied for one course request; further images are linked. */
    public const MAX_TOTAL_BYTES = 500 * 1024 * 1024;

    /** @var github_client Client. */
    private github_client $client;

    /** @var \stdClass Source record. */
    private \stdClass $source;

    /** @var string Commit. */
    private string $sha;

    /** @var string Path of the file being converted. */
    private string $path;

    /** @var array<string, string> Repository path => URL of the module generated from it. */
    private array $modules;

    /** @var array<string, string> Cache of repository path => stored file name, per module. */
    private array $stored = [];

    /** @var int Images stored so far. */
    private int $count = 0;

    /** @var int Bytes this localiser may store. */
    private int $budget;

    /** @var int Bytes stored so far, read by the Book builder. */
    public int $bytes = 0;

    /** @var string[] Problems found, for the job report. */
    public array $warnings = [];

    /**
     * Constructor.
     *
     * @param github_client $client Client
     * @param \stdClass $source Source record
     * @param string $sha Commit
     * @param string $path File path in the repository
     * @param array $modules Repository path => module URL, for files that are part of the course
     * @param int $budget Bytes this localiser may store
     */
    public function __construct(
        github_client $client,
        \stdClass $source,
        string $sha,
        string $path,
        array $modules = [],
        int $budget = self::MAX_TOTAL_BYTES
    ) {
        $this->client = $client;
        $this->source = $source;
        $this->sha = $sha;
        $this->path = $path;
        $this->modules = $modules;
        $this->budget = $budget;
    }

    /**
     * Stores the images of an HTML fragment in a file area and rewrites their sources to @@PLUGINFILE@@.
     *
     * @param string $html HTML
     * @param \context $context Context of the file area
     * @param string $component Component
     * @param string $filearea File area
     * @param int $itemid Item id
     * @return string HTML with rewritten sources
     */
    public function localise(string $html, \context $context, string $component, string $filearea, int $itemid): string {
        $this->stored = [];
        $html = preg_replace_callback(
            '/(<img\b[^>]*?\bsrc\s*=\s*)(["\'])(.*?)\2/is',
            function (array $m) use ($context, $component, $filearea, $itemid): string {
                $url = $this->store(html_entity_decode($m[3], ENT_QUOTES | ENT_HTML5), $context, $component, $filearea, $itemid);
                return $m[1] . $m[2] . s($url) . $m[2];
            },
            $html
        );
        return $this->rewrite_links(self::fit_images($html));
    }

    /**
     * Lets images shrink to the width of the page: a book cuts off what is wider.
     *
     * @param string $html HTML
     * @return string
     */
    private static function fit_images(string $html): string {
        return preg_replace_callback('/<img\b(?:[^>"\']|"[^"]*"|\'[^\']*\')*>/i', function (array $m): string {
            if (!preg_match('/\sclass\s*=\s*(["\'])(.*?)\1/is', $m[0], $class)) {
                return '<img class="img-fluid"' . substr($m[0], 4);
            }
            if (preg_match('/(^|\s)img-fluid(\s|$)/', $class[2])) {
                return $m[0];
            }
            $new = ' class=' . $class[1] . trim($class[2] . ' img-fluid') . $class[1];
            return str_replace($class[0], $new, $m[0]);
        }, $html);
    }

    /**
     * Stores one image and returns the URL to use.
     *
     * @param string $src Original source
     * @param \context $context Context
     * @param string $component Component
     * @param string $filearea File area
     * @param int $itemid Item id
     * @return string New source
     */
    private function store(string $src, \context $context, string $component, string $filearea, int $itemid): string {
        $own = $this->own_path($src);
        if (($own === null && self::is_absolute($src)) || str_starts_with($src, '@@PLUGINFILE@@')) {
            return $src;
        }
        if ($this->count >= self::MAX_ASSETS || $this->bytes >= $this->budget) {
            $this->warnings[] = get_string('warningtoomanyimages', 'local_oercourses', s($this->path));
            return $this->fallback($src);
        }
        $maxbytes = self::max_asset_size();
        try {
            if (preg_match('~^data:(image/[\w.+-]+);base64,(.*)$~is', $src, $m)) {
                $extension = self::TYPES[strtolower($m[1])] ?? null;
                $content = base64_decode(preg_replace('/\s+/', '', $m[2]), true);
                if ($extension === null || $content === false || strlen($content) > $maxbytes) {
                    return '';
                }
                $filename = 'output-' . substr(sha1($content), 0, 12) . '.' . $extension;
                if (!self::is_image($filename, $content)) {
                    return '';
                }
            } else {
                $path = $own ?? github_client::clean_path(dirname($this->path) . '/' . rawurldecode((string)strtok($src, '?#')));
                if ($path === null) {
                    return $src;
                }
                if (isset($this->stored[$path])) {
                    return '@@PLUGINFILE@@/' . rawurlencode($this->stored[$path]);
                }
                if (!self::has_image_extension($path)) {
                    return $this->refuse($src, $path);
                }
                $content = $this->client->fetch_raw(
                    $this->source->repoowner,
                    $this->source->reponame,
                    $this->sha,
                    $path,
                    $maxbytes
                );
                if ($content === null && $own !== null) {
                    // Moved or deleted since: the address may still work on another branch.
                    return $src;
                }
                if ($content === null) {
                    $this->warnings[] = get_string('warningmissingimage', 'local_oercourses', s($path));
                    return $this->fallback($src);
                }
                $filename = clean_filename(basename($path));
                if (in_array($filename, $this->stored, true)) {
                    // Another folder has an image of the same name, for example week1/plot.png and week2/plot.png.
                    $filename = substr(sha1($path), 0, 12) . '-' . $filename;
                }
                if (!self::is_image($filename, $content)) {
                    return $this->refuse($src, $path);
                }
                $this->stored[$path] = $filename;
            }
        } catch (\moodle_exception $e) {
            $this->warnings[] = get_string('warningimagefailed', 'local_oercourses', (object)['path' => s($src),
                'error' => $e->getMessage()]);
            return $this->fallback($src);
        }

        $fs = get_file_storage();
        if (!$fs->file_exists($context->id, $component, $filearea, $itemid, '/', $filename)) {
            $fs->create_file_from_string([
                'contextid' => $context->id,
                'component' => $component,
                'filearea' => $filearea,
                'itemid' => $itemid,
                'filepath' => '/',
                'filename' => $filename,
                'license' => \local_oercourses\source\license_gatekeeper::moodle_license($this->source->licensespdx),
                'author' => \core_text::substr($this->source->repoowner . '/' . $this->source->reponame, 0, 255),
                'source' => \core_text::substr(attribution::blob_url($this->source, $this->sha, $this->path), 0, 1333),
            ], $content);
            $this->count++;
            $this->bytes += strlen($content);
        }
        return '@@PLUGINFILE@@/' . rawurlencode($filename);
    }

    /**
     * Whether an address names its server.
     *
     * @param string $src Address
     * @return bool
     */
    private static function is_absolute(string $src): bool {
        return (bool)preg_match('~^(https?:)?//~i', $src);
    }

    /**
     * Path of a file whose full address points into the repository of this source, on whatever branch.
     *
     * Notebooks often name their images that way, so that they also show in other places.
     *
     * @param string $src Address in the material
     * @return string|null Path in the repository, or null for all other addresses
     */
    private function own_path(string $src): ?string {
        $repo = preg_quote($this->source->repoowner . '/' . $this->source->reponame, '~');
        $places = "raw\\.githubusercontent\\.com/{$repo}|(?:www\\.)?github\\.com/{$repo}/(?:raw|blob)";
        $pattern = "~^(?:https?:)?//(?:{$places})/(?:refs/heads/)?[^/?#]+/([^?#]+)~i";
        return preg_match($pattern, $src, $m) ? github_client::clean_path(rawurldecode($m[1])) : null;
    }

    /**
     * Leaves a file that is not an image on GitHub and notes it.
     *
     * @param string $src Address in the material
     * @param string $path Path in the repository
     * @return string New address
     */
    private function refuse(string $src, string $path): string {
        $this->warnings[] = get_string('warningnotanimage', 'local_oercourses', s($path));
        return $this->fallback($src);
    }

    /**
     * Whether a file name has the extension of a supported image type.
     *
     * @param string $filename File name or path
     * @return bool
     */
    private static function has_image_extension(string $filename): bool {
        $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        return $extension === 'jpeg' || in_array($extension, self::TYPES, true);
    }

    /**
     * Whether a file is a supported image, by its name and its content.
     *
     * The files are served from this site, so nothing else may be stored: an HTML page would run its scripts here.
     *
     * @param string $filename File name
     * @param string $content File content
     * @return bool
     */
    public static function is_image(string $filename, string $content): bool {
        if (!self::has_image_extension($filename)) {
            return false;
        }
        if (strtolower(pathinfo($filename, PATHINFO_EXTENSION)) === 'svg') {
            // Moodle always sends SVG files as a download when they are opened directly.
            return stripos($content, '<svg') !== false;
        }
        $info = @getimagesizefromstring($content);
        return $info !== false && isset(self::TYPES[$info['mime'] ?? '']);
    }

    /**
     * Image URL on GitHub at the pinned commit, for images that could not be stored.
     *
     * @param string $src Relative source
     * @return string
     */
    private function fallback(string $src): string {
        if (str_starts_with($src, 'data:')) {
            return '';
        }
        if (self::is_absolute($src)) {
            return $src;
        }
        $path = github_client::clean_path(dirname($this->path) . '/' . rawurldecode((string)strtok($src, '?#')));
        return $path === null ? $src : attribution::raw_url($this->source, $this->sha, $path);
    }

    /**
     * Rewrites relative links to other repository files.
     *
     * @param string $html HTML
     * @return string
     */
    public function rewrite_links(string $html): string {
        return preg_replace_callback('/(<a\b[^>]*?\bhref\s*=\s*)(["\'])(.*?)\2/is', function (array $m): string {
            $href = html_entity_decode($m[3], ENT_QUOTES | ENT_HTML5);
            if ($href === '' || $href[0] === '#' || preg_match('~^([a-z][a-z0-9+.-]*:|//)~i', $href)) {
                return $m[0];
            }
            $fragment = str_contains($href, '#') ? '#' . substr($href, strpos($href, '#') + 1) : '';
            $path = github_client::clean_path(dirname($this->path) . '/' . rawurldecode((string)strtok($href, '?#')));
            if ($path === null) {
                return $m[0];
            }
            // A link to a folder usually means its README.
            $candidates = [$path, $path . '/README.md', $path . '/readme.md'];
            foreach ($candidates as $candidate) {
                if (isset($this->modules[$candidate])) {
                    return $m[1] . $m[2] . s($this->modules[$candidate]) . $m[2];
                }
            }
            return $m[1] . $m[2] . s(attribution::blob_url($this->source, $this->sha, $path) . $fragment) . $m[2];
        }, $html);
    }

    /**
     * Largest image stored, in bytes.
     *
     * @return int
     */
    public static function max_asset_size(): int {
        $mb = (int)(get_config('local_oercourses', 'maxassetsize') ?: 5);
        return max(1, min(50, $mb)) * 1024 * 1024;
    }
}
