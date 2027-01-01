# Test plan

Tester: ______  Date: ______  Version: ______  Browser: ______  Site: ______

Tick the boxes in your own copy. "Auto" names the automatic test that covers the case as well.

## Setup

- Moodle 4.5 to 5.3 with PostgreSQL or MariaDB. Debugging level DEVELOPER, as the script below needs it.
- The server can reach `api.github.com` and `raw.githubusercontent.com`. Without a token, GitHub answers 60 requests an
  hour to one address: index one source at a time, or set a read-only token.
- Cron does not have to run by itself. After each step that queues work, run
  `php admin/cli/adhoc_task.php --execute` (from Moodle 5.1 on, the path starts with `public/admin`).
- For the AI cases, an AI provider with text generation under *Site administration > AI*. A local model through an
  interface like that of OpenAI is enough. The person who requests the course has accepted the AI policy.
- For the flashcards, the H5P content type Dialog Cards.

The course of the test plan needs no GitHub:

```bash
cd local/oercourses
php tests/fixtures/seed_courses.php --password=<password for the new users>
```

It prints the names of the users and the address of the course. `--modules=400` makes a larger one.

## Test data

| What | Name | For |
|---|---|---|
| People | `creator…` (course creator in one category), `teacher…`, `student…`, all called O'Brien | roles, names |
| Source | "Open statistics …", CC BY 4.0, 60 files `lessons/001.md` to `060.md` | search, build |
| Each file | title "Lesson 1: is n<30 enough? A & B", a formula, a link to the next lesson, three terms, an exercise, Python code | special characters, questions |
| Course | "Statistics A & B …" with the sections "Part A & B" and "Übung 你好" | updates, backup |
| Upstream | `001.md` is changed, `002.md` is gone | *OER updates* |
| Real source | Hugging Face Diffusion Models Class (10 files), Dive into Deep Learning (202 files, many formulas) | real GitHub |

For the licence cases, use repositories of your own with one Markdown file and one of these licence files: MIT, CC BY 4.0,
CC BY-NC 4.0, CC BY-ND 4.0, "All rights reserved", none. One more is private.

## Automatic tests

| What | Command, from the Moodle root | Passed when |
|---|---|---|
| Unit tests | `vendor/bin/phpunit --testsuite local_oercourses_testsuite` | no failures |
| One test | `vendor/bin/phpunit --filter test_interrupted_update local/oercourses/tests/sync/upstream_test.php` | OK |
| Browser tests | `php admin/tool/behat/cli/run.php --tags=@local_oercourses` | 23 scenarios passed |
| JavaScript tests | `node --test 'tests/js/*.test.mjs'` in the folder of the plugin, Node 22.15 or newer | no failure |
| Code | `moodle-plugin-ci phpcs --max-warnings 0`, also `phplint`, `phpmd`, `phpdoc`, `validate`, `savepoints`, `mustache`, `grunt` | no error, no warning |

No automatic test uses the network.

## Short round

- [ ] TP-01 As a manager, *Site administration > Plugins > Local plugins > OER course generator > OER source registry* lists
  the catalogue, each source with its licence.
- [ ] TP-02 As the course creator, open *More > Build from OER* in the category "Statistics & data". Search for `lesson`. The titles
  show "n< 30" and "A & B".
- [ ] TP-03 *Add to course* for three lessons. The counter shows 3, the licence of the course is CC-BY-4.0.
- [ ] TP-04 Rename the first section, add a second one, move a lesson down with the arrow, remove one.
- [ ] TP-05 Enter a full and a short name, *Build course*. The page of the request says that it waits.
- [ ] TP-06 Run the ad hoc tasks. The request is "Ready" and the course is hidden.
- [ ] TP-07 Open a Book: chapters, formula, code with *Run* and *Edit*, and the source with commit and licence below each chapter.
- [ ] TP-08 *Run* prints `True`.
- [ ] TP-09 In the seeded course, *More > OER updates* shows one changed and one removed file.
- [ ] TP-10 *Keep as is* for the removed one. It is no longer offered.
- [ ] TP-11 As the student, the builder, the registry and *OER updates* are refused.
- [ ] TP-12 As the teacher, the page of the request of the course creator (`job.php?id=…`) is refused.

## Registry (manager)

- [ ] TP-20 *Scan repository* with the address of your MIT repository: name, description and licence are found. Save. The source is
  approved and indexed with the next tasks. Auto: `registry.feature`.
- [ ] TP-21 The same with the NC repository: "Needs review". *Approve licence after review* offers it in the builder.
- [ ] TP-116 The same with the unlicensed repository: "Needs review", without *Approve licence after review*. The scan says that the
  authors have to add a licence. Open the approval address of the NC source with the id of this one: refused with a reason.
  Auto: `registry.feature`, `registry_test`.
- [ ] TP-117 A repository with "Commons Clause" above the MIT text is not recognised. Auto: `license_verifier_test`.
- [ ] TP-118 Approve the unlicensed repository with 1.0.2, then update: it waits for review again and the builder no longer offers
  it. The NC repository stays approved. Auto: `install_test`.
- [ ] TP-22 The ND repository is blocked and cannot be approved.
- [ ] TP-23 `https://gitlab.com/a/b`, `https://github.com.example.org/a/b`, `javascript:alert(1)`: "Enter a GitHub repository URL".
- [ ] TP-24 Change the branch of a source to one that does not exist. The index says that there is no such branch, and the
  modules found before stay.
- [ ] TP-25 Disable a source with a waiting course request. The request does not use it. Auto: `course_assembler_test`.
- [ ] TP-26 Delete a source. Courses built from it stay. The audit log of another source shows who changed what.
- [ ] TP-27 Turn the plugin off. A manager without site configuration sees the notice without a link to the settings, an
  administrator with it. Turn it on again: waiting requests are built.
- [ ] TP-101 Edit a source, end the session in another tab, save and log in: back at the same source with its old name. Auto:
  `journeys.feature`.
- [ ] TP-102 Name a source "Is n<30 enough? A & B": list, audit log and builder show all of it. Auto: `registry_test`.
- [ ] TP-103 Rename the repository on GitHub, then *Check licence* with the old address: it still works. Auto:
  `github_client_test`.

## Adding a repository (course creator with the right to import)

- [ ] TP-30 With the policy off, *Add a repository* says that it is turned off.
- [ ] TP-31 With the policy on, the notice has to be ticked. Without the tick, nothing is stored.
- [ ] TP-32 MIT and CC BY are added. NC, ND, unlicensed and "All rights reserved" are refused, each with the reason as a
  sentence. Auto: `custom_import_test`.
- [ ] TP-33 The private and a deleted repository: "GitHub has no public repository at this address."
- [ ] TP-34 A second course creator adds the repository from TP-32: a message says that it is already registered and to ask an
  administrator, nothing is changed. Delete the data of the first one (*Data requests*) and try again: the second one now
  finds the modules. The same after deleting the account of the first one. Auto: `custom_import_test`.
- [ ] TP-35 Request a course from a repository you added. Before the ad hoc tasks run, a manager takes the right
  `local/oercourses:usecustomrepos` away in every category, because the right in one of them is enough. The request fails and
  says that you may no longer build from your repositories. The course builder shows the same message.
  Auto: `test_lost_right_for_own_repositories`.
- [ ] TP-104 Open *Add a repository* from the second category and do as in TP-101: the form is there again. Auto:
  `journeys.feature`.

## Building courses (course creator)

- [ ] TP-39 Request a course. Before the ad hoc tasks run, a manager removes your role in the category. The page of the request says
  that you may no longer build there, and no course appears. The same after deleting the category.
  Auto: `test_lost_right_stops_queued_job`.

- [ ] TP-40 Combine CC BY and CC BY-SA: the licence of the course is CC-BY-SA-4.0. A combination that is not allowed cannot be
  built.
- [ ] TP-41 A short name that exists: the message stands next to the field, and the cart is kept.
- [ ] TP-42 Double click on *Build course*: one request, not two.
- [ ] TP-43 Dive into Deep Learning, chapter "Geometry and Linear Algebraic Operations": the picture of the angle has no stray text
  such as "We will see this angle" beside it, and no `:eqlabel:` stands below a formula. Auto: `parsers_test`, `repair_formulas_test`.
- [ ] TP-99 Build a course from one lesson of "Zero to Mastery PyTorch", which names its images by their full address. The page source
  of the chapters has them as `pluginfile.php`. Only the badge "Open in Colab" comes from another server. Auto:
  `course_assembler_test`.
- [ ] TP-44 The glossary of the seeded course has "a result with p<0.05 in the chosen test" in full. Auto: `parsers_test`.
- [ ] TP-45 A notebook with solution markers of nbgrader becomes an assignment. Students see the starter notebook and no link to the
  file with the solutions. Auto: `extensions_test`.
- [ ] TP-46 With *Chain sections with completion*, the second section opens for a student once the first is complete.
- [ ] TP-47 Six requests at once: the sixth is refused.
- [ ] TP-48 Put a notebook into your repository whose JSON has `"outputs": "42"` in one cell and `"attachments": "a.png"` in another.
  Index the source and build a course from this file and a second one. Both Books are there, with the code of the damaged
  cell. A notebook without `cells` counts as failed in the index, the other files are found. Auto: `parsers_test`, `indexer_test`.
- [ ] TP-49 Build a Book from a README with "You need:" and directly below it "- Python", "- NumPy". The Book shows a list. A line
  "1986. What a year" in the middle of a paragraph stays text, and so do lines with "-" in code, tables and formulas.
  Two more places for a list: below "> Text:" with "> - one", and below a quote with "- one". Auto: `parsers_test`.
- [ ] TP-37 Add two files to your repository: `long.md` with "Use <table to" and 5,000 words after it, and `broken.md` with "Text
  <table that never ends" and 200,000 words after it. Index the source: `long.md` is found, `broken.md` counts as failed, all
  other files are there. If a file only becomes unreadable after it was put into the course, the request names it with "could
  not be read" and the other Books are built. Auto: `parsers_test`, `indexer_test`, `course_assembler_test`.
- [ ] TP-38 Build Books from these files and look at them at 390 and 1366 pixels. Auto: `parsers_test`.
  Dive into Deep Learning, "Statistics": numbers such as 1 and 0.05 have no dollar signs, a chapter is called "p-value", no colon
  stands below "Discussions".
  Stanford CS231n, "Linear classify": all formulas in the text are set as formulas, no `\\(` is left.
  JAX AI Stack, "JAX for PyTorch users": the code starts with `import jax`, without lines such as `id:` or `+++`.
  A price in another file ("$5 and $10") keeps its dollar signs.
- [ ] TP-100 Chapter with an image wider than the page, at 1366 and 390 pixels: the whole image is visible. *Automatic: test_images_fit*
- [ ] TP-105 Type the name of the course, choose a category and search, then add two modules: all of it stays. *Enter* in the
  name of a section removes nothing. Auto: `journeys.feature`.
- [ ] TP-106 Add the same module in two tabs: it is in the course once. Auto: `journeys.feature`.
- [ ] TP-107 A chapter with `week1/plot.png` and `week2/plot.png` shows both pictures. Auto: `course_assembler_test`.
- [ ] TP-108 Notebook with a saved picture of 3 MB: picture and text are complete. Auto: `course_assembler_test`, with 2 MB.
- [ ] TP-109 "### BEGIN SOLUTION" without an end: the starter notebook ends there. Auto: `question_extractor_test`.
- [ ] TP-111 Open a Python cell, run `while True: pass`, press *Stop* and run other code, in Chrome and in Firefox. Auto:
  `builder.feature`, `runner.test.mjs`.

## Updates and copies (teacher)

- [ ] TP-50 *Update* a changed lesson nobody edited: the Book has the new text and the same address. Auto: `upstream_test`.
- [ ] TP-51 Edit a chapter, change the file upstream, *Check now*. The page offers *Add updated copy*. The copy is hidden, your
  text stays. Auto: `upstream_test`.
- [ ] TP-52 Copy the course, then copy the copy. *OER updates* lists the same modules. After a change upstream, a Book nobody
  edited offers *Update*, also when it links to other lessons. Auto: `backup_restore_test`.
- [ ] TP-53 The teacher gets one notification for each new commit, not one a day.
- [ ] TP-110 Open *OER updates* in two tabs. *Keep as is* in the first, then *Update* in the second: a message, the Book is
  unchanged. Auto: `journeys.feature`.

## AI enrichment

- [ ] TP-60 Turn it on, build a course that combines two sources in one section. The section has an introduction marked as
  AI-assisted with its sources, and the question bank a category "…: AI-assisted drafts".
- [ ] TP-61 Look into the log of the model. It received titles and text of the modules, no name, address or user name.
- [ ] TP-62 The model answers with HTML, with JSON that has three options or an answer number 9: these questions are left out, and
  no markup of the answer is active. Auto: `competency_ai_test`.

## Failures

- [ ] TP-70 Block `api.github.com` and `raw.githubusercontent.com` in the firewall (packets dropped, not refused) and run the task
  *Refresh the index of OER sources* and the ad hoc tasks. The first index task ends after 45 seconds with the default
  timeout, the others at once. The modules stay in the search. Unblock: the next run reads what was missing. Auto: `outage_test`.
- [ ] TP-78 Limit the connection so that one file takes about eight seconds, and index a repository with 36 files. Run cron every
  15 seconds. Each run reads 6 to 8 files, one task *Index an OER source* waits for the next part, and after the last file none
  is left. The same with *force* (task data `{"sourceid":…,"force":true}`): each file is read once more, not twice.
  Auto: `outage_test`.
- [ ] TP-71 Request a course while GitHub is blocked. The request says that it is started again. There is no course yet. After
  unblocking, the next run builds it under the same short name. Auto: `course_assembler_test`.
- [ ] TP-72 *Check now* while GitHub is blocked: a message, no change of the status.
- [ ] TP-73 Turn the model off, and then let it accept requests without answering. The course is finished both times, the second one
  after 6 minutes at most, and the request says that the AI service did not answer. Auto: `competency_ai_test`.
- [ ] TP-74 End the process of the ad hoc task in the middle of a build. At the next run, the request ends with "interrupted".
- [ ] TP-75 Log out in a second tab, then press *Add to course*. Moodle asks for the login, nothing is changed.
- [ ] TP-76 Open `sources.php?action=delete&id=1&confirm=1` and `updates.php?id=…&action=check` without `sesskey`: refused.
- [ ] TP-77 Block the address of Pyodide in the browser and press *Run*: a message, and the button works again.
- [ ] TP-79 Index a repository whose newest commit changes many files, for example "Zero to Mastery PyTorch" from the catalogue.
  The index is complete, and *Check now* gives no message. A branch that does not exist is still reported as missing, and the
  limit of GitHub as such. Auto: `outage_test`.
- [ ] TP-112 Put a server with a certificate of its own between Moodle and GitHub: the request is refused, and no token is
  sent.
- [ ] TP-119 Open `job.php` without a number. The student, a guest and a teacher without the role of course creator are refused. A
  course creator without a request reads "You have not requested any courses yet." Take the role of a course creator with
  requests away: their list is still there. Auto: `job_manager_test`, `journeys.feature`.
- [ ] TP-113 The list of files answers 200 with `{"message":"Server Error"}`: the search is unchanged and nobody is notified.
  Auto: `github_client_test`.
- [ ] TP-114 GitHub answers 429 while a course is built: it is built at a later run. Auto: `github_client_test`.
- [ ] TP-115 Open builder, registry, forms and updates by their address as student and as guest: refused. Auto:
  `journeys.feature`.

## Appearance

- [ ] TP-80 Builder, registry, *OER updates* and a request at 390, 768, 1366 and 1920 pixels, light and dark. Nothing reaches over the
  edge, also with a file name of 60 letters without a space. The tables scroll in themselves on the phone.
- [ ] TP-81 The builder with the keyboard only, and with a screen reader: each *Add to course* names its module.

## Update from the published version

- [ ] TP-90 Install 0.4.5, index the catalogue, build a course from Dive into Deep Learning. Update. The task *Repair formulas in
  generated Books* runs once, unedited Books still count as unedited, all other courses are the same as before. The next index
  run compares every source once more and changes nothing.

## Real test

Moodle 5.3 with PostgreSQL, 40 other plugins, 15 sources, 878 indexed modules, a 7B model on a laptop. GitHub was used for
the first index of the catalogue; the outages, licences and upstream changes ran against a local server that answers like
GitHub. To repeat it:

1. Install the plugin, run the tasks until the 12 sources are indexed.
2. As a manager, build a course of 40 modules from Dive into Deep Learning, one of 60 from ML for Beginners.
3. Open the course, ten Books and *OER updates* as manager, teacher and student.
4. Go through TP-30 to TP-33 and TP-50 to TP-53 with a small repository of your own.
5. Go through TP-60 to TP-62 and all cases under "Failures".
6. Back up and restore the course twice.
7. Build one course of 37 files from eight sources of the catalogue: Dive into Deep Learning, Stanford CS231n, JAX AI Stack,
   Zero to Mastery PyTorch, ML for Beginners, Data Science for Beginners, and the two courses of Hugging Face with files in
   Spanish, French, Chinese and Russian. Open all chapters at 390 and 1366 pixels. Look for source text of lists, formulas and
   tables, missing pictures, and parts that reach over the edge.

| Measured with 0.4.6, 26 December 2026 | Result | Limit |
|---|---|---|
| Index of 202 files, first time | 58 s with GitHub | one run 75 s, then the next one continues |
| Index of an unchanged source | below 0.1 s | 5 s |
| Server that does not answer, first source and each further one | 45 s, 0 s | 60 s, 1 s |
| Course requests from Dive into Deep Learning and ML for Beginners (204 and 150 activities) | 47 s, 18 s | 5 min |
| Builder with 878 modules, *OER updates* with 40 Books | 0.2 s each | 2 s |
| Course with one AI introduction and drafts for 4 modules | 52 s | 180 s for one answer |
| The same with a model that never answers | 362 s | 6 min 30 s |
| Repair of 52 Books out of 373 | 0.1 s | 1 min |
| Whole repository "Zero to Mastery PyTorch", 71 files, 1,300 chapters, 455 images (version 1.0.0): index, build | 29 s, 110 s | 10 min |
| Markdown file of 78 KB that needs the slower way of conversion (27 December 2026) | 0.1 s | 10 s |

## Tracing a bug

- *My course requests* shows the notes of a request. The table `local_oercourses_jobs` holds status, message and the
  selection.
- *Site administration > Server > Tasks > Task logs*, filter `oercourses`: each index run prints added, unchanged and failed files.
- The audit log of a source has the time of each index run and licence check.
- *OER updates* finds nothing: does the row in `local_oercourses_sync` have a `latestsha`, and is the source still enabled?
- "the rate limit was reached": wait an hour, or set a token.
- A module is missing from the search: compare the file size with the limit, and look for the file in the task log.
- A report needs the versions of Moodle and the plugin, the address of the repository, the path of the file, the notes of the
  request and the task log. Remove the token.
