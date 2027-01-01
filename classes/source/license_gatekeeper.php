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

/**
 * SPDX and Creative Commons licence rules: classification, detection and compatibility of combined sources.
 *
 * This class is pure logic with no database or network access, so every rule can be unit tested. It is
 * deliberately conservative: anything it cannot classify with confidence goes to an administrator for review
 * rather than being approved.
 *
 * @package    local_oercourses
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class license_gatekeeper {
    /** @var string Not checked yet. */
    public const STATUS_PENDING = 'pending';
    /** @var string Usable for course generation. */
    public const STATUS_APPROVED = 'approved';
    /** @var string Needs an explicit administrator decision. */
    public const STATUS_REVIEW = 'review';
    /** @var string Never usable: derivatives are not allowed. */
    public const STATUS_BLOCKED = 'blocked';

    /** @var string Public domain dedications and no-attribution licences. */
    public const FAMILY_PUBLIC = 'public';
    /** @var string Attribution only: CC BY and permissive code licences. */
    public const FAMILY_BY = 'by';
    /** @var string Creative Commons ShareAlike. */
    public const FAMILY_BYSA = 'bysa';
    /** @var string Copyleft code licences (GPL family, MPL, EPL). */
    public const FAMILY_COPYLEFT = 'copyleft';
    /** @var string Creative Commons NonCommercial. */
    public const FAMILY_BYNC = 'bync';
    /** @var string Creative Commons NonCommercial-ShareAlike. */
    public const FAMILY_BYNCSA = 'byncsa';
    /** @var string Any NoDerivatives licence. */
    public const FAMILY_ND = 'nd';
    /** @var string No licence found or not recognised. */
    public const FAMILY_UNKNOWN = 'unknown';

    /** @var string[] Public domain and no-attribution identifiers. */
    private const PUBLIC_IDS = ['CC0-1.0', 'UNLICENSE', 'PDDL-1.0', '0BSD', 'MIT-0', 'CC-PDDC'];

    /** @var string[] Permissive code and data licences that only require attribution. */
    private const PERMISSIVE_IDS = [
        'MIT', 'APACHE-2.0', 'BSD-2-CLAUSE', 'BSD-3-CLAUSE', 'ISC', 'ZLIB', 'BSL-1.0', 'PSF-2.0', 'PYTHON-2.0',
        'UPL-1.0', 'ODC-BY-1.0', 'CDLA-PERMISSIVE-2.0',
    ];

    /** @var string Identifier for licences restricted by the Commons Clause, which has none of its own. */
    public const COMMONS_CLAUSE = 'LicenseRef-Commons-Clause';

    /** @var string Pattern for copyleft code licences. */
    private const COPYLEFT_PATTERN = '/^(A|L)?GPL-[23]\.0(-ONLY|-OR-LATER)?$|^LGPL-2\.1(-ONLY|-OR-LATER)?$|^MPL-2\.0$|^EPL-2\.0$/';

    /**
     * Normalises an SPDX identifier for comparison.
     *
     * @param string|null $spdx Identifier as reported upstream
     * @return string Upper case identifier, empty when none
     */
    public static function normalise(?string $spdx): string {
        return strtoupper(trim((string)$spdx));
    }

    /**
     * Returns the licence family of an SPDX identifier.
     *
     * @param string|null $spdx SPDX identifier
     * @return string One of the FAMILY_* constants
     */
    public static function family(?string $spdx): string {
        $id = self::normalise($spdx);
        if ($id === '' || $id === 'NOASSERTION' || $id === 'OTHER' || $id === 'NONE') {
            return self::FAMILY_UNKNOWN;
        }
        if (in_array($id, self::PUBLIC_IDS, true)) {
            return self::FAMILY_PUBLIC;
        }
        if (in_array($id, self::PERMISSIVE_IDS, true)) {
            return self::FAMILY_BY;
        }
        if (preg_match(self::COPYLEFT_PATTERN, $id)) {
            return self::FAMILY_COPYLEFT;
        }
        if (preg_match('/^CC-BY(-NC)?(-ND|-SA)?-\d\.\d(-[A-Z]+)?$/', $id, $matches)) {
            $nc = !empty($matches[1]);
            $variant = $matches[2] ?? '';
            if ($variant === '-ND') {
                return self::FAMILY_ND;
            }
            if ($variant === '-SA') {
                return $nc ? self::FAMILY_BYNCSA : self::FAMILY_BYSA;
            }
            return $nc ? self::FAMILY_BYNC : self::FAMILY_BY;
        }
        return self::FAMILY_UNKNOWN;
    }

    /**
     * Decides whether a single source licence can be used.
     *
     * NoDerivatives sources are blocked because building a course is an adaptation. NonCommercial licences need an
     * administrator, who knows whether the site is used commercially. Sources without a recognised licence wait until their
     * authors add one, see can_be_approved().
     *
     * @param string|null $spdx SPDX identifier
     * @return array{status: string, family: string, reason: string}
     */
    public static function classify(?string $spdx): array {
        $family = self::family($spdx);
        switch ($family) {
            case self::FAMILY_ND:
                return ['status' => self::STATUS_BLOCKED, 'family' => $family, 'reason' => 'noderivatives'];
            case self::FAMILY_BYNC:
            case self::FAMILY_BYNCSA:
                return ['status' => self::STATUS_REVIEW, 'family' => $family, 'reason' => 'noncommercial'];
            case self::FAMILY_UNKNOWN:
                $reason = self::normalise($spdx) === '' ? 'unlicensed' : 'unrecognised';
                return ['status' => self::STATUS_REVIEW, 'family' => $family, 'reason' => $reason];
            case self::FAMILY_BYSA:
                return ['status' => self::STATUS_APPROVED, 'family' => $family, 'reason' => 'sharealike'];
            case self::FAMILY_COPYLEFT:
                return ['status' => self::STATUS_APPROVED, 'family' => $family, 'reason' => 'copyleft'];
            case self::FAMILY_PUBLIC:
                return ['status' => self::STATUS_APPROVED, 'family' => $family, 'reason' => 'publicdomain'];
            default:
                return ['status' => self::STATUS_APPROVED, 'family' => $family, 'reason' => 'permissive'];
        }
    }

    /**
     * Whether an administrator may approve a licence after review.
     *
     * Only the question of commercial use can be answered by an administrator. Without a licence, or with one that is not
     * recognised, the authors have not allowed any use, and nobody here can do it for them.
     *
     * @param string|null $spdx SPDX identifier
     * @return bool
     */
    public static function can_be_approved(?string $spdx): bool {
        $decision = self::classify($spdx);
        return $decision['status'] === self::STATUS_REVIEW && $decision['family'] !== self::FAMILY_UNKNOWN;
    }

    /**
     * Describes what a licence allows, for the scan result and the registry.
     *
     * Unknown licences allow nothing: without a licence the default is "all rights reserved".
     *
     * @param string|null $spdx SPDX identifier
     * @return array{known: bool, derivatives: bool, commercial: bool, sharealike: bool, attribution: bool}
     */
    public static function permissions(?string $spdx): array {
        $family = self::family($spdx);
        $nc = str_contains(self::normalise($spdx), '-NC');
        $rules = [
            self::FAMILY_PUBLIC => [true, true, true, false, false],
            self::FAMILY_BY => [true, true, true, false, true],
            self::FAMILY_BYSA => [true, true, true, true, true],
            self::FAMILY_COPYLEFT => [true, true, true, true, true],
            self::FAMILY_BYNC => [true, true, false, false, true],
            self::FAMILY_BYNCSA => [true, true, false, true, true],
            self::FAMILY_ND => [true, false, !$nc, false, true],
            self::FAMILY_UNKNOWN => [false, false, false, false, false],
        ];
        [$known, $derivatives, $commercial, $sharealike, $attribution] = $rules[$family];
        return compact('known', 'derivatives', 'commercial', 'sharealike', 'attribution');
    }

    /**
     * Resolves the licence of a course built from several sources.
     *
     * Rules: any ND source or unrecognised licence stops the build. ShareAlike propagates to the output.
     * NonCommercial combined with ShareAlike (CC BY-SA) or a copyleft code licence is incompatible, and so are two
     * different copyleft licences. Attribution-only sources produce CC BY 4.0, public domain only produces CC0.
     *
     * @param string[] $spdxids SPDX identifiers of all selected sources
     * @return array{ok: bool, spdx: ?string, reason: string, moodlelicense: string}
     */
    public static function resolve(array $spdxids): array {
        $fail = fn(string $reason): array => ['ok' => false, 'spdx' => null, 'reason' => $reason,
            'moodlelicense' => 'unknown'];
        $done = fn(string $spdx, string $reason): array => ['ok' => true, 'spdx' => $spdx, 'reason' => $reason,
            'moodlelicense' => self::moodle_license($spdx)];

        if (!$spdxids) {
            return $fail('nosources');
        }

        $families = [];
        $copyleft = [];
        foreach ($spdxids as $spdx) {
            $family = self::family($spdx);
            $families[$family] = true;
            if ($family === self::FAMILY_COPYLEFT) {
                $copyleft[self::normalise($spdx)] = $spdx;
            }
        }

        if (isset($families[self::FAMILY_ND])) {
            return $fail('noderivatives');
        }
        if (isset($families[self::FAMILY_UNKNOWN])) {
            return $fail('unrecognised');
        }

        $nc = isset($families[self::FAMILY_BYNC]) || isset($families[self::FAMILY_BYNCSA]);
        if ($nc) {
            if (isset($families[self::FAMILY_BYSA]) || $copyleft) {
                return $fail('incompatible');
            }
            if (isset($families[self::FAMILY_BYNCSA])) {
                return $done('CC-BY-NC-SA-4.0', 'noncommercial');
            }
            return $done('CC-BY-NC-4.0', 'noncommercial');
        }

        if ($copyleft) {
            // CC BY-SA 4.0 to GPLv3 is one-way compatible only for some uses; leave such mixes to a person.
            if (count($copyleft) > 1 || isset($families[self::FAMILY_BYSA])) {
                return $fail('mixedcopyleft');
            }
            return $done((string)reset($copyleft), 'copyleft');
        }
        if (isset($families[self::FAMILY_BYSA])) {
            return $done('CC-BY-SA-4.0', 'sharealike');
        }
        if (isset($families[self::FAMILY_BY])) {
            return $done('CC-BY-4.0', 'permissive');
        }
        return $done('CC0-1.0', 'publicdomain');
    }

    /**
     * Maps an SPDX identifier to a licence short name of Moodle's File API.
     *
     * Moodle ships the 4.0 Creative Commons licences only; earlier versions map to the 4.0 entry of the same
     * family, which the attribution footer then names precisely.
     *
     * @param string|null $spdx SPDX identifier
     * @return string Short name from the core license table
     */
    public static function moodle_license(?string $spdx): string {
        $id = self::normalise($spdx);
        if (preg_match('/^CC-BY-NC-ND-/', $id)) {
            return 'cc-nc-nd-4.0';
        }
        if (preg_match('/^CC-BY-ND-/', $id)) {
            return 'cc-nd-4.0';
        }
        if (preg_match('/^CC-BY-NC-SA-/', $id)) {
            return 'cc-nc-sa-4.0';
        }
        if (preg_match('/^CC-BY-NC-/', $id)) {
            return 'cc-nc-4.0';
        }
        if (preg_match('/^CC-BY-SA-/', $id)) {
            return 'cc-sa-4.0';
        }
        if (preg_match('/^CC-BY-/', $id)) {
            return 'cc-4.0';
        }
        if (self::family($id) === self::FAMILY_PUBLIC) {
            return 'public';
        }
        return 'unknown';
    }

    /**
     * Detects a licence from the text of a LICENSE file.
     *
     * Used when the upstream API reports NOASSERTION, which happens for several Creative Commons texts.
     *
     * @param string $text Licence file content
     * @return string|null SPDX identifier, or null when not recognised
     */
    public static function detect_from_text(string $text): ?string {
        // Older licence files are not always UTF-8, for example with a name such as "Müller" in the copyright line.
        $text = preg_replace('/\s+/u', ' ', fix_utf8($text));
        if (stripos($text, 'Commons Clause') !== false) {
            // The clause takes the right to sell out of the licence it stands with, so the rest of the text no longer counts.
            return self::COMMONS_CLAUSE;
        }
        $head = substr($text, 0, 4000);

        $ccpatterns = [
            '/Attribution-NonCommercial-NoDeriv(?:ative)?s (\d\.\d)/i' => 'CC-BY-NC-ND-%s',
            '/Attribution-NonCommercial-ShareAlike (\d\.\d)/i' => 'CC-BY-NC-SA-%s',
            '/Attribution-NoDeriv(?:ative)?s (\d\.\d)/i' => 'CC-BY-ND-%s',
            '/Attribution-NonCommercial (\d\.\d)/i' => 'CC-BY-NC-%s',
            '/Attribution-ShareAlike (\d\.\d)/i' => 'CC-BY-SA-%s',
            '/Creative Commons Attribution (\d\.\d)|\bAttribution (\d\.\d) International/i' => 'CC-BY-%s',
        ];
        foreach ($ccpatterns as $pattern => $format) {
            if (preg_match($pattern, $head, $matches)) {
                $version = $matches[1] !== '' ? $matches[1] : ($matches[2] ?? '');
                return sprintf($format, $version);
            }
        }

        if (preg_match('/\bCC0 1\.0\b|Creative Commons Legal Code CC0/i', $head)) {
            return 'CC0-1.0';
        }
        if (stripos($head, 'This is free and unencumbered software released into the public domain') !== false) {
            return 'Unlicense';
        }
        if (preg_match('/Apache License,? Version 2\.0/i', $head)) {
            return 'Apache-2.0';
        }
        if (preg_match('/GNU AFFERO GENERAL PUBLIC LICENSE Version 3/i', $head)) {
            return 'AGPL-3.0-only';
        }
        if (preg_match('/GNU LESSER GENERAL PUBLIC LICENSE Version 3/i', $head)) {
            return 'LGPL-3.0-only';
        }
        if (preg_match('/GNU GENERAL PUBLIC LICENSE Version 3/i', $head)) {
            return 'GPL-3.0-only';
        }
        if (preg_match('/GNU GENERAL PUBLIC LICENSE Version 2/i', $head)) {
            return 'GPL-2.0-only';
        }
        if (preg_match('/Mozilla Public License,? (?:Version|v\.?) 2\.0/i', $head)) {
            return 'MPL-2.0';
        }
        if (stripos($head, 'Permission is hereby granted, free of charge') !== false) {
            return 'MIT';
        }
        if (stripos($head, 'Redistribution and use in source and binary forms') !== false) {
            return stripos($head, 'Neither the name') !== false ? 'BSD-3-Clause' : 'BSD-2-Clause';
        }
        return null;
    }

    /**
     * Reads the licence from a CITATION.cff file.
     *
     * Supports the scalar form (license: MIT) and the list form, where the first entry is used.
     *
     * @param string $cff CITATION.cff content
     * @return string|null SPDX identifier, or null when absent
     */
    public static function detect_from_citation(string $cff): ?string {
        if (preg_match('/^license:[ \t]*["\']?([A-Za-z0-9.+-]{1,64})["\']?[ \t]*$/m', $cff, $matches)) {
            return $matches[1];
        }
        if (preg_match('/^license:[ \t]*\r?\n[ \t]*-[ \t]*["\']?([A-Za-z0-9.+-]{1,64})["\']?[ \t]*$/m', $cff, $matches)) {
            return $matches[1];
        }
        return null;
    }
}
