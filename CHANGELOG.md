# Changelog

## 1.0.3 (2027-01-01)

### Fixed

- *My course requests* tells people who may not build courses that they have no permission. They saw an empty list before. Nothing
  of others was shown. People who have lost the right still find their earlier requests.
- Templates name the copyright and the licence.
- A source without a licence, or with one that is not recognised, could be approved and was offered to teachers, although no
  course could be built from it. Only NonCommercial licences can be approved now. The registry says what to do instead. The
  update puts such sources back to *Needs review*; courses are not changed.
- A licence with the "Commons Clause", which forbids selling, was taken for the licence below it, for example MIT. It counts as
  not recognised now. Sources that are in the registry already are corrected at their next weekly check, or with *Check licence*.

## 1.0.2 (2027-01-01)

### Security

- The certificate of GitHub is checked for every request, and a redirect is only followed to GitHub itself.
- A small notebook that names one image many thousand times is refused. Before, it used up the memory of the server.
- A notebook with a solution marker of nbgrader but no end marker gave the solution to the students. Now everything behind
  the marker is left out.

### Fixed

- After a long break, *Edit source* and *Add a repository* lead back to the same form once people have logged in again.
- A short failure of GitHub no longer empties the index of a source or reports all generated Books as removed upstream.
- When GitHub limits downloads for a while, the work is done again a few minutes later.
- Two images with the same name in different folders both appear in a Book. Update or build affected Books again.
- Names of courses, sections and sources, subjects and searches keep the text after a sign as in "p<0.05".
- In the course builder, adding a module keeps the names typed so far, the category and the search. *Enter* in a name saves
  the plan.
- Python code that never ends can be ended with *Stop*.
- Licence files with old character encodings are recognised. Course names that are too long are reported next to the field.
  Damaged data in a backup no longer stop the restore.

## 1.0.1 (2026-12-31)

### Fixed

- Wide images were cut off in the chapters of a book. They now shrink to the width of the page. Books built earlier get this when they are
  built again.

## 1.0.0 (2026-12-27)

First stable version.

### Fixed

- Images that a notebook names by their full address on GitHub are stored in the course, if they belong to the same
  repository. Before, they stayed links, so that browsers of learners loaded them from GitHub. In a course from "Zero to
  Mastery PyTorch" this was about every second image. Books built earlier get the images when they are built again.

## 0.4.6 (2026-12-26)

### Fixed

- Cron no longer hangs for minutes when GitHub is slow, refuses connections or does not answer. After three requests
  without an answer, all tasks of the plugin pause for a minute, one run of the index takes about a minute at most, and
  the next run continues where it stopped. Files that could not be read during an outage are read again; before, they
  were missing from the search until their repository changed. A long run is continued as often as needed, also when every
  file is read again.
- A course requested during an outage waits and is built when GitHub answers again. Before, the request failed after
  minutes and left an empty course that kept the short name. Requests that were lost while the plugin was turned off or
  the server restarted end with a message instead of waiting for ever.
- An AI service that is down, breaks the connection or never answers no longer stops a course: requests end after three
  minutes, after two failures the course is finished without AI texts, and the request says so.
- Images whose description contains a formula were shown with the rest of the description as text next to them, and
  labels of formulas (`:eqlabel:`) appeared in Books made from Dive into Deep Learning. A background task repairs the
  Books built earlier.
- A list directly after a paragraph, a quote or indented code, without an empty line, was shown as running text. It is now a
  list, as on GitHub. Books built earlier get it with the next update of their source file.
- Formulas that were shown as source text are now formulas: numbers such as `$1$` or `$0.5$`, formulas across a line break, and
  those with doubled backslashes, which the Stanford CS231n notes use throughout. Titles of chapters such as "$p$-value" lose
  their dollar signs.
- Books made from the JAX tutorials showed the settings of notebook cells and lines such as `+++ {"id": ...}`, and their Python
  code was not marked as Python.
- Chapters of Dive into Deep Learning ended with a stray colon.
- Long file names in the attribution were cut off on a phone.
- An update of a Book that was interrupted, for example by a time limit, left the Book empty.
- In a copied or restored course, Books that nobody had edited counted as edited when they contained links to other
  modules, so updates only added hidden copies.
- Titles, definitions, learning objectives and AI texts were cut off at a comparison such as "p<0.05".
- Teachers were told that a file had been removed upstream when GitHub only shortened the list of files.
- The reason why a repository is refused is a sentence and no longer a code word.
- Long file paths pushed the "Add to course" buttons over the edge of a phone.
- Managers without site configuration no longer get a link to the settings, which they could not open.
- A source whose newest commit is very large, such as "Zero to Mastery PyTorch", could not be indexed or checked for updates
  ("response too large"). GitHub is now asked only for the number of the commit, not for all its changes.
- A teacher who added a repository that a colleague had added before was told that its modules would appear, but never saw
  them. Now a message says that the repository is registered and whom to ask. A repository whose owner was deleted goes to the
  next teacher who adds it.
- One damaged notebook, for example with a text in the place of its outputs, stopped the index of the whole repository and the
  build of the course. Now the damaged part is left out. A file that cannot be read at all counts as failed, and the others are
  read, whatever error the file causes.
- A long Markdown text with a "<" and the name of an HTML tag, but without the ">" near it, could not be converted, because it
  used up the memory for patterns in PHP. It is now converted in a slower way. A text that is still too much is reported as
  unreadable instead of appearing in the Book without its contents.
- A waiting request was still built after the person had lost the right to build courses in the category. It now ends
  with a message. The same goes for modules of repositories the person added, when the right to add repositories was taken
  away in all categories. The course builder says so as well.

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
