# Changelog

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
