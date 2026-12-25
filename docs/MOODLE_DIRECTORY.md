# Listing for the Moodle plugins directory

## Name

OER course generator: build courses from GitHub

## Short summary

Build Moodle courses from open educational resources on GitHub, with licence checks and attribution. Turns Markdown and Jupyter notebooks into books, quizzes and assignments. No AI needed. Alpha release for Moodle 4.5 to 5.3.

## Description

Good open textbooks on machine learning, statistics and programming are published on GitHub. Bringing one into Moodle means copying chapters, repairing formulas and images, and finding out whether two sources with different licences may be combined. OER course generator does the copying and checks the licences first.

### Licences are checked before the build

The plugin has a registry of sources. It starts with twelve openly licensed repositories on AI and STEM subjects, and administrators can add others. For each source, the plugin reads the licence through GitHub and repeats the check every week.

- Licences that forbid adaptations are blocked.
- NonCommercial, missing or unknown licences wait for a decision by an administrator.
- For a course with several sources, the resulting licence is worked out. Combinations that do not fit together are refused.

Every book chapter names its source, author and licence. The check is a help for your decision and does not replace a legal review.

### What a generated course contains

- One book for each file, with images, formulas and notebook outputs
- Question bank entries and quizzes made from definitions, code outputs and exercises in the text
- A course glossary, and flashcards if the H5P type Dialog Cards is installed
- Assignments with a rubric from notebooks in nbgrader format
- Completion conditions, so that a section opens after the previous one

Python examples can be run in the browser of the learner. The code runs in an isolated frame without access to Moodle.

### How teachers use it

They search the catalogue in English or German, pick modules from one or more sources and arrange them in sections. Cron builds the course in the background. It stays hidden from students until somebody has checked it and shows it.

When a source changes later, the teachers get a notification and can update the books. If a teacher has edited a book, the new version is added as a hidden copy, so the edits are kept.

### Rights

Managers look after the registry and approve licences. Managers and course creators can build courses in their categories. Repositories outside the registry are off by default. If an administrator allows them, managers can add them after accepting a notice on legal responsibility.

### Connections to other servers

- Your server contacts GitHub with repository names and file paths. No user data is sent.
- With the default settings, browsers of learners load the Python runtime from the public jsDelivr network, which then sees their IP address. You can host a copy yourself or switch the Python runner off.
- Images above the size limit are not copied. They are linked from GitHub, so the browser loads them there.

### Personal data

The plugin stores who added or changed a source and who requested a course. For repositories outside the registry, it also stores the accepted notice with time and IP address. It stores no data about learners. The Privacy API exports these records. After a deletion request, the user and the IP address are removed, while the record of sources and licences stays with the course.

### Optional AI additions

These are off by default. With a provider under Site administration > AI, the plugin can write short introductions for mixed sections and draft questions for teachers to review. Module titles and text from the open sources are sent to that provider. The person who requests the course must have accepted the AI policy.

### Start in five steps

1. Install the plugin on a staging site and make sure that cron runs and the server can reach GitHub.
2. Open Site administration > Plugins > Local plugins > OER course generator > OER source registry and check the sources.
3. Wait until cron has indexed them.
4. Choose Build from OER on the page My courses or when adding a course.
5. Check the finished course, then make it visible.

### Please note

- This is an alpha release and not yet meant for production sites.
- GitHub is the only supported host.
- A quiz is built only if a module offers at least three suitable questions.
- Updates change books, but no quizzes, glossary entries or assignments.
- Solutions of nbgrader assignments remain public in the original repository, where students can find them.

## Tags

open educational resources, OER, course generator, GitHub, Creative Commons, Jupyter notebook, open textbooks, licence check

## Links

- Source code: https://github.com/Fliega/moodle-local_oercourses
- Documentation: https://github.com/Fliega/moodle-local_oercourses#readme
- Issue tracker: https://github.com/Fliega/moodle-local_oercourses/issues
