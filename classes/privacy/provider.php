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

namespace local_oercourses\privacy;

use core_privacy\local\metadata\collection;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\contextlist;
use core_privacy\local\request\transform;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;

/**
 * Privacy provider for local_oercourses.
 *
 * Personal data lives in two places, both in the system context: the course generation jobs (who requested a
 * course, the legal acknowledgement and the IP address recorded with it) and the authorship columns of the source
 * registry. Deletion anonymises instead of removing rows: the job rows document which licences a course was built
 * under, and the registry must keep its sources. The user id becomes 0 and the IP address is removed.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class provider implements
    \core_privacy\local\metadata\provider,
    \core_privacy\local\request\core_userlist_provider,
    \core_privacy\local\request\plugin\provider {
    /**
     * Describes the personal data stored by the plugin.
     *
     * @param collection $collection Collection to add to
     * @return collection
     */
    public static function get_metadata(collection $collection): collection {
        $collection->add_database_table('local_oercourses_jobs', [
            'userid' => 'privacy:metadata:jobs:userid',
            'courseid' => 'privacy:metadata:jobs:courseid',
            'sourcemanifest' => 'privacy:metadata:jobs:sourcemanifest',
            'disclaimeraccepted' => 'privacy:metadata:jobs:disclaimeraccepted',
            'disclaimerip' => 'privacy:metadata:jobs:disclaimerip',
            'status' => 'privacy:metadata:jobs:status',
            'timecreated' => 'privacy:metadata:jobs:timecreated',
        ], 'privacy:metadata:jobs');
        $collection->add_database_table('local_oercourses_sources', [
            'addedby' => 'privacy:metadata:sources:addedby',
            'usermodified' => 'privacy:metadata:sources:usermodified',
            'repourl' => 'privacy:metadata:sources:repourl',
            'timecreated' => 'privacy:metadata:sources:timecreated',
            'timemodified' => 'privacy:metadata:sources:timemodified',
        ], 'privacy:metadata:sources');
        $collection->add_external_location_link('github', [
            'repourl' => 'privacy:metadata:github:repourl',
        ], 'privacy:metadata:github');
        return $collection;
    }

    /**
     * Returns the contexts with data of a user.
     *
     * @param int $userid User id
     * @return contextlist
     */
    public static function get_contexts_for_userid(int $userid): contextlist {
        $contextlist = new contextlist();
        if (self::user_has_data($userid)) {
            $contextlist->add_system_context();
        }
        return $contextlist;
    }

    /**
     * Returns the users with data in a context.
     *
     * @param userlist $userlist List to fill
     */
    public static function get_users_in_context(userlist $userlist): void {
        if (!$userlist->get_context() instanceof \context_system) {
            return;
        }
        $userlist->add_from_sql('userid', 'SELECT userid FROM {local_oercourses_jobs} WHERE userid > 0', []);
        $userlist->add_from_sql('addedby', 'SELECT addedby FROM {local_oercourses_sources} WHERE addedby > 0', []);
        $userlist->add_from_sql(
            'usermodified',
            'SELECT usermodified FROM {local_oercourses_sources} WHERE usermodified > 0',
            []
        );
    }

    /**
     * Exports the data of a user.
     *
     * @param approved_contextlist $contextlist Approved contexts
     */
    public static function export_user_data(approved_contextlist $contextlist): void {
        global $DB;

        $userid = (int)$contextlist->get_user()->id;
        foreach ($contextlist->get_contexts() as $context) {
            if (!$context instanceof \context_system) {
                continue;
            }

            $jobs = [];
            $rs = $DB->get_recordset('local_oercourses_jobs', ['userid' => $userid], 'timecreated, id');
            foreach ($rs as $job) {
                $jobs[] = [
                    'courseid' => (int)$job->courseid,
                    'sources' => json_decode((string)$job->sourcemanifest, true),
                    'resolvedlicense' => $job->resolvedlicense,
                    'disclaimeraccepted' => transform::yesno((bool)$job->disclaimeraccepted),
                    'disclaimerip' => $job->disclaimerip,
                    'status' => $job->status,
                    'timecreated' => transform::datetime((int)$job->timecreated),
                ];
            }
            $rs->close();

            $sources = [];
            $rs = $DB->get_recordset_select(
                'local_oercourses_sources',
                'addedby = :a OR usermodified = :m',
                ['a' => $userid, 'm' => $userid],
                'id'
            );
            foreach ($rs as $source) {
                $sources[] = [
                    'name' => $source->name,
                    'repourl' => $source->repourl,
                    'addedbyyou' => transform::yesno((int)$source->addedby === $userid),
                    'lastmodifiedbyyou' => transform::yesno((int)$source->usermodified === $userid),
                    'timecreated' => transform::datetime((int)$source->timecreated),
                    'timemodified' => transform::datetime((int)$source->timemodified),
                ];
            }
            $rs->close();

            $subcontext = [get_string('pluginname', 'local_oercourses')];
            if ($jobs) {
                writer::with_context($context)->export_data(
                    array_merge($subcontext, [get_string('privacy:path:jobs', 'local_oercourses')]),
                    (object)['jobs' => $jobs]
                );
            }
            if ($sources) {
                writer::with_context($context)->export_data(
                    array_merge($subcontext, [get_string('privacy:path:sources', 'local_oercourses')]),
                    (object)['sources' => $sources]
                );
            }
        }
    }

    /**
     * Anonymises the data of all users in a context.
     *
     * @param \context $context Context
     */
    public static function delete_data_for_all_users_in_context(\context $context): void {
        global $DB;

        if (!$context instanceof \context_system) {
            return;
        }
        $DB->execute('UPDATE {local_oercourses_jobs} SET userid = 0, disclaimerip = NULL');
        $DB->execute('UPDATE {local_oercourses_sources} SET addedby = 0');
        $DB->execute('UPDATE {local_oercourses_sources} SET usermodified = 0');
    }

    /**
     * Anonymises the data of one user.
     *
     * @param approved_contextlist $contextlist Approved contexts
     */
    public static function delete_data_for_user(approved_contextlist $contextlist): void {
        foreach ($contextlist->get_contexts() as $context) {
            if ($context instanceof \context_system) {
                self::anonymise([(int)$contextlist->get_user()->id]);
            }
        }
    }

    /**
     * Anonymises the data of several users in a context.
     *
     * @param approved_userlist $userlist Approved users
     */
    public static function delete_data_for_users(approved_userlist $userlist): void {
        if ($userlist->get_context() instanceof \context_system) {
            self::anonymise(array_map('intval', $userlist->get_userids()));
        }
    }

    /**
     * Whether a user has any data stored by the plugin.
     *
     * @param int $userid User id
     * @return bool
     */
    private static function user_has_data(int $userid): bool {
        global $DB;

        return $DB->record_exists('local_oercourses_jobs', ['userid' => $userid])
            || $DB->record_exists_select(
                'local_oercourses_sources',
                'addedby = :a OR usermodified = :m',
                ['a' => $userid, 'm' => $userid]
            );
    }

    /**
     * Replaces user ids with 0 and removes IP addresses.
     *
     * @param int[] $userids Users to anonymise
     */
    private static function anonymise(array $userids): void {
        global $DB;

        if (!$userids) {
            return;
        }
        [$insql, $params] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED);
        $DB->execute("UPDATE {local_oercourses_jobs} SET userid = 0, disclaimerip = NULL WHERE userid $insql", $params);
        $DB->execute("UPDATE {local_oercourses_sources} SET addedby = 0 WHERE addedby $insql", $params);
        $DB->execute("UPDATE {local_oercourses_sources} SET usermodified = 0 WHERE usermodified $insql", $params);
    }
}
