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

namespace local_oercourses\reportbuilder\local\entities;

use core_reportbuilder\local\entities\base;
use core_reportbuilder\local\filters\boolean_select;
use core_reportbuilder\local\filters\date;
use core_reportbuilder\local\filters\select;
use core_reportbuilder\local\filters\text;
use core_reportbuilder\local\helpers\format;
use core_reportbuilder\local\report\column;
use core_reportbuilder\local\report\filter;
use html_writer;
use lang_string;
use local_oercourses\source\license_gatekeeper;
use stdClass;

/**
 * Report builder entity for registry sources.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class source extends base {
    /** @var string[] Badge colour per licence status. */
    private const STATUS_BADGES = [
        license_gatekeeper::STATUS_APPROVED => 'success',
        license_gatekeeper::STATUS_REVIEW => 'warning',
        license_gatekeeper::STATUS_BLOCKED => 'danger',
        license_gatekeeper::STATUS_PENDING => 'secondary',
    ];

    /**
     * Database tables used by this entity.
     *
     * @return string[]
     */
    protected function get_default_tables(): array {
        return ['local_oercourses_sources'];
    }

    /**
     * Default entity title.
     *
     * @return lang_string
     */
    protected function get_default_entity_title(): lang_string {
        return new lang_string('source', 'local_oercourses');
    }

    /**
     * Adds columns, filters and conditions.
     *
     * @return base
     */
    public function initialise(): base {
        foreach ($this->get_all_columns() as $column) {
            $this->add_column($column);
        }
        foreach ($this->get_all_filters() as $filter) {
            $this->add_filter($filter)->add_condition($filter);
        }
        return $this;
    }

    /**
     * Returns the licence status options.
     *
     * @return string[]
     */
    public static function status_options(): array {
        $options = [];
        foreach (array_keys(self::STATUS_BADGES) as $status) {
            $options[$status] = get_string('status' . $status, 'local_oercourses');
        }
        return $options;
    }

    /**
     * Renders a licence status as a badge.
     *
     * @param string|null $status Status code
     * @return string HTML
     */
    public static function status_badge(?string $status): string {
        $status = $status ?? license_gatekeeper::STATUS_PENDING;
        $colour = self::STATUS_BADGES[$status] ?? 'secondary';
        $label = self::status_options()[$status] ?? s($status);
        return html_writer::span($label, "badge text-bg-{$colour} local-oercourses-status");
    }

    /**
     * Defines the columns.
     *
     * @return column[]
     */
    protected function get_all_columns(): array {
        $alias = $this->get_table_alias('local_oercourses_sources');
        $columns = [];

        $columns[] = (new column('name', new lang_string('sourcename', 'local_oercourses'), $this->get_entity_name()))
            ->add_joins($this->get_joins())
            ->set_type(column::TYPE_TEXT)
            ->add_fields("{$alias}.name, {$alias}.description")
            ->set_is_sortable(true)
            ->add_callback(static function (?string $name, stdClass $row): string {
                $html = format_string((string)$name, true, ['context' => \context_system::instance()]);
                if (!empty($row->description)) {
                    // Not shorten_text(): it takes the "<" of a comparison for a tag.
                    $text = \core_text::strlen($row->description) > 120
                        ? \core_text::substr($row->description, 0, 117) . '...' : $row->description;
                    $html .= html_writer::div(s($text), 'small text-body-secondary');
                }
                return $html;
            });

        $columns[] = (new column(
            'repository',
            new lang_string('repository', 'local_oercourses'),
            $this->get_entity_name()
        ))
            ->add_joins($this->get_joins())
            ->set_type(column::TYPE_TEXT)
            ->add_fields("{$alias}.repourl, {$alias}.repoowner, {$alias}.reponame")
            ->set_is_sortable(true, ["{$alias}.repoowner", "{$alias}.reponame"])
            ->add_callback(static function (?string $url, stdClass $row): string {
                if ($url === null) {
                    return '';
                }
                return html_writer::link(
                    new \moodle_url($url),
                    s($row->repoowner . '/' . $row->reponame),
                    ['target' => '_blank', 'rel' => 'noopener noreferrer']
                );
            });

        $columns[] = (new column('branch', new lang_string('branch', 'local_oercourses'), $this->get_entity_name()))
            ->add_joins($this->get_joins())
            ->set_type(column::TYPE_TEXT)
            ->add_field("{$alias}.branch")
            ->set_is_sortable(true)
            ->add_callback(static fn(?string $branch): string => html_writer::tag('code', s((string)$branch)));

        $columns[] = (new column(
            'subjecttags',
            new lang_string('subjecttags', 'local_oercourses'),
            $this->get_entity_name()
        ))
            ->add_joins($this->get_joins())
            ->set_type(column::TYPE_TEXT)
            ->add_field("{$alias}.subjecttags")
            ->set_is_sortable(true)
            ->add_callback(static fn(?string $tags): string => s((string)$tags));

        $columns[] = (new column('licensespdx', new lang_string('license', 'local_oercourses'), $this->get_entity_name()))
            ->add_joins($this->get_joins())
            ->set_type(column::TYPE_TEXT)
            ->add_fields("{$alias}.licensespdx, {$alias}.licensesource")
            ->set_is_sortable(true)
            ->add_callback(static function (?string $spdx, stdClass $row): string {
                if ($spdx === null || $spdx === '') {
                    return get_string('licensenone', 'local_oercourses');
                }
                $html = html_writer::tag('code', s($spdx));
                if (!empty($row->licensesource)) {
                    $html .= html_writer::div(
                        get_string('licenseorigin' . $row->licensesource, 'local_oercourses'),
                        'small text-body-secondary'
                    );
                }
                return $html;
            });

        $columns[] = (new column(
            'licensestatus',
            new lang_string('licensestatus', 'local_oercourses'),
            $this->get_entity_name()
        ))
            ->add_joins($this->get_joins())
            ->set_type(column::TYPE_TEXT)
            ->add_fields("{$alias}.licensestatus, {$alias}.licensereason")
            ->set_is_sortable(true)
            ->add_callback(static function (?string $status, stdClass $row): string {
                $html = self::status_badge($status);
                if (!empty($row->licensereason)) {
                    $html .= html_writer::div(
                        get_string('reason' . $row->licensereason, 'local_oercourses'),
                        'small text-body-secondary'
                    );
                }
                return $html;
            });

        $columns[] = (new column(
            'licensecheckedat',
            new lang_string('licensecheckedat', 'local_oercourses'),
            $this->get_entity_name()
        ))
            ->add_joins($this->get_joins())
            ->set_type(column::TYPE_TIMESTAMP)
            ->add_field("{$alias}.licensecheckedat")
            ->set_is_sortable(true)
            ->add_callback(static function (?int $time, stdClass $row): string {
                return $time ? format::userdate($time, $row) : get_string('never');
            });

        $columns[] = (new column(
            'isverified',
            new lang_string('isverified', 'local_oercourses'),
            $this->get_entity_name()
        ))
            ->add_joins($this->get_joins())
            ->set_type(column::TYPE_BOOLEAN)
            ->add_field("{$alias}.isverified")
            ->set_is_sortable(true)
            ->add_callback([format::class, 'boolean_as_text']);

        $columns[] = (new column('enabled', new lang_string('enabled', 'local_oercourses'), $this->get_entity_name()))
            ->add_joins($this->get_joins())
            ->set_type(column::TYPE_BOOLEAN)
            ->add_field("{$alias}.enabled")
            ->set_is_sortable(true)
            ->add_callback([format::class, 'boolean_as_text']);

        $columns[] = (new column(
            'timemodified',
            new lang_string('timemodified', 'local_oercourses'),
            $this->get_entity_name()
        ))
            ->add_joins($this->get_joins())
            ->set_type(column::TYPE_TIMESTAMP)
            ->add_field("{$alias}.timemodified")
            ->set_is_sortable(true)
            ->add_callback([format::class, 'userdate']);

        return $columns;
    }

    /**
     * Defines the filters.
     *
     * @return filter[]
     */
    protected function get_all_filters(): array {
        $alias = $this->get_table_alias('local_oercourses_sources');
        $filters = [];

        $filters[] = (new filter(
            text::class,
            'name',
            new lang_string('sourcename', 'local_oercourses'),
            $this->get_entity_name(),
            "{$alias}.name"
        ))
            ->add_joins($this->get_joins());

        $filters[] = (new filter(
            text::class,
            'repository',
            new lang_string('repository', 'local_oercourses'),
            $this->get_entity_name(),
            "{$alias}.repourl"
        ))
            ->add_joins($this->get_joins());

        $filters[] = (new filter(
            text::class,
            'subjecttags',
            new lang_string('subjecttags', 'local_oercourses'),
            $this->get_entity_name(),
            "{$alias}.subjecttags"
        ))
            ->add_joins($this->get_joins());

        $filters[] = (new filter(
            text::class,
            'licensespdx',
            new lang_string('license', 'local_oercourses'),
            $this->get_entity_name(),
            "{$alias}.licensespdx"
        ))
            ->add_joins($this->get_joins());

        $filters[] = (new filter(
            select::class,
            'licensestatus',
            new lang_string('licensestatus', 'local_oercourses'),
            $this->get_entity_name(),
            "{$alias}.licensestatus"
        ))
            ->add_joins($this->get_joins())
            ->set_options_callback([self::class, 'status_options']);

        $filters[] = (new filter(
            boolean_select::class,
            'isverified',
            new lang_string('isverified', 'local_oercourses'),
            $this->get_entity_name(),
            "{$alias}.isverified"
        ))
            ->add_joins($this->get_joins());

        $filters[] = (new filter(
            boolean_select::class,
            'enabled',
            new lang_string('enabled', 'local_oercourses'),
            $this->get_entity_name(),
            "{$alias}.enabled"
        ))
            ->add_joins($this->get_joins());

        $filters[] = (new filter(
            date::class,
            'licensecheckedat',
            new lang_string('licensecheckedat', 'local_oercourses'),
            $this->get_entity_name(),
            "{$alias}.licensecheckedat"
        ))
            ->add_joins($this->get_joins());

        return $filters;
    }
}
