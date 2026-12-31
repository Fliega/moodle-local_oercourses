# Listing for the Moodle Marketplace

## Name

OER course generator: build courses from GitHub

## Short summary

Build Moodle courses from open educational resources (OER) on GitHub, with licence checks and attribution. Turns Markdown and Jupyter notebooks into books, quizzes and assignments. For Moodle 4.5 to 5.3.

## Description

`Local plugin [local/oercourses]`

The best chapter is in one open textbook, the best exercise in another. Search both, pick what you need, and Moodle builds a course from it. For course creators; no other plugin is needed.

**Highlights**

- **Search**: chapters and notebooks from twelve open sources on AI and data science, or public GitHub repositories you add
- **Licence check**: tells you if the sources may be mixed and which licence your course gets
- **Attribution**: each chapter names its source and authors
- **Books with everything**: text, formulas and pictures become Moodle books, with a glossary
- **Quizzes and assignments**: made from the text and from notebooks, hidden until you have read them
- **Python in the browser**: students run many of the examples right on the page
- **Updates**: Moodle tells you when the authors have changed a chapter, and your own edits stay
- **Outside services**: your server fetches the files from GitHub, and browsers load Python from jsDelivr unless you host it yourself

*Limits: The licence check is a help and no legal advice. Works with GitHub only. Notebooks that need a graphics card open in Colab instead.*

## Pictures

The first picture is the header drawing of the README as a still PNG. The others are screenshots of a running Moodle, in this order:

1. OER course generator. Files from two repositories, CC BY-SA 4.0 and MIT, become a hidden Moodle course under CC BY-SA 4.0. A third repository with a NoDerivatives licence is blocked.
2. A teacher searches for gradient descent. Two of the three modules found are already in the course on the right, which shows the combined licence CC BY-SA 4.0 and the button Build course.
3. The finished course as a student sees it: two books are done, the quiz is still to do, and the next section stays locked until that quiz is complete.
4. A book chapter made from a Markdown file, with its diagram of an error curve, a short explanation and a Python example with the buttons Run and Edit.
5. Three glossary entries taken from the chapters: label, learning rate and local minimum. Below each one stand the source file, its version and the licence.
6. The list of modules with their source files. Two have changed at the source: one can be updated, the other was edited in the course, so its update would be added as a hidden copy.

## Tags

open educational resources, OER, course generator, GitHub, Creative Commons, Jupyter notebook, open textbooks, licence check

## Privacy field

The plugin stores who added or changed a source and who requested a course. For repositories outside the registry it also stores the accepted notice with time and IP address. It stores no data about learners. The server contacts GitHub with repository names and file paths, without user data. With the default settings, browsers of learners load the Python runtime from the public jsDelivr network, which then sees their IP address; you can host a copy or switch the Python runner off. Images that were not copied are loaded from their original server. Optional AI functions are off by default and send module titles and text from the open sources to the AI provider set up in Moodle. The Privacy API supports export, and deletion removes the user and the IP address from the records.

## Links

- Source code: https://fliega.github.io/#plugin=moodle-local_oercourses
- Documentation: https://github.com/Fliega/moodle-local_oercourses#readme
- Issue tracker: https://github.com/Fliega/moodle-local_oercourses/issues
