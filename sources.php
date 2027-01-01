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
 * OER source registry: list of upstream repositories with licence status and management actions.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use core\output\notification;
use core_reportbuilder\system_report_factory;
use local_oercourses\event\registry_viewed;
use local_oercourses\helper;
use local_oercourses\output\registry_panels;
use local_oercourses\output\registry_summary;
use local_oercourses\reportbuilder\local\systemreports\sources;
use local_oercourses\source\catalog_seeder;
use local_oercourses\source\license_verifier;
use local_oercourses\source\registry;

require(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');

$action = optional_param('action', '', PARAM_ALPHA);
$id = optional_param('id', 0, PARAM_INT);
$confirm = optional_param('confirm', 0, PARAM_BOOL);

admin_externalpage_setup('local_oercourses_sources');
$context = context_system::instance();
require_capability('local/oercourses:managesources', $context);

$baseurl = new moodle_url('/local/oercourses/sources.php');

if ($action === 'delete' && $id) {
    $source = registry::get($id);
    if ($confirm) {
        require_sesskey();
        registry::delete($id);
        redirect(
            $baseurl,
            get_string('sourcedeleted', 'local_oercourses', format_string($source->name)),
            null,
            notification::NOTIFY_SUCCESS
        );
    }
    echo $OUTPUT->header();
    echo $OUTPUT->confirm(
        get_string('deletesourceconfirm', 'local_oercourses', format_string($source->name)),
        new moodle_url($baseurl, ['action' => 'delete', 'id' => $id, 'confirm' => 1, 'sesskey' => sesskey()]),
        $baseurl
    );
    echo $OUTPUT->footer();
    die();
}

if ($action !== '') {
    require_sesskey();
    $source = $id ? registry::get($id) : null;
    $name = $source ? format_string($source->name) : '';

    switch ($action) {
        case 'verify':
            try {
                $source = (new license_verifier())->verify($id, false);
                redirect($baseurl, get_string('licensechecked', 'local_oercourses', (object)[
                    'name' => $name,
                    'status' => get_string('status' . $source->licensestatus, 'local_oercourses'),
                ]), null, notification::NOTIFY_SUCCESS);
            } catch (moodle_exception $e) {
                redirect($baseurl, get_string('licensecheckfailed', 'local_oercourses', (object)[
                    'name' => $name,
                    'error' => $e->getMessage(),
                ]), null, notification::NOTIFY_ERROR);
            }
            break;

        case 'approve':
            try {
                registry::approve_license($id);
            } catch (moodle_exception $e) {
                redirect($baseurl, $e->getMessage(), null, notification::NOTIFY_ERROR);
            }
            redirect(
                $baseurl,
                get_string('licenseapproved', 'local_oercourses', $name),
                null,
                notification::NOTIFY_SUCCESS
            );
            break;

        case 'enable':
        case 'disable':
            registry::set_enabled($id, $action === 'enable');
            redirect(
                $baseurl,
                get_string('source' . $action . 'd', 'local_oercourses', $name),
                null,
                notification::NOTIFY_SUCCESS
            );
            break;

        case 'savepolicy':
            $values = [];
            foreach (helper::POLICY_SETTINGS as $setting) {
                $values[$setting] = optional_param($setting, 0, PARAM_BOOL);
            }
            $changed = helper::save_policy($values);
            redirect(
                $baseurl,
                get_string($changed ? 'policysaved' : 'policyunchanged', 'local_oercourses'),
                null,
                $changed ? notification::NOTIFY_SUCCESS : notification::NOTIFY_INFO
            );
            break;

        case 'restorecatalogue':
            $added = catalog_seeder::seed(true);
            redirect(
                $baseurl,
                get_string('catalogrestored', 'local_oercourses', $added),
                null,
                $added ? notification::NOTIFY_SUCCESS : notification::NOTIFY_INFO
            );
            break;

        default:
            throw new moodle_exception('invalidaction', 'error', $baseurl);
    }
}

registry_viewed::create(['context' => $context])->trigger();

$report = system_report_factory::create(sources::class, $context);

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('registry', 'local_oercourses'));
echo html_writer::tag('p', get_string('registryintro', 'local_oercourses'), ['class' => 'lead']);

echo $OUTPUT->render(new registry_summary(registry::count_by_status(), helper::is_enabled()));

echo $OUTPUT->render(new registry_panels(helper::policy()));

echo html_writer::start_div('d-flex flex-wrap justify-content-end gap-2 mb-3 local-oercourses-actions');
echo $OUTPUT->single_button(
    new moodle_url($baseurl, ['action' => 'restorecatalogue']),
    get_string('restorecatalogue', 'local_oercourses'),
    'post'
);
echo html_writer::end_div();

echo $report->output();
echo $OUTPUT->footer();
