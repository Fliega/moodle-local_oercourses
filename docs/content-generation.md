# Content generation

This page describes in detail how sources are checked and how courses are built and updated. The [README](../README.md)
has the overview.

## Licence checks

- The licence of each source is read through the GitHub API. If GitHub reports none, the plugin uses the licence text
  and `CITATION.cff`.
- NoDerivatives licences are blocked, because building a course is an adaptation.
- NonCommercial licences need a decision by an administrator.
- Sources without a licence, or with one that is not recognised, cannot be approved. Nobody has allowed their use. A licence
  with the "Commons Clause" counts as not recognised.
- Public domain dedications and permissive, ShareAlike and copyleft licences are approved.
- Licences are checked again every week.
- For courses with several sources, the resulting licence is determined before the build. For example, CC BY and CC
  BY-SA result in a CC BY-SA course. Combinations that cannot be mixed are refused.

## Indexing

- The index is pinned to a commit. It lists Markdown and Jupyter files and skips files that have not changed.
- Each module is tagged with frameworks (PyTorch, TensorFlow, JAX, scikit-learn and others), difficulty, GPU needs and
  whether its code runs in the browser.
- Translations and housekeeping files of a repository are left out.

## Search

- The search covers titles, chapter headings, learning objectives, imported libraries, subjects and repository names, in
  English and German.
- Abbreviations (NLP, CNN, LLM), translations (neuronale Netze, Statistik), plurals, umlauts, and British and American
  spelling are matched. Results are ranked.
- When no module matches every word, the builder shows the closest modules.
- The builder shows how much of the catalogue is indexed. Administrators can queue missing sources with *Index now*.

## Books

- Each file becomes one Book, with one chapter per heading.
- Mathematical notation is kept for MathJax.
- Images and notebook outputs are stored as Moodle files with licence and author.
- Links between files become links between Books.
- Every chapter carries the attribution. Notebooks also have Colab and download links.
- Heading levels are corrected so that none is skipped. Missing alternative text is taken from captions, titles or file
  names.
- Python code cells have *Run* and *Edit* buttons. The code runs with Pyodide (WebAssembly) in the browser, in an
  isolated frame without access to the Moodle page or session. Code that needs large frameworks or a GPU has a Colab
  link instead.

## Questions, glossary and assignments

- **Question bank:** matching questions from defined terms, questions about the output of short, self-contained notebook
  cells, and essay questions from exercise lists. Essay questions are not used in the quiz.
- **Quizzes:** random questions per module, a pass grade, and completion on passing. A quiz needs at least three
  gradable questions.
- **Glossary:** one course glossary with the terms of all modules.
- **H5P flashcards:** Dialog Cards for modules with at least three terms, when the content type is installed on the
  site.
- **nbgrader assignments:** a notebook with solution markers becomes an assignment with the starter notebook, a rubric
  and a hidden solution file. The Book shows the starter version. The attribution names the original
  notebook and links to the repository, not to the file. The file contains the solutions and stays public on GitHub.

## Completion

Books are completed by viewing, quizzes by passing and assignments by submitting. Each section opens once the previous
one is complete.

## Upstream updates

- A daily task compares generated Books with their upstream files and notifies the teachers.
- The *OER updates* page of the course lists the changes, links to the comparison on GitHub and offers the update.
- Books that nobody has edited are updated in place. For edited Books, a hidden copy with the new version is added, so
  changes made by teachers are not overwritten.

## Competencies

When enabled, each source has one competency framework and each module one competency, described by the learning
objectives found in the file. The competencies are linked to the course and completed with the closing activity of the
module, which needs *Chain sections with completion*. Courses built from the same files share the competencies.

The person who requests the course needs the capability `moodle/competency:coursecompetencymanage` in the course, which
editing teachers have by default. When an administrator hides the framework of a source, its modules are not linked.

## AI enrichment

The enrichment is off by default and uses the AI subsystem of Moodle (`\core_ai\manager`). It adds two kinds of content,
both marked as AI-assisted and with the attribution kept:

- Introductions for sections that combine sources. The prompt contains the section title and the titles and source names
  of the modules.
- Draft conceptual questions in a separate question category for teachers to review. The prompt contains the title and
  up to 6,000 characters of the text of a module.

It is used only when a provider for text generation is available and the user who requested the course has accepted the
AI policy of the site.
