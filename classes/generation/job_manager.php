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

namespace local_oercourses\generation;

use local_oercourses\event\course_generation_requested;
use local_oercourses\source\license_gatekeeper;
use local_oercourses\source\registry;

/**
 * Creates and reads course generation jobs.
 *
 * A job stores the full manifest (modules pinned to their commits), the resolved output licence and, for custom
 * repositories, the legal acknowledgement. It is the audit trail of each generated course.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class job_manager {
    /** @var string Jobs table. */
    public const TABLE = 'local_oercourses_jobs';

    /** @var string Waiting for cron. */
    public const STATUS_QUEUED = 'queued';
    /** @var string Being built. */
    public const STATUS_RUNNING = 'running';
    /** @var string Built. */
    public const STATUS_COMPLETED = 'completed';
    /** @var string Stopped with an error. */
    public const STATUS_FAILED = 'failed';

    /** @var int Longest full name of a course, the limit of Moodle 4.5. */
    public const MAX_FULLNAME = 254;

    /** @var int Longest short name of a course that the forms of Moodle accept. */
    public const MAX_SHORTNAME = 100;

    /** @var int Most courses one user may have waiting or running at a time. */
    public const MAX_OPEN_JOBS = 5;

    /**
     * Checks a request and returns the problems found, keyed by form field.
     *
     * @param array $cart Cart
     * @param array $course fullname, shortname, categoryid
     * @param bool $disclaimer Whether the legal notice was accepted
     * @return array{errors: array<string, string>, items: array<int, \stdClass>, license: array, needsdisclaimer: bool}
     */
    public static function check(array $cart, array $course, bool $disclaimer): array {
        global $DB, $USER;
        $errors = [];
        $ids = cart::item_ids($cart);
        $items = catalogue::get_usable($ids);
        if (!$ids) {
            $errors['cart'] = get_string('errorcartempty', 'local_oercourses');
        } else if (count($items) !== count($ids)) {
            $errors['cart'] = get_string('errorcartunavailable', 'local_oercourses');
        }

        if (self::open_jobs((int)$USER->id) >= self::MAX_OPEN_JOBS) {
            $errors['jobs'] = get_string('errortoomanyjobs', 'local_oercourses', self::MAX_OPEN_JOBS);
        }

        $fullname = trim((string)($course['fullname'] ?? ''));
        $shortname = trim((string)($course['shortname'] ?? ''));
        if ($fullname === '') {
            $errors['fullname'] = get_string('required');
        } else if (\core_text::strlen($fullname) > self::MAX_FULLNAME) {
            $errors['fullname'] = get_string('maximumchars', '', self::MAX_FULLNAME);
        }
        if ($shortname === '') {
            $errors['shortname'] = get_string('required');
        } else if (\core_text::strlen($shortname) > self::MAX_SHORTNAME) {
            $errors['shortname'] = get_string('maximumchars', '', self::MAX_SHORTNAME);
        } else if ($DB->record_exists('course', ['shortname' => $shortname])) {
            $errors['shortname'] = get_string('shortnametaken', '', s($shortname));
        }
        $custom = array_filter($items, fn($i) => $i->origin === registry::ORIGIN_CUSTOM);
        $errors += self::missing_rights((int)$USER->id, (int)($course['categoryid'] ?? 0), (bool)$custom);

        $spdx = array_values(array_unique(array_map(fn($i) => (string)$i->licensespdx, $items)));
        $license = license_gatekeeper::resolve($spdx);
        if ($items && !$license['ok']) {
            $reason = get_string('reason' . $license['reason'], 'local_oercourses');
            $errors['cart'] = get_string('errorlicensemix', 'local_oercourses', $reason);
        }

        // Repositories a teacher imported themselves were not reviewed by an administrator: the teacher takes
        // responsibility for them when the policy asks for it.
        $needsdisclaimer = $custom && get_config('local_oercourses', 'requiredisclaimer');
        if ($needsdisclaimer && !$disclaimer) {
            $errors['disclaimer'] = get_string('errordisclaimer', 'local_oercourses');
        }
        return ['errors' => $errors, 'items' => $items, 'license' => $license, 'needsdisclaimer' => $needsdisclaimer];
    }

    /**
     * Rights a person lacks for a course. Checked for the request and again when the course is built.
     *
     * Adding repositories is allowed per category, but a repository does not belong to one. So its modules can be used as
     * long as the person may add repositories in any category.
     *
     * @param int $userid User
     * @param int $categoryid Category of the course
     * @param bool $custom Whether modules come from a repository the person added
     * @return array<string, string> Messages keyed by form field
     */
    public static function missing_rights(int $userid, int $categoryid, bool $custom): array {
        $errors = [];
        $category = \core_course_category::get($categoryid, IGNORE_MISSING, false, $userid);
        if (!$category || !has_capability('local/oercourses:generatecourses', $category->get_context(), $userid)) {
            $errors['categoryid'] = get_string('errornocategory', 'local_oercourses');
        }
        $right = 'local/oercourses:usecustomrepos';
        if ($custom && !get_user_capability_contexts($right, true, $userid, true, '', '', '', '', 1)[0]) {
            $errors['cart'] = get_string('errorcustomright', 'local_oercourses');
        }
        return $errors;
    }

    /**
     * Counts the requests of a user that wait or run. Those without progress for a day count as abandoned.
     *
     * @param int $userid User
     * @return int
     */
    private static function open_jobs(int $userid): int {
        global $DB;
        return $DB->count_records_select(
            self::TABLE,
            'userid = :userid AND status IN (:queued, :running) AND timemodified > :since',
            ['userid' => $userid, 'queued' => self::STATUS_QUEUED, 'running' => self::STATUS_RUNNING, 'since' => time() - DAYSECS]
        );
    }

    /**
     * Stores a job and queues it.
     *
     * @param array $cart Cart
     * @param array $course fullname, shortname, categoryid
     * @param bool $disclaimer Whether the legal notice was accepted
     * @return \stdClass Job record
     * @throws \moodle_exception When the request is not valid
     */
    public static function create(array $cart, array $course, bool $disclaimer): \stdClass {
        global $DB, $USER;

        $check = self::check($cart, $course, $disclaimer);
        if ($check['errors']) {
            throw new \moodle_exception('errorrequestinvalid', 'local_oercourses', '', implode(' ', $check['errors']));
        }

        $sections = [];
        foreach ($cart['sections'] as $section) {
            $items = [];
            foreach ($section['items'] as $id) {
                $item = $check['items'][$id];
                $items[] = ['indexid' => (int)$item->id, 'sourceid' => (int)$item->sourceid, 'filepath' => $item->filepath,
                    'commitsha' => $item->commitsha, 'blobsha' => $item->blobsha, 'title' => $item->moduletitle];
            }
            $sections[] = ['title' => $section['title'], 'items' => $items];
        }
        $manifest = [
            'fullname' => trim($course['fullname']),
            'shortname' => trim($course['shortname']),
            'categoryid' => (int)$course['categoryid'],
            'sections' => $sections,
        ];

        $now = time();
        $job = (object)[
            'userid' => (int)$USER->id,
            'categoryid' => (int)$course['categoryid'],
            'courseid' => 0,
            'sourcemanifest' => json_encode($manifest),
            'resolvedlicense' => $check['license']['spdx'],
            'disclaimeraccepted' => (int)($check['needsdisclaimer'] && $disclaimer),
            'disclaimerip' => $check['needsdisclaimer'] && $disclaimer ? getremoteaddr() : null,
            'status' => self::STATUS_QUEUED,
            'progress' => 0,
            'message' => null,
            'timecreated' => $now,
            'timemodified' => $now,
        ];
        $job->id = $DB->insert_record(self::TABLE, $job);

        $task = new \local_oercourses\task\generate_course();
        $task->set_custom_data(['jobid' => (int)$job->id]);
        // Run as the teacher who asked, so the course and its activities are created with their permissions.
        $task->set_userid((int)$USER->id);
        \core\task\manager::queue_adhoc_task($task);

        course_generation_requested::create([
            'objectid' => (int)$job->id,
            'context' => \context_coursecat::instance((int)$course['categoryid']),
            'other' => ['modules' => count(cart::item_ids($cart)), 'license' => (string)$job->resolvedlicense],
        ])->trigger();
        return $job;
    }

    /**
     * Loads a job.
     *
     * @param int $id Job id
     * @param int $strictness MUST_EXIST or IGNORE_MISSING
     * @return \stdClass|null
     */
    public static function get(int $id, int $strictness = MUST_EXIST): ?\stdClass {
        global $DB;
        $job = $DB->get_record(self::TABLE, ['id' => $id], '*', $strictness);
        if (!$job) {
            return null;
        }
        $intfields = ['id', 'userid', 'categoryid', 'courseid', 'disclaimeraccepted', 'progress', 'timecreated', 'timemodified'];
        foreach ($intfields as $field) {
            $job->$field = (int)$job->$field;
        }
        return $job;
    }

    /**
     * Updates the state of a job.
     *
     * @param int $id Job id
     * @param array $fields Fields to change
     */
    public static function update(int $id, array $fields): void {
        global $DB;
        $fields['id'] = $id;
        $fields['timemodified'] = time();
        $DB->update_record(self::TABLE, (object)$fields);
    }

    /**
     * Whether the current user may see a job: their own, or any job for managers of the registry.
     *
     * @param \stdClass $job Job
     * @return bool
     */
    public static function can_view(\stdClass $job): bool {
        global $USER;
        return (int)$job->userid === (int)$USER->id
            || has_capability('local/oercourses:managesources', \context_system::instance());
    }

    /**
     * Whether the current user has a list of requests: people who may build courses in a category, and those who did so before.
     *
     * @return bool
     */
    public static function can_view_list(): bool {
        global $DB, $USER;
        if (!isloggedin() || isguestuser()) {
            return false;
        }
        return \core_course_category::make_categories_list('local/oercourses:generatecourses')
            || $DB->record_exists(self::TABLE, ['userid' => $USER->id]);
    }
}
