# OER course generator for Moodle

A local plugin that builds Moodle courses from openly licensed course material on GitHub and checks the licences of the
sources.

[![CI](https://github.com/Fliega/moodle-local_oercourses/actions/workflows/ci.yml/badge.svg?branch=main)](https://github.com/Fliega/moodle-local_oercourses/actions/workflows/ci.yml)
[![Release](https://img.shields.io/github/v/release/Fliega/moodle-local_oercourses?include_prereleases&label=release)](https://github.com/Fliega/moodle-local_oercourses/releases)
![Moodle 4.5 to 5.3](https://img.shields.io/badge/Moodle-4.5%20to%205.3-f98012)
[![License: GPL v3 or later](https://img.shields.io/badge/license-GPL--3.0--or--later-blue)](LICENSE)

[Features](#features) · [Compatibility](#compatibility) · [Installation](#installation) ·
[Content generation](docs/content-generation.md) · [Changelog](CHANGELOG.md) · [Support](SUPPORT.md)

![Course builder with ranked search results and the selected modules](docs/screenshots/builder.png)

## Overview

Universities and open projects publish course material on GitHub, for example *Dive into Deep Learning*, the Hugging Face
courses, the Stanford CS231n notes and the Microsoft curricula. Transferring such material to Moodle by hand takes time,
and combining sources with different licences is prone to errors. This plugin keeps a registry of repositories with
checked licences and assembles courses from them.

The result is a regular Moodle course with Books, quizzes, a glossary, assignments and completion tracking. Courses are
built by cron and created hidden, so that teachers can check them before learners have access. No AI service is needed. An
optional connection to the Moodle AI subsystem adds drafts for teachers to review.

## Features

### Sources and licences

- Source registry with search, filters, download and an audit log for each source
- Catalogue of twelve openly licensed AI and STEM repositories, added on installation; the plugin contains only
  references, no third-party content
- Automatic licence check: NoDerivatives licences are blocked, NonCommercial and unknown licences need a decision by an
  administrator
- Resulting licence for courses with several sources; combinations that cannot be mixed are refused
- Licence scan before a repository is added, and weekly checks afterwards
- Optional use of custom repositories by teachers, with the same licence check and a logged notice of legal
  responsibility

### Course building

- Search in English and German across titles, headings, learning objectives, libraries and subjects
- Selection of modules from several repositories, arranged into sections
- One Book per file, with images, formulas, notebook outputs, internal links and attribution
- Corrected heading levels, and alternative text for images from captions, titles or file names
- Python code that runs in the browser of the learner, in an isolated frame

### Assessment and maintenance

- Question bank and quizzes with questions taken from the material
- Course glossary, optional H5P flashcards, and assignments from nbgrader notebooks with a rubric
- Sections that open when the previous one is complete
- Daily comparison with the upstream files, notification of teachers, and updates that keep edited Books
- Optional competency frameworks and optional AI drafts, both off by default

[Content generation](docs/content-generation.md) describes these functions in detail.

## Screenshots

**Generated course with quiz, glossary, assignment and completion conditions**

![Generated course with activities and completion conditions](docs/screenshots/activities.png)

**Generated Book with attribution**

![Chapter of a generated Book with source, author and licence](docs/screenshots/book.png)

**Upstream changes of a course**

![Page with changed upstream files and update options](docs/screenshots/updates.png)

**Registry of sources**

![Registry with the licence status of each source](docs/screenshots/registry.png)

| Entry point on the new course page | Progress of a course request | Custom repository |
| --- | --- | --- |
| ![Build from OER button and notice on the new course page](docs/screenshots/newcourse.png) | ![Progress page of a course request](docs/screenshots/job.png) | ![Form for adding a custom repository](docs/screenshots/import.png) |

| Licence scan before adding a source | Audit log of a source |
| --- | --- |
| ![Result of the licence scan of a repository](docs/screenshots/scan.png) | ![Audit log of a source](docs/screenshots/auditlog.png) |

## Compatibility

| | |
| --- | --- |
| Component | `local_oercourses` |
| Install path | `local/oercourses` |
| Moodle | 4.5 LTS to 5.3 LTS |
| PHP | 8.1 or later, as required by the Moodle release |
| Databases | PostgreSQL and MariaDB (tested) |
| Release | 1.0.0 |
| Dependencies | None. Optional: H5P Dialog Cards, an AI provider |

The server needs outbound HTTPS access to `api.github.com` and `raw.githubusercontent.com`, and Moodle cron must be
running. Flashcards need the H5P content type Dialog Cards, the competency mapping needs enabled competencies, and the AI
drafts need an AI provider with text generation.

## Quality

Version 1.0.0, 27 December 2026. Outage, AI and rights were tried with version 0.4.6 on 26 December 2026:

| What | How much |
| --- | --- |
| Unit tests | 287 tests with 2,319 checks on Moodle 5.3 (PostgreSQL and MariaDB) and Moodle 4.5 (PostgreSQL) |
| Browser tests | 11 scenarios in Chrome and in Firefox on Moodle 5.3, in Chrome on Moodle 4.5, with accessibility checks of the builder and the registry |
| Real sources | 878 modules indexed from the catalogue; courses of 40 and 60 modules (204 and 150 activities); a course of 37 files from eight repositories with 458 chapters checked at 390 and 1366 pixels; a whole repository of 71 files with 1,300 chapters and 455 images |
| Outage | GitHub refusing, hanging, answering with an error, and answering slowly, for index, build and updates |
| AI | A 7B model on a laptop; also turned off, hanging, and answering with invalid or malicious text |
| Rights | Pages and actions as visitor, student, teacher, tutor, course creator, manager and administrator |

Not tested: Safari, real phones, flashcards with the H5P content type Dialog Cards, an AI service outside of the own network, and a legal check of the
licences. These figures do not replace a trial on your own site. The [test plan](docs/TEST_PLAN.md) has all cases, the test
data and the measured times.

## Installation

1. Download the ZIP file from the [releases page](https://github.com/Fliega/moodle-local_oercourses/releases) and upload
   it under *Site administration > Plugins > Install plugins*. Alternatively, copy the plugin to `local/oercourses`
   (`public/local/oercourses` in Moodle 5.1 and later).
2. Open *Site administration > Notifications* and complete the installation. The catalogue is added, and its approved
   sources are queued for indexing.
3. Check the sources under *Site administration > Plugins > Local plugins > OER course generator > OER source registry*.

Users with the capability `local/oercourses:generatecourses` find *Build from OER* on the course listing, course
management, *My courses* and *Add a new course* pages, and the course builder in the *More* menu of course categories.
Modules appear in the builder once cron has indexed the sources.

When the plugin is uninstalled, its tables, settings and tasks are removed. Generated courses, their activities and
competency frameworks stay.

## Configuration

*Site administration > Plugins > Local plugins > OER course generator > Settings*

| Setting | Default | Purpose |
| --- | --- | --- |
| Enabled | On | When off, the plugin runs no tasks, sends no requests and hides the teacher pages |
| Offer the builder when creating courses | On | Button and notice on the pages where courses are created |
| Allow teachers to add custom repositories | Off | For users with `local/oercourses:usecustomrepos` |
| Require a legal responsibility notice | On | Acceptance is stored with user, time and IP address |
| Check new sources automatically | On | Licence check when a source is added or its repository changes |
| GitHub token | Empty | Optional read-only token; raises the limit of GitHub from 60 to 5,000 requests an hour |
| Request timeout | 15 seconds | Waiting time for GitHub |
| Preferred framework | PyTorch | Used for books with examples in several frameworks |
| Files indexed, file size, image size | 400, 5 MB, 5 MB | Limits per repository, file and image |
| Quizzes, glossary, flashcards, assignments | On | Activities built next to each Book |
| Chain sections with completion | On | Completion tracking and restrictions in generated courses |
| Questions per quiz, quiz pass grade | 10, 60 % | Quiz settings |
| Watch upstream changes | On | Daily comparison and notification of teachers |
| Map modules to competencies | Off | One competency framework per source |
| AI enrichment | Off | Section introductions and draft questions |
| Python runner, Pyodide URL | On, jsDelivr | Execution of Python code in the browser |

For networks without internet access, *Pyodide URL* can point to a local copy. The server with the copy must send
`Access-Control-Allow-Origin: *`, because the code runs in an isolated frame.

## Capabilities

| Capability | Context | Default roles | Purpose |
| --- | --- | --- | --- |
| `local/oercourses:managesources` | System | Manager | Manage the registry and approve licences |
| `local/oercourses:generatecourses` | Category | Manager, course creator | Build courses from approved sources |
| `local/oercourses:usecustomrepos` | Category | Manager | Add repositories that are not in the registry |

The *OER updates* page of a course uses the core capability `moodle/course:manageactivities`.

## Security and privacy

- HTML from repositories is cleaned before it is stored in Books, questions and glossary entries. Scripts and embedded
  frames are removed.
- Only images (PNG, JPEG, GIF, SVG, WebP) are copied from repositories, at most 500 MB per course. Images from other
  servers, larger images and those beyond this limit stay links, so that browsers load them from there.
- When a source is disabled or loses its licence approval, waiting course requests and offered updates stop.
- Each user can have five course requests waiting at a time.
- The plugin stores who added or changed a source, and who requested a course, with the accepted notice and IP address for
  custom repositories. On deletion, the Privacy API provider replaces the user id with 0 and removes the IP address. The
  rows stay as the licence audit trail of the course.
- Requests to GitHub contain repository names and file paths, and the token if one is set.
- With the default Pyodide URL, the browsers of learners load the Python runtime from the jsDelivr network.
- When AI enrichment is on, module titles and text are sent to the AI provider configured in Moodle.
- The plugin provides no web services. All pages work without JavaScript, except for the Python runner.

## Backup and restore

Course backups contain the upstream file, commit and content hash of each generated Book. A restored course is watched for
upstream changes when the target site has the same source in its registry. The registry and the audit trail belong to the
site and are not part of course backups.

## Known limitations

- GitHub is the only supported host.
- Questions come only from defined terms, short cells with printed output and exercise lists. When a module has fewer than
  three gradable questions, no quiz is built.
- Updates apply to Books. Quizzes, glossary entries and assignments are not changed.
- The solutions of nbgrader assignments stay public in the upstream repository. The attribution has to name the file
  and the repository, so students who look for the solutions can find them, but it does not link to the file.
- Repositories with several licence files are classified by the licence GitHub detects. Check such sources by hand.
- The automatic licence check does not replace a legal review.

## Roadmap

- GitLab and other Git hosts
- Badges for completed courses, and citation lists from `.bib` and `CITATION.cff` files
- IMS Common Cartridge export
- An overview of notation for chapters with many formulas

## Support and contributing

- Questions, bug reports and feature requests: [SUPPORT.md](SUPPORT.md)
- Security problems: [SECURITY.md](SECURITY.md)
- Development and pull requests: [CONTRIBUTING.md](CONTRIBUTING.md)
- Version history: [CHANGELOG.md](CHANGELOG.md)

## License

Copyright 2026 [Fliega](https://github.com/Fliega). Licensed under the [GNU General Public License v3 or later](LICENSE).
Provided without warranty; use at your own risk.
