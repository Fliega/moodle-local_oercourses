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

namespace local_oercourses\source;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->libdir . '/filelib.php');

/**
 * Minimal read-only client for the GitHub REST API.
 *
 * Only api.github.com and raw.githubusercontent.com are contacted, through Moodle's curl wrapper so the site's
 * blocked hosts and ports, proxy settings and the curl security helper apply. Owner and repository names are
 * validated before they reach a URL, certificates are checked, responses are size-limited and redirects are capped.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class github_client {
    /** @var string API base URL. */
    public const API = 'https://api.github.com';

    /** @var int Largest response accepted, in bytes. Licence files are a few kilobytes. */
    public const MAX_RESPONSE = 512 * 1024;

    /** @var string Base URL for file contents pinned to a commit. */
    public const RAW = 'https://raw.githubusercontent.com';

    /** @var string[] The only hosts this client contacts. */
    public const HOSTS = ['api.github.com', 'raw.githubusercontent.com'];

    /** @var int Largest tree listing accepted, in bytes. GitHub truncates trees at 100,000 entries or 7 MB. */
    public const MAX_TREE = 8 * 1024 * 1024;

    /** @var int After this many failures in a row, GitHub counts as unreachable for a while. */
    public const MAX_FAILURES = 3;

    /** @var int Seconds without requests after repeated failures, so a hanging server cannot hold up cron. */
    public const PAUSE = 60;

    /** @var int Redirects followed for one request. */
    public const MAX_REDIRECTS = 3;

    /** @var int Requests in a row that got no answer, in this process. */
    private static int $failures = 0;

    /** @var int No requests before this time. */
    private static int $pauseduntil = 0;

    /** @var string Pattern for owner and repository names accepted by GitHub. */
    public const NAME_PATTERN = '/^[A-Za-z0-9](?:[A-Za-z0-9._-]{0,99})$/';

    /**
     * Fetches the detected licence and the licence file of a repository.
     *
     * @param string $owner Repository owner
     * @param string $repo Repository name
     * @param string $ref Branch or tag
     * @return array{found: bool, spdx: ?string, text: ?string}
     * @throws \moodle_exception When the request fails or the API refuses it
     */
    public function fetch_license(string $owner, string $repo, string $ref): array {
        $data = $this->get_json($owner, $repo, 'license', ['ref' => $ref]);
        if ($data === null) {
            return ['found' => false, 'spdx' => null, 'text' => null];
        }
        $spdx = isset($data['license']['spdx_id']) && is_string($data['license']['spdx_id'])
            ? $data['license']['spdx_id'] : null;
        return ['found' => true, 'spdx' => $spdx, 'text' => $this->decode_content($data)];
    }

    /**
     * Fetches the public metadata of a repository: display name, description and default branch.
     *
     * @param string $owner Repository owner
     * @param string $repo Repository name
     * @return array{found: bool, name: ?string, description: ?string, defaultbranch: ?string, archived: bool}
     * @throws \moodle_exception When the request fails or the API refuses it
     */
    public function fetch_repository(string $owner, string $repo): array {
        $data = $this->get_json($owner, $repo, '', []);
        // The site's token may reach private repositories. They are treated as missing, also in what the user is told.
        if ($data === null || !empty($data['private'])) {
            return ['found' => false, 'name' => null, 'description' => null, 'defaultbranch' => null, 'archived' => false];
        }
        $text = fn(string $key): ?string => isset($data[$key]) && is_string($data[$key]) && $data[$key] !== ''
            ? $data[$key] : null;
        return [
            'found' => true,
            'name' => $text('name'),
            'description' => $text('description'),
            'defaultbranch' => $text('default_branch'),
            'archived' => !empty($data['archived']),
        ];
    }

    /**
     * Fetches CITATION.cff from the repository root, if present.
     *
     * @param string $owner Repository owner
     * @param string $repo Repository name
     * @param string $ref Branch or tag
     * @return string|null File content, or null when the file does not exist
     * @throws \moodle_exception When the request fails or the API refuses it
     */
    public function fetch_citation(string $owner, string $repo, string $ref): ?string {
        $data = $this->get_json($owner, $repo, 'contents/CITATION.cff', ['ref' => $ref]);
        return $data === null ? null : $this->decode_content($data);
    }

    /**
     * Resolves the commit a branch points to, so that everything read afterwards is pinned to it.
     *
     * @param string $owner Repository owner
     * @param string $repo Repository name
     * @param string $branch Branch name
     * @return string|null 40 character commit SHA, or null when the branch does not exist
     * @throws \moodle_exception
     */
    public function resolve_commit(string $owner, string $repo, string $branch): ?string {
        // Only the SHA as plain text. The JSON answer holds all changes of the commit, which can be larger than any limit.
        $path = 'commits/' . rawurlencode($branch);
        $sha = $this->get_body($owner, $repo, $path, [], self::MAX_RESPONSE, 'application/vnd.github.sha', [422]);
        if ($sha === null) {
            return null;
        }
        $sha = trim($sha);
        if (!preg_match('/^[0-9a-f]{40}$/', $sha)) {
            throw new \moodle_exception('errorupstream', 'local_oercourses', '', 'no commit SHA');
        }
        return $sha;
    }

    /**
     * Lists every file of a commit with the Git trees API.
     *
     * @param string $owner Repository owner
     * @param string $repo Repository name
     * @param string $sha Commit SHA
     * @return array{files: array<string, array{sha: string, size: int}>, truncated: bool} Files keyed by path
     * @throws \moodle_exception
     */
    public function fetch_tree(string $owner, string $repo, string $sha): array {
        self::require_sha($sha);
        $data = $this->get_json($owner, $repo, 'git/trees/' . $sha, ['recursive' => 1], self::MAX_TREE);
        if (!is_array($data['tree'] ?? null)) {
            // An empty list would remove all modules from the index and report all files as deleted.
            throw new \moodle_exception('errorupstream', 'local_oercourses', '', 'no list of files');
        }
        $files = [];
        foreach ($data['tree'] as $entry) {
            if (($entry['type'] ?? '') !== 'blob' || !is_string($entry['path'] ?? null) || !is_string($entry['sha'] ?? null)) {
                continue;
            }
            $files[$entry['path']] = ['sha' => $entry['sha'], 'size' => (int)($entry['size'] ?? 0)];
        }
        return ['files' => $files, 'truncated' => !empty($data['truncated'])];
    }

    /**
     * Downloads one file of a commit from raw.githubusercontent.com.
     *
     * @param string $owner Repository owner
     * @param string $repo Repository name
     * @param string $sha Commit SHA, so the content can never change under a generated course
     * @param string $path File path inside the repository
     * @param int $maxbytes Largest file accepted
     * @return string|null File content, or null when the file does not exist
     * @throws \moodle_exception
     */
    public function fetch_raw(string $owner, string $repo, string $sha, string $path, int $maxbytes): ?string {
        self::require_name($owner, $repo);
        self::require_sha($sha);
        $path = self::clean_path($path);
        if ($path === null) {
            throw new \moodle_exception('errorinvalidpath', 'local_oercourses');
        }
        $segments = array_map('rawurlencode', explode('/', $path));
        $url = self::RAW . '/' . rawurlencode($owner) . '/' . rawurlencode($repo) . '/' . $sha . '/' . implode('/', $segments);
        [$body, $code] = $this->request($url, ['User-Agent: Moodle-local_oercourses'], $maxbytes);
        if ($code === 404) {
            return null;
        }
        if ($code !== 200) {
            throw new \moodle_exception('errorupstream', 'local_oercourses', '', 'HTTP ' . $code);
        }
        return $body;
    }

    /**
     * Normalises a repository path and rejects anything that could leave the repository.
     *
     * @param string $path Path, possibly with "./" and "../" segments
     * @return string|null Clean path, or null when it is not valid
     */
    public static function clean_path(string $path): ?string {
        $path = str_replace('\\', '/', $path);
        $parts = [];
        foreach (explode('/', $path) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..') {
                if (!$parts) {
                    return null;
                }
                array_pop($parts);
                continue;
            }
            if (preg_match('/[\x00-\x1f]/', $part)) {
                return null;
            }
            $parts[] = $part;
        }
        $clean = implode('/', $parts);
        return $clean === '' || strlen($clean) > 255 ? null : $clean;
    }

    /**
     * Throws when an owner or repository name is not valid.
     *
     * @param string $owner Owner
     * @param string $repo Repository
     * @throws \moodle_exception
     */
    private static function require_name(string $owner, string $repo): void {
        if (!preg_match(self::NAME_PATTERN, $owner) || !preg_match(self::NAME_PATTERN, $repo)) {
            throw new \moodle_exception('errorinvalidrepo', 'local_oercourses');
        }
    }

    /**
     * Throws when a commit SHA is not valid.
     *
     * @param string $sha SHA
     * @throws \coding_exception
     */
    private static function require_sha(string $sha): void {
        if (!preg_match('/^[0-9a-f]{40}$/', $sha)) {
            throw new \coding_exception('Invalid commit SHA');
        }
    }

    /**
     * Performs a GET request against a repository endpoint.
     *
     * @param string $owner Repository owner
     * @param string $repo Repository name
     * @param string $path Endpoint below /repos/{owner}/{repo}/
     * @param array $params Query parameters
     * @param int $maxbytes Largest response accepted
     * @return array|null Decoded JSON, or null on 404
     * @throws \moodle_exception
     */
    protected function get_json(
        string $owner,
        string $repo,
        string $path,
        array $params,
        int $maxbytes = self::MAX_RESPONSE
    ): ?array {
        $body = $this->get_body($owner, $repo, $path, $params, $maxbytes, 'application/vnd.github+json');
        if ($body === null) {
            return null;
        }
        $data = json_decode($body, true);
        if (!is_array($data)) {
            throw new \moodle_exception('errorupstream', 'local_oercourses', '', 'HTTP 200');
        }
        return $data;
    }

    /**
     * Performs a GET request against a repository endpoint and checks the status of the answer.
     *
     * @param string $owner Repository owner
     * @param string $repo Repository name
     * @param string $path Endpoint below /repos/{owner}/{repo}/
     * @param array $params Query parameters
     * @param int $maxbytes Largest response accepted
     * @param string $accept Media type to ask for
     * @param int[] $missing Further status codes that mean "does not exist": GitHub answers 422 for unknown branches
     * @return string|null Body of the answer, or null on 404
     * @throws \moodle_exception
     */
    private function get_body(
        string $owner,
        string $repo,
        string $path,
        array $params,
        int $maxbytes,
        string $accept,
        array $missing = []
    ): ?string {
        self::require_name($owner, $repo);

        $base = self::API . '/repos/' . rawurlencode($owner) . '/' . rawurlencode($repo);
        $url = new \moodle_url($path === '' ? $base : $base . '/' . $path, $params);

        $headers = [
            'Accept: ' . $accept,
            'X-GitHub-Api-Version: 2022-11-28',
            'User-Agent: Moodle-local_oercourses',
        ];
        $token = trim((string)get_config('local_oercourses', 'githubtoken'));
        if ($token !== '') {
            $headers[] = 'Authorization: Bearer ' . $token;
        }

        [$body, $code] = $this->request($url->out(false), $headers, $maxbytes);
        $data = json_decode($body, true);

        // The PHPUnit curl mock always reports 200, so a "Not Found" body is treated as 404 as well.
        $notfound = is_array($data) && ($data['message'] ?? null) === 'Not Found' && !isset($data['sha']);
        if ($code === 404 || in_array($code, $missing, true) || $notfound) {
            return null;
        }
        // GitHub answers 403 or 429 with a "rate limit" message when the limit is hit; other 403s are refusals.
        $ratelimited = $code === 429 || ($code === 403 && stripos((string)($data['message'] ?? ''), 'rate limit') !== false);
        if ($ratelimited) {
            throw new \moodle_exception('errorratelimit', 'local_oercourses');
        }
        if ($code !== 200) {
            throw new \moodle_exception('errorupstream', 'local_oercourses', '', 'HTTP ' . $code);
        }
        return $body;
    }

    /**
     * Sends a GET request and keeps count of failures, so that callers with many files do not wait for each of them.
     *
     * @param string $url Absolute URL on an allowed host
     * @param array $headers Request headers
     * @param int $maxbytes Largest response accepted
     * @return array{0: string, 1: int} Body and HTTP status
     * @throws outage_exception When GitHub does not answer or did not answer several times just now
     * @throws \moodle_exception
     */
    protected function request(string $url, array $headers, int $maxbytes): array {
        if (self::is_paused()) {
            throw new outage_exception();
        }
        try {
            [$body, $code] = $this->send($url, $headers, $maxbytes);
            // The server for files answers 429 to many requests in a short time. A few minutes later it works again.
            if ($code >= 500 || ($code === 429 && str_starts_with($url, self::RAW))) {
                throw new outage_exception('HTTP ' . $code);
            }
        } catch (outage_exception $e) {
            if (!$e->slow && ++self::$failures >= self::MAX_FAILURES) {
                self::$failures = 0;
                self::$pauseduntil = time() + self::PAUSE;
            }
            throw $e;
        }
        self::$failures = 0;
        return [$body, $code];
    }

    /**
     * Whether no requests are sent at the moment, because GitHub did not answer several times in a row.
     *
     * @return bool
     */
    public static function is_paused(): bool {
        return time() < self::$pauseduntil;
    }

    /**
     * Forgets earlier failures. Tests use it to start clean.
     */
    public static function forget_failures(): void {
        self::$failures = 0;
        self::$pauseduntil = 0;
    }

    /**
     * Sends a GET request and follows redirects, as GitHub sends them for repositories that got a new name.
     *
     * The curl class of Moodle would follow them to any host, also without encryption, and send the token along.
     *
     * @param string $url Absolute URL on an allowed host
     * @param array $headers Request headers
     * @param int $maxbytes Largest response accepted
     * @return array{0: string, 1: int} Body and HTTP status
     * @throws \moodle_exception
     */
    protected function send(string $url, array $headers, int $maxbytes): array {
        if (!self::is_allowed($url)) {
            throw new \coding_exception('Address not allowed: ' . $url);
        }
        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
            [$body, $code, $next] = $this->transfer($url, $headers, $maxbytes);
            if (!in_array($code, [301, 302, 303, 307, 308], true)) {
                return [$body, $code];
            }
            if (!self::is_allowed($next)) {
                break;
            }
            $url = $next;
        }
        throw new \moodle_exception('errorupstream', 'local_oercourses', '', 'HTTP ' . $code);
    }

    /**
     * Whether a request may go to an address: https and one of the hosts of GitHub.
     *
     * @param string $url Address
     * @return bool
     */
    public static function is_allowed(string $url): bool {
        $parts = parse_url($url);
        return is_array($parts) && ($parts['scheme'] ?? '') === 'https' && in_array($parts['host'] ?? '', self::HOSTS, true)
            && !isset($parts['port']) && !isset($parts['user']);
    }

    /**
     * Sends one GET request through Moodle's curl wrapper with timeouts and a size limit.
     *
     * @param string $url Address
     * @param array $headers Request headers
     * @param int $maxbytes Largest response accepted
     * @return array{0: string, 1: int, 2: string} Body, HTTP status and the address of a redirect
     * @throws \moodle_exception
     */
    protected function transfer(string $url, array $headers, int $maxbytes): array {
        $curl = new \curl();
        $curl->setHeader($headers);
        $body = $curl->get($url, [], $this->options($maxbytes));
        if (in_array($curl->get_errno(), [CURLE_ABORTED_BY_CALLBACK, CURLE_FILESIZE_EXCEEDED], true)) {
            throw new \moodle_exception('errorupstream', 'local_oercourses', '', 'response too large');
        }
        if ($curl->get_errno()) {
            throw new outage_exception((string)$curl->error, ($curl->get_info()['size_download'] ?? 0) > 0);
        }
        if (!is_string($body) || strlen($body) > $maxbytes) {
            throw new \moodle_exception('errorupstream', 'local_oercourses', '', 'response too large');
        }
        $info = $curl->get_info();
        return [$body, (int)($info['http_code'] ?? 0), (string)($info['redirect_url'] ?? '')];
    }

    /**
     * Options of curl for each request.
     *
     * @param int $maxbytes Largest response accepted
     * @return array
     */
    protected function options(int $maxbytes): array {
        // Clamp so a misconfigured value can neither hang cron nor fail every request.
        $timeout = min(120, max(5, (int)get_config('local_oercourses', 'requesttimeout')));
        return [
            'CURLOPT_TIMEOUT' => $timeout,
            'CURLOPT_CONNECTTIMEOUT' => min(10, $timeout),
            // Moodle would follow a redirect to any host.
            'CURLOPT_FOLLOWLOCATION' => false,
            // Moodle does not check certificates by default. Without it, somebody in between gets the token and sets the licence.
            'CURLOPT_SSL_VERIFYPEER' => true,
            'CURLOPT_SSL_VERIFYHOST' => 2,
            'CURLOPT_MAXFILESIZE' => $maxbytes,
            'CURLOPT_NOPROGRESS' => false,
            'CURLOPT_PROGRESSFUNCTION' => self::size_guard($maxbytes),
        ];
    }

    /**
     * Progress callback that stops a download as soon as it exceeds the limit.
     *
     * Servers may leave out the length of a response, and then CURLOPT_MAXFILESIZE alone does not stop it.
     *
     * @param int $maxbytes Size limit
     * @return \Closure Returns 1 to stop the transfer, 0 to go on
     */
    public static function size_guard(int $maxbytes): \Closure {
        return static function ($curl, $expected, $received) use ($maxbytes): int {
            return $expected > $maxbytes || $received > $maxbytes ? 1 : 0;
        };
    }

    /**
     * Decodes the base64 content of a contents or licence response.
     *
     * @param array $data Decoded response
     * @return string|null
     */
    private function decode_content(array $data): ?string {
        if (($data['encoding'] ?? '') !== 'base64' || !isset($data['content']) || !is_string($data['content'])) {
            return null;
        }
        $decoded = base64_decode($data['content'], false);
        return $decoded === false ? null : $decoded;
    }
}
