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

/**
 * Creates the people, sources and courses of the test plan on a test site, without GitHub.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

require(__DIR__ . '/../../../../config.php');
require_once($CFG->libdir . '/clilib.php');
require_once($CFG->libdir . '/testing/generator/lib.php');
require_once(__DIR__ . '/fake_github_client.php');

use local_oercourses\builder\course_assembler;
use local_oercourses\generation\job_manager;
use local_oercourses\source\indexer;
use local_oercourses\source\registry;
use local_oercourses\sync\upstream_watcher;
use local_oercourses\tests\fake_github_client;

[$options, $unrecognised] = cli_get_params(['help' => false, 'password' => '', 'modules' => 60], ['h' => 'help']);
if ($options['help'] || $unrecognised || $options['password'] === '') {
    cli_writeln('Creates a course creator, a teacher, a student, a source and a course built from it.');
    cli_writeln('Options: --password=<for the new users> [--modules=60]');
    exit($options['help'] ? 0 : 1);
}
if (!$CFG->debugdeveloper) {
    cli_error('This script is for test sites only. Set debugging to DEVELOPER first.');
}

\core\session\manager::set_user(get_admin());
$generator = new testing_data_generator();
$run = userdate(time(), '%y%m%d%H%M%S');
$category = $generator->create_category(['name' => 'Statistics & data ' . $run]);
$people = [];
foreach (['creator', 'teacher', 'student'] as $name) {
    $people[$name] = $generator->create_user(['username' => $name . $run, 'firstname' => ucfirst($name), 'lastname' => "O'Brien",
        'password' => $options['password']]);
}
$roleid = $DB->get_field('role', 'id', ['shortname' => 'coursecreator'], MUST_EXIST);
role_assign($roleid, $people['creator']->id, context_coursecat::instance($category->id));

$files = [];
for ($i = 1; $i <= (int)$options['modules']; $i++) {
    $files[sprintf('lessons/%03d.md', $i)] = "# Lesson $i: is n<30 enough? A & B\n\nSee [the next](" . sprintf('%03d.md', $i + 1)
        . "). The angle \$\\theta\$ is small.\n\n## Learning objectives\n\n- Explain why p<0.05 is only a convention\n\n"
        . "## Terms\n\n**Significant $i**: a result with p<0.05 in the chosen test\n\n"
        . "**Sample $i**: people taking part\n\n**Power $i**: the chance to find a real effect\n\n```python\nprint(3 < 5)\n```\n\n"
        . "## Exercises\n\n1. Compute the mean of the numbers 1 to $i and explain it.\n";
}
$client = new fake_github_client($files);
$source = registry::create((object)['name' => 'Open statistics ' . $run, 'repourl' => 'https://github.com/example-org/s' . $run,
    'branch' => 'main', 'description' => 'Lessons "one" & two', 'licensespdx' => 'CC-BY-4.0',
    'licensesource' => registry::ORIGIN_ADMIN]);
$start = microtime(true);
$stats = (new indexer($client))->index((int)$source->id);
cli_writeln(sprintf('%d files indexed in %.1f s.', $stats['added'], microtime(true) - $start));

\core\session\manager::set_user($people['creator']);
$ids = array_map('intval', $DB->get_fieldset_select(indexer::TABLE, 'id', 'sourceid = ? ORDER BY filepath', [$source->id]));
$half = (int)ceil(count($ids) / 2);
$job = job_manager::create(
    ['sections' => [['title' => 'Part A & B', 'items' => array_slice($ids, 0, $half)],
        ['title' => 'Übung 你好', 'items' => array_slice($ids, $half)]]],
    ['fullname' => 'Statistics A & B ' . $run, 'shortname' => 'OER' . $run, 'categoryid' => (int)$category->id],
    true
);
$start = microtime(true);
$job = (new course_assembler($client))->run((int)$job->id);
cli_writeln(sprintf('Course request %d: %s in %.1f s.', $job->id, $job->status, microtime(true) - $start));

$generator->enrol_user($people['teacher']->id, $job->courseid, 'editingteacher');
$generator->enrol_user($people['student']->id, $job->courseid, 'student');

// One changed and one removed file.
$client->commit = str_repeat('b', 40);
$client->files['lessons/001.md'] .= "\nOne sentence more.\n";
unset($client->files['lessons/002.md']);
$summary = (new upstream_watcher($client))->check((int)$job->courseid);
cli_writeln(sprintf('Upstream: %d changed, %d removed.', $summary['changed'], $summary['removed']));
cli_writeln('Users: ' . implode(', ', array_column($people, 'username')));
cli_writeln('Course: ' . (new moodle_url('/course/view.php', ['id' => $job->courseid]))->out(false));
