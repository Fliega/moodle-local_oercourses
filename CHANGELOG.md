# Changelog

## 0.4.5 (2026-12-25)

### Fixed

- The page with updates of the sources no longer ends with an error when the course is hidden or the login has expired.
- On Moodle 4.5, managers without site configuration find the source registry and the course builder in the administration
  menu.
- Names with characters such as `&` are shown correctly on the pages and in messages.
- The course builder fits the screen of a phone.

## 0.4.4 (2026-12-24)

### Fixed

- "Map modules to competencies" links the modules of a new course to their competencies. Since the first release, the
  setting had no effect.
- "AI enrichment" writes the introductions of sections that combine sources, and draft questions for each module. Both
  were missing as well. **If this setting is on, titles and text of the modules are now sent to the AI provider of the
  site.** Turn it off if you do not want that.
- When one of the last steps of a course fails, the request ends with a warning instead of an error.

### Changed

- Competencies are linked only when the person who requested the course may manage the competencies of the course, and
  only when the framework is visible.

Courses built earlier are not changed.

## 0.4.3 (2026-12-23)

### Security

- The attribution of nbgrader assignments names the notebook, but no longer links to it: the upstream file holds the
  solutions. The repository, the commit and the licence are still given. Version 0.4.2 had removed only the notebook
  buttons.
- After the upgrade, a background task removes these links from generated Books, assignments, quizzes, questions,
  glossary entries and section texts. H5P flashcards built earlier keep the address in their licence details; delete
  and rebuild them if that matters.

## 0.4.2 (2026-12-23)

### Security

- HTML from repositories is cleaned before it is stored in Books, questions and glossary entries. After the upgrade, a
  background task cleans the Books and questions built by earlier versions, and removes copied files that are not images.
- Python code of generated Books runs in a sandboxed frame without access to the Moodle page, the session or the site.
  A self-hosted Pyodide copy needs the header `Access-Control-Allow-Origin: *`, and an https site needs an https address.
- Only images are copied from repositories, checked by file name and content.
- Waiting course requests and offered updates stop when their source is disabled or loses its licence approval.
- Books of nbgrader assignments no longer link to the upstream notebook with the solutions.
- Repositories that GitHub reports as private are refused, also when the site's token could read them.

### Changed

- Downloads stop as soon as they exceed the size limit.
- At most 500 MB of images are copied per course, and each user can have five course requests waiting.

### Fixed

- Accessibility: licence, branch and commit codes have enough contrast on tinted backgrounds.
