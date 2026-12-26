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

namespace local_oercourses\tests;

/**
 * GitHub client for tests: serves a fixed tree and file contents, records the requests.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class fake_github_client extends \local_oercourses\source\github_client {
    /** @var string Commit returned for every branch. */
    public string $commit = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    /** @var array<string, string> Path => content. */
    public array $files = [];

    /** @var string[] Paths downloaded, in order. */
    public array $downloads = [];

    /** @var bool Whether the file list is cut, as GitHub does for very large repositories. */
    public bool $truncated = false;

    /** @var array<string, \Throwable> Path => error thrown instead of the content. */
    public array $errors = [];

    /**
     * Constructor.
     *
     * @param array $files Path => content
     */
    public function __construct(array $files = []) {
        $this->files = $files;
    }

    /**
     * Returns the fixed commit.
     *
     * @param string $owner Owner
     * @param string $repo Repository
     * @param string $branch Branch
     * @return string|null
     */
    public function resolve_commit(string $owner, string $repo, string $branch): ?string {
        return $branch === 'missing' ? null : $this->commit;
    }

    /**
     * Lists the files, with the content hash as blob id.
     *
     * @param string $owner Owner
     * @param string $repo Repository
     * @param string $sha Commit
     * @return array
     */
    public function fetch_tree(string $owner, string $repo, string $sha): array {
        $files = [];
        foreach ($this->files as $path => $content) {
            $files[$path] = ['sha' => sha1($content), 'size' => strlen($content)];
        }
        return ['files' => $files, 'truncated' => $this->truncated];
    }

    /**
     * Returns a file.
     *
     * @param string $owner Owner
     * @param string $repo Repository
     * @param string $sha Commit
     * @param string $path Path
     * @param int $maxbytes Size limit
     * @return string|null
     */
    public function fetch_raw(string $owner, string $repo, string $sha, string $path, int $maxbytes): ?string {
        $this->downloads[] = $path;
        if (isset($this->errors[$path])) {
            throw $this->errors[$path];
        }
        return $this->files[$path] ?? null;
    }
}
