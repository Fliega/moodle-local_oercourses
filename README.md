<!--
  local_oercourses README.
  @copyright  2026 Fliega {@link https://github.com/Fliega}
  @author     Fliega
  @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
-->
# OER course generator (local_oercourses)

Build Moodle courses from openly licensed university material, with the licence checks done for you.

![Moodle 4.5 to 5.3](https://img.shields.io/badge/Moodle-4.5%20to%205.3-f98012)
![PHP 8.1+](https://img.shields.io/badge/PHP-8.1%2B-777bb4)
[![Moodle plugin CI](https://github.com/Fliega/moodle-local_oercourses/actions/workflows/ci.yml/badge.svg)](https://github.com/Fliega/moodle-local_oercourses/actions/workflows/ci.yml)
![License GPL v3+](https://img.shields.io/badge/license-GPLv3%2B-blue)

Universities and open projects publish excellent course material on GitHub: Dive into Deep Learning, the Hugging Face
courses, Stanford CS231n notes, the Microsoft curricula. Turning that material into a Moodle course by hand takes days,
and getting the licences right is easy to get wrong. `local_oercourses` keeps a curated, licence-checked registry of
such repositories and assembles native Moodle courses from them: Books, quizzes, glossaries, assignments and
completion paths. The core needs no AI service; an optional bridge to the Moodle AI subsystem adds drafts for
teachers to review.

## Features

**Governance**

- **Source registry** for administrators, built on Report builder: search, filter, sort and download sources; add,
  edit, enable, disable and delete them. Each source has an audit log built from the standard log.
- **Curated catalogue** of twelve openly licensed AI and STEM repositories, seeded on install. The plugin ships only
  pointers (a JSON manifest), never third-party content.
- **Licence gatekeeper**: reads each licence through the GitHub API, falls back to the licence text and
  `CITATION.cff`, and classifies it. NoDerivatives is blocked, NonCommercial and unknown licences need review,
  permissive, ShareAlike and copyleft licences are approved. Weekly re-checks keep the status current.
- **Licence resolution for remixes**: CC BY + CC BY-SA gives a CC BY-SA course; combinations that cannot be mixed
  are refused before anything is built.
- **Scan before adding** and a **governance policy** panel (custom repositories, legal responsibility notice).

**Course building**

- **Indexer** pinned to commits: lists Markdown and Jupyter files, skips unchanged blobs, tags each module with
  frameworks (PyTorch, TensorFlow, JAX, scikit-learn and more), difficulty, GPU needs and whether its code runs in
  the browser.
- **Smart search**: titles, chapter headings, learning objectives, imported libraries, subjects and repository
  names, in English and German. Abbreviations (NLP, CNN, LLM), translations (neuronale Netze, Statistik), plurals,
  umlauts and British or American spelling all match; results are ranked, and when no module matches every word
  the builder shows the closest ones instead of an empty page. It also says how much of the catalogue is indexed
  and lets administrators index missing sources at once.
- **Course builder** for teachers in a course category: search the catalogue, collect modules from several
  repositories in a cart, arrange them into sections, and request a course. It is built in the background with a
  progress page and created hidden, so teachers can check it before students see it.
- **Book builder**: one Book per file, one chapter per heading, maths kept for MathJax, images and notebook outputs
  stored as Moodle files with licence and author (`@@PLUGINFILE@@`), links between files turned into links between
  Books, attribution on every chapter, and Colab and download links for notebooks.
- **Accessibility fixes**: heading levels without gaps and alt text from captions, titles or file names.
- **In-browser Python**: code cells get Run and Edit buttons that use Pyodide (WebAssembly) in an isolated frame
  without access to the Moodle page or session. Code that needs heavy
  frameworks or a GPU shows a Colab link instead.

**Assessment and sequencing**

- **Question bank**: matching questions from defined terms, "What does this code print?" questions from short,
  self-contained notebook cells, and essay questions from exercise lists (kept out of the quiz, for teachers).
- **Quizzes** with random questions per module, a pass grade and completion on passing.
- **Course glossary** with the terms of all modules.
- **H5P flashcards** (Dialog Cards) when the content type is installed on the site.
- **nbgrader assignments**: notebooks with solution markers become an assignment with the starter notebook, a
  rubric and a hidden solution file. The Book shows the starter version without links to the
  original notebook. The upstream file with the solutions stays public on GitHub, and the attribution links to it.
- **Completion chain**: Books complete on view, quizzes on pass, assignments on submission; each section opens once
  the previous one is complete.

**Maintenance and extensions**

- **Upstream diff watcher**: a daily task compares generated Books with their upstream files and notifies the
  teachers. The *OER updates* page of the course shows what changed, links to the GitHub diff and offers to update.
  Books nobody edited are updated in place; edited Books get a hidden copy with the new version, so teacher work is
  never overwritten.
- **Competencies**: one framework per source and one competency per module, described by the learning objectives
  found in the file, linked to the course and completed with the module's closing activity.
- **Custom repositories** for teachers, when the site allows it: same licence gate, visible to the teacher who added
  them, with a logged legal responsibility notice.
- **Optional AI enrichment** through `\core_ai\manager`: section introductions for sections that combine sources, and
  draft conceptual questions in a separate category. Off by default, marked as AI-assisted, attribution kept.

Every action fires a Moodle event. Work done by cron is logged as automatic and never attributed to the admin account.

## Use cases

- A data science department builds "Grundlagen des maschinellen Lernens" from three repositories in an afternoon,
  with quizzes and a completion path, and the licence stated correctly.
- An OER coordinator curates which repositories the institution trusts and blocks material that may not be adapted.
- A teacher keeps a course current: when Dive into Deep Learning fixes a chapter, the course shows "Update available".
- A privacy-minded or offline-first site uses the plugin with no AI provider at all.

## Screenshots

![Course builder: a German search finds English material, ranked, with the cart on the right](docs/screenshots/builder.png)

![The "Build from OER" button and notice on the new course page](docs/screenshots/newcourse.png)

![Progress of a course request](docs/screenshots/job.png)

![A generated course with quiz, glossary, assignment and completion chain](docs/screenshots/activities.png)

![A generated Book with attribution](docs/screenshots/book.png)

![Upstream changes of a course](docs/screenshots/updates.png)

![Adding a custom repository](docs/screenshots/import.png)

![OER source registry](docs/screenshots/registry.png)

![Scanning a repository before adding it](docs/screenshots/scan.png)

![Audit log of a source](docs/screenshots/auditlog.png)

## Requirements

- Moodle 4.5 LTS to 5.3 (`$plugin->requires = 2024100700`).
- PHP as required by your Moodle version (8.1 or later).
- Outbound HTTPS to `api.github.com` and `raw.githubusercontent.com` for licence checks, indexing and building.
- Cron, for indexing, course building and upstream checks.
- Optional: the H5P Dialog Cards content type for flashcards; enabled competencies for the competency mapping; an AI
  provider with text generation for the enrichment.
- The Python runner loads Pyodide from jsDelivr by default. Set *Pyodide URL* to a local copy for closed networks. The
  server with the copy must send `Access-Control-Allow-Origin: *`, because the code runs in an isolated frame.

## Installation

1. Copy the plugin to `local/oercourses` (Moodle 4.5 and 5.0) or `public/local/oercourses` (Moodle 5.1 and later).
2. Visit *Site administration > Notifications*, or run `php admin/cli/upgrade.php`.
3. Open *Site administration > Plugins > Local plugins > OER course generator > OER source registry*.
4. Teachers with *Build courses from approved OER sources* find a **Build from OER** button on the course
   listing, course management, *My courses* and *Add a new course* pages, and the builder in the "More" menu of
   every course category where they may build courses.

The catalogue is seeded during installation and every approved source is queued for indexing at once, so the
builder fills up as soon as cron has processed the ad hoc tasks (`php admin/cli/cron.php`, or
`php admin/cli/adhoc_task.php --execute`). Until then the builder shows how many sources are indexed, and
administrators can queue missing ones with **Index now**.

## Configuration

*Site administration > Plugins > Local plugins > OER course generator > Settings*

| Setting | Default | Purpose |
| --- | --- | --- |
| Enabled | On | Off stops all tasks, outbound requests and teacher pages. |
| Offer the builder when creating courses | On | The "Build from OER" button and the notice on the new course page. |
| Allow teachers to add custom repositories | Off | Lets users with `local/oercourses:usecustomrepos` add public GitHub repositories that pass the licence check. |
| Require a legal responsibility notice | On | Custom repositories need an accepted notice, logged with user, time and IP address. |
| Check new sources automatically | On | Queue a licence check when a source is added or its repository changes. |
| GitHub token | empty | Optional read-only token; raises the GitHub rate limit from 60 to 5,000 requests an hour. |
| Request timeout | 15 s | How long to wait for GitHub. |
| Preferred framework | PyTorch | Which tab of multi-framework books (such as D2L) is used. |
| Files indexed per source, file and asset size limits | 400, 5 MB, 5 MB | Bounds for large repositories. |
| Build quizzes, glossary, flashcards, assignments | On | The activities built next to each Book. |
| Chain sections with completion | On | Completion tracking and section restrictions in generated courses. |
| Questions per quiz, quiz pass grade | 10, 60 % | Quiz settings. |
| Watch upstream changes | On | Daily comparison with upstream files and teacher notifications. |
| Map modules to competencies | Off | Competency frameworks per source. |
| AI enrichment | Off | Optional section introductions and draft questions through the AI subsystem. |
| Python runner, Pyodide URL | On, jsDelivr | In-browser code cells. |

## Uninstalling

Use *Site administration > Plugins > Plugins overview > Uninstall*. All tables, settings, tasks, capabilities and
cached data are removed. Generated courses, their activities and competency frameworks stay.

## Capabilities

| Capability | Context | Default roles | Purpose |
| --- | --- | --- | --- |
| `local/oercourses:managesources` | System | Manager | Manage the registry and approve licences. |
| `local/oercourses:generatecourses` | Category | Manager, Course creator | Build courses from approved sources. |
| `local/oercourses:usecustomrepos` | Category | Manager | Add repositories that are not in the registry. |

The *OER updates* page of a course uses the core capability `moodle/course:manageactivities`.

## Web services

None. All pages are server-rendered forms that work without JavaScript; the Python runner is the only JavaScript.

## Privacy

The plugin stores who added or changed a registry source, and who requested a course together with the legal
acknowledgement and IP address for custom repositories. The privacy provider exports this data and anonymises it on
deletion: the rows stay as the licence audit trail of each course, but the user id becomes 0 and the IP address is
removed. Requests to GitHub contain repository names and file paths only. The AI enrichment, when turned on, sends
module text and titles to the configured AI provider under the site's AI policy.

## Backup and restore

Generated modules keep their upstream file, commit and content hash. This mapping is part of course backups (as
repository URL and branch) and is restored when the target site has the same source in its registry, so the restored
course is watched for upstream changes too. The registry and the generation audit trail are site-level data and are
not part of course backups.

## Security

- HTML from repositories is cleaned before it is stored in Books, questions and glossary entries. Markup that Moodle
  does not allow, such as scripts and embedded frames, is removed.
- Only images (PNG, JPEG, GIF, SVG, WebP) are copied from repositories, at most 500 MB per course.
- Disabling a source, or losing its licence approval, also stops waiting course requests and offered updates.
- Each user can have five course requests waiting at a time.

## Known limitations

- GitHub is the only supported host.
- Questions come only from what the material provides: defined terms, short printable cells and exercise lists.
  Many repositories have few of them, and then no quiz is built for a module (at least three gradable questions are
  needed).
- Updates apply to Books. Quizzes, glossary entries and assignments built next to a Book are not changed by an update.
- Repositories with several licence files are classified by the licence GitHub detects. Check such sources by hand.
- Behat scenarios that need JavaScript (accessibility checks) run in CI only; the other scenarios and all PHPUnit
  tests were run on Moodle 4.5 and 5.3 during development.

## Roadmap

- GitLab and other Git hosts.
- Badges for completed courses, and citation lists from `.bib` and `CITATION.cff` files.
- IMS Common Cartridge export.
- A notation cheat sheet for maths-heavy chapters.

## Contributing

Issues and pull requests are welcome. Code must pass `moodle-plugin-ci` (code checker with no warnings, PHPDoc,
PHPUnit and Behat).

## License

GNU GPL v3 or later. Author: [Fliega](https://github.com/Fliega).

Use at your own risk.
