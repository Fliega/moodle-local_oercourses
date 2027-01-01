<picture><source media="(prefers-color-scheme: dark)" srcset="docs/images/hero-dark.svg"><img src="docs/images/hero-light.svg" width="100%" alt="OER course generator. Files from two repositories, CC BY-SA 4.0 and MIT, become a hidden Moodle course under CC BY-SA 4.0. A third repository with a NoDerivatives licence is blocked."></picture>

<p align="center">
<a href="https://github.com/Fliega/moodle-local_oercourses/releases"><img src="docs/images/button-download.svg" width="124" alt="Download"></a>
<a href="docs/content-generation.md"><img src="docs/images/button-build.svg" width="142" alt="How it builds"></a>
<a href="docs/reference.md#known-limitations"><img src="docs/images/button-limits.svg" width="178" alt="Before you trust it"></a>
</p>

Good course material lies on GitHub, for example *Dive into Deep Learning* or the Microsoft curricula. Copying it into Moodle
takes time, and the licence of the mixture is easy to get wrong. This plugin reads the licence first and builds the course
second. You search, pick files and arrange them; cron makes the course and keeps it hidden until you show it.

| The repository says | Then |
|---|---|
| CC BY, CC BY-SA, CC0, MIT, Apache, GPL | it can be used |
| NonCommercial | an administrator decides |
| No licence, or one that is not recognised | it waits until its authors add one |
| NoDerivatives | it is blocked |
| Licences that cannot be mixed, such as GPL with CC BY-SA | no course is built from the two together |

The check runs again every week. It does not replace a legal review.

<details>
<summary><b>What is in the finished course</b>: Books, quizzes, a glossary, assignments</summary>

<br>

Each file becomes a Book with its images, formulas and the attribution. Python cells can run in the browser of the learner.
Defined terms and short code cells become quiz questions; with fewer than three usable questions there is no quiz. Notebooks
made for nbgrader become assignments with a rubric. Their solutions stay public on GitHub, and students can find them there.

</details>

<details>
<summary><b>When the authors change their text</b>, you are told, and your own edits stay</summary>

<br>

A daily task compares the Books with GitHub. A Book nobody has edited is updated in place when you ask for it. For an edited
one, the new version is added as a hidden copy. Quizzes, glossary and assignments are not updated.

</details>

<details>
<summary><b>What it starts with</b>: twelve repositories on AI and data science</summary>

<br>

The plugin contains only their addresses, no content. Administrators can add other public repositories, and may allow
teachers to do so. GitHub is the only supported host.

</details>

<details>
<summary><b>What leaves your site</b></summary>

<br>

Requests to GitHub with repository names and file paths. The browsers of learners load Python from jsDelivr, unless you set
your own copy. No AI service is needed. If you switch on the optional AI drafts, titles and text of the files go to the AI
provider of your Moodle.

</details>

**Install** the ZIP under *Site administration > Plugins > Install plugins* on Moodle 4.5 to 5.3. The server needs cron and
access to `api.github.com` and `raw.githubusercontent.com`. The builder is behind *Build from OER* on the page for new courses.

## Quality

<details>
<summary>352 unit tests, and courses of up to 60 files built from the real sources. Licences were not checked by a lawyer.</summary>

<br>

| What | How much (version 1.0.3; the rows marked * were measured with 1.0.0) |
|---|---|
| Unit tests | 352 tests with 2,489 checks, Moodle 4.5 and 5.3, each on PostgreSQL and MariaDB |
| Browser tests | 23 scenarios with 340 steps in Chrome on Moodle 4.5 and 5.3, with accessibility checks; in Firefox with version 1.0.1 |
| JavaScript | 12 tests of the scripts of the page with Node |
| Real sources * | 878 files indexed; courses of 40 and 60 files; one course of 37 files from eight repositories; one whole repository with 1,300 chapters and 455 images |
| Outages (0.4.6) | GitHub refusing, hanging, slow, and answering with an error |
| AI drafts (0.4.6) | a 7B model on a laptop; also switched off, hanging, and giving invalid or malicious text |
| Rights (0.4.6) | every page as visitor, student, teacher, tutor, course creator, manager and administrator |

Not tested: Safari, real phones, H5P flashcards, and AI services outside of the own network. Try it on your own site first; the
[test plan](docs/TEST_PLAN.md) has all cases.

</details>

---

[Reference](docs/reference.md) | [Changes](CHANGELOG.md) | [Help](SUPPORT.md) | [Security](SECURITY.md) | [Contribute](CONTRIBUTING.md) | [GPL v3 or later](LICENSE), by [Fliega](http://fliega.com), no warranty
